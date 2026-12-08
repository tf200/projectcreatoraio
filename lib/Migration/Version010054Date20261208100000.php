<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Migration;

use Closure;
use DateTime;
use DateTimeZone;
use OCA\ProjectCreatorAIO\Service\DeckDefaultCardsService;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Progress on project boards was never recorded in the project activity: the
 * Deck listener's registration asked for a class Deck doesn't have. Deck's own
 * activity kept it, so this fills in the milestones from there, the way the
 * Deck listener records them now:
 *
 * - a critical process step done or reopened, one entry each;
 * - other cards done, one entry per person per day with the cards.
 *
 * Deck writes a row for every person who could see the board, so the same
 * change is read once. Whether a card is a critical step is taken from its
 * labels today; cards deleted since are left out.
 */
class Version010054Date20261208100000 extends SimpleMigrationStep {
	private const TABLE = 'project_activity_events';
	private const SUBJECTS = ['card_update_done', 'card_update_undone'];

	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		try {
			$added = $this->addDeckProgress();
			if ($added > 0) {
				$output->info(sprintf('Added %d Deck progress milestones from Deck\'s activity.', $added));
			}
		} catch (\Throwable $e) {
			$output->warning('Deck progress was not added to the project milestones: ' . $e->getMessage());
		}
	}

	private function addDeckProgress(): int {
		$cards = $this->projectCards();
		if ($cards === []) {
			return 0;
		}
		$changes = self::changes($this->activityRows(array_keys($cards)), $cards);

		$added = 0;
		$open = [];
		foreach ($changes as $change) {
			$card = $cards[$change['cardId']];
			$actor = $change['actor'];
			$name = $actor !== '' ? ($this->userManager->getDisplayName($actor) ?? $actor) : null;
			$base = ['projectName' => $card['projectName']];

			if ($card['critical']) {
				$this->insert($card['projectId'], $change['done'] ? ProjectActivityService::EVENT_DECK_STEP_COMPLETED : ProjectActivityService::EVENT_DECK_STEP_REOPENED,
					$actor, $name, $base + ['cardId' => $change['cardId'], 'cardTitle' => $card['title']], $change['time']);
				$added++;
				continue;
			}
			if (!$change['done']) {
				continue;
			}
			$key = $card['projectId'] . '|' . $actor;
			$entry = ['id' => $change['cardId'], 'title' => $card['title']];
			if (isset($open[$key]) && $change['time'] - $open[$key]['firstAt'] < ProjectActivityService::DAY_SECONDS) {
				if (!in_array($entry, $open[$key]['cards'], true)) {
					$open[$key]['cards'][] = $entry;
				}
				$open[$key]['last'] = $change['time'];
				continue;
			}
			if (isset($open[$key])) {
				$added += $this->insertCards($open[$key]);
			}
			$open[$key] = ['projectId' => $card['projectId'], 'actor' => $actor, 'name' => $name, 'base' => $base, 'firstAt' => $change['time'], 'last' => $change['time'], 'cards' => [$entry]];
		}
		foreach ($open as $group) {
			$added += $this->insertCards($group);
		}
		return $added;
	}

	/**
	 * Done and reopened, oldest first and once per change, from Deck's rows.
	 * "card_update_done" is also what Deck writes when a move out of the done
	 * column clears "done"; its "after" then is empty.
	 *
	 * @param list<array{object_id: int, subject: string, user: string, timestamp: int, subjectparams: string}> $rows
	 * @param array<int, array<string, mixed>> $cards
	 * @return list<array{cardId: int, done: bool, actor: string, time: int}>
	 */
	public static function changes(array $rows, array $cards): array {
		$seen = [];
		$changes = [];
		foreach ($rows as $row) {
			$cardId = (int)$row['object_id'];
			if (!isset($cards[$cardId]) || !in_array($row['subject'], self::SUBJECTS, true)) {
				continue;
			}
			$params = json_decode((string)$row['subjectparams'], true);
			$params = is_array($params) ? $params : [];
			$done = $row['subject'] === 'card_update_done' && !(array_key_exists('after', $params) && empty($params['after']));
			$key = $cardId . '|' . $row['timestamp'] . '|' . $row['user'] . '|' . (int)$done;
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$changes[] = ['cardId' => $cardId, 'done' => $done, 'actor' => (string)$row['user'], 'time' => (int)$row['timestamp']];
		}
		usort($changes, static fn (array $a, array $b): int => $a['time'] <=> $b['time'] ?: $a['cardId'] <=> $b['cardId']);
		return $changes;
	}

	/**
	 * The live cards on project boards, with their project and whether they
	 * carry the critical process step label.
	 *
	 * @return array<int, array{projectId: int, projectName: string, title: string, critical: bool}>
	 */
	private function projectCards(): array {
		// Projects keep their board id as text, so they are matched in PHP,
		// not joined (PostgreSQL won't compare text with a number).
		$projects = [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'board_id')->from('custom_projects');
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$boardId = (int)trim((string)($row['board_id'] ?? ''));
			if ($boardId > 0) {
				$projects[$boardId] = ['projectId' => (int)$row['id'], 'projectName' => trim((string)($row['name'] ?? ''))];
			}
		}
		$result->closeCursor();
		if ($projects === []) {
			return [];
		}

		$stacks = [];
		foreach (array_chunk(array_keys($projects), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'board_id')->from('deck_stacks')
				->where($qb->expr()->in('board_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$stacks[(int)$row['id']] = $projects[(int)$row['board_id']];
			}
			$result->closeCursor();
		}

		$cards = [];
		foreach (array_chunk(array_keys($stacks), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'title', 'stack_id')->from('deck_cards')
				->where($qb->expr()->in('stack_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$cards[(int)$row['id']] = $stacks[(int)$row['stack_id']] + [
					'title' => trim((string)($row['title'] ?? '')),
					'critical' => false,
				];
			}
			$result->closeCursor();
		}

		foreach (array_chunk(array_keys($cards), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('al.card_id', 'l.title')
				->from('deck_assigned_labels', 'al')
				->innerJoin('al', 'deck_labels', 'l', $qb->expr()->eq('l.id', 'al.label_id'))
				->where($qb->expr()->in('al.card_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				if (DeckDefaultCardsService::isCriticalLabelTitle((string)$row['title'])) {
					$cards[(int)$row['card_id']]['critical'] = true;
				}
			}
			$result->closeCursor();
		}
		return $cards;
	}

	/**
	 * @param list<int> $cardIds
	 * @return list<array{object_id: int, subject: string, user: string, timestamp: int, subjectparams: string}>
	 */
	private function activityRows(array $cardIds): array {
		$rows = [];
		foreach (array_chunk($cardIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('object_id', 'subject', 'user', 'timestamp', 'subjectparams')
				->from('activity')
				->where($qb->expr()->eq('app', $qb->createNamedParameter('deck')))
				->andWhere($qb->expr()->eq('object_type', $qb->createNamedParameter('deck_card')))
				->andWhere($qb->expr()->in('subject', $qb->createNamedParameter(self::SUBJECTS, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->in('object_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$rows[] = [
					'object_id' => (int)$row['object_id'],
					'subject' => (string)$row['subject'],
					'user' => (string)($row['user'] ?? ''),
					'timestamp' => (int)$row['timestamp'],
					'subjectparams' => (string)($row['subjectparams'] ?? ''),
				];
			}
			$result->closeCursor();
		}
		return $rows;
	}

	/** @param array<string, mixed> $group */
	private function insertCards(array $group): int {
		$this->insert($group['projectId'], ProjectActivityService::EVENT_DECK_CARDS_COMPLETED, $group['actor'], $group['name'], $group['base'] + [
			'cards' => $group['cards'],
			'count' => count($group['cards']),
			'firstAt' => $group['firstAt'],
			'mergeKey' => '',
		], $group['last']);
		return 1;
	}

	/** @param array<string, mixed> $payload */
	private function insert(int $projectId, string $type, string $actor, ?string $name, array $payload, int $time): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)
			->values([
				'project_id' => $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT),
				'actor_uid' => $qb->createNamedParameter($actor !== '' ? $actor : null),
				'actor_display_name' => $qb->createNamedParameter($name),
				'event_type' => $qb->createNamedParameter($type),
				'source' => $qb->createNamedParameter(ProjectActivityService::SOURCE_DECK),
				'payload_json' => $qb->createNamedParameter(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'),
				'occurred_at' => $qb->createNamedParameter((new DateTime('@' . $time))->setTimezone(new DateTimeZone('UTC')), IQueryBuilder::PARAM_DATETIME_MUTABLE),
				'major' => $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
			])
			->executeStatement();
	}
}
