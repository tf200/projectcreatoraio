<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Service;

use DateTimeInterface;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEvent;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEventMapper;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * The Agenda tab's share of the project activity: meetings, from the calendar
 * itself, and date proposals, from the Calendar app's proposal tables.
 *
 * A meeting belongs to a project when its event carries the Calendar fork's
 * X-NEXTCLOUD-PROJECT-ID property. Only the organizer's own changes to their
 * own copy count: the copies the calendar writes into attendees' calendars,
 * and the replies it writes back, are the same meeting again.
 *
 * Proposals have no events of their own, so a background job compares the
 * proposal tables with what it saw last time.
 */
class AgendaActivityService {
	public const PROJECT_ID_PROPERTY = 'X-NEXTCLOUD-PROJECT-ID';
	private const SEEN_KEY = 'agenda_proposals_seen';

	public function __construct(
		private readonly ProjectMapper $projectMapper,
		private readonly ProjectActivityService $activity,
		private readonly ProjectActivityEventMapper $eventMapper,
		private readonly IDBConnection $db,
		private readonly IAppConfig $appConfig,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
		private readonly ProjectAccessService $access,
	) {
	}

	/**
	 * A calendar object was created, changed or deleted.
	 *
	 * @param 'created'|'updated'|'deleted' $change
	 * @param array<string, mixed> $calendarData
	 * @param array<string, mixed> $objectData
	 */
	public function handleCalendarObject(string $change, array $calendarData, array $objectData, ?IUser $actor): void {
		if ($actor === null) {
			return;
		}
		$owner = (string)($calendarData['principaluri'] ?? '');
		if ($owner !== 'principals/users/' . $actor->getUID()) {
			return;
		}
		$ics = (string)($objectData['calendardata'] ?? '');
		if ($ics === '' || !str_contains($ics, self::PROJECT_ID_PROPERTY)) {
			return;
		}

		try {
			$meeting = self::readMeeting($ics);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not read a calendar object for the project activity', ['exception' => $e]);
			return;
		}
		if ($meeting === null) {
			return;
		}
		// Anyone can put a project number in their own event; only someone
		// who can see the project adds to its activity.
		$project = $this->projectMapper->find($meeting['projectId']);
		if (!$project instanceof Project || !$this->access->canView($actor->getUID(), $project)) {
			return;
		}

		$email = strtolower(trim((string)$actor->getEMailAddress()));
		$isOrganizer = $meeting['organizer'] === '' || ($email !== '' && $meeting['organizer'] === $email);
		$payload = [
			'uid' => $meeting['uid'],
			'title' => $meeting['title'],
			'start' => $meeting['start'],
			'allDay' => $meeting['allDay'],
		];

		if (!$isOrganizer) {
			// An attendee's answer in their own calendar.
			$response = $email !== '' ? ($meeting['attendance'][$email] ?? '') : '';
			if ($change === 'updated' && in_array($response, ['ACCEPTED', 'DECLINED', 'TENTATIVE'], true)) {
				$this->activity->recordMerged($project, ProjectActivityService::EVENT_MEETING_ANSWERED, ProjectActivityService::SOURCE_AGENDA,
					$actor->getUID(), $actor->getDisplayName(), $payload + ['response' => strtolower($response)], $meeting['uid']);
			}
			return;
		}

		if ($change === 'deleted' || $meeting['cancelled']) {
			$this->activity->record($project, ProjectActivityService::EVENT_MEETING_DELETED, ProjectActivityService::SOURCE_AGENDA, $actor, $payload);
			return;
		}

		// A proposal turned into a meeting may update the placeholder it had
		// put in the calendar instead of creating an event; the first time a
		// meeting is seen, it is new.
		if ($change === 'created' || $this->findMeetingEvent($project, $meeting['uid']) === null) {
			$this->activity->record($project, ProjectActivityService::EVENT_MEETING_CREATED, ProjectActivityService::SOURCE_AGENDA, $actor, $payload);
			return;
		}
		// A meeting moved to another time is a milestone; keep where it was.
		$previousStart = $this->lastKnownStart($project, $meeting['uid']);
		if ($previousStart !== null && $meeting['start'] !== null && $previousStart !== $meeting['start']) {
			$payload['fromStart'] = $previousStart;
		}
		$this->activity->recordMerged($project, ProjectActivityService::EVENT_MEETING_UPDATED, ProjectActivityService::SOURCE_AGENDA,
			$actor->getUID(), $actor->getDisplayName(), $payload, $meeting['uid']);
	}

	/** The start the activity last recorded for a meeting, or null. */
	private function lastKnownStart(Project $project, string $uid): ?string {
		if ($uid === '') {
			return null;
		}
		foreach ($this->eventMapper->findRecentBySource((int)$project->getId(), ProjectActivityService::SOURCE_AGENDA, 200) as $event) {
			if (!in_array($event->getEventType(), [ProjectActivityService::EVENT_MEETING_CREATED, ProjectActivityService::EVENT_MEETING_UPDATED], true)) {
				continue;
			}
			$payload = $event->getPayloadArray();
			if ((string)($payload['uid'] ?? '') === $uid) {
				$start = $payload['start'] ?? null;
				return is_string($start) && $start !== '' ? $start : null;
			}
		}
		return null;
	}

