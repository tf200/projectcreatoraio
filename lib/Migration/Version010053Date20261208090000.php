<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Migration;

use Closure;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Communicatie's Mijlpalen tab lists a project's milestones (major events)
 * from its activity. Each entry now says whether it is one ("major"), set
 * when it is recorded (ProjectActivityService::isMajor). This adds the column
 * and marks the entries recorded before by the same rules.
 */
class Version010053Date20261208090000 extends SimpleMigrationStep {
	private const TABLE = 'project_activity_events';
	private const INDEX = 'proj_act_major_idx';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->getTable(self::TABLE);
		$changed = false;
		if (!$table->hasColumn('major')) {
			// Nullable, as Nextcloud wants for booleans (Oracle has none).
			$table->addColumn('major', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$changed = true;
		}
		if (!$table->hasIndex(self::INDEX)) {
			$table->addIndex(['project_id', 'major', 'occurred_at'], self::INDEX);
			$changed = true;
		}
		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$types = array_merge(ProjectActivityService::MAJOR_EVENT_TYPES, [
			ProjectActivityService::EVENT_PLANNING_UPDATED,
			ProjectActivityService::EVENT_MEETING_UPDATED,
		]);
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'event_type', 'payload_json')
			->from(self::TABLE)
			->where($qb->expr()->in('event_type', $qb->createNamedParameter($types, IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			$payload = json_decode((string)($row['payload_json'] ?? ''), true);
			if (ProjectActivityService::isMajor((string)$row['event_type'], is_array($payload) ? $payload : [])) {
				$ids[] = (int)$row['id'];
			}
		}
		$result->closeCursor();

		foreach (array_chunk($ids, 500) as $chunk) {
			$update = $this->db->getQueryBuilder();
			$update->update(self::TABLE)
				->set('major', $update->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
				->where($update->expr()->in('id', $update->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		if ($ids !== []) {
			$output->info(sprintf('Marked %d earlier activity entries as milestones.', count($ids)));
		}
	}
}
