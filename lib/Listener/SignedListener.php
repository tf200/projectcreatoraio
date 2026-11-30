<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Listener;

use OCA\Libresign\Events\SignedEvent;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Db\ProjectSigningRequestMapper;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Someone signed a file the project sent for signature (the Signatures app,
 * LibreSign). Registered by class name, so without that app it never fires.
 *
 * @template-implements IEventListener<Event>
 */
class SignedListener implements IEventListener {
	public function __construct(
		private readonly ProjectSigningRequestMapper $requests,
		private readonly ProjectMapper $projectMapper,
		private readonly ProjectActivityService $activity,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof SignedEvent) {
			return;
		}
		try {
			$fileId = (int)$event->getLibreSignFile()->getNodeId();
			$request = $fileId > 0 ? $this->requests->findLatestByFile($fileId) : null;
			$project = $request !== null ? $this->projectMapper->find((int)$request->getProjectId()) : null;
			if ($project === null) {
				return;
			}
			$user = $event->getUser();
			$signer = trim((string)$event->getSignRequest()->getDisplayName());
			$this->activity->recordWithActorInfo($project, ProjectActivityService::EVENT_SIGNING_COMPLETED, ProjectActivityService::SOURCE_FILES,
				$user->getUID(), $signer !== '' ? $signer : $user->getDisplayName(), [
					'fileId' => $fileId,
					'fileName' => (string)$request->getFileName(),
				]);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not record a signature in the project activity', ['exception' => $e]);
		}
	}
}
