<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\BackgroundJob;

use OCA\ProjectCreatorAIO\Service\AgendaActivityService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Records meeting proposals made, changed, answered, confirmed or withdrawn in
 * a project's Agenda; the Calendar app has no events for them.
 */
class SyncAgendaActivityJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly AgendaActivityService $agenda,
	) {
		parent::__construct($time);

		$this->setInterval(5 * 60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		$this->agenda->syncProposals();
	}
}
