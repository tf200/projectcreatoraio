<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Service;

use DateTime;
use DateTimeInterface;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEvent;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEventMapper;
use OCA\ProjectCreatorAIO\Db\ProjectNote;
use OCA\ProjectCreatorAIO\Db\TimelineItem;
use OCP\IUser;
use Psr\Log\LoggerInterface;

class ProjectActivityService {
	public const SOURCE_INTERNAL = 'internal';
	public const SOURCE_DECK = 'deck';
	public const SOURCE_FILES = 'files';
	public const SOURCE_TALK = 'talk';
	public const SOURCE_WHITEBOARD = 'whiteboard';
	public const SOURCE_PLANNING = 'planning';
	public const SOURCE_AGENDA = 'agenda';

	/** Repeats of one thing by one person within this many seconds share an entry. */
	public const MERGE_WINDOW_SECONDS = 3600;

	public const EVENT_PROJECT_CREATED = 'project_created';
	public const EVENT_PROJECT_UPDATED = 'project_updated';
	public const EVENT_PROJECT_ARCHIVED = 'project_archived';
	public const EVENT_PROJECT_RESTORED = 'project_restored';
	public const EVENT_PROJECT_DELETED = 'project_deleted';
	public const EVENT_MEMBER_ADDED = 'member_added';
	public const EVENT_MEMBER_REMOVED = 'member_removed';
	public const EVENT_OWNER_CHANGED = 'owner_changed';
	public const EVENT_PROJECT_HANDED_OVER = 'project_handed_over';
	public const EVENT_WHITEBOARD_UPDATED = 'whiteboard_updated';
	public const EVENT_PROJECT_NOTES_UPDATED = 'project_notes_updated';
	public const EVENT_NOTE_CREATED = 'note_created';
	public const EVENT_NOTE_UPDATED = 'note_updated';
	public const EVENT_NOTE_DELETED = 'note_deleted';
	public const EVENT_TIMELINE_ITEM_CREATED = 'timeline_item_created';
	public const EVENT_TIMELINE_ITEM_UPDATED = 'timeline_item_updated';
	public const EVENT_TIMELINE_ITEM_DELETED = 'timeline_item_deleted';
	public const EVENT_TIMELINE_REORDERED = 'timeline_reordered';
	public const EVENT_PLANNING_UPDATED = 'planning_updated';
	public const EVENT_TASK_RESCHEDULED = 'task_rescheduled';
	public const EVENT_SCENARIO_SAVED = 'scenario_saved';
	public const EVENT_SCENARIO_UPDATED = 'scenario_updated';
	public const EVENT_SCENARIO_DELETED = 'scenario_deleted';

	// Agenda
	public const EVENT_MEETING_CREATED = 'meeting_created';
	public const EVENT_MEETING_UPDATED = 'meeting_updated';
	public const EVENT_MEETING_DELETED = 'meeting_deleted';
	public const EVENT_MEETING_ANSWERED = 'meeting_answered';
	public const EVENT_PROPOSAL_CREATED = 'proposal_created';
	public const EVENT_PROPOSAL_UPDATED = 'proposal_updated';
	public const EVENT_PROPOSAL_DELETED = 'proposal_deleted';
	public const EVENT_PROPOSAL_ANSWERED = 'proposal_answered';
	public const EVENT_PROPOSAL_CONFIRMED = 'proposal_confirmed';

	// Members
	public const EVENT_MEMBER_ROLES_CHANGED = 'member_roles_changed';
	public const EVENT_EXTERNAL_INVITED = 'external_member_invited';
	public const EVENT_EXTERNAL_INVITE_RESENT = 'external_invite_resent';
	public const EVENT_EXTERNAL_UPDATED = 'external_member_updated';
	public const EVENT_EXTERNAL_REVOKED = 'external_member_revoked';
	public const EVENT_CARD_POLICY_UPDATED = 'card_policy_updated';
	public const EVENT_PROJECT_EXPORTED = 'project_exported';