	/**
	 * The meeting in an iCalendar text, or null when it is no project meeting.
	 *
	 * @return array{projectId: int, uid: string, title: string, start: ?string, allDay: bool, organizer: string, cancelled: bool, attendance: array<string, string>}|null
	 */
	public static function readMeeting(string $ics): ?array {
		$calendar = Reader::read($ics);
		$event = null;
		foreach ($calendar->select('VEVENT') as $candidate) {
			// The series itself, not one changed occurrence.
			if ($event === null || !isset($candidate->{'RECURRENCE-ID'})) {
				$event = $candidate;
			}
		}
		if (!$event instanceof VEvent || !isset($event->{self::PROJECT_ID_PROPERTY})) {
			return null;
		}
		$projectId = (int)trim((string)$event->{self::PROJECT_ID_PROPERTY});
		if ($projectId <= 0) {
			return null;
		}

		$start = null;
		$allDay = false;
		if (isset($event->DTSTART)) {
			$allDay = !$event->DTSTART->hasTime();
			$date = $event->DTSTART->getDateTime();
			$start = $allDay ? $date->format('Y-m-d') : $date->format(DateTimeInterface::ATOM);
		}
		$attendance = [];
		foreach ($event->select('ATTENDEE') as $attendee) {
			$address = self::address((string)$attendee->getValue());
			if ($address !== '') {
				$attendance[$address] = strtoupper((string)($attendee['PARTSTAT'] ?? 'NEEDS-ACTION'));
			}
		}

		return [
			'projectId' => $projectId,
			'uid' => (string)($event->UID ?? ''),
			'title' => trim((string)($event->SUMMARY ?? '')),
			'start' => $start,
			'allDay' => $allDay,
			'organizer' => isset($event->ORGANIZER) ? self::address((string)$event->ORGANIZER->getValue()) : '',
			'cancelled' => strtoupper(trim((string)($event->STATUS ?? ''))) === 'CANCELLED',
			'attendance' => $attendance,
		];
	}

	private static function address(string $value): string {
		return strtolower(trim(preg_replace('/^mailto:/i', '', trim($value)) ?? ''));
	}

	private function findMeetingEvent(Project $project, string $uid): ?ProjectActivityEvent {
		if ($uid === '') {
			return null;
		}
		foreach ($this->eventMapper->findRecentBySource((int)$project->getId(), ProjectActivityService::SOURCE_AGENDA, 200) as $event) {
			if ($event->getEventType() === ProjectActivityService::EVENT_MEETING_CREATED
				&& (string)($event->getPayloadArray()['uid'] ?? '') === $uid) {
				return $event;
			}
		}
		return null;
	}

	/**
	 * Compares the Calendar app's project proposals with the last run and
	 * records what changed. The first run only remembers what is there.
	 */
	public function syncProposals(): void {
		$current = $this->readProposals();
		if ($current === null) {
			return;
		}
		$raw = $this->appConfig->getValueString('projectcreatoraio', self::SEEN_KEY, '', lazy: true);
		$seen = $raw === '' ? null : json_decode($raw, true);

		if (is_array($seen)) {
			foreach (self::proposalChanges($seen, $current, $this->meetingUids()) as $change) {
				$this->recordProposalChange($change);
			}
		}

		$this->appConfig->setValueString('projectcreatoraio', self::SEEN_KEY, json_encode($current, JSON_THROW_ON_ERROR), lazy: true);
	}

	/**
	 * What happened between two looks at the proposals.
	 *
	 * @param array<string, array<string, mixed>> $seen
	 * @param array<string, array<string, mixed>> $current
	 * @param array<string, true> $meetingUids Event UIDs of project meetings
	 * @return list<array{type: string, proposal: array<string, mixed>, participant?: array<string, mixed>}>
	 */
	public static function proposalChanges(array $seen, array $current, array $meetingUids): array {
		$changes = [];
		foreach ($current as $id => $proposal) {
			$before = $seen[$id] ?? null;
			if ($before === null) {
				$changes[] = ['type' => ProjectActivityService::EVENT_PROPOSAL_CREATED, 'proposal' => $proposal];
				continue;
			}
			if (($before['hash'] ?? '') !== $proposal['hash']) {
				$changes[] = ['type' => ProjectActivityService::EVENT_PROPOSAL_UPDATED, 'proposal' => $proposal];
			}
			foreach ($proposal['participants'] as $participantId => $participant) {
				$was = $before['participants'][$participantId]['responded'] ?? false;
				if ($participant['responded'] && !$was) {
					$changes[] = ['type' => ProjectActivityService::EVENT_PROPOSAL_ANSWERED, 'proposal' => $proposal, 'participant' => $participant];
				}
			}
		}
		foreach ($seen as $id => $proposal) {
			if (isset($current[$id])) {
				continue;
			}
			$confirmed = isset($meetingUids[(string)($proposal['uuid'] ?? '')]);
			$changes[] = [
				'type' => $confirmed ? ProjectActivityService::EVENT_PROPOSAL_CONFIRMED : ProjectActivityService::EVENT_PROPOSAL_DELETED,
				'proposal' => $proposal,
			];
		}
		return $changes;
	}

