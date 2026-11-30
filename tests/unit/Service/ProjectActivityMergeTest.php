<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Tests\Unit\Service;

use DateTime;
use OCA\ProjectCreatorAIO\Controller\TimelineApiController;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEvent;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEventMapper;
use OCA\ProjectCreatorAIO\Migration\Version010051Date20261130090000;
use OCA\ProjectCreatorAIO\Service\AgendaActivityService;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Repeats recorded as one entry per person per hour, the planning diff, the
 * agenda's reading of meetings and proposals, and the migration's grouping.
 */
final class ProjectActivityMergeTest extends TestCase {
	private function project(): Project {
		$project = new Project();
		$project->setId(42);
		$project->setName('Alpha');
		return $project;
	}

	private function latest(int $firstAt, int $count, string $key = ''): ProjectActivityEvent {
		$event = new ProjectActivityEvent();
		$event->setId(9);
		$event->setOccurredAt(new DateTime('@' . ($firstAt + 60)));
		$event->setPayloadArray(['count' => $count, 'firstAt' => $firstAt, 'mergeKey' => $key, 'fileSize' => 10]);
		return $event;
	}

	public function testARepeatWithinTheHourCountsUpTheEntryAndMovesItToNow(): void {
		$mapper = $this->createMock(ProjectActivityEventMapper::class);
		$mapper->method('findLatestByActor')->willReturn($this->latest(1_000_000, 3));
		$mapper->expects($this->never())->method('createEvent');
		$mapper->expects($this->once())->method('update')->with($this->callback(function (ProjectActivityEvent $event): bool {
			$payload = $event->getPayloadArray();
			return $payload['count'] === 4
				&& $payload['firstAt'] === 1_000_000
				&& $payload['fileSize'] === 20
				&& $event->getOccurredAt()->getTimestamp() === 1_000_000 + 1800;
		}))->willReturnArgument(0);

		(new ProjectActivityService($mapper, $this->createMock(LoggerInterface::class)))
			->recordMerged($this->project(), ProjectActivityService::EVENT_WHITEBOARD_UPDATED, ProjectActivityService::SOURCE_WHITEBOARD,
				'alice', 'Alice', ['fileSize' => 20], '', new DateTime('@' . (1_000_000 + 1800)));
	}

	public function testAnHourAfterTheFirstRepeatANewEntryStarts(): void {
		$mapper = $this->createMock(ProjectActivityEventMapper::class);
		$mapper->method('findLatestByActor')->willReturn($this->latest(1_000_000, 3));
		$mapper->expects($this->never())->method('update');
		$mapper->expects($this->once())->method('createEvent')->with(
			42, ProjectActivityService::EVENT_WHITEBOARD_UPDATED, 'alice', 'Alice',
			['fileSize' => 20, 'count' => 1, 'firstAt' => 1_000_000 + 3600, 'mergeKey' => '', 'projectName' => 'Alpha'],
		);

		(new ProjectActivityService($mapper, $this->createMock(LoggerInterface::class)))
			->recordMerged($this->project(), ProjectActivityService::EVENT_WHITEBOARD_UPDATED, ProjectActivityService::SOURCE_WHITEBOARD,
				'alice', 'Alice', ['fileSize' => 20], '', new DateTime('@' . (1_000_000 + 3600)));
	}

	public function testRepeatsInAnotherConversationGetTheirOwnEntry(): void {
		$mapper = $this->createMock(ProjectActivityEventMapper::class);
		$mapper->method('findLatestByActor')->willReturn($this->latest(1_000_000, 2, 'room-a|users:alice'));
		$mapper->expects($this->never())->method('update');
		$mapper->expects($this->once())->method('createEvent');

		(new ProjectActivityService($mapper, $this->createMock(LoggerInterface::class)))
			->recordMerged($this->project(), ProjectActivityService::EVENT_TALK_MESSAGE_SENT, ProjectActivityService::SOURCE_TALK,
				'alice', 'Alice', [], 'room-b|users:alice', new DateTime('@' . (1_000_000 + 60)));
	}