	// Documents
	public const EVENT_DOCUMENT_TYPE_SET = 'document_type_set';
	public const EVENT_DOCUMENT_REPROCESSED = 'document_reprocessed';
	public const EVENT_DOCUMENT_FIELDS_UPDATED = 'document_fields_updated';
	public const EVENT_SIGNING_REQUESTED = 'signing_requested';
	public const EVENT_SIGNING_COMPLETED = 'signing_completed';
	// The last signature: every signer has signed the document.
	public const EVENT_SIGNING_FINISHED = 'signing_finished';
	public const EVENT_SIGNING_CANCELLED = 'signing_cancelled';

	// Deck events
	public const EVENT_DECK_CARD_CREATED = 'deck_card_created';
	public const EVENT_DECK_CARD_UPDATED = 'deck_card_updated';
	public const EVENT_DECK_CARD_DELETED = 'deck_card_deleted';
	public const EVENT_DECK_ACL_ADDED = 'deck_acl_added';
	public const EVENT_DECK_ACL_REMOVED = 'deck_acl_removed';
	public const EVENT_DECK_ACL_UPDATED = 'deck_acl_updated';
	public const EVENT_DECK_BOARD_CREATED = 'deck_board_created';
	public const EVENT_DECK_BOARD_UPDATED = 'deck_board_updated';
	public const EVENT_DECK_BOARD_DELETED = 'deck_board_deleted';
	// Progress on the board: a critical process step done or reopened, and
	// other cards done, one entry per person per day.
	public const EVENT_DECK_STEP_COMPLETED = 'deck_step_completed';
	public const EVENT_DECK_STEP_REOPENED = 'deck_step_reopened';
	public const EVENT_DECK_CARDS_COMPLETED = 'deck_cards_completed';

	// Files events
	public const EVENT_FILE_CREATED = 'file_created';
	public const EVENT_FILE_UPDATED = 'file_updated';
	public const EVENT_FILE_DELETED = 'file_deleted';
	public const EVENT_FILE_RENAMED = 'file_renamed';
	public const EVENT_FILE_MOVED = 'file_moved';
	public const EVENT_FILE_COPIED = 'file_copied';
	public const EVENT_FOLDER_CREATED = 'folder_created';
	public const EVENT_FOLDER_DELETED = 'folder_deleted';

	// Talk events
	public const EVENT_TALK_MESSAGE_SENT = 'talk_message_sent';
	public const EVENT_TALK_DIRECT_MESSAGE_SENT = 'talk_direct_message_sent';
	public const EVENT_TALK_DIRECT_CHAT_CREATED = 'talk_direct_chat_created';
	public const EVENT_TALK_PARTICIPANT_ADDED = 'talk_participant_added';
	public const EVENT_TALK_PARTICIPANT_REMOVED = 'talk_participant_removed';
	public const EVENT_TALK_CALL_STARTED = 'talk_call_started';
	public const EVENT_TALK_CALL_ENDED = 'talk_call_ended';
	public const EVENT_TALK_ROOM_UPDATED = 'talk_room_updated';
	public const EVENT_TALK_REACTION_ADDED = 'talk_reaction_added';
	public const EVENT_TALK_REACTION_REMOVED = 'talk_reaction_removed';
	public const EVENT_TALK_USER_JOINED = 'talk_user_joined';
	// A call in the project's group chat ended, with how long it took.
	public const EVENT_TALK_CALL_HELD = 'talk_call_held';

	/** Milestones whatever their payload; see isMajor(). */
	public const MAJOR_EVENT_TYPES = [
		self::EVENT_PROJECT_CREATED,
		self::EVENT_PROJECT_HANDED_OVER,
		self::EVENT_PROJECT_ARCHIVED,
		self::EVENT_PROJECT_RESTORED,
		self::EVENT_DECK_STEP_COMPLETED,
		self::EVENT_DECK_STEP_REOPENED,
		self::EVENT_DECK_CARDS_COMPLETED,
		self::EVENT_SIGNING_REQUESTED,
		self::EVENT_SIGNING_COMPLETED,
		self::EVENT_SIGNING_FINISHED,
		self::EVENT_SIGNING_CANCELLED,
		self::EVENT_MEETING_CREATED,
		self::EVENT_MEETING_DELETED,
		self::EVENT_PROPOSAL_CONFIRMED,
		self::EVENT_TALK_CALL_HELD,
	];

