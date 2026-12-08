<?php

namespace OCA\ProjectCreatorAIO\Service;

use DateInterval;
use DateTime;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\Label;
use OCA\Deck\Db\Stack;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\LabelService;
use OCA\Deck\Service\StackService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

class DeckDefaultCardsService
{
	/** Spelling approved by the client in the review of 25 November 2026. */
	private const IMPORTANT_LABEL_TITLE = 'Kritieke processtap';
	/** Earlier names of that label; a board that still has one gets it renamed. */
	private const LEGACY_IMPORTANT_LABEL_TITLES = ['Kritieke Processtap', 'Belangrijk'];
	private const IMPORTANT_LABEL_COLOR = 'FF0000';
	private const DEFAULT_CARD_DEADLINE_INTERVAL = 'P3M';

	private DefaultLanguageL10n $contentL10n;

	public function __construct(
		private readonly CardService $cardService,
		private readonly LabelService $labelService,
		private readonly StackService $stackService,
		private readonly BoardService $boardService,
		private readonly LoggerInterface $logger,
		private readonly ?IDBConnection $db = null,
		?DefaultLanguageL10n $contentL10n = null,
	) {
		$this->contentL10n = $contentL10n ?? DefaultLanguageL10n::instance();
	}

	/** @return array<string, \OCA\Deck\Db\Card> */
	public function seedForProjectType(int $projectType, Board $board, IUser $owner): array
	{
		// Every project board gets the Blokkade label, whatever its type.
		if ($this->db !== null && (int)$board->getId() > 0) {
			try {
				(new BlockerLabel($this->db))->ensure((int)$board->getId());
			} catch (Throwable $e) {
				$this->logger->warning('Unable to add the Blokkade label', ['boardId' => (int)$board->getId(), 'exception' => $e]);
			}
		}

		$nextPriorityCards = ProjectTypeDeckDefaults::getNextPriorityCards($projectType);
		$processStepCards = ProjectTypeDeckDefaults::getProcessStepCards($projectType);

		if ($nextPriorityCards === [] && $processStepCards === []) {
			return [];
		}

		try {
			$boardId = (int)$board->getId();
			if ($boardId <= 0) {
				return [];
			}

			$board = $this->boardService->find($boardId, true);

			$stacks = $this->getBoardStacks($board, $owner);
			$processStepsStack = $this->findStackByOrder($stacks, 0);
			$nextPriorityStack = $this->findStackByOrder($stacks, 1);

			if ($processStepsStack === null || $nextPriorityStack === null) {
				$this->logger->warning('Deck default card seeding skipped: missing default stacks', [
					'boardId' => $boardId,
					'hasProcessSteps' => $processStepsStack !== null,
					'hasNextPriority' => $nextPriorityStack !== null,
				]);
				return [];
			}

			$importantLabelId = $this->ensureImportantLabelId($boardId, $board, $owner);

			$seededCards = $this->seedCardsIntoStack(
				$boardId,
				$nextPriorityStack,
				$nextPriorityCards,
				$owner->getUID(),
				$importantLabelId,
			);

			$seededCards += $this->seedCardsIntoStack(
				$boardId,
				$processStepsStack,
				$processStepCards,
				$owner->getUID(),
				$importantLabelId,
			);

			$this->syncCardDependencies($seededCards, $projectType);

			return $seededCards;
		} catch (Throwable $e) {
			$this->logger->error('Deck default card seeding failed', [
				'exception' => $e,
				'boardId' => $board->getId(),
				'projectType' => $projectType,
			]);
			throw $e;
		}
	}

	/**
	 * @return Stack[]
	 */
	private function getBoardStacks(Board $board, IUser $owner): array
	{
		$stacks = $board->getStacks() ?? [];
		if (!empty($stacks)) {
			return $stacks;
		}

		return $this->stackService->findAll((int)$board->getId());
	}

	/**
	 * @param Stack[] $stacks
	 */
	private function findStackByOrder(array $stacks, int $order): ?Stack
	{
		foreach ($stacks as $stack) {
			if ((int)$stack->getOrder() === $order) {
				return $stack;
			}
		}
		return null;
	}

	private function ensureImportantLabelId(int $boardId, Board $board, IUser $owner): ?int
	{
		$label = $this->findLabelByTitle($board, self::IMPORTANT_LABEL_TITLE);
		if ($label !== null) {
			return (int) $label->getId();
		}

		foreach (self::LEGACY_IMPORTANT_LABEL_TITLES as $legacyTitle) {
			$legacyLabel = $this->findLabelByTitle($board, $legacyTitle);
			if ($legacyLabel === null) {
				continue;
			}

			try {
				$updatedLabel = $this->labelService->update(
					(int) $legacyLabel->getId(),
					self::IMPORTANT_LABEL_TITLE,
					self::IMPORTANT_LABEL_COLOR
				);
				return (int) $updatedLabel->getId();
			} catch (Throwable $e) {
				$this->logger->warning('Unable to rename legacy important label; using existing label title', [
					'boardId' => $boardId,
					'legacyTitle' => $legacyTitle,
					'exception' => $e,
				]);
				return (int) $legacyLabel->getId();
			}
		}

		try {
			/** @var Label $label */
			$label = $this->labelService->create(self::IMPORTANT_LABEL_TITLE, self::IMPORTANT_LABEL_COLOR, $boardId);
			return (int)$label->getId();
		} catch (Throwable $e) {
			try {
				$refreshedBoard = $this->boardService->find($boardId, true);
				$refreshedLabel = $this->findLabelByTitle($refreshedBoard, self::IMPORTANT_LABEL_TITLE);
				return $refreshedLabel !== null ? (int) $refreshedLabel->getId() : null;
			} catch (Throwable $e2) {
				$this->logger->warning('Unable to create/find important label; important cards will be unlabelled', [
					'boardId' => $boardId,
					'exception' => $e2,
				]);
				return null;
			}
		}
	}

