<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Tests\Unit\Listener;

use OCA\Libresign\Db\File as LibreSignFile;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Events\SignedEvent;
use OCA\Libresign\Events\SignRequestCanceledEvent;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Db\ProjectSigningRequest;
use OCA\ProjectCreatorAIO\Db\ProjectSigningRequestMapper;
use OCA\ProjectCreatorAIO\Listener\SignedListener;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCA\ProjectCreatorAIO\Service\ProjectSigningService;
use OCP\Files\File;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Signatures on a project's files: credited to the signer, the last one as
 * the document fully signed, and signers taken off a request.
 */
final class SignedListenerTest extends TestCase {
	private ProjectActivityService&MockObject $activity;
	private ProjectSigningRequestMapper&MockObject $requests;
	private ProjectSigningRequest $request;

	private function listener(bool $private = false): SignedListener {
		$project = new Project();
		$project->setId(42);
		$this->request = new ProjectSigningRequest();
		$this->request->setProjectId(42);
		$this->request->setFileName('Offerte.pdf');
		$this->request->setStatus('pending');
		$this->request->setCreatedBy('owner');
		$this->requests = $this->createMock(ProjectSigningRequestMapper::class);
		$this->requests->method('findLatestByFile')->with(77)->willReturn($this->request);
		$projects = $this->createMock(ProjectMapper::class);
		$projects->method('find')->with(42)->willReturn($project);
		$this->activity = $this->createMock(ProjectActivityService::class);
		$signing = $this->createMock(ProjectSigningService::class);
		$signing->method('isInPrivateFolder')->willReturn($private);
		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnCallback(static fn (string $uid): string => ucfirst($uid));
		return new SignedListener($this->requests, $projects, $this->activity, $signing, $this->createMock(IUserSession::class), $users, $this->createMock(LoggerInterface::class));
	}

	private function signed(int $fileStatus, string $method = 'account', string $identifier = 'klaas'): SignedEvent {
		$file = new LibreSignFile();
		$file->setNodeId(77);
		$file->setStatus($fileStatus);
		$file->setUserId('owner');
		$signRequest = new SignRequest();
		$signRequest->setDisplayName('Klaas Klant');
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue($identifier);
		$identify = $this->createConfiguredMock(IIdentifyMethod::class, ['getName' => $method, 'getEntity' => $entity]);
		// The Signatures app's user is the file's owner, not the signer.
		$owner = $this->createConfiguredMock(IUser::class, ['getUID' => 'owner', 'getDisplayName' => 'Owner']);
		return new SignedEvent($signRequest, $file, $identify, $owner, $this->createMock(File::class));
	}

	public function testASignatureIsCreditedToTheSigner(): void {
		$listener = $this->listener();
		$this->requests->expects($this->never())->method('update');
		$this->activity->expects($this->once())->method('recordWithActorInfo')->with(
			$this->anything(), ProjectActivityService::EVENT_SIGNING_COMPLETED, ProjectActivityService::SOURCE_FILES,
			'klaas', 'Klaas Klant', ['fileId' => 77, 'fileName' => 'Offerte.pdf'],
		);
		$listener->handle($this->signed(2));
	}

	public function testTheLastSignatureFinishesTheDocument(): void {
		$listener = $this->listener();
		$this->requests->expects($this->once())->method('update')->willReturnArgument(0);
		$this->activity->expects($this->once())->method('recordWithActorInfo')
			->with($this->anything(), ProjectActivityService::EVENT_SIGNING_FINISHED, $this->anything(), 'klaas', 'Klaas Klant', $this->anything());
		$listener->handle($this->signed(SignedListener::FILE_STATUS_SIGNED));
		$this->assertSame('signed', $this->request->getStatus());
	}

	public function testASignerByEmailHasNoAccount(): void {
		$listener = $this->listener();
		$this->activity->expects($this->once())->method('recordWithActorInfo')
			->with($this->anything(), $this->anything(), $this->anything(), null, 'Klaas Klant', $this->anything());
		$listener->handle($this->signed(2, 'email', 'klaas@example.com'));
	}

	public function testAPrivateFileIsMarkedSo(): void {
		$listener = $this->listener(true);
		$this->activity->expects($this->once())->method('recordWithActorInfo')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), ['fileId' => 77, 'fileName' => 'Offerte.pdf', 'storageScope' => 'private']);
		$listener->handle($this->signed(2));
	}

	public function testASignerTakenOffIsMergedPerFile(): void {
		$listener = $this->listener();
		$file = new LibreSignFile();
		$file->setNodeId(77);
		$signRequest = new SignRequest();
		$signRequest->setDisplayName('Anna');
		$identify = $this->createMock(IIdentifyMethod::class);
		$this->activity->expects($this->once())->method('recordMerged')->with(
			$this->anything(), ProjectActivityService::EVENT_SIGNING_CANCELLED, ProjectActivityService::SOURCE_FILES,
			'owner', 'Owner', ['fileId' => 77, 'fileName' => 'Offerte.pdf', 'signers' => ['Anna']], 'file:77', null,
			ProjectActivityService::MERGE_WINDOW_SECONDS, 'signers',
		);
		$listener->handle(new SignRequestCanceledEvent($signRequest, $file, $identify));
	}
}
