<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Service;

use DateTimeInterface;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEvent;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEventMapper;

/**
 * A project's milestones (Communicatie's Mijlpalen tab): its activity entries
 * marked major (ProjectActivityService::isMajor), newest first, as one viewer
 * may see them. Everyone on the project reads them; progress on the board
 * shows only the cards the viewer can read, so card policies that keep cards
 * from external collaborators keep them out here too.
 */
class ProjectMilestoneService {
	private const CURSOR_VERSION = 1;
	/** Rows read per round while filtering fills a page. */
	private const MAX_ROUNDS = 5;

	/** The tab's filters and the event types each stands for. */
	public const TOPICS = [
		'progress' => [
			ProjectActivityService::EVENT_DECK_STEP_COMPLETED,
			ProjectActivityService::EVENT_DECK_STEP_REOPENED,
			ProjectActivityService::EVENT_DECK_CARDS_COMPLETED,
		],
		'planning' => [
			ProjectActivityService::EVENT_PROJECT_CREATED,
			ProjectActivityService::EVENT_PROJECT_HANDED_OVER,
			ProjectActivityService::EVENT_PROJECT_ARCHIVED,
			ProjectActivityService::EVENT_PROJECT_RESTORED,
			ProjectActivityService::EVENT_PLANNING_UPDATED,
		],
		'documents' => [
			ProjectActivityService::EVENT_SIGNING_REQUESTED,
			ProjectActivityService::EVENT_SIGNING_COMPLETED,
			ProjectActivityService::EVENT_SIGNING_FINISHED,
			ProjectActivityService::EVENT_SIGNING_CANCELLED,
		],
		'meetings' => [
			ProjectActivityService::EVENT_MEETING_CREATED,
			ProjectActivityService::EVENT_MEETING_UPDATED,
			ProjectActivityService::EVENT_MEETING_DELETED,
			ProjectActivityService::EVENT_PROPOSAL_CONFIRMED,
			ProjectActivityService::EVENT_TALK_CALL_HELD,
		],
	];

	public function __construct(
		private readonly ProjectActivityEventMapper $eventMapper,
		private readonly NativeDeckActivityReader $deck,
	) {
	}

	/**
	 * @return array{events: list<array<string, mixed>>, hasMore: bool, nextCursor: ?string}
	 */
	public function getMilestones(Project $project, string $userId, int $limit, ?string $topic = null, ?string $cursor = null): array {
		$projectId = (int)$project->getId();
		$topic = isset(self::TOPICS[$topic ?? '']) ? $topic : null;
		$types = $topic !== null ? self::TOPICS[$topic] : null;
		$position = $this->decodeCursor($cursor, $projectId, $userId, $topic);
		$readable = [];
		$canRead = function (int $cardId) use (&$readable, $userId): bool {
			return $readable[$cardId] ??= $this->deck->canReadCard($cardId, $userId);
		};

		$events = [];
		$hasMore = false;
		for ($round = 0; $round < self::MAX_ROUNDS && count($events) < $limit; $round++) {
			$rows = $this->eventMapper->findMajorBefore($projectId, $limit + 1, $types, $position);
			$read = 0;
			foreach ($rows as $row) {
				if (count($events) >= $limit) {
					break;
				}
				$read++;
				$position = ['timestamp' => $row->getOccurredAt()?->format(DateTimeInterface::ATOM) ?? '', 'id' => (int)$row->getId()];
				$visible = self::forViewer(ProjectActivityService::prepareEventForUser($row, $userId), $canRead);
				if ($visible !== null) {
					$events[] = $visible;
				}
			}
			// Rows left unread are the next page's; a full batch read through
			// (some hidden from this viewer) may have more after it.
			$hasMore = $read < count($rows) || count($rows) > $limit;
			if (!$hasMore) {
				break;
			}
		}

		return [
			'events' => $events,
			'hasMore' => $hasMore,
			'nextCursor' => $hasMore ? $this->encodeCursor($projectId, $userId, $topic, $position) : null,
		];
	}

	/**
	 * An entry as a viewer sees it, or null when it is none of theirs: progress
	 * on cards they can't read is left out, and an entry of cards done keeps
	 * only the ones they can read.
	 *
	 * @param callable(int): bool $canRead
	 * @return array<string, mixed>|null
	 */
	public static function forViewer(ProjectActivityEvent $event, callable $canRead): ?array {
		$data = $event->jsonSerialize();
		$payload = $data['payload'];
		switch ($event->getEventType()) {
			case ProjectActivityService::EVENT_DECK_STEP_COMPLETED:
			case ProjectActivityService::EVENT_DECK_STEP_REOPENED:
				return $canRead((int)($payload['cardId'] ?? 0)) ? $data : null;
			case ProjectActivityService::EVENT_DECK_CARDS_COMPLETED:
				$cards = array_values(array_filter(
					(array)($payload['cards'] ?? []),
					static fn ($card): bool => is_array($card) && $canRead((int)($card['id'] ?? 0)),
				));
				if ($cards === []) {
					return null;
				}
				$data['payload']['cards'] = $cards;
				$data['payload']['count'] = count($cards);
				return $data;
			default:
				return $data;
		}
	}

	/** @param array{timestamp: string, id: int}|null $position */
	private function encodeCursor(int $projectId, string $userId, ?string $topic, ?array $position): ?string {
		if ($position === null) {
			return null;
		}
		$json = json_encode([
			'version' => self::CURSOR_VERSION,
			'projectId' => $projectId,
			'userId' => $userId,
			'topic' => $topic ?? '',
			'position' => $position,
		], JSON_UNESCAPED_SLASHES);
		return $json === false ? null : rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
	}

	/** @return array{timestamp: string, id: int}|null */
	private function decodeCursor(?string $cursor, int $projectId, string $userId, ?string $topic): ?array {
		if ($cursor === null || trim($cursor) === '') {
			return null;
		}
		$decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
		$data = $decoded === false ? null : json_decode($decoded, true);
		$position = is_array($data) ? ($data['position'] ?? null) : null;
		if (!is_array($data)
			|| ($data['version'] ?? null) !== self::CURSOR_VERSION
			|| ($data['projectId'] ?? null) !== $projectId
			|| ($data['userId'] ?? null) !== $userId
			|| ($data['topic'] ?? null) !== ($topic ?? '')
			|| !is_array($position)
			|| !is_string($position['timestamp'] ?? null) || $position['timestamp'] === ''
			|| !is_int($position['id'] ?? null) || $position['id'] <= 0) {
			return null;
		}
		return ['timestamp' => $position['timestamp'], 'id' => $position['id']];
	}
}