	/** The planning fields whose change is a milestone; preparation weeks are not. */
	public const MAJOR_PLANNING_FIELDS = ['desiredStartDate', 'actualStartDate', 'actualHandoverDate', 'actualEndDate', 'executionWeeks'];

	/** Days merged into one deck_cards_completed entry per person. */
	public const DAY_SECONDS = 86400;

	public function __construct(
		private readonly ProjectActivityEventMapper $eventMapper,
		private readonly LoggerInterface $logger,
	) {
	}

	public function record(
		Project $project,
		string $eventType,
		string $source = self::SOURCE_INTERNAL,
		?IUser $actor = null,
		array $payload = [],
	): void {
		$actorUid = $actor?->getUID();
		$actorDisplayName = $actor !== null ? $this->getUserDisplayName($actor) : null;
		$this->recordWithActorInfo($project, $eventType, $source, $actorUid, $actorDisplayName, $payload);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public function recordWithActorInfo(
		Project $project,
		string $eventType,
		string $source = self::SOURCE_INTERNAL,
		?string $actorUid = null,
		?string $actorDisplayName = null,
		array $payload = [],
	): void {
		$projectId = (int) ($project->getId() ?? 0);
		if ($projectId <= 0) {
			return;
		}

		$payload['projectName'] = trim((string) ($project->getName() ?? ''));

		try {
			$this->eventMapper->createEvent($projectId, $eventType, $actorUid, $actorDisplayName, $payload, null, $source, self::isMajor($eventType, $payload));
		} catch (\Throwable $e) {
			$this->logger->error('Failed to record project activity event', [
				'exception' => $e,
				'projectId' => $projectId,
				'eventType' => $eventType,
				'source' => $source,
			]);
		}
	}

	/**
	 * Whether an event is a milestone, shown on Communicatie's Mijlpalen tab:
	 * the project's phases, progress on its board's process steps, signatures,
	 * meetings and calls, and changes to the dates and weeks that set its plan.
	 * A meeting counts when it is planned, moved or cancelled, not when only
	 * its title or attendees change.
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function isMajor(string $eventType, array $payload): bool {
		// A file in someone's private folder is theirs alone.
		if (($payload['storageScope'] ?? null) === 'private') {
			return false;
		}
		if (in_array($eventType, self::MAJOR_EVENT_TYPES, true)) {
			return true;
		}
		if ($eventType === self::EVENT_PLANNING_UPDATED) {
			foreach ((array)($payload['changes'] ?? []) as $change) {
				if (is_array($change) && in_array($change['field'] ?? null, self::MAJOR_PLANNING_FIELDS, true)) {
					return true;
				}
			}
			return false;
		}
		if ($eventType === self::EVENT_MEETING_UPDATED) {
			$from = (string)($payload['fromStart'] ?? '');
			return $from !== '' && $from !== (string)($payload['start'] ?? '');
		}
		return false;
	}

	/**
	 * Records a thing someone may do many times in a row (a whiteboard save, a
	 * chat message) as one entry per person per hour: a repeat within the hour
	 * of that entry's first occurrence counts up its "count" and moves it to
	 * now, carrying the newest payload. $groupKey keeps apart repeats that are
	 * not the same thing (two direct chats). $windowSeconds makes the window
	 * longer, as for cards done in a day. With $listKey, the payload's list
	 * under that key is added to the entry's list and "count" is its length,
	 * so a card done twice in the window counts once.
	 *
	 * @param array<string, mixed> $payload
	 */
	public function recordMerged(
		Project $project,
		string $eventType,
		string $source,
		?string $actorUid,
		?string $actorDisplayName,
		array $payload = [],
		string $groupKey = '',
		?DateTimeInterface $now = null,
		int $windowSeconds = self::MERGE_WINDOW_SECONDS,
		?string $listKey = null,
	): void {
		$projectId = (int) ($project->getId() ?? 0);
		if ($projectId <= 0) {
			return;
		}
		$now = $now instanceof DateTimeInterface ? DateTime::createFromInterface($now) : new DateTime();

		try {
			$latest = $this->eventMapper->findLatestByActor($projectId, $eventType, $actorUid);
			if ($latest !== null) {
				$previous = $latest->getPayloadArray();
				$firstAt = (int) ($previous['firstAt'] ?? ($latest->getOccurredAt()?->getTimestamp() ?? 0));
				$sameGroup = (string) ($previous['mergeKey'] ?? '') === $groupKey;
				$age = $now->getTimestamp() - $firstAt;
				if ($sameGroup && $age >= 0 && $age < $windowSeconds) {
					$merged = array_merge($previous, $payload);
					$merged['count'] = max(1, (int) ($previous['count'] ?? 1)) + 1;
					if ($listKey !== null) {
						$merged[$listKey] = array_values(array_unique(array_merge((array)($previous[$listKey] ?? []), (array)($payload[$listKey] ?? [])), SORT_REGULAR));
						$merged['count'] = count($merged[$listKey]);
					}
					$merged['firstAt'] = $firstAt;
					$merged['mergeKey'] = $groupKey;
					$merged['projectName'] = trim((string) ($project->getName() ?? ''));
					$latest->setPayloadArray($merged);
					$latest->setOccurredAt($now);
					// A merged meeting edit stays a milestone once it moved the meeting.
					$latest->setMajor((bool)$latest->getMajor() || self::isMajor($eventType, $merged));
					if ($actorDisplayName !== null) {
						$latest->setActorDisplayName($actorDisplayName);
					}
					$this->eventMapper->update($latest);
					return;
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not merge project activity event; recording it on its own', [
				'exception' => $e,
				'projectId' => $projectId,
				'eventType' => $eventType,
			]);
		}

		$payload['count'] = $listKey !== null ? count((array)($payload[$listKey] ?? [])) : 1;
		$payload['firstAt'] = $now->getTimestamp();
		$payload['mergeKey'] = $groupKey;
		$this->recordWithActorInfo($project, $eventType, $source, $actorUid, $actorDisplayName, $payload);
	}

	/** Whether a group-chat call that started at this time is recorded already. */
	public function hasCallHeld(Project $project, int $startedAt): bool {
		foreach ($this->eventMapper->findRecentBySource((int)$project->getId(), self::SOURCE_TALK, 50) as $event) {
			if ($event->getEventType() === self::EVENT_TALK_CALL_HELD && (int)($event->getPayloadArray()['startedAt'] ?? 0) === $startedAt) {
				return true;
			}
		}
		return false;
	}

	public function recordProjectCreated(Project $project, ?IUser $actor = null): void {
		$this->record($project, self::EVENT_PROJECT_CREATED, self::SOURCE_INTERNAL, $actor);
	}

	public function recordProjectUpdated(Project $project, ?IUser $actor, array $changedFields): void {
		if (empty($changedFields)) {
			return;
		}
		$this->record($project, self::EVENT_PROJECT_UPDATED, self::SOURCE_INTERNAL, $actor, [
			'changedFields' => $changedFields,
		]);
	}

	public function recordProjectArchived(Project $project, ?IUser $actor): void {
		$this->record($project, self::EVENT_PROJECT_ARCHIVED, self::SOURCE_INTERNAL, $actor);
	}

	public function recordProjectRestored(Project $project, ?IUser $actor): void {
		$this->record($project, self::EVENT_PROJECT_RESTORED, self::SOURCE_INTERNAL, $actor);
	}

	public function recordProjectDeleted(Project $project, ?IUser $actor): void {
		$this->record($project, self::EVENT_PROJECT_DELETED, self::SOURCE_INTERNAL, $actor);
	}

	public function recordMemberAdded(Project $project, IUser $member, ?IUser $actor = null): void {
		$this->record($project, self::EVENT_MEMBER_ADDED, self::SOURCE_INTERNAL, $actor, [
			'memberUid' => $member->getUID(),
			'memberDisplayName' => $this->getUserDisplayName($member),
		]);
	}

	public function recordMemberRemoved(Project $project, string $memberUid, ?string $memberDisplayName = null, ?IUser $actor = null): void {
		$this->record($project, self::EVENT_MEMBER_REMOVED, self::SOURCE_INTERNAL, $actor, [
			'memberUid' => $memberUid,
			'memberDisplayName' => $memberDisplayName ?? $memberUid,
		]);
	}

	/** @param array<string, mixed> $summary What the handover changed */
	public function recordHandedOver(Project $project, ?IUser $actor, array $summary): void {
		$this->record($project, self::EVENT_PROJECT_HANDED_OVER, self::SOURCE_INTERNAL, $actor, $summary);
	}

	public function recordOwnerChanged(Project $project, IUser $previousOwner, IUser $newOwner, ?IUser $actor = null): void {
		$this->record($project, self::EVENT_OWNER_CHANGED, self::SOURCE_INTERNAL, $actor, [
			'previousOwnerUid' => $previousOwner->getUID(),
			'previousOwnerDisplayName' => $this->getUserDisplayName($previousOwner),
			'memberUid' => $newOwner->getUID(),
			'memberDisplayName' => $this->getUserDisplayName($newOwner),
		]);
	}

	/**
	 * @param array<string, mixed> $extraPayload
	 */
	public function recordWhiteboardUpdated(Project $project, IUser $actor, array $extraPayload = []): void {
		$this->recordMerged($project, self::EVENT_WHITEBOARD_UPDATED, self::SOURCE_WHITEBOARD, $actor->getUID(), $this->getUserDisplayName($actor), $extraPayload);
	}

	/**
	 * @return ProjectActivityEvent[]
	 */
	public function getWhiteboardActivity(int $projectId, int $limit = 20, int $offset = 0): array {
		return $this->eventMapper->findForProject($projectId, self::EVENT_WHITEBOARD_UPDATED, $limit, $offset);
	}

	/**
	 * @return ProjectActivityEvent[]
	 */
	public function getProjectActivity(int $projectId, string $userId, int $limit = 20, int $offset = 0, ?string $source = null): array {
		return array_map(
			static fn (ProjectActivityEvent $event): ProjectActivityEvent => self::prepareEventForUser($event, $userId),
			$this->eventMapper->findForProject($projectId, null, $limit, $offset, $source),
		);
	}

	public static function prepareEventForUser(ProjectActivityEvent $event, string $userId): ProjectActivityEvent {
		$payload = $event->getPayloadArray();
		$isDirectChatEvent = in_array($event->getEventType(), [
			self::EVENT_TALK_DIRECT_CHAT_CREATED,
			self::EVENT_TALK_DIRECT_MESSAGE_SENT,
		], true);
		$otherUserId = (string)($payload['targetUserId'] ?? $payload['otherUserId'] ?? '');

		if ($isDirectChatEvent && $event->getActorUid() !== $userId && $otherUserId !== $userId) {
			$redacted = clone $event;
			$redacted->setPayloadArray([
				'redacted' => true,
				'isDirectChat' => true,
				'projectName' => $payload['projectName'] ?? '',
			]);
			return $redacted;
		}

		$isPrivateNote = in_array($event->getEventType(), [
			self::EVENT_NOTE_CREATED,
			self::EVENT_NOTE_UPDATED,
			self::EVENT_NOTE_DELETED,
		], true) && ($payload['visibility'] ?? null) === 'private';

		if (!$isPrivateNote || $event->getActorUid() === $userId) {
			return $event;
		}

		$redacted = clone $event;
		$redacted->setPayloadArray([
			'visibility' => 'private',
			'redacted' => true,
			'projectName' => $payload['projectName'] ?? '',
		]);
		return $redacted;
	}

	public function recordProjectNotesUpdated(Project $project, IUser $actor, bool $publicUpdated, bool $privateUpdated): void {
		if (!$publicUpdated && !$privateUpdated) {
			return;
		}

		$this->record($project, self::EVENT_PROJECT_NOTES_UPDATED, self::SOURCE_INTERNAL, $actor, [
			'publicUpdated' => $publicUpdated,
			'privateUpdated' => $privateUpdated,
		]);
	}

	public function recordNoteCreated(Project $project, ProjectNote $note, IUser $actor): void {
		$this->record($project, self::EVENT_NOTE_CREATED, self::SOURCE_INTERNAL, $actor, $this->buildNotePayload($note));
	}

	public function recordNoteUpdated(Project $project, ProjectNote $note, IUser $actor): void {
		$this->record($project, self::EVENT_NOTE_UPDATED, self::SOURCE_INTERNAL, $actor, $this->buildNotePayload($note));
	}

	public function recordNoteDeleted(Project $project, ProjectNote $note, IUser $actor): void {
		$this->record($project, self::EVENT_NOTE_DELETED, self::SOURCE_INTERNAL, $actor, $this->buildNotePayload($note));
	}

	public function recordTimelineItemCreated(Project $project, TimelineItem $item, ?IUser $actor): void {
		$this->record($project, self::EVENT_TIMELINE_ITEM_CREATED, self::SOURCE_INTERNAL, $actor, $this->buildTimelinePayload($item));
	}

	public function recordTimelineItemUpdated(Project $project, TimelineItem $item, ?IUser $actor): void {
		$this->record($project, self::EVENT_TIMELINE_ITEM_UPDATED, self::SOURCE_INTERNAL, $actor, $this->buildTimelinePayload($item));
	}

	public function recordTimelineItemDeleted(Project $project, TimelineItem $item, ?IUser $actor): void {
		$this->record($project, self::EVENT_TIMELINE_ITEM_DELETED, self::SOURCE_INTERNAL, $actor, $this->buildTimelinePayload($item));
	}

	public function recordTimelineReordered(Project $project, int $count, ?IUser $actor): void {
		$this->record($project, self::EVENT_TIMELINE_REORDERED, self::SOURCE_INTERNAL, $actor, [
			'count' => $count,
		]);
	}

	/**
	 * A save of the planning dates, with what each changed field was and is.
	 *
	 * @param list<array{field: string, from: mixed, to: mixed}> $changes
	 */
	public function recordPlanningUpdated(Project $project, ?IUser $actor, array $changes): void {
		if ($changes === []) {
			return;
		}
		$this->record($project, self::EVENT_PLANNING_UPDATED, self::SOURCE_PLANNING, $actor, ['changes' => array_values($changes)]);
	}

	public function recordTaskRescheduled(Project $project, ?IUser $actor, int $cardId, string $title, ?string $fromStart, ?string $fromEnd, string $toStart, string $toEnd): void {
		if ($fromStart === $toStart && $fromEnd === $toEnd) {
			return;
		}
		$this->record($project, self::EVENT_TASK_RESCHEDULED, self::SOURCE_PLANNING, $actor, [
			'cardId' => $cardId,
			'cardTitle' => $title,
			'fromStart' => $fromStart,
			'fromEnd' => $fromEnd,
			'toStart' => $toStart,
			'toEnd' => $toEnd,
		]);
	}

	public function recordScenario(Project $project, ?IUser $actor, string $eventType, string $name): void {
		$this->record($project, $eventType, self::SOURCE_PLANNING, $actor, ['scenarioName' => $name]);
	}

	/**
	 * @param list<string> $from
	 * @param list<string> $to
	 */
	public function recordMemberRolesChanged(Project $project, ?IUser $actor, string $memberUid, string $memberDisplayName, array $from, array $to): void {
		$sortedFrom = $from;
		$sortedTo = $to;
		sort($sortedFrom);
		sort($sortedTo);
		if ($sortedFrom === $sortedTo) {
			return;
		}
		$this->record($project, self::EVENT_MEMBER_ROLES_CHANGED, self::SOURCE_INTERNAL, $actor, [
			'memberUid' => $memberUid,
			'memberDisplayName' => $memberDisplayName,
			'fromRoles' => array_values($from),
			'toRoles' => array_values($to),
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildNotePayload(ProjectNote $note): array {
		return [
			'noteId' => (int) ($note->getId() ?? 0),
			'title' => trim((string) ($note->getTitle() ?? '')),
			'visibility' => trim((string) ($note->getVisibility() ?? 'public')),
			'noteType' => ProjectNote::normalizeNoteType($note->getNoteType()),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildTimelinePayload(TimelineItem $item): array {
		return [
			'itemId' => (int) ($item->getId() ?? 0),
			'label' => trim((string) ($item->getLabel() ?? '')),
			'itemType' => trim((string) ($item->getItemType() ?? 'phase')),
		];
	}

	private function getUserDisplayName(IUser $user): string {
		$displayName = trim((string) ($user->getDisplayName() ?? ''));
		return $displayName !== '' ? $displayName : (string) $user->getUID();
	}
}
