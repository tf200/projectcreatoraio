<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Db;

use DateTime;
use DateTimeInterface;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class ProjectActivityEventMapper extends QBMapper {
	public const TABLE_NAME = 'project_activity_events';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, ProjectActivityEvent::class);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public function createEvent(
		int $projectId,
		string $eventType,
		?string $actorUid,
		?string $actorDisplayName,
		array $payload = [],
		?DateTimeInterface $occurredAt = null,
		string $source = 'internal',
		bool $major = false,
	): ProjectActivityEvent {
		$event = new ProjectActivityEvent();
		$event->setProjectId($projectId);
		$event->setEventType($eventType);
		$event->setSource($source);
		$event->setActorUid($actorUid);
		$event->setActorDisplayName($actorDisplayName);
		$event->setPayloadArray($payload);
		$event->setOccurredAt($occurredAt instanceof DateTimeInterface ? DateTime::createFromInterface($occurredAt) : new DateTime());
		$event->setMajor($major);

		return $this->insert($event);
	}

	/**
	 * @return ProjectActivityEvent[]
	 */
	public function findForDigest(int $projectId, int $afterEventId = 0, ?DateTimeInterface $notBefore = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterEventId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		if ($notBefore instanceof DateTimeInterface) {
			$qb->andWhere($qb->expr()->gte('occurred_at', $qb->createNamedParameter(DateTime::createFromInterface($notBefore), IQueryBuilder::PARAM_DATETIME_MUTABLE)));
		}

		return $this->findEntities($qb);
	}

	/**
	 * @return ProjectActivityEvent[]
	 */
	public function findForProject(int $projectId, ?string $eventType = null, int $limit = 20, int $offset = 0, ?string $source = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('occurred_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);

		if ($eventType !== null && $eventType !== '') {
			$qb->andWhere($qb->expr()->eq('event_type', $qb->createNamedParameter($eventType, IQueryBuilder::PARAM_STR)));
		}

		if ($source !== null && $source !== '') {
			$qb->andWhere($qb->expr()->eq('source', $qb->createNamedParameter($source, IQueryBuilder::PARAM_STR)));
		}

		return $this->findEntities($qb);
	}

	/**
	 * @param array{timestamp?: string, id?: int}|null $cursor
	 * @return ProjectActivityEvent[]
	 */
	public function findForProjectBefore(int $projectId, int $limit = 20, ?string $source = null, ?array $cursor = null, ?string $excludeSource = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('occurred_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);

		if ($source !== null && $source !== '') {
			$qb->andWhere($this->sourceCondition($qb, $source));
		}
		if ($excludeSource !== null && $excludeSource !== '') {
			$qb->andWhere($qb->expr()->neq('source', $qb->createNamedParameter($excludeSource, IQueryBuilder::PARAM_STR)));
		}

		$timestamp = (string)($cursor['timestamp'] ?? '');
		$id = (int)($cursor['id'] ?? 0);
		if ($timestamp !== '' && $id > 0) {
			$before = new DateTime($timestamp);
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->lt('occurred_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
				$qb->expr()->andX(
					$qb->expr()->eq('occurred_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
					$qb->expr()->lt('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
				),
			));
		}

		return $this->findEntities($qb);
	}

	/**
	 * A project's milestones (major events), newest first, from before the
	 * cursor. $types narrows them to some event types.
	 *
	 * @param list<string>|null $types
	 * @param array{timestamp?: string, id?: int}|null $cursor
	 * @return ProjectActivityEvent[]
	 */
	public function findMajorBefore(int $projectId, int $limit = 20, ?array $types = null, ?array $cursor = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('major', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->orderBy('occurred_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);

		if ($types !== null) {
			if ($types === []) {
				return [];
			}
			$qb->andWhere($qb->expr()->in('event_type', $qb->createNamedParameter($types, IQueryBuilder::PARAM_STR_ARRAY)));
		}

		$timestamp = (string)($cursor['timestamp'] ?? '');
		$id = (int)($cursor['id'] ?? 0);
		if ($timestamp !== '' && $id > 0) {
			$before = new DateTime($timestamp);
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->lt('occurred_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
				$qb->expr()->andX(
					$qb->expr()->eq('occurred_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
					$qb->expr()->lt('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
				),
			));
		}

		return $this->findEntities($qb);
	}

	/**
	 * Event types the Activity tab's topic filters stand for. Notes and
	 * planning events were recorded with the source "internal" before these
	 * filters existed, so they are matched by type as well as by source.
	 */
	public const TOPIC_EVENT_TYPES = [
		'notes' => ['note_created', 'note_updated', 'note_deleted', 'project_notes_updated'],
		'planning' => ['timeline_item_created', 'timeline_item_updated', 'timeline_item_deleted', 'timeline_reordered'],
	];

	/**
	 * What a source filter matches: one source, or for a topic (notes,
	 * planning) its own source plus the older event types it covers.
	 */
	private function sourceCondition(IQueryBuilder $qb, string $source): string {
		$bySource = $qb->expr()->eq('source', $qb->createNamedParameter($source, IQueryBuilder::PARAM_STR));
		$types = self::TOPIC_EVENT_TYPES[$source] ?? null;
		if ($types === null) {
			return (string)$bySource;
		}
		return (string)$qb->expr()->orX(
			$bySource,
			$qb->expr()->in('event_type', $qb->createNamedParameter($types, IQueryBuilder::PARAM_STR_ARRAY)),
		);
	}

	/**
	 * The newest event of one type by one person in a project, or null.
	 */
	public function findLatestByActor(int $projectId, string $eventType, ?string $actorUid): ?ProjectActivityEvent {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('event_type', $qb->createNamedParameter($eventType, IQueryBuilder::PARAM_STR)))
			->orderBy('occurred_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults(1);
		if ($actorUid === null || $actorUid === '') {
			$qb->andWhere($qb->expr()->isNull('actor_uid'));
		} else {
			$qb->andWhere($qb->expr()->eq('actor_uid', $qb->createNamedParameter($actorUid, IQueryBuilder::PARAM_STR)));
		}

		return $this->findEntities($qb)[0] ?? null;
	}

	/**
	 * A project's newest events from one source, newest first.
	 *
	 * @return ProjectActivityEvent[]
	 */
	public function findRecentBySource(int $projectId, string $source, int $limit = 100): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('source', $qb->createNamedParameter($source, IQueryBuilder::PARAM_STR)))
			->orderBy('occurred_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);

		return $this->findEntities($qb);
	}

	public function deleteByProject(int $projectId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