	public function testPlanningChangesListOnlyTheFieldsThatChanged(): void {
		$before = ['desiredStartDate' => '2026-10-31', 'actualStartDate' => null, 'executionWeeks' => 12];
		$after = ['desiredStartDate' => '2027-01-18', 'actualStartDate' => null, 'executionWeeks' => 14];
		$this->assertSame([
			['field' => 'desiredStartDate', 'from' => '2026-10-31', 'to' => '2027-01-18'],
			['field' => 'executionWeeks', 'from' => 12, 'to' => 14],
		], TimelineApiController::planningChanges($before, $after));
		$this->assertSame([], TimelineApiController::planningChanges($before, $before));
	}

	public function testAProjectMeetingIsReadFromItsCalendarText(): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:abc-1\r\nSUMMARY:Bouwoverleg\r\n"
			. "DTSTART:20261203T090000Z\r\nDTEND:20261203T100000Z\r\nX-NEXTCLOUD-PROJECT-ID:42\r\n"
			. "ORGANIZER;CN=Ann:mailto:Ann@Example.com\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.com\r\n"
			. "END:VEVENT\r\nEND:VCALENDAR\r\n";
		$meeting = AgendaActivityService::readMeeting($ics);
		$this->assertSame(42, $meeting['projectId']);
		$this->assertSame('abc-1', $meeting['uid']);
		$this->assertSame('Bouwoverleg', $meeting['title']);
		$this->assertSame('2026-12-03T09:00:00+00:00', $meeting['start']);
		$this->assertSame('ann@example.com', $meeting['organizer']);
		$this->assertSame(['bob@example.com' => 'ACCEPTED'], $meeting['attendance']);
		$this->assertFalse($meeting['cancelled']);

		$this->assertNull(AgendaActivityService::readMeeting(str_replace("X-NEXTCLOUD-PROJECT-ID:42\r\n", '', $ics)));
	}

	public function testProposalChangesAreFoundBetweenTwoLooks(): void {
		$proposal = fn (string $hash, bool $answered) => [
			'id' => 5, 'uuid' => 'u-5', 'owner' => 'ann', 'projectId' => 42, 'title' => 'Kick-off', 'dateCount' => 2, 'hash' => $hash,
			'participants' => ['1' => ['name' => 'Bob', 'address' => 'bob@example.com', 'responded' => $answered]],
		];
		$types = fn (array $changes) => array_column($changes, 'type');

		$this->assertSame(['proposal_created'], $types(AgendaActivityService::proposalChanges([], ['5' => $proposal('a', false)], [])));
		$this->assertSame(['proposal_updated', 'proposal_answered'],
			$types(AgendaActivityService::proposalChanges(['5' => $proposal('a', false)], ['5' => $proposal('b', true)], [])));
		$this->assertSame([], AgendaActivityService::proposalChanges(['5' => $proposal('a', true)], ['5' => $proposal('a', true)], []));
		$this->assertSame(['proposal_confirmed'], $types(AgendaActivityService::proposalChanges(['5' => $proposal('a', true)], [], ['u-5' => true])));
		$this->assertSame(['proposal_deleted'], $types(AgendaActivityService::proposalChanges(['5' => $proposal('a', true)], [], [])));
	}

	public function testTheMigrationGroupsEachPersonsRunsByTheHour(): void {
		$rows = [
			['key' => 'p1|alice', 'time' => 0],
			['key' => 'p1|alice', 'time' => 1200],
			['key' => 'p1|alice', 'time' => 3599],
			['key' => 'p1|alice', 'time' => 3600],
			['key' => 'p1|bob', 'time' => 3700],
		];
		$groups = Version010051Date20261130090000::groups($rows);
		$this->assertSame([3, 1, 1], array_map('count', $groups));
	}
}
