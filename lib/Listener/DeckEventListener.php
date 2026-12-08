<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Listener;

use OCA\Deck\Db\LabelMapper;
use OCA\Deck\Db\StackMapper;
use OCA\Deck\Event\CardUpdatedEvent;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Service\DeckDefaultCardsService;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Progress on a project's Deck board, for the milestones (Communicatie's
 * Mijlpalen tab): a card done or reopened. Deck marks a card done when it is
 * ticked or moved into the done column, and sends CardUpdatedEvent with the
 * card as it was, so comparing "done" before and after catches both.
 *
 * - A critical process step done or reopened is an entry of its own.
 * - Other cards done are one entry per person per day, with the cards.
 *
 * Everything else on the board (edits, moves between other columns, sharing)
 * is left to Deck's own activity, which the Activity tab reads.
 *
 * @template-implements IEventListener<Event>
 */
class DeckEventListener implements IEventListener {
	public function __construct(
		private readonly ProjectMapper $projectMapper,
		private readonly StackMapper $stackMapper,
		private readonly LabelMapper $labelMapper,
		private readonly ProjectActivityService $projectActivityService,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof CardUpdatedEvent) {
			return;
		}
		try {
			$this->handleCardUpdated($event);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not record Deck progress in the project activity', ['exception' => $e]);
		}
	}

	private function handleCardUpdated(CardUpdatedEvent $event): void {
		$before = $event->getCardBefore();
		if ($before === null) {
			return;
		}
		$card = $event->getCard();
		$wasDone = $before->getDone() !== null;
		$isDone = $card->getDone() !== null;
		if ($wasDone === $isDone) {
			return;
		}

		$boardId = $this->getBoardIdFromCard($card);
		$project = $boardId !== null ? $this->projectMapper->findByBoardId($boardId) : null;
		if ($project === null) {
			return;
		}

		$cardId = (int)($card->getId() ?? 0);
		$title = trim((string)$card->getTitle());
		$actor = $this->userSession->getUser();

		if ($this->isCritical($cardId)) {
			$this->projectActivityService->record(
				$project,
				$isDone ? ProjectActivityService::EVENT_DECK_STEP_COMPLETED : ProjectActivityService::EVENT_DECK_STEP_REOPENED,
				ProjectActivityService::SOURCE_DECK,
				$actor,
				['cardId' => $cardId, 'cardTitle' => $title],
			);
			return;
		}
		if (!$isDone) {
			return;
		}
		$this->projectActivityService->recordMerged(
			$project,
			ProjectActivityService::EVENT_DECK_CARDS_COMPLETED,
			ProjectActivityService::SOURCE_DECK,
			$actor?->getUID(),
			$actor?->getDisplayName(),
			['cards' => [['id' => $cardId, 'title' => $title]]],
			'',
			null,
			ProjectActivityService::DAY_SECONDS,
			'cards',
		);
	}

	private function isCritical(int $cardId): bool {
		if ($cardId <= 0) {
			return false;
		}
		foreach ($this->labelMapper->findAssignedLabelsForCard($cardId) as $label) {
			if (DeckDefaultCardsService::isCriticalLabelTitle($label->getTitle())) {
				return true;
			}
		}
		return false;
	}

	private function getBoardIdFromCard($card): ?int {
		$stackId = (int)$card->getStackId();
		if ($stackId <= 0) {
			return null;
		}
		try {
			return $this->stackMapper->find($stackId)->getBoardId();
		} catch (\Throwable) {
			return null;
		}
	}
}
