<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Listener;

use OCA\Libresign\Events\SignedEvent;
use OCA\Libresign\Events\SignRequestCanceledEvent;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Db\ProjectSigningRequest;
use OCA\ProjectCreatorAIO\Db\ProjectSigningRequestMapper;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCA\ProjectCreatorAIO\Service\ProjectSigningService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Signatures on files the project sent out (Signatures app, LibreSign):
 *
 * - Each signature is recorded, credited to the signer. The Signatures app's
 *   event names the file's owner as its user, so the signer comes from the
 *   sign request and, for an account, its identify method.
 * - The last one, when every signer has signed, is recorded as the document
 *   fully signed (the app sets the file's status before it sends the event),
 *   and the project's signing request is marked signed.
 * - A signer taken off a request still waiting for them is recorded as
 *   cancelled, one entry per file per person per hour with the signers.
 *
 * @template-implements IEventListener<Event>
 */
class SignedListener implements IEventListener {
	/** The Signatures app's FileStatus::SIGNED. */
	public const FILE_STATUS_SIGNED = 3;

	public function __construct(
		private readonly ProjectSigningRequestMapper $requests,
		private readonly ProjectMapper $projectMapper,
		private readonly ProjectActivityService $activity,
		private readonly ProjectSigningService $signing,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			if ($event instanceof SignedEvent) {
				$this->handleSigned($event);
			} elseif ($event instanceof SignRequestCanceledEvent) {
				$this->handleCancelled($event);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not record a signature in the project activity', ['exception' => $e]);
		}
	}

	private function handleSigned(SignedEvent $event): void {
		$fileId = (int)$event->getLibreSignFile()->getNodeId();
		[$request, $project] = $this->find($fileId);
		if ($request === null || $project === null) {
			return;
		}

		$signRequest = $event->getSignRequest();
		$identifyMethod = $event->getIdentifyMethod();
		$signerUid = $identifyMethod->getName() === 'account' ? trim($identifyMethod->getEntity()->getIdentifierValue()) : '';
		$signerName = trim((string)$signRequest->getDisplayName());
		$finished = (int)$event->getLibreSignFile()->getStatus() === self::FILE_STATUS_SIGNED;

		if ($finished) {
			$request->setStatus('signed');
			$this->requests->update($request);
		}
		$this->activity->recordWithActorInfo(
			$project,
			$finished ? ProjectActivityService::EVENT_SIGNING_FINISHED : ProjectActivityService::EVENT_SIGNING_COMPLETED,
			ProjectActivityService::SOURCE_FILES,
			$signerUid !== '' ? $signerUid : null,
			$signerName !== '' ? $signerName : ($signerUid !== '' ? $signerUid : null),
			$this->payload($project, $request, $fileId),
		);
	}

	private function handleCancelled(SignRequestCanceledEvent $event): void {
		$fileId = (int)$event->getLibreSignFile()->getNodeId();
		[$request, $project] = $this->find($fileId);
		if ($request === null || $project === null) {
			return;
		}
		$signer = trim((string)$event->getSignRequest()->getDisplayName());
		// Whoever took the signer off, else the person who asked for the signatures.
		$actorUid = $this->userSession->getUser()?->getUID() ?? (string)$request->getCreatedBy();
		$actorName = $actorUid !== '' ? ($this->userManager->getDisplayName($actorUid) ?? $actorUid) : null;
		$this->activity->recordMerged(
			$project,
			ProjectActivityService::EVENT_SIGNING_CANCELLED,
			ProjectActivityService::SOURCE_FILES,
			$actorUid !== '' ? $actorUid : null,
			$actorName,
			$this->payload($project, $request, $fileId) + ['signers' => $signer !== '' ? [$signer] : []],
			'file:' . $fileId,
			null,
			ProjectActivityService::MERGE_WINDOW_SECONDS,
			'signers',
		);
	}

	/** @return array{0: ?ProjectSigningRequest, 1: ?Project} */
	private function find(int $fileId): array {
		$request = $fileId > 0 ? $this->requests->findLatestByFile($fileId) : null;
		$project = $request !== null ? $this->projectMapper->find((int)$request->getProjectId()) : null;
		return [$request, $project instanceof Project ? $project : null];
	}

	/** @return array<string, mixed> */
	private function payload(Project $project, ProjectSigningRequest $request, int $fileId): array {
		return [
			'fileId' => $fileId,
			'fileName' => (string)$request->getFileName(),
		] + ($this->signing->isInPrivateFolder($project, $fileId) ? ['storageScope' => 'private'] : []);
	}
}
