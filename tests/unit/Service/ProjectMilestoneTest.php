<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Tests\Unit\Service;

use DateTime;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\Label;
use OCA\Deck\Db\LabelMapper;
use OCA\Deck\Db\Stack;
use OCA\Deck\Db\StackMapper;
use OCA\Deck\Event\CardUpdatedEvent;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEvent;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEventMapper;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Listener\DeckEventListener;
use OCA\ProjectCreatorAIO\Migration\Version010054Date20261208100000;
use OCA\ProjectCreatorAIO\Service\DeckDefaultCardsService;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCA\ProjectCreatorAIO\Service\ProjectMilestoneService;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The milestones on Communicatie's Mijlpalen tab: which entries are major,
 * Deck progress, what a viewer sees, and the history read from Deck.
 */
final class ProjectMilestoneTest extends TestCase {
	private function project(): Project {
		$project = new Project();
		$project->setId(42);
		$project->setName('Alpha');
		return $project;
	}

	public function testTheProjectsStepsSignaturesMeetingsAndProgressAreMajor(): void {
		foreach (ProjectActivityService::MAJOR_EVENT_TYPES as $type) {
			$this->assertTrue(ProjectActivityService::isMajor($type, []), $type);
		}
		foreach ([ProjectActivityService::EVENT_TALK_MESSAGE_SENT, ProjectActivityService::EVENT_WHITEBOARD_UPDATED, ProjectActivityService::EVENT_NOTE_CREATED, ProjectActivityService::EVENT_TASK_RESCHEDULED, ProjectActivityService::EVENT_SCENARIO_SAVED, ProjectActivityService::EVENT_MEETING_ANSWERED] as $type) {
			$this->assertFalse(ProjectActivityService::isMajor($type, []), $type);
		}
	}

	public function testAPlanningSaveIsMajorWhenItMovesADateOrTheWeeksOnSite(): void {
		$change = static fn (string $field): array => ['changes' => [['field' => $field, 'from' => null, 'to' => '2027-01-04']]];
		$this->assertTrue(ProjectActivityService::isMajor(ProjectActivityService::EVENT_PLANNING_UPDATED, $change('desiredStartDate')));
		$this->assertTrue(ProjectActivityService::isMajor(ProjectActivityService::EVENT_PLANNING_UPDATED, $change('executionWeeks')));
		$this->assertFalse(ProjectActivityService::isMajor(ProjectActivityService::EVENT_PLANNING_UPDATED, $change('requiredPreparationWeeks')));
		$this->assertFalse(ProjectActivityService::isMajor(ProjectActivityService::EVENT_PLANNING_UPDATED, []));
	}

	public function testAMeetingChangeIsMajorOnlyWhenItMoved(): void {
		$type = ProjectActivityService::EVENT_MEETING_UPDATED;
		$this->assertTrue(ProjectActivityService::isMajor($type, ['start' => '2026-12-10', 'fromStart' => '2026-12-08']));
		$this->assertFalse(ProjectActivityService::isMajor($type, ['start' => '2026-12-10']));
		$this->assertFalse(ProjectActivityService::isMajor($type, ['start' => '2026-12-10', 'fromStart' => '2026-12-10']));
	}

	public function testAFileInAPrivateFolderIsNeverAMilestone(): void {
		$this->assertFalse(ProjectActivityService::isMajor(ProjectActivityService::EVENT_SIGNING_FINISHED, ['storageScope' => 'private']));
	}

	public function testRecordingMarksTheEntryMajor(): void {
		$mapper = $this->createMock(ProjectActivityEventMapper::class);
		$mapper->expects($this->once())->method('createEvent')
			->with(42, ProjectActivityService::EVENT_SIGNING_FINISHED, 'klaas', 'Klaas', $this->anything(), null, ProjectActivityService::SOURCE_FILES, true);
		(new ProjectActivityService($mapper, $this->createMock(LoggerInterface::class)))
			->recordWithActorInfo($this->project(), ProjectActivityService::EVENT_SIGNING_FINISHED, ProjectActivityService::SOURCE_FILES, 'klaas', 'Klaas', ['fileName' => 'Offerte.pdf']);
	}

