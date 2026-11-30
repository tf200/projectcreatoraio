<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Migration;

use Closure;
use DateTime;
use DateTimeZone;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The activity now keeps one entry per person per hour for things done many
 * times in a row (ProjectActivityService::recordMerged). This brings what was
 * recorded before in line:
 *
 * - Whiteboard saves: an open board saved every few seconds, one entry each,
 *   so they pushed everything else off the Activity tab. Each person's saves
 *   within an hour of the first become one entry with their count.
 * - Talk messages: the Talk listener never ran (its registration checked for
 *   Talk before Talk was loaded), so none were recorded. They are filled in
 *   from Talk's own chat history, grouped the same way.
 */
class Version010051Date20261130090000 extends SimpleMigrationStep {
	private const WINDOW = ProjectActivityService::MERGE_WINDOW_SECONDS;
	private const TABLE = 'project_activity_events';

	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$merged = $this->mergeWhiteboardSaves();
		if ($merged > 0) {
			$output->info(sprintf('Merged %d whiteboard save entries into hourly ones.', $merged));
		}
		try {
			$added = $this->addTalkMessages();
			if ($added > 0) {
				$output->info(sprintf('Added %d Talk message entries from the chat history.', $added));
			}
		} catch (\Throwable $e) {
			$output->warning('Talk messages were not added to the project activity: ' . $e->getMessage());
		}
	}

	private function mergeWhiteboardSaves(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'project_id', 'actor_uid', 'occurred_at', 'payload_json')
			->from(self::TABLE)
			->where($qb->expr()->eq('event_type', $qb->createNamedParameter(ProjectActivityService::EVENT_WHITEBOARD_UPDATED)))
			->orderBy('project_id')
			->addOrderBy('actor_uid')
			->addOrderBy('occurred_at')
			->addOrderBy('id');
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'id' => (int)$row['id'],
				'key' => $row['project_id'] . '|' . ($row['actor_uid'] ?? ''),
				'time' => $this->timestamp($row['occurred_at']),
				'payload' => json_decode((string)($row['payload_json'] ?? ''), true) ?: [],
			];
		}
		$result->closeCursor();

		$removed = [];
		foreach (self::groups($rows) as $group) {
			$last = $group[count($group) - 1];
			$count = 0;
			foreach ($group as $row) {
				$count += max(1, (int)($row['payload']['count'] ?? 1));
			}
			$payload = $last['payload'];
			$payload['count'] = $count;
			$payload['firstAt'] = $group[0]['time'];
			$payload['mergeKey'] = '';
			$update = $this->db->getQueryBuilder();
			$update->update(self::TABLE)
				->set('payload_json', $update->createNamedParameter(json_encode($payload)))
				->where($update->expr()->eq('id', $update->createNamedParameter($last['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
			foreach (array_slice($group, 0, -1) as $row) {
				$removed[] = $row['id'];
			}
		}

		foreach (array_chunk($removed, 500) as $ids) {
			$delete = $this->db->getQueryBuilder();
			$delete->delete(self::TABLE)
				->where($delete->expr()->in('id', $delete->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		return count($removed);
	}

	private function addTalkMessages(): int {
		// Which Talk room belongs to which project, and whether it is a direct chat.
		$rooms = [];
		$projects = $this->db->getQueryBuilder();
		$projects->select('id', 'name', 'talk_conversation_token')->from('custom_projects')
			->where($projects->expr()->isNotNull('talk_conversation_token'));
		$result = $projects->executeQuery();
		$names = [];
		while ($row = $result->fetch()) {
			$names[(int)$row['id']] = trim((string)$row['name']);
			if ((string)$row['talk_conversation_token'] !== '') {
				$rooms[(string)$row['talk_conversation_token']] = ['projectId' => (int)$row['id'], 'direct' => null];
			}
		}
		$result->closeCursor();

		$direct = $this->db->getQueryBuilder();
		$direct->select('id', 'project_id', 'user1_id', 'user2_id', 'talk_conversation_token')->from('proj_direct_chats');
		$result = $direct->executeQuery();
		while ($row = $result->fetch()) {
			if ((string)$row['talk_conversation_token'] !== '') {
				$rooms[(string)$row['talk_conversation_token']] = ['projectId' => (int)$row['project_id'], 'direct' => $row];
			}
		}
		$result->closeCursor();
		if ($rooms === []) {
			return 0;
		}

		// Rooms already in the activity are left alone.
		$recorded = [];
		$existing = $this->db->getQueryBuilder();
		$existing->select('payload_json')->from(self::TABLE)
			->where($existing->expr()->in('event_type', $existing->createNamedParameter([
				ProjectActivityService::EVENT_TALK_MESSAGE_SENT,
				ProjectActivityService::EVENT_TALK_DIRECT_MESSAGE_SENT,
			], IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $existing->executeQuery();
		while ($row = $result->fetch()) {
			$key = (string)((json_decode((string)$row['payload_json'], true) ?: [])['mergeKey'] ?? '');
			$recorded[explode('|', $key)[0]] = true;
		}
		$result->closeCursor();

		$roomIds = [];
		$talk = $this->db->getQueryBuilder();
		$talk->select('id', 'token')->from('talk_rooms')
			->where($talk->expr()->in('token', $talk->createNamedParameter(array_keys($rooms), IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $talk->executeQuery();
		while ($row = $result->fetch()) {
			if (!isset($recorded[(string)$row['token']])) {
				$roomIds[(string)$row['id']] = (string)$row['token'];
			}
		}
		$result->closeCursor();
		if ($roomIds === []) {
			return 0;
		}

		$guestNames = [];
		$attendees = $this->db->getQueryBuilder();
		$attendees->select('actor_type', 'actor_id', 'display_name')->from('talk_attendees')
			->where($attendees->expr()->in('room_id', $attendees->createNamedParameter(array_map('intval', array_keys($roomIds)), IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $attendees->executeQuery();
		while ($row = $result->fetch()) {
			$guestNames[$row['actor_type'] . ':' . $row['actor_id']] = trim((string)$row['display_name']);
		}
		$result->closeCursor();

		$comments = $this->db->getQueryBuilder();
		$comments->select('object_id', 'actor_type', 'actor_id', 'message', 'creation_timestamp')
			->from('comments')
			->where($comments->expr()->eq('object_type', $comments->createNamedParameter('chat')))
			->andWhere($comments->expr()->in('verb', $comments->createNamedParameter(['comment', 'object_shared'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($comments->expr()->in('object_id', $comments->createNamedParameter(array_keys($roomIds), IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($comments->expr()->in('actor_type', $comments->createNamedParameter(['users', 'guests', 'emails'], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('object_id')
			->addOrderBy('actor_type')
			->addOrderBy('actor_id')
			->addOrderBy('creation_timestamp')
			->addOrderBy('id');
		$result = $comments->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$token = $roomIds[(string)$row['object_id']];
			$rows[] = [
				'key' => $token . '|' . $row['actor_type'] . ':' . $row['actor_id'],
				'token' => $token,
				'actorType' => (string)$row['actor_type'],
				'actorId' => (string)$row['actor_id'],
				'message' => (string)$row['message'],
				'time' => $this->timestamp($row['creation_timestamp']),
			];
		}
		$result->closeCursor();

		$added = 0;
		foreach (self::groups($rows) as $group) {
			$last = $group[count($group) - 1];
			$room = $rooms[$last['token']];
			$isUser = $last['actorType'] === 'users';
			$user = $isUser ? $this->userManager->get($last['actorId']) : null;
			$actorUid = $isUser ? $last['actorId'] : null;
			$actorName = $user?->getDisplayName()
				?? (($guestNames[$last['actorType'] . ':' . $last['actorId']] ?? '') ?: ($isUser ? $last['actorId'] : 'Guest'));
			$message = $last['message'];
			if ($message !== '' && str_starts_with($message, '{')) {
				// A shared file or object: Talk keeps its details as JSON.
				$message = '';
			}
			$preview = mb_substr($message, 0, 200) . (mb_strlen($message) > 200 ? '...' : '');
			$payload = [
				'messagePreview' => $preview,
				'messageLength' => mb_strlen($message),
				'projectName' => $names[$room['projectId']] ?? '',
				'count' => count($group),
				'firstAt' => $group[0]['time'],
				'mergeKey' => $last['key'],
			];
			if (!$isUser) {
				$payload['actorType'] = 'guest';
			}
			$eventType = ProjectActivityService::EVENT_TALK_MESSAGE_SENT;
			if ($room['direct'] !== null) {
				$eventType = ProjectActivityService::EVENT_TALK_DIRECT_MESSAGE_SENT;
				$payload['isDirectChat'] = true;
				$payload['directChatId'] = (int)$room['direct']['id'];
				$payload['otherUserId'] = (string)$room['direct']['user1_id'] === (string)$actorUid
					? (string)$room['direct']['user2_id']
					: (string)$room['direct']['user1_id'];
			}

			$insert = $this->db->getQueryBuilder();
			$insert->insert(self::TABLE)->values([
				'project_id' => $insert->createNamedParameter($room['projectId'], IQueryBuilder::PARAM_INT),
				'event_type' => $insert->createNamedParameter($eventType),
				'source' => $insert->createNamedParameter(ProjectActivityService::SOURCE_TALK),
				'actor_uid' => $insert->createNamedParameter($actorUid),
				'actor_display_name' => $insert->createNamedParameter($actorName),
				'payload_json' => $insert->createNamedParameter(json_encode($payload)),
				'occurred_at' => $insert->createNamedParameter((new DateTime('@' . $last['time']))->setTimezone(new DateTimeZone('UTC')), IQueryBuilder::PARAM_DATETIME_MUTABLE),
			])->executeStatement();
			$added++;
		}
		return $added;
	}

	/**
	 * Rows sorted by key then time, cut into runs of one key where each run
	 * spans less than the merge window from its first row.
	 *
	 * @param list<array{key: string, time: int}> $rows
	 * @return list<list<array<string, mixed>>>
	 */
	public static function groups(array $rows): array {
		$groups = [];
		$current = [];
		foreach ($rows as $row) {
			if ($current !== [] && ($current[0]['key'] !== $row['key'] || $row['time'] - $current[0]['time'] >= self::WINDOW)) {
				$groups[] = $current;
				$current = [];
			}
			$current[] = $row;
		}
		if ($current !== []) {
			$groups[] = $current;
		}
		return $groups;
	}

	private function timestamp(mixed $value): int {
		if ($value instanceof \DateTimeInterface) {
			return $value->getTimestamp();
		}
		// Stored in UTC without a zone.
		$date = new DateTime((string)$value, new DateTimeZone('UTC'));
		return $date->getTimestamp();
	}
}
