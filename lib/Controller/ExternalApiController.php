<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Controller;

use DateTime;
use DateTimeZone;
use OCA\Organization\Service\ExternalCollaboratorService;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Service\ProjectAccessService;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCA\ProjectCreatorAIO\Service\ProjectService;
use OCA\ProjectCreatorAIO\Service\TimelinePlanningService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCA\ProjectCreatorAIO\Service\DefaultLanguageL10n;
use OCP\IL10N;

/**
 * Invites, lists and revokes external collaborators on a project. The
 * organization app stores them; this controller decides who may manage them.
 */
class ExternalApiController extends Controller {
	private const DEFAULT_GRANT_DAYS = 90;

	private IL10N $l;

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private ProjectMapper $projectMapper,
		private ProjectService $projectService,
		private ProjectAccessService $access,
		private ?ExternalCollaboratorService $externals = null,
		?IL10N $l = null,
		private ?ProjectActivityService $activity = null,
		private ?IUserManager $userManager = null,
	) {
		parent::__construct($appName, $request);
		$this->l = $l ?? DefaultLanguageL10n::userL10n();
	}

	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function index(int $projectId): DataResponse {
		return $this->respond(function () use ($projectId): DataResponse {
			$project = $this->requireManageableProject($projectId);
			return new DataResponse(['externals' => $this->externals()->listForProject((int)$project->getId())]);
		});
	}

	/**
	 * @param string[] $drascivsRoles
	 * @param string[] $functionalRoleKeys
	 */
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function invite(
		int $projectId,
		string $email = '',
		string $displayName = '',
		?string $company = null,
		?string $phone = null,
		?string $expiresAt = null,
		array $drascivsRoles = [],
		array $functionalRoleKeys = [],
	): DataResponse {
		return $this->respond(function () use ($projectId, $email, $displayName, $company, $phone, $expiresAt, $drascivsRoles, $functionalRoleKeys): DataResponse {
			$project = $this->requireManageableProject($projectId);
			$roles = $this->projectService->validateMemberRoles($project, $drascivsRoles, $functionalRoleKeys);

			$result = $this->externals()->invite(
				(int)$project->getOrganizationId(),
				(int)$project->getId(),
				$this->currentUserId(),
				$email,
				$displayName,
				$company,
				$phone,
				$this->resolveEndDate($project, $expiresAt),
				$roles['functionalRoleKeys'],
				$roles['drasciRoles'],
			);

			$this->recordExternal($project, ProjectActivityService::EVENT_EXTERNAL_INVITED, '', [
				'memberDisplayName' => trim($displayName) !== '' ? trim($displayName) : trim($email),
				'company' => $company,
			]);

			return new DataResponse([
				'external' => $result['external'],
				'grant' => $result['grant'],
				'activated' => $result['activated'],
				'emailSent' => $result['emailSent'],
				'inviteUrl' => $result['inviteUrl'],
			], 201);
		});
	}

	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function revoke(int $projectId, string $userId): DataResponse {
		return $this->respond(function () use ($projectId, $userId): DataResponse {
			$project = $this->requireManageableProject($projectId);
			$grant = $this->externals()->revoke(
				(int)$project->getOrganizationId(),
				(int)$project->getId(),
				$userId,
				$this->currentUserId(),
			);
			$this->recordExternal($project, ProjectActivityService::EVENT_EXTERNAL_REVOKED, $userId);

			return new DataResponse(['grant' => $grant]);
		});
	}

	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function resend(int $projectId, string $userId): DataResponse {
		return $this->respond(function () use ($projectId, $userId): DataResponse {
			$project = $this->requireManageableProject($projectId);
			$result = $this->externals()->resend(
				(int)$project->getOrganizationId(),
				(int)$project->getId(),
				$userId,
				$this->currentUserId(),
			);

			$this->recordExternal($project, ProjectActivityService::EVENT_EXTERNAL_INVITE_RESENT, $userId);

			return new DataResponse($result);
		});
	}

	/**
	 * Changes when the external's access ends.
	 */
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function update(int $projectId, string $userId, ?string $expiresAt = null): DataResponse {
		return $this->respond(function () use ($projectId, $userId, $expiresAt): DataResponse {
			$project = $this->requireManageableProject($projectId);
			if ($expiresAt === null || trim($expiresAt) === '') {
				throw new OCSBadRequestException($this->l->t('An end date is required.'));
			}
			$endDate = $this->resolveEndDate($project, $expiresAt);
			$grant = $this->externals()->changeEndDate(
				(int)$project->getOrganizationId(),
				(int)$project->getId(),
				$userId,
				$endDate,
				$this->currentUserId(),
			);
			$this->recordExternal($project, ProjectActivityService::EVENT_EXTERNAL_UPDATED, $userId, [
				'endDate' => $endDate instanceof \DateTimeInterface ? $endDate->format('Y-m-d') : null,
			]);

			return new DataResponse(['grant' => $grant]);
		});
	}

	/**
	 * An activity entry for a change to an external member. Recording never
	 * stops the change itself.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function recordExternal(Project $project, string $eventType, string $userId, array $payload = []): void {
		if ($this->activity === null) {
			return;
		}
		try {
			if ($userId !== '') {
				$payload['memberUid'] = $userId;
				$payload['memberDisplayName'] ??= $this->userManager?->getDisplayName($userId) ?? $userId;
			}
			$this->activity->record($project, $eventType, ProjectActivityService::SOURCE_INTERNAL, $this->userSession->getUser(), $payload);
		} catch (\Throwable) {
			// The activity service logs its own failures.
		}
	}

	/**
	 * This is not an OCS controller, so a refusal is turned into JSON here;
	 * otherwise the page gets a server error instead of the reason.
	 *
	 * @param callable(): DataResponse $action
	 */
	private function respond(callable $action): DataResponse {
		try {
			return $action();
		} catch (OCSException $e) {
			$status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
			return new DataResponse(['message' => $e->getMessage()], $status);
		}
	}

	/**
	 * Org admins of the project's organization and the project owner.
	 */
	private function requireManageableProject(int $projectId): Project {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSNotFoundException($this->l->t('Project not found'));
		}

		$userId = $this->currentUserId();
		$this->access->assertCanView($userId, $project);

		$isOwner = trim((string)$project->getOwnerId()) === $userId;
		if (!$isOwner && !$this->access->canAdminister($userId, $project)) {
			throw new OCSForbiddenException($this->l->t('Only project owners and organization administrators can manage external collaborators.'));
		}

		return $project;
	}

	/**
	 * A given date ends at the end of that day. Without one the grant runs until
	 * the planned end of work on site, or for 90 days when no end is planned.
	 */
	private function resolveEndDate(Project $project, ?string $expiresAt): DateTime {
		$utc = new DateTimeZone('UTC');
		$now = new DateTime('now', $utc);

		if ($expiresAt !== null && trim($expiresAt) !== '') {
			$date = DateTime::createFromFormat('!Y-m-d', substr(trim($expiresAt), 0, 10), $utc);
			if ($date === false) {
				throw new OCSBadRequestException($this->l->t('The end date must be a date like 2026-12-31.'));
			}
			return $date->setTime(23, 59, 59);
		}

		$start = $project->getActualStartDate();
		$end = $project->getActualEndDate();
		$planned = TimelinePlanningService::plannedEndDate(
			$start instanceof DateTime ? $start->format('Y-m-d') : null,
			$project->getExecutionWeeks(),
			$end instanceof DateTime ? $end->format('Y-m-d') : null,
		);
		if ($planned !== null) {
			$date = DateTime::createFromFormat('!Y-m-d', $planned, $utc);
			if ($date !== false && $date->setTime(23, 59, 59) > $now) {
				return $date;
			}
		}

		return $now->modify('+' . self::DEFAULT_GRANT_DAYS . ' days');
	}

	private function externals(): ExternalCollaboratorService {
		if ($this->externals === null) {
			throw new OCSException($this->l->t('External collaborators need the organization app.'), 503);
		}
		return $this->externals;
	}

	private function currentUserId(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSForbiddenException($this->l->t('Authentication required'));
		}
		return $user->getUID();
	}
}
