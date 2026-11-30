<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Listener;

use OCA\ProjectCreatorAIO\Service\AgendaActivityService;
use OCP\Calendar\Events\AbstractCalendarObjectEvent;
use OCP\Calendar\Events\CalendarObjectCreatedEvent;
use OCP\Calendar\Events\CalendarObjectDeletedEvent;
use OCP\Calendar\Events\CalendarObjectMovedToTrashEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;

/**
 * Project meetings created, changed or cancelled in the calendar.
 *
 * @template-implements IEventListener<Event>
 */
class CalendarObjectListener implements IEventListener {
	public function __construct(
		private readonly AgendaActivityService $agenda,
		private readonly IUserSession $userSession,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof AbstractCalendarObjectEvent) {
			return;
		}
		$change = match (true) {
			$event instanceof CalendarObjectCreatedEvent => 'created',
			$event instanceof CalendarObjectMovedToTrashEvent, $event instanceof CalendarObjectDeletedEvent => 'deleted',
			default => 'updated',
		};
		$this->agenda->handleCalendarObject($change, $event->getCalendarData(), $event->getObjectData(), $this->userSession->getUser());
	}
}