	public function testCardsDoneInADayAddUpOnceEach(): void {
		$latest = new ProjectActivityEvent();
		$latest->setId(9);
		$latest->setOccurredAt(new DateTime('@1000000'));
		$latest->setPayloadArray(['count' => 2, 'firstAt' => 1_000_000, 'mergeKey' => '', 'cards' => [['id' => 1, 'title' => 'A'], ['id' => 2, 'title' => 'B']]]);
		$mapper = $this->createMock(ProjectActivityEventMapper::class);
		$mapper->method('findLatestByActor')->willReturn($latest);
		$mapper->expects($this->once())->method('update')->with($this->callback(function (ProjectActivityEvent $event): bool {
			$payload = $event->getPayloadArray();
			return $payload['count'] === 3
				&& array_column($payload['cards'], 'id') === [1, 2, 3]
				&& $event->getMajor() === true;
		}))->willReturnArgument(0);
		$service = new ProjectActivityService($mapper, $this->createMock(LoggerInterface::class));

		// Card 2 again and card 3, eight hours later: still the same day's entry.
		$service->recordMerged($this->project(), ProjectActivityService::EVENT_DECK_CARDS_COMPLETED, ProjectActivityService::SOURCE_DECK, 'jan', 'Jan',
			['cards' => [['id' => 2, 'title' => 'B'], ['id' => 3, 'title' => 'C']]], '', new DateTime('@' . (1_000_000 + 8 * 3600)), ProjectActivityService::DAY_SECONDS, 'cards');
	}

	public function testAViewerSeesOnlyProgressOnCardsTheyCanRead(): void {
		$canRead = static fn (int $cardId): bool => $cardId !== 2;
		$event = static function (string $type, array $payload): ProjectActivityEvent {
			$event = new ProjectActivityEvent();
			$event->setEventType($type);
			$event->setPayloadArray($payload);
			return $event;
		};

		$this->assertNull(ProjectMilestoneService::forViewer($event(ProjectActivityService::EVENT_DECK_STEP_COMPLETED, ['cardId' => 2]), $canRead));
		$this->assertNotNull(ProjectMilestoneService::forViewer($event(ProjectActivityService::EVENT_DECK_STEP_COMPLETED, ['cardId' => 1]), $canRead));

		$cards = ProjectMilestoneService::forViewer($event(ProjectActivityService::EVENT_DECK_CARDS_COMPLETED, ['count' => 2, 'cards' => [['id' => 1, 'title' => 'A'], ['id' => 2, 'title' => 'Secret']]]), $canRead);
		$this->assertSame([['id' => 1, 'title' => 'A']], $cards['payload']['cards']);
		$this->assertSame(1, $cards['payload']['count']);
		$this->assertNull(ProjectMilestoneService::forViewer($event(ProjectActivityService::EVENT_DECK_CARDS_COMPLETED, ['cards' => [['id' => 2, 'title' => 'Secret']]]), $canRead));

		$this->assertNotNull(ProjectMilestoneService::forViewer($event(ProjectActivityService::EVENT_SIGNING_FINISHED, []), $canRead));
	}

	public function testTheCriticalLabelMatchesItsNamesInAnyCase(): void {
		$this->assertTrue(DeckDefaultCardsService::isCriticalLabelTitle('Kritieke processtap'));
		$this->assertTrue(DeckDefaultCardsService::isCriticalLabelTitle('KRITIEKE PROCESSTAP '));
		$this->assertTrue(DeckDefaultCardsService::isCriticalLabelTitle('Belangrijk'));
		$this->assertFalse(DeckDefaultCardsService::isCriticalLabelTitle('Later'));
		$this->assertFalse(DeckDefaultCardsService::isCriticalLabelTitle(null));
	}

	public function testDecksHistoryIsReadOncePerChange(): void {
		$cards = [5 => ['projectId' => 42], 6 => ['projectId' => 42]];
		$row = static fn (int $card, string $subject, string $user, int $time, array $params = []): array => [
			'object_id' => $card, 'subject' => $subject, 'user' => $user, 'timestamp' => $time, 'subjectparams' => json_encode($params),
		];
		$changes = Version010054Date20261208100000::changes([
			// Deck writes the same change for every person on the board.
			$row(5, 'card_update_done', 'jan', 200),
			$row(5, 'card_update_done', 'jan', 200),
			// A move out of the done column clears "done": the same subject, an empty "after".
			$row(5, 'card_update_done', 'anna', 300, ['before' => ['date' => '2026-12-01'], 'after' => null]),
			$row(6, 'card_update_undone', 'jan', 100),
			$row(6, 'card_update_done', 'jan', 150, ['before' => null, 'after' => ['date' => '2026-12-01']]),
			// A card on no project board.
			$row(7, 'card_update_done', 'jan', 120),
		], $cards);

		$this->assertSame([
			['cardId' => 6, 'done' => false, 'actor' => 'jan', 'time' => 100],
			['cardId' => 6, 'done' => true, 'actor' => 'jan', 'time' => 150],
			['cardId' => 5, 'done' => true, 'actor' => 'jan', 'time' => 200],
			['cardId' => 5, 'done' => false, 'actor' => 'anna', 'time' => 300],
		], $changes);
	}