	/** @param array{type: string, proposal: array<string, mixed>, participant?: array<string, mixed>} $change */
	private function recordProposalChange(array $change): void {
		$proposal = $change['proposal'];
		// The proposal's project number is the owner's to set: only an owner
		// who can see the project adds to its activity, answers included.
		$project = $this->projectMapper->find((int)$proposal['projectId']);
		if (!$project instanceof Project || !$this->access->canView((string)$proposal['owner'], $project)) {
			return;
		}
		$payload = [
			'proposalId' => (int)$proposal['id'],
			'uid' => (string)$proposal['uuid'],
			'title' => (string)$proposal['title'],
			'dateCount' => (int)$proposal['dateCount'],
			'participantCount' => count($proposal['participants']),
		];

		if ($change['type'] === ProjectActivityService::EVENT_PROPOSAL_ANSWERED) {
			// A vote comes in through a link sent by email, not a login: the name
			// is the one the organizer typed, never tied to an account.
			$participant = $change['participant'] ?? [];
			$name = trim((string)($participant['name'] ?? '')) ?: (string)($participant['address'] ?? '');
			$this->activity->recordWithActorInfo($project, $change['type'], ProjectActivityService::SOURCE_AGENDA,
				null, $name, $payload + ['actorType' => 'guest']);
			return;
		}

		// A confirmed proposal became a meeting, which was recorded when it was
		// written to the calendar: that entry now says it came from the proposal.
		if ($change['type'] === ProjectActivityService::EVENT_PROPOSAL_CONFIRMED) {
			$meeting = $this->findMeetingEvent($project, (string)$proposal['uuid']);
			if ($meeting !== null) {
				$meeting->setPayloadArray(['fromProposal' => true] + $meeting->getPayloadArray());
				$this->eventMapper->update($meeting);
				return;
			}
		}

		$owner = $this->userManager->get((string)$proposal['owner']);
		$this->activity->recordWithActorInfo($project, $change['type'], ProjectActivityService::SOURCE_AGENDA,
			$owner?->getUID() ?? (string)$proposal['owner'], $owner?->getDisplayName() ?? (string)$proposal['owner'], $payload);
	}

	/**
	 * The project proposals now, keyed by id; null when the Calendar app's
	 * tables are not there.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	private function readProposals(): ?array {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'uid', 'uuid', 'title', 'description', 'location', 'duration', 'project_id')
				->from('calendar_proposal_dts')
				->where($qb->expr()->isNotNull('project_id'));
			$proposals = [];
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$proposals[(string)$row['id']] = [
					'id' => (int)$row['id'],
					'uuid' => (string)$row['uuid'],
					'owner' => (string)$row['uid'],
					'projectId' => (int)$row['project_id'],
					'title' => trim((string)$row['title']),
					'details' => [(string)$row['title'], (string)$row['description'], (string)$row['location'], (int)$row['duration']],
					'dates' => [],
					'participants' => [],
				];
			}
			$result->closeCursor();
			if ($proposals === []) {
				return [];
			}

			$dates = $this->db->getQueryBuilder();
			$dates->select('pid', 'date')->from('calendar_proposal_dats');
			$result = $dates->executeQuery();
			while ($row = $result->fetch()) {
				if (isset($proposals[(string)$row['pid']])) {
					$proposals[(string)$row['pid']]['dates'][] = (int)$row['date'];
				}
			}
			$result->closeCursor();

			$participants = $this->db->getQueryBuilder();
			$participants->select('id', 'pid', 'name', 'address', 'status')->from('calendar_proposal_pts');
			$result = $participants->executeQuery();
			while ($row = $result->fetch()) {
				if (isset($proposals[(string)$row['pid']])) {
					$proposals[(string)$row['pid']]['participants'][(string)$row['id']] = [
						'name' => (string)$row['name'],
						'address' => strtolower(trim((string)$row['address'])),
						'responded' => (string)$row['status'] === 'R',
					];
				}
			}
			$result->closeCursor();
		} catch (\Throwable $e) {
			$this->logger->debug('Calendar proposals could not be read for the project activity', ['exception' => $e]);
			return null;
		}

		foreach ($proposals as &$proposal) {
			sort($proposal['dates']);
			$proposal['dateCount'] = count($proposal['dates']);
			$proposal['hash'] = md5(json_encode([$proposal['details'], $proposal['dates']]) ?: '');
			unset($proposal['details'], $proposal['dates']);
		}
		unset($proposal);
		return $proposals;
	}

	/** @return array<string, true> */
	private function meetingUids(): array {
		$uids = [];
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('event_uid')->from('calendar_project_events');
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$uids[(string)$row['event_uid']] = true;
			}
			$result->closeCursor();
		} catch (\Throwable) {
			// No link table: no proposal can be told apart as confirmed.
		}
		return $uids;
	}
}