	/**
	 * Whether a label marks a critical process step: its name now or an
	 * earlier one, ignoring case as Deck's dashboard and the Tasks tab do
	 * (src/new/tasks-progress.js).
	 */
	public static function isCriticalLabelTitle(?string $title): bool
	{
		$title = mb_strtolower(trim((string)$title));
		foreach ([self::IMPORTANT_LABEL_TITLE, ...self::LEGACY_IMPORTANT_LABEL_TITLES] as $name) {
			if ($title === mb_strtolower($name)) {
				return true;
			}
		}
		return false;
	}

	private function findLabelByTitle(Board $board, string $title): ?Label
	{
		$labels = $board->getLabels() ?? [];
		foreach ($labels as $label) {
			if ($label instanceof Label && $label->getTitle() === $title) {
				return $label;
			}
		}
		return null;
	}

	/**
	 * @param array<int, array{key: string, title: string, important: bool}> $cards
	 * @return array<string, \OCA\Deck\Db\Card>
	 */
	private function seedCardsIntoStack(int $boardId, Stack $stack, array $cards, string $ownerUid, ?int $importantLabelId): array
	{
		$seededCards = [];
		foreach ($cards as $index => $cardTemplate) {
			try {
				// Cards are shared by the whole project: title in the server default language.
				$card = $this->cardService->create(
					ProjectTypeDeckDefaults::translateTitle($cardTemplate['title'], $this->contentL10n->get()),
					(int)$stack->getId(),
					'plain',
					(int)$index,
					$ownerUid,
					'',
					$this->buildDefaultCardDeadline(),
					new DateTime(),
				);
			} catch (Throwable $e) {
				$this->logger->error('Deck default card seeding: unable to create card', [
					'exception' => $e,
					'stackId' => $stack->getId(),
					'stackOrder' => $stack->getOrder(),
					'title' => $cardTemplate['title'] ?? null,
				]);
				throw $e;
			}

			$seededCards[$cardTemplate['key']] = $card;
			if ($importantLabelId !== null && ($cardTemplate['important'] ?? false)) {
				try {
					$this->cardService->assignLabelForSystem((int)$card->getId(), $importantLabelId);
				} catch (Throwable $e) {
					$this->logger->warning('Deck default card seeding: unable to assign important label', [
						'exception' => $e,
						'cardId' => (int)$card->getId(),
						'title' => $cardTemplate['title'] ?? null,
					]);
				}
			}
		}

		return $seededCards;
	}

	private function buildDefaultCardDeadline(): DateTime
	{
		return (new DateTime())->add(new DateInterval(self::DEFAULT_CARD_DEADLINE_INTERVAL));
	}

	/**
	 * @param array<string, \OCA\Deck\Db\Card> $seededCards
	 */
	private function syncCardDependencies(array $seededCards, int $projectType): void
	{
		if ($this->db === null) {
			return;
		}

		foreach (ProjectTypeDeckDefaults::getDefaultDependencyKeys($projectType) as $successorKey => $predecessorKeys) {
			$successorCard = $seededCards[$successorKey] ?? null;
			if ($successorCard === null) {
				continue;
			}
			$cardId = (int) $successorCard->getId();

			foreach ($predecessorKeys as $predKey) {
				$predCard = $seededCards[$predKey] ?? null;
				if ($predCard === null) {
					continue;
				}
				$predId = (int) $predCard->getId();

				$this->persistDependency($cardId, $predId);
			}
		}
	}

	private function persistDependency(int $cardId, int $dependentCardId): void
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')
				->from('deck_dependent_cards')
				->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('dependent_card_id', $qb->createNamedParameter($dependentCardId, IQueryBuilder::PARAM_INT)))
				->setMaxResults(1);
			if ($qb->executeQuery()->fetchOne() !== false) {
				return;
			}

			$qb = $this->db->getQueryBuilder();
			$qb->insert('deck_dependent_cards')
				->values([
					'card_id' => $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT),
					'dependent_card_id' => $qb->createNamedParameter($dependentCardId, IQueryBuilder::PARAM_INT),
				]);
			$qb->executeStatement();
		} catch (Throwable $e) {
			$this->logger->error('Unable to persist default Deck card dependency', [
				'cardId' => $cardId,
				'dependentCardId' => $dependentCardId,
				'exception' => $e,
			]);
		}
	}
}