	/** @return array{0: DeckEventListener, 1: ProjectActivityService&\PHPUnit\Framework\MockObject\MockObject} */
	private function deckListener(bool $critical): array {
		$stack = new Stack();
		$stack->setBoardId(7);
		$stacks = $this->createMock(StackMapper::class);
		$stacks->method('find')->willReturn($stack);
		$projects = $this->createMock(ProjectMapper::class);
		$projects->method('findByBoardId')->with(7)->willReturn($this->project());
		$label = new Label();
		$label->setTitle($critical ? 'Kritieke processtap' : 'Later');
		$labels = $this->createMock(LabelMapper::class);
		$labels->method('findAssignedLabelsForCard')->willReturn([$label]);
		$activity = $this->createMock(ProjectActivityService::class);
		$user = $this->createConfiguredMock(IUser::class, ['getUID' => 'jan', 'getDisplayName' => 'Jan']);
		$session = $this->createConfiguredMock(IUserSession::class, ['getUser' => $user]);
		return [new DeckEventListener($projects, $stacks, $labels, $activity, $session, $this->createMock(LoggerInterface::class)), $activity];
	}

	private function cardEvent(?DateTime $doneBefore, ?DateTime $doneAfter): CardUpdatedEvent {
		$before = new Card();
		$before->setId(5);
		$before->setTitle('Quickscan');
		$before->setStackId(3);
		$before->setDone($doneBefore);
		$after = new Card();
		$after->setId(5);
		$after->setTitle('Quickscan');
		$after->setStackId(3);
		$after->setDone($doneAfter);
		return new CardUpdatedEvent($after, $before);
	}

	public function testACriticalStepDoneIsAnEntryOfItsOwn(): void {
		[$listener, $activity] = $this->deckListener(true);
		$activity->expects($this->once())->method('record')
			->with($this->anything(), ProjectActivityService::EVENT_DECK_STEP_COMPLETED, ProjectActivityService::SOURCE_DECK, $this->anything(), ['cardId' => 5, 'cardTitle' => 'Quickscan']);
		$activity->expects($this->never())->method('recordMerged');
		$listener->handle($this->cardEvent(null, new DateTime()));
	}

	public function testACriticalStepReopenedIsRecorded(): void {
		[$listener, $activity] = $this->deckListener(true);
		$activity->expects($this->once())->method('record')
			->with($this->anything(), ProjectActivityService::EVENT_DECK_STEP_REOPENED, $this->anything(), $this->anything(), $this->anything());
		$listener->handle($this->cardEvent(new DateTime(), null));
	}

	public function testOtherCardsDoneAreMergedPerDay(): void {
		[$listener, $activity] = $this->deckListener(false);
		$activity->expects($this->never())->method('record');
		$activity->expects($this->once())->method('recordMerged')->with(
			$this->anything(), ProjectActivityService::EVENT_DECK_CARDS_COMPLETED, ProjectActivityService::SOURCE_DECK, 'jan', 'Jan',
			['cards' => [['id' => 5, 'title' => 'Quickscan']]], '', null, ProjectActivityService::DAY_SECONDS, 'cards',
		);
		$listener->handle($this->cardEvent(null, new DateTime()));
	}

	public function testOtherChangesToACardAreLeftToDeck(): void {
		[$listener, $activity] = $this->deckListener(true);
		$activity->expects($this->never())->method('record');
		$activity->expects($this->never())->method('recordMerged');
		$listener->handle($this->cardEvent(null, null));
		$listener->handle($this->cardEvent(new DateTime('2026-12-01'), new DateTime('2026-12-02')));
		[$listener, $activity] = $this->deckListener(false);
		$activity->expects($this->never())->method('recordMerged');
		$listener->handle($this->cardEvent(new DateTime(), null));
	}
}
