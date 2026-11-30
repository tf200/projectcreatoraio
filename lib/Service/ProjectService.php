<?php

namespace OCA\ProjectCreatorAIO\Service;

use DateTime;
use Exception;
use OC\Files\SetupManager;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Board;
use OCA\Organization\Db\Organization;
use OCA\ProjectCreatorAIO\Db\BoardPolicyMembership;
use OCA\ProjectCreatorAIO\Db\BoardPolicyMembershipMapper;
use OCA\ProjectCreatorAIO\Db\BoardPolicyRole;
use OCA\ProjectCreatorAIO\Db\BoardPolicyRoleMapper;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectDirectChat;
use OCA\ProjectCreatorAIO\Db\ProjectDirectChatMapper;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Db\ProjectMemberRole;
use OCA\ProjectCreatorAIO\Db\ProjectMemberRoleMapper;
use OCA\ProjectCreatorAIO\Db\ProjectMemberSourceMapper;
use OCA\ProjectCreatorAIO\Db\ProjectNote;
use OCA\ProjectCreatorAIO\Db\ProjectNoteMapper;
use OCA\ProjectCreatorAIO\ProjectStatus;
use OCP\AppFramework\OCS\OCSException;
use OCP\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use Throwable;
use OCP\IL10N;

class ProjectService {
	private const CV_FIELD_OBJECT_OWNERSHIP = 'cv_object_ownership';
	private const CV_FIELD_TRACE_OWNERSHIP = 'cv_trace_ownership';
	private const CV_FIELD_BUILDING_TYPE = 'cv_building_type';
	private const CV_FIELD_AVP_LOCATION = 'cv_avp_location';

	/** Name of the public notes folder in projects created before folder names were translated. */
	private const PUBLIC_NOTES_FOLDER = 'Public Notes';

	/**
	 * Earlier Dutch names of that folder. Projects created between 24 and
	 * 26 November 2026 got "Openbare notities" before the client renamed it to
	 * "Gedeelde notities"; their notes must still be found.
	 */
	private const FORMER_PUBLIC_NOTES_FOLDERS = ['Openbare notities'];

	/** Order of the 'Done' stack among the default stacks of a new board. */
	private const DONE_STACK_ORDER = 5;

	public const DRASCI_ROLES = [
		'driver' => 'Driver',
		'responsible' => 'Responsible',
		'accountable' => 'Accountable',
		'supportive' => 'Supportive',
		'consulted' => 'Consulted',
		'informed' => 'Informed',
		'verifier' => 'Verifier',
		'signer' => 'Signer',
	];

	// Card-visibility helpers live in CardVisibility.

	private IL10N $l;

	private DefaultLanguageL10n $contentL10n;

	public function __construct(
		protected IUserSession $userSession,
		protected IShareManager $shareManager,
		protected ?object $boardService,
		private readonly ?object $deckDefaultCardsService,
		protected IRootFolder $rootFolder,
		protected ProjectMapper $projectMapper,
		protected ProjectNoteMapper $noteMapper,
		protected FileTreeService $fileTreeService,
		protected ?object $organizationMapper,
		protected ?object $organizationUserMapper,
		protected ?object $subscriptionMapper,
		protected ?object $planMapper,
		protected IGroupManager $groupManager,
		protected ?object $folderManager,
		protected IDBConnection $db,
		protected IUserManager $userManager,
		private readonly ?object $folderStorageManager,
		private readonly ?object $changeHelper,
		private readonly ProjectNotificationService $projectNotificationService,
		private readonly ProjectActivityService $projectActivityService,
		private readonly ProjectDeckActivityService $projectDeckActivityService,
		private readonly ProjectTalkIntegrationService $projectTalkIntegrationService,
		private readonly ?object $cardMapper,
		private readonly ?object $stackService,
		private readonly ?object $deckPermissionService,
		private readonly LoggerInterface $logger,
		private readonly ProjectMemberRoleMapper $memberRoleMapper,
		private readonly BoardPolicyRoleMapper $policyRoleMapper,
		private readonly BoardPolicyMembershipMapper $policyMembershipMapper,
		private readonly CardPolicyService $cardPolicyService,
		private readonly OrganizationPdfService $organizationPdfService,
		private readonly ProjectAccessService $access,
		private readonly ?ProjectAdministratorAccessService $administratorAccessService = null,
		private readonly ?ProjectDirectChatMapper $directChatMapper = null,
		private readonly ?ProjectMemberResolver $projectMemberResolver = null,
		private readonly ?ProjectMemberSourceMapper $memberSourceMapper = null,
		?IL10N $l = null,
		?DefaultLanguageL10n $contentL10n = null,
		private readonly ?TimelinePlanningService $planningService = null,
	) {
		$this->l = $l ?? DefaultLanguageL10n::userL10n();
		$this->contentL10n = $contentL10n ?? DefaultLanguageL10n::instance();
	}

	/**
	 * The main public method to create a complete project.
	 * It orchestrates all the necessary steps and handles rollbacks.
	 */
	public function createProject(
		string $name,
		string $number,
		int $type,
		array $members,
		string $description,
		?int $organizationId = null,
		?string $clientName = null,
		array|string|null $clientRole = null,
		?string $clientPhone = null,
		?string $clientEmail = null,
		?string $clientAddress = null,
		?string $locStreet = null,
		?string $locCity = null,
		?string $locZip = null,
		?int $requiredPreparationWeeks = null,
		mixed $disciplines = null,
	): Project {
		try {
			$encodedDisciplines = $disciplines === null ? null : Project::encodeDisciplines($disciplines);
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), 400);
		}

		$createdBoard = null;
		$createdGroup = null;
		$createdFolders = [];
		$createdConversationToken = null;
		$createdProject = null;

		try {
			$owner = $this->userSession->getUser();
			if ($owner === null) {
				throw new OCSException($this->l->t('You must be logged in to create a project.'));
			}
			if ($this->folderManager === null || $this->folderStorageManager === null) {
				throw new OCSException($this->l->t('Team Folders must be enabled to create quota-managed projects.'), 503);
			}

			$organization = null;
			$plan = null;
			if ($this->organizationMapper !== null && $this->subscriptionMapper !== null && $this->planMapper !== null) {
				$organization = $this->resolveOrganizationForCurrentUser($owner->getUID(), $organizationId, false);
				$this->assertUsersBelongToOrganization(array_merge($members, [$owner->getUID()]), $organization->getId());

				$subscription = $this->subscriptionMapper->findByOrganizationId($organization->getId());
				$plan = $this->planMapper->find($subscription->getPlanId());
				$count = $this->organizationMapper->getProjectsCount($organization->getId());

				if ($count >= $plan->getMaxProjects()) {
					throw new OCSException($this->l->t(
						'The maximum number of projects allowed for this plan (%d) has been reached. You currently have %d projects. Please upgrade your plan to create additional projects.',
						[$plan->getMaxProjects(), $count],
					));
				}
			}

			$group = $this->createGroupForMembers(
				array_merge($members, [$owner->getUID()])
			);
			$createdGroup = $group;

			$boardId = null;
			if ($this->boardService !== null) {
				$createdBoard = $this->createBoardForProject(
					$name,
					$owner,
					$group->getGID(),
					$type,
				);
				$boardId = $createdBoard->getId();
			}

			$createdFolders = $this->createFoldersForProject(
				$name,
				$members,
				$owner,
				$group,
				$plan
			);

			$createdWhiteBoardId = $this->createWhiteboardFile(
				$createdFolders['shared']['name'],
				$name,
				$createdFolders['shared']['group_folder_id'] ?? null,
				$createdFolders['shared']['folder'] ?? null
			);

			if ($createdWhiteBoardId <= 0) {
				throw new OCSException($this->l->t('Whiteboard file creation failed.'));
			}

			$resolvedOrgId = $organization !== null ? $organization->getId() : $organizationId;
			$this->createDefaultPdfFile(
				$createdFolders['shared']['name'],
				$resolvedOrgId,
				$createdFolders['shared']['group_folder_id'] ?? null,
				$createdFolders['shared']['folder'] ?? null
			);
			$this->refreshTeamFolderSize($createdFolders['shared']['group_folder_id']);

			$whiteBoardId = (string)$createdWhiteBoardId;
			$memberIds = array_values(array_unique(array_merge($members, [$owner->getUID()])));
			if ($this->projectTalkIntegrationService->isAvailable()) {
				$conversation = $this->projectTalkIntegrationService->createProjectConversation(
					$name,
					$owner,
					$memberIds,
				);
				$createdConversationToken = $conversation['token'];
			}

			$project = $this->projectMapper->createProject(
				$organization,
				$name,
				$number,
				$type,
				$description,
				$owner->getUID(),
				$boardId,
				$group->getGID(),
				$createdConversationToken,
				$createdFolders['shared']['id'],
				$createdFolders['shared']['group_folder_id'],
				$createdFolders['shared']['name'],
				$createdFolders['private'],
				$whiteBoardId,
				$requiredPreparationWeeks,
				$clientName,
				Project::encodeClientRoles($clientRole),
				$clientPhone,
				$clientEmail,
				$clientAddress,
				$locStreet,
				$locCity,
				$locZip,
				$encodedDisciplines,
			);
			$createdProject = $project;
			$this->administratorAccessService?->syncProject($project);
			$this->memberRoleMapper->replaceRoles((int)$project->getId(), $owner->getUID(), ['accountable']);
			// Everyone with project access sees the cards; Informed is the
			// lowest role that does, the same default team members get.
			$this->memberRoleMapper->insertBulk((int)$project->getId(), array_map(
				static fn (string $uid): array => ['userId' => $uid, 'role' => 'informed'],
				array_values(array_diff($memberIds, [$owner->getUID()])),
			));
			$this->memberSourceMapper?->addSources((int)$project->getId(), $memberIds);

			$seededCards = [];
			if ($this->deckDefaultCardsService !== null && $createdBoard !== null) {
				$seededCards = $this->deckDefaultCardsService->seedForProjectType(
					$type,
					$createdBoard,
					$owner,
				);
			}

			if ($createdBoard !== null) {
				$stacks = $this->stackService !== null ? $this->stackService->findAll((int)$createdBoard->getId()) : [];
				$this->cardPolicyService->seedDefaultPolicies(
					(int)$createdBoard->getId(),
					$stacks,
					$owner,
					$seededCards,
				);
			}

			// On creation, conditional sets start hidden by default until the
			// questionnaire is explicitly saved.
			if ($this->boardService !== null) {
				$this->applyCardVisibilityToDeckCards(
					$project,
					$this->extractCardVisibilityAnswers($project),
				);
			}

			$this->projectActivityService->recordProjectCreated(
				$project,
				$owner,
			);

			if ($createdConversationToken !== null && $createdConversationToken !== '') {
				try {
					$this->refreshFilesystemMountsForUser($owner);
					$this->projectTalkIntegrationService->shareFileInConversation(
						$createdConversationToken,
						$createdWhiteBoardId,
						$owner,
						$project->getFolderPath(),
						$project->getName(),
						(int)($project->getId() ?? 0),
						(int)($project->getFolderId() ?? 0),
					);
				} catch (Throwable $e) {
					$this->logger->warning('Failed inline project whiteboard share in Talk conversation', [
						'projectId' => (int)($project->getId() ?? 0),
						'whiteboardFileId' => $createdWhiteBoardId,
						'conversationToken' => $createdConversationToken,
						'actorUserId' => $owner->getUID(),
						'projectFolderId' => (int)($project->getFolderId() ?? 0),
						'projectFolderPath' => $project->getFolderPath(),
						'projectName' => $project->getName(),
						'exception' => $e,
					]);
				}
			}

			return $project;

		} catch (Throwable $e) {
			if ($createdConversationToken !== null && $createdConversationToken !== '') {
				$this->projectTalkIntegrationService->deleteConversation($createdConversationToken);
			}

			if ($createdProject !== null) {
				try {
					$this->memberRoleMapper->deleteByProject((int)$createdProject->getId());
					$this->projectMapper->deleteProject($createdProject);
				} catch (Throwable $cleanupError) {
					$this->logger->error('Failed to remove an incomplete project record', [
						'projectId' => (int)($createdProject->getId() ?? 0),
						'exception' => $cleanupError,
					]);
				}
			}

			$this->cleanupResources(
				$createdBoard,
				$createdGroup,
				$createdFolders['all'] ?? [],
				$createdFolders['shared']['group_folder_id'] ?? null,
			);

			throw $e;
		}
	}

	/**
	 * Search users constrained to one organization.
	 * Admins can specify any organization ID, non-admins are restricted to their own organization.
	 *
	 * @return array<int, array{id: string, user: string, label: string, displayName: string, subname: string}>
	 */
	public function searchUsers(
		string $search,
		?int $organizationId = null,
		int $limit = 25,
		int $offset = 0,
	): array {
		$search = trim($search);
		if ($search == '') {
			return [];
		}

		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSException($this->l->t('You must be logged in to search users.'));
		}

		if ($this->organizationMapper === null) {
			// Fallback: Search all Nextcloud users
			$nextcloudUsers = $this->userManager->find($search, max(1, $limit), max(0, $offset));
			$users = [];
			foreach ($nextcloudUsers as $ncUser) {
				$uid = $ncUser->getUID();
				$displayName = $ncUser->getDisplayName() ?: $uid;
				$email = $ncUser->getEMailAddress() ?: '';
				$users[] = [
					'id' => $uid,
					'user' => $uid,
					'label' => $displayName,
					'displayName' => $displayName,
					'subname' => $email,
				];
			}
			return $users;
		}

		$organization = $this->resolveOrganizationForCurrentUser($user->getUID(), $organizationId, false);

		$qb = $this->db->getQueryBuilder();
		$qb->select('user_uid')
			->from('organization_members')
			->where(
				$qb->expr()->eq('organization_id', $qb->createNamedParameter($organization->getId(), \PDO::PARAM_INT))
			)
			->andWhere(
				$qb->expr()->iLike('user_uid', $qb->createNamedParameter('%' . $search . '%'))
			)
			->orderBy('user_uid', 'ASC')
			->setMaxResults(max(1, $limit))
			->setFirstResult(max(0, $offset));

		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$users = [];
		foreach ($rows as $row) {
			$uid = (string)($row['user_uid'] ?? '');
			if ($uid === '') {
				continue;
			}

			$nextcloudUser = $this->userManager->get($uid);
			if ($nextcloudUser === null) {
				continue;
			}

			$displayName = $nextcloudUser->getDisplayName() ?: $uid;
			$email = $nextcloudUser->getEMailAddress() ?: '';

			$users[] = [
				'id' => $uid,
				'user' => $uid,
				'label' => $displayName,
				'displayName' => $displayName,
				'subname' => $email,
			];
		}

		return $users;
	}

	/**
	 * @return array<int, array{id: string, displayName: string, email: string, isOwner: bool}>
	 */
	public function getProjectMembers(int $projectId): array {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$ownerId = trim((string)($project->getOwnerId() ?? ''));
		$groupGid = trim((string)($project->getProjectGroupGid() ?? ''));

		$memberIds = $groupGid !== ''
			? $this->getMemberUserIdsByGroup($groupGid)
			: [];

		if ($ownerId !== '' && !in_array($ownerId, $memberIds, true)) {
			$memberIds[] = $ownerId;
		}

		$roleRows = $this->memberRoleMapper->findByProject($projectId);
		$rolesByUser = [];
		foreach ($roleRows as $roleRow) {
			$rolesByUser[$roleRow->getUserId()][] = $roleRow->getDrasciRole();
		}

		$functionalRolesByUser = $this->getFunctionalRoleKeysByUser($project, $memberIds);

		$members = [];
		foreach ($memberIds as $memberId) {
			$user = $this->userManager->get($memberId);
			if ($user === null) {
				continue;
			}

			$roles = $rolesByUser[$memberId] ?? [];
			$members[] = $this->formatProjectMember($user, $ownerId, $roles, $functionalRolesByUser[$memberId] ?? []);
		}

		usort($members, static function (array $a, array $b): int {
			if ($a['isOwner'] !== $b['isOwner']) {
				return $a['isOwner'] ? -1 : 1;
			}

			return strcasecmp($a['displayName'], $b['displayName']);
		});

		return $members;
	}

	/**
	 * @return array<int, array{key: string, name: string}>
	 */
	public function getProjectFunctionalRoles(int $projectId): array {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$boardId = (int)($project->getBoardId() ?? 0);
		if ($boardId <= 0) {
			return [];
		}

		return array_map(static fn (BoardPolicyRole $role): array => [
			'key' => (string)$role->getRoleKey(),
			'name' => (string)$role->getRoleName(),
		], $this->policyRoleMapper->findByBoard($boardId));
	}

	/**
	 * Build a read-only overview of effective Deck access for project members.
	 *
	 * @return array<string, mixed>
	 */
	public function getDeckAccessSummary(int $projectId, string $viewerId, bool $teamScope): array {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$members = $this->getProjectMembers($projectId);
		if (!$teamScope) {
			$members = array_values(array_filter(
				$members,
				static fn (array $member): bool => $member['id'] === $viewerId,
			));
		}

		$functionalRoleLabels = [];
		foreach ($this->getProjectFunctionalRoles($projectId) as $role) {
			$functionalRoleLabels[$role['key']] = $role['name'];
		}

		$boardId = (int)($project->getBoardId() ?? 0);
		if ($boardId <= 0) {
			return $this->formatDeckAccessSummary(null, [], $members, $functionalRoleLabels, $teamScope);
		}

		if ($this->cardMapper === null
			|| !method_exists($this->cardMapper, 'findAllByBoardId')
			|| $this->deckPermissionService === null
			|| !method_exists($this->deckPermissionService, 'checkPermission')) {
			throw new OCSException($this->l->t('Deck access information is unavailable because Deck is not enabled.'), 503);
		}

		try {
			$cards = $this->cardMapper->findAllByBoardId($boardId);
		} catch (Throwable $e) {
			throw new OCSException($this->l->t('The Deck board for this project is unavailable.'), 503, $e);
		}

		return $this->formatDeckAccessSummary($boardId, $cards, $members, $functionalRoleLabels, $teamScope);
	}

	/**
	 * @param object[] $cards
	 * @param array<int, array<string, mixed>> $members
	 * @param array<string, string> $functionalRoleLabels
	 * @return array<string, mixed>
	 */
	private function formatDeckAccessSummary(
		?int $boardId,
		array $cards,
		array $members,
		array $functionalRoleLabels,
		bool $teamScope,
	): array {
		$totalCards = count($cards);
		$summaries = [];

		foreach ($members as $member) {
			$userId = (string)$member['id'];
			$canRead = $boardId !== null && $this->hasNativeDeckPermission($boardId, Acl::PERMISSION_READ, $userId);
			$canEdit = $boardId !== null && $this->hasNativeDeckPermission($boardId, Acl::PERMISSION_EDIT, $userId);
			$actionCards = [
				'view' => [],
				'move' => [],
				'verify' => [],
				'sign' => [],
			];

			foreach ($cards as $card) {
				$canView = $canRead && $this->cardPolicyService->assertActionLogic($card, $boardId, 'view', $userId);
				if ($canView) {
					$actionCards['view'][] = $card;
				}

				if (!$canEdit || !$canView) {
					continue;
				}

				foreach (['move', 'verify', 'sign'] as $action) {
					if ($this->cardPolicyService->assertActionLogic($card, $boardId, $action, $userId)) {
						$actionCards[$action][] = $card;
					}
				}
			}

			$actions = [];
			foreach ($actionCards as $action => $allowedCards) {
				$allowedCount = count($allowedCards);
				$actions[$action] = [
					'allowed' => $allowedCount,
					'total' => $totalCards,
					'status' => $this->deckAccessStatus($allowedCount, $totalCards),
					'allowedCards' => array_map(static fn (object $card): array => [
						'id' => (int)$card->getId(),
						'title' => (string)$card->getTitle(),
					], $allowedCards),
				];
			}

			$roleKeys = array_values($member['functionalRoleKeys'] ?? []);
			$summaries[] = [
				'id' => $userId,
				'displayName' => (string)$member['displayName'],
				'isOwner' => (bool)$member['isOwner'],
				'drascivsRoles' => array_values($member['drascivsRoles'] ?? $member['drasciRoles'] ?? []),
				'drascivsRoleLabels' => array_values($member['drascivsRoleLabels'] ?? $member['drasciRoleLabels'] ?? []),
				'drasciRoles' => array_values($member['drasciRoles']),
				'drasciRoleLabels' => array_values($member['drasciRoleLabels']),
				'drasciRole' => $member['drasciRole'],
				'drasciRoleLabel' => (string)$member['drasciRoleLabel'],
				'functionalRoleKeys' => $roleKeys,
				'functionalRoleLabels' => array_values(array_map(
					static fn (string $roleKey): string => $functionalRoleLabels[$roleKey] ?? $roleKey,
					$roleKeys,
				)),
				'boardAccess' => $canEdit ? 'edit' : ($canRead ? 'read' : 'none'),
				'actions' => $actions,
			];
		}

		return [
			'boardId' => $boardId,
			'totalCards' => $totalCards,
			'scope' => $teamScope ? 'team' : 'self',
			'members' => $summaries,
		];
	}

	private function hasNativeDeckPermission(int $boardId, int $permission, string $userId): bool {
		if ($this->deckPermissionService === null || !method_exists($this->deckPermissionService, 'checkPermission')) {
			return false;
		}

		try {
			$this->deckPermissionService->checkPermission(null, $boardId, $permission, $userId);
			return true;
		} catch (Throwable) {
			return false;
		}
	}

	private function deckAccessStatus(int $allowed, int $total): string {
		if ($allowed === 0 || $total === 0) {
			return 'none';
		}

		return $allowed === $total ? 'all' : 'some';
	}

	/**
	 * Adds an organization member to the project group and provisions a private folder link.
	 *
	 * @param string[] $drasciRoles
	 */
	public function addMemberToProject(
		int $projectId,
		string $userId,
		array $drasciRoles,
		?array $functionalRoleKeys = null,
	): array {
		$userId = trim($userId);
		if ($userId === '') {
			throw new OCSException($this->l->t('A user ID is required to add a project member.'), 400);
		}

		$drasciRoles = $this->normalizeDrasciRoles($drasciRoles);

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$functionalRoles = $functionalRoleKeys === null
			? null
			: $this->resolveFunctionalRoles($project, $functionalRoleKeys, true);

		$groupGid = trim((string)($project->getProjectGroupGid() ?? ''));
		if ($groupGid === '') {
			throw new OCSException($this->l->t('This project cannot accept members because the member group is not configured.'), 500);
		}

		if (!$this->access->isEligibleProjectMember($userId, $project)) {
			throw new OCSException($this->l->t('User does not belong to this organization.'), 403);
		}

		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new OCSException($this->l->t('User "%s" does not exist.', [$userId]), 404);
		}

		$alreadyMember = $this->groupManager->isInGroup($userId, $groupGid);
		$group = null;
		$addedToGroup = false;
		$privateFolderProvisioning = ['created' => false, 'folder' => null];

		if (!$alreadyMember) {
			$group = $this->groupManager->get($groupGid);
			if ($group === null) {
				throw new OCSException($this->l->t('Project member group not found.'), 404);
			}

			$group->addUser($user);
			$addedToGroup = true;
		}

		try {
			$privateFolderProvisioning = $this->ensurePrivateFolderForMember($project, $userId);
		} catch (Throwable $e) {
			$this->rollbackPrivateFolderProvisioning($project, $userId, $privateFolderProvisioning);
			if ($addedToGroup && $group !== null) {
				$group->removeUser($user);
			}

			throw $e;
		}

		$ownerId = trim((string)($project->getOwnerId() ?? ''));

		$this->db->beginTransaction();
		try {
			$this->memberRoleMapper->replaceRoles($projectId, $userId, $drasciRoles);
			if ($functionalRoles !== null) {
				$this->replaceFunctionalRoleMemberships($project, $userId, $functionalRoles);
			} else {
				$this->cardPolicyService->syncLegacyProjectMemberRole((int)($project->getBoardId() ?? 0), $userId, $drasciRoles);
			}
			$this->memberSourceMapper?->addSource($projectId, $userId);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			$this->rollbackPrivateFolderProvisioning($project, $userId, $privateFolderProvisioning);
			if ($addedToGroup && $group !== null) {
				$group->removeUser($user);
			}
			throw $e;
		}

		if ($addedToGroup) {
			$conversationToken = trim((string)($project->getTalkConversationToken() ?? ''));
			if ($conversationToken !== '') {
				$this->projectTalkIntegrationService->addUserToConversation(
					$conversationToken,
					$user,
					$this->userSession->getUser(),
				);
			}
			$this->projectNotificationService->notifyMemberAdded(
				$project,
				$user,
				$this->userSession->getUser(),
			);
			$this->projectActivityService->recordMemberAdded(
				$project,
				$user,
				$this->userSession->getUser(),
			);
		}

		return [
			'added' => !$alreadyMember,
			'alreadyMember' => $alreadyMember,
			'member' => $this->formatProjectMember(
				$user,
				$ownerId,
				$drasciRoles,
				$functionalRoles === null
					? ($this->getFunctionalRoleKeysByUser($project, [$userId])[$userId] ?? [])
					: array_keys($functionalRoles),
			),
		];
	}

	/**
	 * Batch version of addMemberToProject for zero-click team assignment.
	 *
	 * Single project load, single role normalization, single IN-query for
	 * organization memberships and single IN-query for existing group members.
	 * Only missing users touch group/roles/Talk/notify. Already-members are
	 * returned untouched (roles preserved). Additive only, never removes.
	 *
	 * @param string[] $userIds
	 * @param string[] $drasciRoles
	 * @param ?string[] $onlyTeamUserIds limits the team members that are added, e.g. to a single new team member
	 * @return array{added: string[], alreadyMembers: string[], rejected: array<int, array{userId: string, reason: string}>, teamId: ?int}
	 */
	public function addMembersToProjectBulk(
		int $projectId,
		array $userIds,
		array $drasciRoles = [],
		?array $functionalRoleKeys = null,
		?int $teamId = null,
		?array $onlyTeamUserIds = null,
	): array {
		if ($drasciRoles === []) {
			$drasciRoles = ['informed'];
		}
		$drasciRoles = $this->normalizeDrasciRoles($drasciRoles);

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$functionalRoles = $functionalRoleKeys === null
			? null
			: $this->resolveFunctionalRoles($project, $functionalRoleKeys, true);

		$groupGid = trim((string)($project->getProjectGroupGid() ?? ''));
		if ($groupGid === '') {
			throw new OCSException($this->l->t('This project cannot accept members because the member group is not configured.'), 500);
		}

		$organizationId = (int)$project->getOrganizationId();
		$candidates = array_values(array_unique(array_filter(
			array_map(static fn ($uid): string => trim((string)$uid), $userIds),
			static fn (string $uid): bool => $uid !== '',
		)));

		$manualUserIds = array_fill_keys($candidates, true);
		$teamUserIds = [];
		$resolvedTeamId = null;
		if ($teamId !== null && $teamId > 0) {
			$teamUserIds = array_fill_keys($this->resolveTeamUserIds($teamId, $organizationId), true);
			if ($onlyTeamUserIds !== null) {
				$teamUserIds = array_intersect_key($teamUserIds, array_fill_keys($onlyTeamUserIds, true));
			}
			$resolvedTeamId = $teamId;
			$candidates = array_values(array_unique(array_merge($candidates, array_keys($teamUserIds))));
		}

		$candidates = array_slice($candidates, 0, 100);
		if ($candidates === []) {
			return ['added' => [], 'alreadyMembers' => [], 'rejected' => [], 'teamId' => $resolvedTeamId];
		}

		$memberships = $this->getOrganizationMembershipsBulk($candidates);
		$validCandidates = [];
		$rejected = [];
		foreach ($candidates as $uid) {
			$membership = $memberships[$uid] ?? null;
			if ($membership === null || (int)$membership['organization_id'] !== $organizationId) {
				$rejected[] = ['userId' => $uid, 'reason' => $this->l->t('User does not belong to this organization.')];
				continue;
			}
			$validCandidates[] = $uid;
		}

		if ($validCandidates === []) {
			return ['added' => [], 'alreadyMembers' => [], 'rejected' => $rejected, 'teamId' => $resolvedTeamId];
		}

		$existingMembers = $this->getExistingGroupMembers($groupGid, $validCandidates);
		$existingSet = array_fill_keys($existingMembers, true);
		$alreadyMembers = array_values(array_filter($validCandidates, static fn (string $uid): bool => isset($existingSet[$uid])));
		$toAdd = array_values(array_filter($validCandidates, static fn (string $uid): bool => !isset($existingSet[$uid])));
		$this->recordMemberSources($projectId, $alreadyMembers, $manualUserIds, $teamUserIds, $resolvedTeamId);

		if ($toAdd === []) {
			return ['added' => [], 'alreadyMembers' => $alreadyMembers, 'rejected' => $rejected, 'teamId' => $resolvedTeamId];
		}

		$group = $this->groupManager->get($groupGid);
		if ($group === null) {
			throw new OCSException($this->l->t('Project member group not found.'), 404);
		}

		$usersById = [];
		foreach ($toAdd as $uid) {
			$user = $this->userManager->get($uid);
			if ($user === null) {
				$rejected[] = ['userId' => $uid, 'reason' => $this->l->t('User "%s" does not exist.', [$uid])];
				continue;
			}
			$usersById[$uid] = $user;
		}

		if ($usersById === []) {
			return ['added' => [], 'alreadyMembers' => $alreadyMembers, 'rejected' => $rejected, 'teamId' => $resolvedTeamId];
		}

		$addedUids = [];
		foreach ($usersById as $uid => $user) {
			try {
				$group->addUser($user);
				$addedUids[] = $uid;
			} catch (Throwable $e) {
				$this->logger->warning('Bulk member add: group add failed', [
					'projectId' => $projectId,
					'userId' => $uid,
					'exception' => $e,
				]);
				$rejected[] = ['userId' => $uid, 'reason' => $this->l->t('Could not add user to project group.')];
			}
		}

		if ($addedUids === []) {
			return ['added' => [], 'alreadyMembers' => $alreadyMembers, 'rejected' => $rejected, 'teamId' => $resolvedTeamId];
		}

		$provisionedUids = [];
		foreach ($addedUids as $uid) {
			try {
				$this->ensurePrivateFolderForMember($project, $uid);
				$provisionedUids[] = $uid;
			} catch (Throwable $e) {
				try {
					$failedUser = $usersById[$uid] ?? null;
					if ($failedUser !== null) {
						$group->removeUser($failedUser);
					}
				} catch (Throwable) {
				}
				$rejected[] = ['userId' => $uid, 'reason' => $this->l->t('Could not provision private files.')];
			}
		}

		if ($provisionedUids === []) {
			return ['added' => [], 'alreadyMembers' => $alreadyMembers, 'rejected' => $rejected, 'teamId' => $resolvedTeamId];
		}

		$this->db->beginTransaction();
		try {
			$this->memberRoleMapper->deleteByProjectAndUsers($projectId, $provisionedUids);
			$rows = [];
			foreach ($provisionedUids as $uid) {
				foreach ($drasciRoles as $role) {
					$rows[] = ['userId' => $uid, 'role' => $role];
				}
			}
			$this->memberRoleMapper->insertBulk($projectId, $rows);
			$this->recordMemberSources($projectId, $provisionedUids, $manualUserIds, $teamUserIds, $resolvedTeamId);
			foreach ($provisionedUids as $uid) {
				if ($functionalRoles !== null) {
					$this->replaceFunctionalRoleMemberships($project, $uid, $functionalRoles);
				} else {
					$this->cardPolicyService->syncLegacyProjectMemberRole((int)($project->getBoardId() ?? 0), $uid, $drasciRoles);
				}
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			foreach ($provisionedUids as $uid) {
				try {
					$addedUser = $usersById[$uid] ?? null;
					if ($addedUser !== null) {
						$group->removeUser($addedUser);
					}
				} catch (Throwable) {
				}
			}
			throw $e;
		}

		$actor = $this->userSession->getUser();
		$conversationToken = trim((string)($project->getTalkConversationToken() ?? ''));
		if ($conversationToken !== '') {
			$talkUsers = array_values(array_filter(
				array_map(static fn (string $uid) => $usersById[$uid] ?? null, $provisionedUids),
			));
			$this->projectTalkIntegrationService->addUsersToConversation($conversationToken, $talkUsers, $actor);
		}

		foreach ($provisionedUids as $uid) {
			$user = $usersById[$uid] ?? null;
			if ($user === null) {
				continue;
			}
			try {
				$this->projectNotificationService->notifyMemberAdded($project, $user, $actor);
			} catch (Throwable) {
			}
			try {
				$this->projectActivityService->recordMemberAdded($project, $user, $actor);
			} catch (Throwable) {
			}
		}

		return ['added' => $provisionedUids, 'alreadyMembers' => $alreadyMembers, 'rejected' => $rejected, 'teamId' => $resolvedTeamId];
	}

	/**
	 * @param string[] $userIds
	 * @param array<string, true> $manualUserIds
	 * @param array<string, true> $teamUserIds
	 */
	private function recordMemberSources(int $projectId, array $userIds, array $manualUserIds, array $teamUserIds, ?int $teamId): void {
		if ($this->memberSourceMapper === null) {
			return;
		}

		foreach ($userIds as $uid) {
			if (isset($manualUserIds[$uid])) {
				$this->memberSourceMapper->addSource($projectId, $uid);
			}
			if ($teamId !== null && isset($teamUserIds[$uid])) {
				$this->memberSourceMapper->addSource($projectId, $uid, $teamId);
			}
		}
	}

	/**
	 * @return string[]
	 */
	private function resolveTeamUserIds(int $teamId, int $organizationId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('organization_id')
			->from('organization_teams')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false || (int)($row['organization_id'] ?? 0) !== $organizationId) {
			throw new OCSException($this->l->t('Team does not belong to this organization.'), 400);
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('user_uid')
			->from('organization_team_members')
			->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('organization_id', $qb->createNamedParameter($organizationId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$uids = [];
		foreach ($rows as $teamRow) {
			$uid = trim((string)($teamRow['user_uid'] ?? ''));
			if ($uid !== '') {
				$uids[] = $uid;
			}
		}

		return array_values(array_unique($uids));
	}

	/**
	 * @param string[] $userIds
	 * @return array<string, array{organization_id: int, role: string}>
	 */
	private function getOrganizationMembershipsBulk(array $userIds): array {
		if ($this->organizationUserMapper !== null && method_exists($this->organizationUserMapper, 'getOrganizationMemberships')) {
			return $this->organizationUserMapper->getOrganizationMemberships($userIds);
		}

		$userIds = array_values(array_unique(array_filter(array_map('trim', $userIds))));
		if ($userIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('user_uid', 'organization_id', 'role')
			->from('organization_members')
			->where($qb->expr()->in('user_uid', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$memberships = [];
		foreach ($rows as $row) {
			$uid = (string)($row['user_uid'] ?? '');
			if ($uid === '') {
				continue;
			}
			$memberships[$uid] = [
				'organization_id' => (int)($row['organization_id'] ?? 0),
				'role' => (string)($row['role'] ?? ''),
			];
		}

		return $memberships;
	}

	/**
	 * Single IN-query for existing group members, avoids per-user isInGroup.
	 *
	 * @param string[] $userIds
	 * @return string[]
	 */
	private function getExistingGroupMembers(string $groupGid, array $userIds): array {
		$userIds = array_values(array_unique(array_filter(array_map('trim', $userIds))));
		if ($groupGid === '' || $userIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('uid')
			->from('group_user')
			->where($qb->expr()->eq('gid', $qb->createNamedParameter($groupGid)))
			->andWhere($qb->expr()->in('uid', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$found = [];
		foreach ($rows as $row) {
			$uid = (string)($row['uid'] ?? '');
			if ($uid !== '') {
				$found[$uid] = true;
			}
		}

		return array_keys($found);
	}

	/**
	 * Manually assign or update DRASCIVS roles for an existing project member.
	 *
	 * @param ?string[] $drasciRoles
	 */
	public function updateProjectMemberRoles(
		int $projectId,
		string $userId,
		?array $drasciRoles = null,
		?array $functionalRoleKeys = null,
	): array {
		$userId = trim($userId);
		if ($userId === '') {
			throw new OCSException($this->l->t('A user ID is required.'), 400);
		}
		if ($drasciRoles === null && $functionalRoleKeys === null) {
			throw new OCSException($this->l->t('At least one role dimension must be provided.'), 400);
		}
		if ($drasciRoles !== null) {
			$drasciRoles = $this->normalizeDrasciRoles($drasciRoles);
		}

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$functionalRoles = $functionalRoleKeys === null
			? null
			: $this->resolveFunctionalRoles($project, $functionalRoleKeys, false);

		$groupGid = trim((string)($project->getProjectGroupGid() ?? ''));
		$ownerId = trim((string)($project->getOwnerId() ?? ''));

		$isInGroup = $groupGid !== '' && $this->groupManager->isInGroup($userId, $groupGid);
		if (!$isInGroup && $userId !== $ownerId) {
			throw new OCSException($this->l->t('User is not a project member.'), 404);
		}

		if (!$this->access->isEligibleProjectMember($userId, $project)) {
			throw new OCSException($this->l->t('User does not belong to this organization.'), 403);
		}

		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new OCSException($this->l->t('User "%s" does not exist.', [$userId]), 404);
		}

		$rolesBefore = $this->memberRoleLabels($project, $userId);

		$this->db->beginTransaction();
		try {
			if ($drasciRoles !== null) {
				$this->memberRoleMapper->replaceRoles($projectId, $userId, $drasciRoles);
			}
			if ($functionalRoles !== null) {
				$this->replaceFunctionalRoleMemberships($project, $userId, $functionalRoles);
			} elseif ($drasciRoles !== null) {
				$this->cardPolicyService->syncLegacyProjectMemberRole((int)($project->getBoardId() ?? 0), $userId, $drasciRoles);
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		$effectiveFunctionalRoleKeys = $functionalRoles !== null
			? array_keys($functionalRoles)
			: ($this->getFunctionalRoleKeysByUser($project, [$userId])[$userId] ?? []);
		$effectiveDrasciRoles = $drasciRoles;
		if ($effectiveDrasciRoles === null) {
			$effectiveDrasciRoles = array_map(
				static fn (ProjectMemberRole $role): string => (string)$role->getDrasciRole(),
				$this->memberRoleMapper->findByProjectAndUser($projectId, $userId),
			);
		}

		$this->projectActivityService->recordMemberRolesChanged(
			$project,
			$this->userSession->getUser(),
			$userId,
			(string)($user->getDisplayName() ?: $userId),
			$rolesBefore,
			$this->memberRoleLabels($project, $userId),
		);

		return [
			'member' => $this->formatProjectMember($user, $ownerId, $effectiveDrasciRoles, $effectiveFunctionalRoleKeys),
		];
	}

	/**
	 * A member's roles as the activity entry names them: the DRASCIVS roles in
	 * English (they are never translated), then the project roles by name.
	 *
	 * @return list<string>
	 */
	private function memberRoleLabels(Project $project, string $userId): array {
		$labels = [];
		try {
			foreach ($this->memberRoleMapper->findByProjectAndUser((int)$project->getId(), $userId) as $role) {
				$labels[] = ucfirst((string)$role->getDrasciRole());
			}
			$keys = $this->getFunctionalRoleKeysByUser($project, [$userId])[$userId] ?? [];
			if ($keys !== []) {
				$names = [];
				foreach ($this->policyRoleMapper->findByBoard((int)($project->getBoardId() ?? 0)) as $role) {
					$names[(string)$role->getRoleKey()] = (string)$role->getRoleName();
				}
				foreach ($keys as $key) {
					$labels[] = $names[$key] ?? (string)$key;
				}
			}
		} catch (Throwable $e) {
			$this->logger->warning('Could not read member roles for the activity entry', ['exception' => $e]);
		}
		return array_values(array_unique($labels));
	}

	/**
	 * @param string[] $projectMemberIds
	 * @return array<string, string[]>
	 */
	private function getFunctionalRoleKeysByUser(Project $project, array $projectMemberIds): array {
		$boardId = (int)($project->getBoardId() ?? 0);
		if ($boardId <= 0) {
			return [];
		}

		$projectMembers = [];
		foreach ($projectMemberIds as $projectMemberId) {
			$projectMemberId = trim((string)$projectMemberId);
			if ($projectMemberId !== '') {
				$projectMembers[$projectMemberId] = true;
			}
		}
		if ($projectMembers === []) {
			return [];
		}

		$roles = $this->policyRoleMapper->findByBoard($boardId);
		$rolesById = [];
		foreach ($roles as $role) {
			$rolesById[(int)$role->getId()] = (string)$role->getRoleKey();
		}

		$memberships = $this->policyMembershipMapper->findByRoles(array_keys($rolesById));
		$roleKeysByUser = [];
		$groupMembers = [];
		foreach ($memberships as $membership) {
			$roleKey = $rolesById[(int)$membership->getRoleId()] ?? null;
			if ($roleKey === null) {
				continue;
			}

			$participantId = trim((string)$membership->getParticipantId());
			if ($participantId === '') {
				continue;
			}

			if ($membership->getParticipantType() === 'user') {
				if (isset($projectMembers[$participantId])) {
					$roleKeysByUser[$participantId][$roleKey] = true;
				}
				continue;
			}

			if ($membership->getParticipantType() !== 'group') {
				continue;
			}

			if (!array_key_exists($participantId, $groupMembers)) {
				$groupMembers[$participantId] = [];
				$group = $this->groupManager->get($participantId);
				foreach ($group?->getUsers() ?? [] as $user) {
					$userId = trim((string)$user->getUID());
					if (isset($projectMembers[$userId])) {
						$groupMembers[$participantId][$userId] = true;
					}
				}
			}

			foreach ($groupMembers[$participantId] as $userId => $_) {
				$roleKeysByUser[$userId][$roleKey] = true;
			}
		}

		foreach ($roleKeysByUser as &$roleKeys) {
			$roleKeys = array_keys($roleKeys);
			sort($roleKeys);
		}
		unset($roleKeys);

		return $roleKeysByUser;
	}

	/**
	 * @param mixed[] $roleKeys
	 * @return array<string, BoardPolicyRole>
	 */
	/**
	 * Checks roles before they are stored for later, e.g. on an external
	 * collaborator's invitation, so they cannot fail when applied.
	 *
	 * @param string[] $drasciRoles
	 * @param string[] $functionalRoleKeys
	 * @return array{drasciRoles: string[], functionalRoleKeys: string[]}
	 */
	public function validateMemberRoles(Project $project, array $drasciRoles, array $functionalRoleKeys): array {
		$functionalRoles = $functionalRoleKeys === []
			? []
			: $this->resolveFunctionalRoles($project, $functionalRoleKeys, true);

		return [
			'drasciRoles' => $this->normalizeDrasciRoles($drasciRoles),
			'functionalRoleKeys' => array_keys($functionalRoles),
		];
	}

	private function resolveFunctionalRoles(Project $project, array $roleKeys, bool $requireOne): array {
		$normalizedKeys = [];
		foreach ($roleKeys as $roleKey) {
			if (!is_string($roleKey) || trim($roleKey) === '') {
				throw new OCSException($this->l->t('Functional role keys must be non-empty strings.'), 400);
			}
			$normalizedKeys[trim($roleKey)] = true;
		}

		if ($requireOne && $normalizedKeys === []) {
			throw new OCSException($this->l->t('At least one functional project role is required.'), 400);
		}

		$boardId = (int)($project->getBoardId() ?? 0);
		if ($boardId <= 0) {
			throw new OCSException($this->l->t('This project has no Deck board for functional role assignment.'), 409);
		}

		$roles = [];
		foreach ($this->policyRoleMapper->findByBoard($boardId) as $role) {
			$roleKey = (string)$role->getRoleKey();
			if (isset($normalizedKeys[$roleKey])) {
				$roles[$roleKey] = $role;
			}
		}

		$unknownKeys = array_diff(array_keys($normalizedKeys), array_keys($roles));
		if ($unknownKeys !== []) {
			throw new OCSException($this->l->t('Unknown functional project roles: %s', [implode(', ', $unknownKeys)]), 400);
		}

		ksort($roles);
		return $roles;
	}

	/**
	 * @param array<string, BoardPolicyRole> $selectedRoles
	 */
	private function replaceFunctionalRoleMemberships(Project $project, string $userId, array $selectedRoles): void {
		$boardId = (int)($project->getBoardId() ?? 0);
		$boardRoles = $this->policyRoleMapper->findByBoard($boardId);
		$selectedRoleIds = array_map(static fn (BoardPolicyRole $role): int => (int)$role->getId(), $selectedRoles);

		foreach ($boardRoles as $role) {
			$roleId = (int)$role->getId();
			$membership = $this->policyMembershipMapper->findUnique($roleId, 'user', $userId);
			$shouldExist = in_array($roleId, $selectedRoleIds, true);

			if ($membership !== null && !$shouldExist) {
				$this->policyMembershipMapper->delete($membership);
				continue;
			}
			if ($membership !== null || !$shouldExist) {
				continue;
			}

			$membership = new BoardPolicyMembership();
			$membership->setRoleId($roleId);
			$membership->setParticipantType('user');
			$membership->setParticipantId($userId);
			$this->policyMembershipMapper->insert($membership);
		}
	}

	/**
	 * @return string[]
	 */
	private function getMemberUserIdsByGroup(string $groupGid): array {
		if ($groupGid === '') {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('uid')
			->from('group_user')
			->where(
				$qb->expr()->eq('gid', $qb->createNamedParameter($groupGid))
			)
			->orderBy('uid', 'ASC');

		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$memberIds = [];
		$seen = [];
		foreach ($rows as $row) {
			$uid = (string)($row['uid'] ?? '');
			if ($uid !== '' && !isset($seen[$uid])) {
				$seen[$uid] = true;
				$memberIds[] = $uid;
			}
		}

		return $memberIds;
	}

	/**
	 * @return array{created: bool, folder: ?Folder}
	 */
	private function ensurePrivateFolderForMember(Project $project, string $userId): array {
		$projectId = (int)($project->getId() ?? 0);
		if ($projectId <= 0) {
			throw new OCSException($this->l->t('Invalid project while creating private folder.'), 500);
		}

		$existingLink = $this->projectMapper->findPrivateFolderForUser($projectId, $userId);
		if ($existingLink !== null) {
			return ['created' => false, 'folder' => null];
		}

		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
			$projectName = trim((string)($project->getName() ?? ''));
			if ($projectName === '') {
				$projectName = $this->contentL10n->get()->t('Project');
			}

			// Same name as at project creation: server default language.
			$privateFolderName = $this->getUniqueFolderName($projectName, $this->contentL10n->get()->t('Private Files'), $userFolder);
			$privateFolder = $userFolder->newFolder($privateFolderName);

			$this->projectMapper->createPrivateFolderLink(
				$projectId,
				$userId,
				(int)$privateFolder->getId(),
				$privateFolder->getPath(),
			);
			$this->administratorAccessService?->syncProject($project);
			return ['created' => true, 'folder' => $privateFolder];
		} catch (Throwable $e) {
			$this->logger->error('Failed to ensure private folder for member', [
				'projectId' => $projectId,
				'userId' => $userId,
				'exception' => $e,
			]);
			throw new OCSException($this->l->t('Unable to provision private files for invited member: %s', [$e->getMessage()]), 500, $e);
		}
	}

	/**
	 * @param array{created: bool, folder: ?Folder} $privateFolderProvisioning
	 */
	private function rollbackPrivateFolderProvisioning(Project $project, string $userId, array $privateFolderProvisioning): void {
		if (($privateFolderProvisioning['created'] ?? false) !== true) {
			return;
		}

		$projectId = (int)($project->getId() ?? 0);
		if ($projectId > 0) {
			$this->projectMapper->deletePrivateFolderLink($projectId, $userId);
		}

		$folder = $privateFolderProvisioning['folder'] ?? null;
		if ($folder instanceof Folder && $folder->isDeletable()) {
			$folder->delete();
		}
	}

	/**
	 * @param string[] $functionalRoleKeys
	 * @param string[] $drasciRoles
	 */
	private function formatProjectMember(
		IUser $user,
		string $ownerId,
		array $drasciRoles = [],
		array $functionalRoleKeys = [],
	): array {
		$userId = $user->getUID();
		$drasciRoles = $this->sortDrasciRoles($drasciRoles);
		$drasciRoleLabels = array_map(
			fn (string $role): string => $this->drasciRoleLabel($role),
			$drasciRoles,
		);
		$legacyRole = $drasciRoles[0] ?? null;

		return [
			'id' => $userId,
			'displayName' => $user->getDisplayName() ?: $userId,
			'email' => $user->getEMailAddress() ?: '',
			'isOwner' => $ownerId !== '' && $userId === $ownerId,
			'drascivsRoles' => $drasciRoles,
			'drascivsRoleLabels' => $drasciRoleLabels,
			'drasciRoles' => $drasciRoles,
			'drasciRoleLabels' => $drasciRoleLabels,
			'drasciRole' => $legacyRole,
			'drasciRoleLabel' => $drasciRoleLabels[0] ?? $this->l->t('Unassigned'),
			'functionalRoleKeys' => array_values($functionalRoleKeys),
		];
	}

	/** Display label of a D-RASCI-VS role key in the user's language; the keys stay the API values. */
	private function drasciRoleLabel(string $role): string {
		return match ($role) {
			'driver' => 'Driver',
			'responsible' => 'Responsible',
			'accountable' => 'Accountable',
			'supportive' => 'Supportive',
			'consulted' => 'Consulted',
			'informed' => 'Informed',
			'verifier' => 'Verifier',
			'signer' => 'Signer',
			default => self::DRASCI_ROLES[$role] ?? $role,
		};
	}

	/** @param mixed[] $drasciRoles */
	private function normalizeDrasciRoles(array $drasciRoles): array {
		$normalized = [];
		foreach ($drasciRoles as $role) {
			if (!is_string($role)) {
				throw new OCSException($this->l->t('Every DRASCIVS role must be a string.'), 400);
			}
			$role = trim($role);
			if (!array_key_exists($role, self::DRASCI_ROLES)) {
				throw new OCSException($this->l->t('A valid DRASCIVS role is required. Allowed: %s', [implode(', ', array_keys(self::DRASCI_ROLES))]), 400);
			}
			$normalized[$role] = true;
		}

		if ($normalized === []) {
			throw new OCSException($this->l->t('At least one DRASCIVS role is required.'), 400);
		}

		return $this->sortDrasciRoles(array_keys($normalized));
	}

	/** @param string[] $drasciRoles */
	private function sortDrasciRoles(array $drasciRoles): array {
		$selected = array_fill_keys($drasciRoles, true);
		return array_values(array_filter(
			array_keys(self::DRASCI_ROLES),
			static fn (string $role): bool => isset($selected[$role]),
		));
	}

	public function buildProjectPayload(Project $project): array {
		$payload = $project->jsonSerialize();
		$payload['talk_url'] = $this->projectTalkIntegrationService->buildConversationUrl(
			$project->getTalkConversationToken(),
		);

		return $payload;
	}

	/**
	 * @param Project[] $projects
	 * @return array<int, array<string, mixed>>
	 */
	public function buildProjectPayloads(array $projects): array {
		return array_map(fn (Project $project): array => $this->buildProjectPayload($project), $projects);
	}

	/**
	 * The organisation a new project by the current user would go to, with its
	 * plan's project limit and how many projects it already has: the same
	 * organisation, plan and count the create request checks.
	 *
	 * @return array{organizationId: ?int, organizationName: string, maxProjects: ?int, projectsCount: ?int, sharedStoragePerProject: ?int}
	 */
	public function getCreationAllowance(?int $organizationId = null): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSException($this->l->t('You must be logged in to create a project.'));
		}
		if ($this->organizationMapper === null || $this->subscriptionMapper === null || $this->planMapper === null) {
			return ['organizationId' => $organizationId, 'organizationName' => '', 'maxProjects' => null, 'projectsCount' => null, 'sharedStoragePerProject' => null];
		}

		$organization = $this->resolveOrganizationForCurrentUser($user->getUID(), $organizationId, false);
		$subscription = $this->subscriptionMapper->findByOrganizationId($organization->getId());
		$plan = $this->planMapper->find($subscription->getPlanId());

		return [
			'organizationId' => (int)$organization->getId(),
			'organizationName' => (string)$organization->getName(),
			'maxProjects' => (int)$plan->getMaxProjects(),
			'projectsCount' => (int)$this->organizationMapper->getProjectsCount($organization->getId()),
			'sharedStoragePerProject' => (int)$plan->getSharedStoragePerProject(),
		];
	}

	private function resolveOrganizationForCurrentUser(
		string $userId,
		?int $organizationId = null,
		bool $mustBeOrgAdmin = true,
	): ?object {
		if ($this->organizationMapper === null || $this->organizationUserMapper === null) {
			return null;
		}
		$isAdmin = $this->groupManager->isInGroup($userId, 'admin');

		if ($isAdmin) {
			if ($organizationId === null) {
				throw new OCSException($this->l->t('An organization ID is required for admins.'));
			}

			$organization = $this->organizationMapper->find($organizationId);
			if ($organization === null) {
				throw new OCSException($this->l->t('The selected organization does not exist.'));
			}

			return $organization;
		}

		$membership = $this->access->getOrganizationMembership($userId);
		if ($membership === null) {
			throw new OCSException($this->l->t('No organization is assigned to your user account.'));
		}

		if ($mustBeOrgAdmin && $membership['role'] !== 'admin') {
			throw new OCSException($this->l->t('Only organization admins can create projects.'));
		}

		$resolvedOrganizationId = (int)$membership['organization_id'];

		if ($organizationId !== null && $organizationId !== $resolvedOrganizationId) {
			throw new OCSException($this->l->t('You can only manage projects for your own organization.'));
		}

		$organization = $this->organizationMapper->find($resolvedOrganizationId);
		if ($organization === null) {
			throw new OCSException($this->l->t('No organization is assigned to your user account.'));
		}

		return $organization;
	}

	/**
	 * @param string[] $userIds
	 */
	private function assertUsersBelongToOrganization(array $userIds, int $organizationId): void {
		foreach ($userIds as $userId) {
			if (!$this->access->belongsToOrganization((string)$userId, $organizationId)) {
				throw new OCSException($this->l->t(
					'User "%s" does not belong to the selected organization.',
					[(string)$userId],
				));
			}
		}
	}

	private function createGroupForMembers(array $members): IGroup {
		$projectGroupName = $this->generateProjectGroupId();

		// Create the group
		$createdGroup = $this->groupManager->createGroup($projectGroupName);

		if ($createdGroup === null) {
			throw new Exception($this->l->t("Failed to create project group '%s'.", [$projectGroupName]));
		}

		$this->logger->debug('Adding project members to project group through Nextcloud group API', [
			'projectGroupGid' => $createdGroup->getGID(),
			'memberIds' => array_values(array_unique(array_map('strval', $members))),
		]);

		foreach (array_values(array_unique(array_map('strval', $members))) as $userId) {
			$user = $this->userManager->get($userId);
			if ($user === null) {
				continue;
			}

			$createdGroup->addUser($user);
		}

		$this->logger->debug('Finished adding project members to project group', [
			'projectGroupGid' => $createdGroup->getGID(),
			'memberIds' => array_values(array_unique(array_map('strval', $members))),
		]);

		return $createdGroup;
	}

	private function generateProjectGroupId(): string {
		$prefix = 'proj-';

		while (true) {
			$groupId = $prefix . bin2hex(random_bytes(8));
			if (!$this->groupManager->groupExists($groupId)) {
				return $groupId;
			}
		}
	}

	/**
	 * Creates and shares a Deck board for the project.
	 */
	private function createBoardForProject(string $projectName, IUser $owner, string $projectGroupGid, int $projectType): Board {
		$color = strtoupper(sprintf('%06X', random_int(0, 0xFFFFFF)));
		// The board, its stacks and folders are shared by the whole project:
		// they are named in the server default language, never the creator's.
		$cl = $this->contentL10n->get();
		$board = $this->boardService->create($cl->t('%s - Main Board', [$projectName]), $owner->getUID(), $color);

		if ($this->stackService !== null) {
			$defaultStacks = [
				0 => $cl->t('Process steps'),
				1 => $cl->t('Next priority'),
				2 => $cl->t('In progress'),
				3 => $cl->t('To review'),
				4 => $cl->t('Approved'),
				5 => $cl->t('Done'),
			];

			// The done stack is recognised by its position, not by its (translated) title.
			$doneStack = null;
			foreach ($defaultStacks as $order => $title) {
				$stack = $this->stackService->create($title, (int)$board->getId(), $order);
				if ($order === self::DONE_STACK_ORDER) {
					$doneStack = $stack;
				}
			}

			if ($projectType === ProjectTypeDeckDefaults::TYPE_COMBI && $doneStack !== null) {
				$this->stackService->setDoneStack((int)$doneStack->getId(), (int)$board->getId(), true);
			}
		}

		$this->boardService->addAcl(
			$board->getId(),
			IShare::TYPE_GROUP,
			$projectGroupGid,
			true,
			false,
			false
		);

		return $board;
	}

	public function getBoardWorkflow(int $boardId): array {
		return $this->cardPolicyService->getBoardWorkflow($boardId);
	}


	/**
	 * Creates and shares all necessary folders for the project.
	 * @return array{'shared': Folder, 'private': Folder[], 'all': Folder[]}
	 */
	private function createFoldersForProject(
		string $projectName,
		array $members,
		IUser $owner,
		IGroup $group,
		?object $plan,
	): array {
		if ($this->folderManager === null || $this->folderStorageManager === null) {
			throw new OCSException($this->l->t('Team Folders must be enabled to create quota-managed projects.'), 503);
		}
		if ($plan === null) {
			throw new OCSException($this->l->t('The organization plan is required to provision project storage.'), 500);
		}
		if ($plan->getSharedStoragePerProject() <= 0) {
			throw new OCSException($this->l->t('The organization plan must define a positive project storage quota.'), 500);
		}

		$ownerFolder = $this->rootFolder->getUserFolder($owner->getUID());
		$allCreatedFolders = [];

		// Create shared folders
		$sharedFolderName = $this->getUniqueFolderName(
			$projectName,
			$this->contentL10n->get()->t('Shared Files'),
			$ownerFolder
		);

		$groupFolderId = $this->folderManager->createFolder($sharedFolderName);
		$folder = $this->folderManager->getFolder($groupFolderId);
		if ($folder === null) {
			throw new OCSException($this->l->t('The project Team Folder could not be loaded after creation.'), 500);
		}
		$rootId = $folder->rootId;

		$this->folderManager->addApplicableGroup($groupFolderId, $group->getGID());
		$this->folderManager->setFolderQuota($groupFolderId, $plan->getSharedStoragePerProject());
		$this->folderManager->setGroupPermissions(
			$groupFolderId,
			$group->getGID(),
			Constants::PERMISSION_ALL
		);

		// Create private folders for each member
		$privateFolders = [];
		$allMembers = array_merge($members, [$owner->getUID()]);

		foreach ($allMembers as $memberId) {
			// Get the specific member's root folder
			$memberFolder = $this->rootFolder->getUserFolder($memberId);
			$privateFolderName = $this->getUniqueFolderName(
				$projectName,
				$this->contentL10n->get()->t('Private Files'),
				$memberFolder
			);

			$privateFolder = $memberFolder->newFolder($privateFolderName);

			$allCreatedFolders[] = $privateFolder;
			$privateFolders[] = [
				'userId' => $memberId,
				'folderId' => $privateFolder->getId(),
				'path' => $privateFolder->getPath(),
			];
		}

		return [
			'shared' => ['id' => $rootId, 'name' => $sharedFolderName, 'group_folder_id' => $groupFolderId],
			'private' => $privateFolders,
			'all' => $allCreatedFolders,
		];
	}

	private function refreshFilesystemMountsForUser(IUser $user): void {
		try {
			/** @var SetupManager $setupManager */
			$setupManager = \OC::$server->get(SetupManager::class);
			$setupManager->tearDown();
			\OC\Files\Filesystem::initMountPoints($user);

			$this->logger->debug('Refreshed filesystem mounts before inline Talk whiteboard share', [
				'userId' => $user->getUID(),
			]);
		} catch (Throwable $e) {
			$this->logger->warning('Failed to refresh filesystem mounts before inline Talk whiteboard share', [
				'userId' => $user->getUID(),
				'exception' => $e,
			]);
		}
	}

	private function getUniqueFolderName(string $projectName, string $suffix, Folder $folder): string {
		$folderName = "{$projectName} - {$suffix}";

		if (!$folder->nodeExists($folderName)) {
			return $folderName;
		}

		$counter = 2;
		while (true) {
			$folderName = "{$projectName} ({$counter}) - {$suffix}";
			if (!$folder->nodeExists($folderName)) {
				return $folderName;
			}
			$counter++;
		}
	}

	private function cleanupResources(
		?object $board,
		?IGroup $group,
		?array $folders,
		?int $groupFolderId = null,
	): void {
		if ($this->folderManager !== null && $this->folderStorageManager !== null && $groupFolderId !== null && $groupFolderId > 0) {
			try {
				$groupFolder = $this->folderManager->getFolder($groupFolderId);
				if ($groupFolder !== null) {
					$this->folderStorageManager->deleteStoragesForFolder($groupFolder);
					$this->folderManager->removeFolder($groupFolderId);
				}
			} catch (Throwable $e) {
				error_log('Failed to cleanup group folder: ' . $e->getMessage());
			}
		}

		if (!empty($folders)) {
			foreach ($folders as $folder) {
				if ($folder !== null && $folder->isDeletable()) {
					$folder->delete();
				}
			}
		}

		if ($board !== null && $this->boardService !== null) {
			try {
				$this->boardService->delete((int)$board->getId());
			} catch (Throwable $e) {
				$this->logger->error('Failed to remove an incomplete Deck board', [
					'boardId' => (int)$board->getId(),
					'exception' => $e,
				]);
			}
		}

		if ($group !== null) {
			$group->delete();
		}
	}

	/**
	 * Finds the project folder and delegates tree-building to the FileTreeService.
	 */
	public function getProjectFiles(int $projectId): array {
		$currentUser = $this->userSession->getUser();
		if ($currentUser === null) {
			throw new OCSException($this->l->t('Authentication required'), 401);
		}

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new Exception($this->l->t('Project with ID %s not found.', [$projectId]));
		}

		$userFolder = $this->rootFolder->getUserFolder($currentUser->getUID());
		$sharedFiles = $userFolder->get($project->getFolderPath());

		if (empty($sharedFiles)) {
			throw new NotFoundException($this->l->t('Project folder node not found on the filesystem.'));
		}

		$sharedFilesTree = $this->fileTreeService->buildTree($sharedFiles);

		$privateFolderLinks = [];
		$privateFilesTrees = [];
		$isProjectAdministrator = $this->canAdministrateProject($project, $currentUser->getUID());

		if ($isProjectAdministrator) {
			$privateFolderLinks = $this->projectMapper->findAllPrivateFoldersByProject($projectId);
		} else {
			$link = $this->projectMapper->findPrivateFolderForUser($projectId, $currentUser->getUID());
			if ($link !== null) {
				$privateFolderLinks[] = $link;
			}
		}

		foreach ($privateFolderLinks as $link) {
			try {
				$privateFolderNode = null;
				if ($isProjectAdministrator) {
					foreach ($this->rootFolder->getById((int)$link->getFolderId()) as $node) {
						if ($node instanceof Folder) {
							$privateFolderNode = $node;
							break;
						}
					}
				} else {
					$privateFolderNode = $userFolder->get(basename((string)$link->getFolderPath()));
				}
				if (!$privateFolderNode instanceof Folder) {
					continue;
				}
				$privateFilesTrees[] = $this->fileTreeService->buildTree($privateFolderNode);
			} catch (NotFoundException $e) {
				continue;
			}
		}

		return [
			'shared' => [$sharedFilesTree],
			'private' => $privateFilesTrees
		];
	}

	private function canAdministrateProject(Project $project, string $userId): bool {
		return $this->access->canAdminister($userId, $project);
	}

	/**
	 * Returns project notes stored as files.
	 *
	 * public note:  <project shared folder>/Public Notes/public-note.md
	 * private note: <user private project folder>/private-note.md (per-user)
	 *
	 * @return array{public: string, private: string, private_available: bool}
	 */
	public function getProjectNotes(int $projectId): array {
		$currentUser = $this->userSession->getUser();
		if ($currentUser === null) {
			throw new OCSException($this->l->t('Authentication required'));
		}

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$userFolder = $this->rootFolder->getUserFolder($currentUser->getUID());

		$projectRoot = null;
		try {
			$node = $userFolder->get($project->getFolderPath());
			if ($node instanceof Folder) {
				$projectRoot = $node;
			}
		} catch (NotFoundException $e) {
			$projectRoot = null;
		}

		$public = $projectRoot instanceof Folder
			? $this->readOrCreateNoteFile($projectRoot, $this->publicNotesFolderName($projectRoot), 'public-note.md')
			: '';

		$privateFolder = $this->resolvePrivateFolderForCurrentUser($userFolder, $projectId, $currentUser->getUID());
		if ($privateFolder === null) {
			return [
				'public' => $public,
				'private' => '',
				'private_available' => false,
			];
		}

		// Legacy fallback: older versions stored "private" note in the shared folder.
		$privateNoteFileName = 'private-note.md';
		if (!$privateFolder->nodeExists($privateNoteFileName) && $projectRoot instanceof Folder) {
			$legacy = $this->readLegacySharedPrivateNote($projectRoot);
			if ($legacy !== '') {
				$this->writeOrCreateFile($privateFolder, $privateNoteFileName, $legacy);
			}
		}

		$private = $this->readOrCreateFile($privateFolder, $privateNoteFileName);

		return [
			'public' => $public,
			'private' => $private,
			'private_available' => true,
		];
	}

	/**
	 * Updates project notes.
	 *
	 * @return array{public: string, private: string, private_available: bool}
	 */
	public function updateProjectNotes(int $projectId, ?string $publicNote = null, ?string $privateNote = null): array {
		$currentUser = $this->userSession->getUser();
		if ($currentUser === null) {
			throw new OCSException($this->l->t('Authentication required'));
		}

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$userFolder = $this->rootFolder->getUserFolder($currentUser->getUID());

		if ($publicNote !== null) {
			$projectRoot = $userFolder->get($project->getFolderPath());
			if (!$projectRoot instanceof Folder) {
				throw new OCSException($this->l->t('Project shared folder not found'), 404);
			}
			$this->writeOrCreateNoteFile($projectRoot, $this->publicNotesFolderName($projectRoot), 'public-note.md', $publicNote);
		}

		if ($privateNote !== null) {
			$privateFolder = $this->resolvePrivateFolderForCurrentUser($userFolder, $projectId, $currentUser->getUID());
			if ($privateFolder === null) {
				throw new OCSException($this->l->t('Private note is not available for this user'), 403);
			}
			$this->writeOrCreateFile($privateFolder, 'private-note.md', $privateNote);
		}

		$this->projectActivityService->recordProjectNotesUpdated(
			$project,
			$currentUser,
			$publicNote !== null,
			$privateNote !== null,
		);

		return $this->getProjectNotes($projectId);
	}

	/**
	 * Check if user has a private folder for this project
	 */
	public function hasPrivateFolderForUser(int $projectId, string $userId): bool {
		$link = $this->projectMapper->findPrivateFolderForUser($projectId, $userId);
		return $link !== null;
	}

	/**
	 * Get paginated list of notes for a project by visibility
	 *
	 * @return array{notes: array, total: int, private_available: bool}
	 */
	public function getProjectNotesList(int $projectId, string $userId, string $visibility = 'public', string $noteType = '', int $page = 1, int $limit = 12): array {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$offset = ($page - 1) * $limit;

		if ($visibility === 'private') {
			$notes = $this->noteMapper->findPrivateByProjectAndUser($projectId, $userId, $noteType, $limit, $offset);
			$total = $this->noteMapper->countPrivateByProjectAndUser($projectId, $userId, $noteType);
		} else {
			$notes = $this->noteMapper->findPublicByProject($projectId, $noteType, $limit, $offset);
			$total = $this->noteMapper->countPublicByProject($projectId, $noteType);
		}

		$hasPrivateFolder = $this->hasPrivateFolderForUser($projectId, $userId);

		return [
			'notes' => array_map(fn ($note) => $note->jsonSerialize(), $notes),
			'total' => $total,
			'private_available' => $hasPrivateFolder,
		];
	}

	public function getCardNotesList(int $projectId, string $userId, int $page = 1, int $limit = 12): array {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$boardId = $project->getBoardId();
		if ($boardId === null || $boardId === '' || $this->cardMapper === null || $this->deckPermissionService === null) {
			return [
				'notes' => [],
				'total' => 0,
				'private_available' => $this->hasPrivateFolderForUser($projectId, $userId),
			];
		}

		$offset = ($page - 1) * $limit;
		$this->deckPermissionService->checkPermission(null, (int)$boardId, Acl::PERMISSION_READ, $userId);
		$cards = $this->cardMapper->findAllByBoardId((int)$boardId, $limit, $offset);
		$total = $this->cardMapper->countByBoardId((int)$boardId);

		$cardIds = array_map(fn ($card) => (int)$card->getId(), $cards);

		$notesByCardId = [];
		if (!empty($cardIds)) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from('deck_private_notes')
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->in('card_id', $qb->createNamedParameter($cardIds, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('created_at', 'DESC');

			$rows = $qb->executeQuery()->fetchAll();
			foreach ($rows as $row) {
				$notesByCardId[(int)$row['card_id']][] = [
					'id' => (int)$row['id'],
					'cardId' => (int)$row['card_id'],
					'userId' => $row['user_id'],
					'text' => $row['text'],
					'createdAt' => (int)$row['created_at'],
					'lastModified' => (int)$row['last_modified'],
				];
			}
		}

		return [
			'notes' => array_map(function ($card) use ($projectId, $notesByCardId) {
				$cardId = (int)$card->getId();
				$cardNotes = $notesByCardId[$cardId] ?? [];

				return [
					'id' => 'card_' . $cardId,
					'cardId' => $cardId,
					'projectId' => $projectId,
					'userId' => $card->getOwner() ?? '',
					'title' => $card->getTitle() ?? '',
					'content' => $card->getDescription() ?? '',
					'visibility' => 'card',
					'createdAt' => $this->formatDeckTimestamp($card->getCreatedAt()),
					'updatedAt' => $this->formatDeckTimestamp($card->getLastModified()),
					'cardNotes' => $cardNotes,
					'cardNoteCount' => count($cardNotes),
				];
			}, $cards),
			'total' => $total,
			'private_available' => $this->hasPrivateFolderForUser($projectId, $userId),
		];
	}

	public function getCardCommentsList(int $projectId, string $userId, int $page = 1, int $limit = 20): array {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$boardId = $project->getBoardId();
		if ($boardId === null || $boardId === '' || $this->cardMapper === null || $this->deckPermissionService === null) {
			return [
				'comments' => [],
				'total' => 0,
			];
		}

		$boardId = (int)$boardId;
		$this->deckPermissionService->checkPermission(null, $boardId, Acl::PERMISSION_READ, $userId);

		$cards = $this->cardMapper->findAllByBoardId($boardId);
		$visibleCardIds = [];
		foreach ($cards as $card) {
			if ($this->cardPolicyService->assertActionLogic($card, $boardId, 'view', $userId)) {
				$visibleCardIds[] = (int)$card->getId();
			}
		}

		if ($visibleCardIds === []) {
			return [
				'comments' => [],
				'total' => 0,
			];
		}

		$offset = ($page - 1) * $limit;

		$qb = $this->db->getQueryBuilder();

		// Count total comments
		$countQb = $this->db->getQueryBuilder();
		$countQb->selectAlias($countQb->func()->count('c.id'), 'cnt')
			->from('comments', 'c')
			->innerJoin('c', 'deck_cards', 'card', $countQb->expr()->eq('c.object_id', $countQb->expr()->castColumn('card.id', IQueryBuilder::PARAM_STR)))
			->innerJoin('card', 'deck_stacks', 'stack', $countQb->expr()->eq('card.stack_id', 'stack.id'))
			->where($countQb->expr()->eq('stack.board_id', $countQb->createNamedParameter($boardId, IQueryBuilder::PARAM_INT)))
			->andWhere($countQb->expr()->in('card.id', $countQb->createNamedParameter($visibleCardIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($countQb->expr()->eq('c.object_type', $countQb->createNamedParameter('deckCard')));
		$total = (int)$countQb->executeQuery()->fetchOne();

		// Fetch comments with card info
		$qb->select(
			'c.id', 'c.object_id', 'c.message', 'c.actor_id', 'c.actor_type',
			'c.creation_timestamp', 'c.parent_id', 'c.meta_data',
			'card.title as card_title', 'card.id as card_id'
		)
			->from('comments', 'c')
			->innerJoin('c', 'deck_cards', 'card', $qb->expr()->eq('c.object_id', $qb->expr()->castColumn('card.id', IQueryBuilder::PARAM_STR)))
			->innerJoin('card', 'deck_stacks', 'stack', $qb->expr()->eq('card.stack_id', 'stack.id'))
			->where($qb->expr()->eq('stack.board_id', $qb->createNamedParameter($boardId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('card.id', $qb->createNamedParameter($visibleCardIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('c.object_type', $qb->createNamedParameter('deckCard')))
			->orderBy('c.creation_timestamp', 'DESC')
			->addOrderBy('c.id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);

		$rows = $qb->executeQuery()->fetchAll();

		$comments = array_map(function ($row) {
			$actorDisplayName = $this->userManager->getDisplayName($row['actor_id']) ?? $row['actor_id'];
			$noteType = ProjectNote::NOTE_TYPE_GENERAL;
			if (is_string($row['meta_data'] ?? null) && $row['meta_data'] !== '') {
				$metadata = json_decode($row['meta_data'], true);
				if (is_array($metadata) && ProjectNote::isValidNoteType($metadata['deck.noteType'] ?? null)) {
					$noteType = $metadata['deck.noteType'];
				}
			}

			return [
				'id' => (int)$row['id'],
				'cardId' => (int)$row['card_id'],
				'cardTitle' => $row['card_title'],
				'actorId' => $row['actor_id'],
				'actorDisplayName' => $actorDisplayName,
				'message' => $row['message'],
				'createdAt' => $this->formatDeckTimestamp((int)$row['creation_timestamp']),
				'parentId' => $row['parent_id'] !== '0' ? (int)$row['parent_id'] : null,
				'noteType' => $noteType,
			];
		}, $rows);

		return [
			'comments' => $comments,
			'total' => $total,
		];
	}

	private function formatDeckTimestamp(?int $timestamp): ?string {
		if ($timestamp === null || $timestamp <= 0) {
			return null;
		}
		return (new \DateTime())->setTimestamp($timestamp)->format(\DateTime::ATOM);
	}

	private function resolvePrivateFolderForCurrentUser(Folder $userFolder, int $projectId, string $userId): ?Folder {
		$link = $this->projectMapper->findPrivateFolderForUser($projectId, $userId);
		if ($link === null) {
			return null;
		}

		$folderId = (int)($link->getFolderId() ?? 0);
		if ($folderId <= 0) {
			return null;
		}

		$node = $userFolder->getFirstNodeById($folderId);
		return $node instanceof Folder ? $node : null;
	}

	private function readLegacySharedPrivateNote(Folder $projectRoot): string {
		$legacyFolderName = 'Private Notes';
		$legacyFileName = 'private-note.md';

		if (!$projectRoot->nodeExists($legacyFolderName)) {
			return '';
		}

		$legacyFolder = $projectRoot->get($legacyFolderName);
		if (!$legacyFolder instanceof Folder) {
			return '';
		}

		if (!$legacyFolder->nodeExists($legacyFileName)) {
			return '';
		}

		$node = $legacyFolder->get($legacyFileName);
		if (!$node instanceof File) {
			return '';
		}

		$content = $node->getContent();
		return is_string($content) ? $content : '';
	}

	/**
	 * Name of the public notes folder: the one the project already has (the
	 * original English name, an earlier Dutch name or the current translation),
	 * otherwise the name in the server default language for a new folder.
	 */
	private function publicNotesFolderName(Folder $projectRoot): string {
		$translated = $this->contentL10n->get()->t('Public Notes');
		foreach (array_unique([self::PUBLIC_NOTES_FOLDER, ...self::FORMER_PUBLIC_NOTES_FOLDERS, $translated]) as $candidate) {
			if ($projectRoot->nodeExists($candidate)) {
				return $candidate;
			}
		}
		return $translated;
	}

	private function readOrCreateNoteFile(Folder $projectRoot, string $notesFolderName, string $noteFileName): string {
		$notesFolder = null;
		if ($projectRoot->nodeExists($notesFolderName)) {
			$notesFolder = $projectRoot->get($notesFolderName);
			if (!$notesFolder instanceof Folder) {
				throw new OCSException($this->l->t('%s exists but is not a folder', [$notesFolderName]), 500);
			}
		} else {
			$notesFolder = $projectRoot->newFolder($notesFolderName);
		}

		if (!$notesFolder->nodeExists($noteFileName)) {
			$noteFile = $notesFolder->newFile($noteFileName);
			$noteFile->putContent('');
			return '';
		}

		$node = $notesFolder->get($noteFileName);
		if (!$node instanceof File) {
			throw new OCSException($this->l->t('%s exists but is not a file', [$noteFileName]), 500);
		}

		$content = $node->getContent();
		return is_string($content) ? $content : '';
	}

	private function writeOrCreateNoteFile(Folder $projectRoot, string $notesFolderName, string $noteFileName, string $content): void {
		$notesFolder = null;
		if ($projectRoot->nodeExists($notesFolderName)) {
			$notesFolder = $projectRoot->get($notesFolderName);
			if (!$notesFolder instanceof Folder) {
				throw new OCSException($this->l->t('%s exists but is not a folder', [$notesFolderName]), 500);
			}
		} else {
			$notesFolder = $projectRoot->newFolder($notesFolderName);
		}

		$this->writeOrCreateFile($notesFolder, $noteFileName, $content);
	}

	private function readOrCreateFile(Folder $folder, string $fileName): string {
		if (!$folder->nodeExists($fileName)) {
			$file = $folder->newFile($fileName);
			$file->putContent('');
			return '';
		}

		$node = $folder->get($fileName);
		if (!$node instanceof File) {
			throw new OCSException($this->l->t('%s exists but is not a file', [$fileName]), 500);
		}

		$content = $node->getContent();
		return is_string($content) ? $content : '';
	}

	private function writeOrCreateFile(Folder $folder, string $fileName, string $content): void {
		if (!$folder->nodeExists($fileName)) {
			$file = $folder->newFile($fileName);
			$file->putContent($content);
			return;
		}

		$node = $folder->get($fileName);
		if (!$node instanceof File) {
			throw new OCSException($this->l->t('%s exists but is not a file', [$fileName]), 500);
		}

		$node->putContent($content);
	}

	public function findProjectByBoard(int $boardId) {
		return $this->projectMapper->findByBoardId($boardId);
	}

	/**
	 * @return array{
	 *   project_id: int,
	 *   project_type: int,
	 *   questions: array<int, array{field: string, category: string, question: string, options: array<int, array{label: string, show: int}>>>,
	 *   answers: array{cv_object_ownership: ?int, cv_trace_ownership: ?int, cv_building_type: ?int, cv_avp_location: ?int},
	 *   enabled_sets: int[]
	 * }
	 */
	public function getProjectCardVisibility(int $projectId): array {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$projectType = (int)($project->getType() ?? -1);
		$answers = $this->extractCardVisibilityAnswers($project);

		return [
			'project_id' => (int)$project->getId(),
			'project_type' => $projectType,
			'questions' => $this->getCardVisibilityQuestions(),
			'answers' => $answers,
			'enabled_sets' => $this->getEnabledCardVisibilitySets($answers),
		];
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{
	 *   project_id: int,
	 *   project_type: int,
	 *   questions: array<int, array{field: string, category: string, question: string, options: array<int, array{label: string, show: int}>>>,
	 *   answers: array{cv_object_ownership: ?int, cv_trace_ownership: ?int, cv_building_type: ?int, cv_avp_location: ?int},
	 *   enabled_sets: int[],
	 *   deck_cards_updated: int
	 * }
	 */
	public function updateProjectCardVisibility(int $projectId, array $payload): array {
		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$projectType = (int)($project->getType() ?? -1);
		if ($projectType !== ProjectTypeDeckDefaults::TYPE_COMBI) {
			throw new OCSException($this->l->t('Form configuration is only available for Combi projects.'), 400);
		}

		if (array_key_exists(self::CV_FIELD_OBJECT_OWNERSHIP, $payload)) {
			$project->setCvObjectOwnership(
				$this->normalizeCardVisibilityAnswer($payload[self::CV_FIELD_OBJECT_OWNERSHIP], self::CV_FIELD_OBJECT_OWNERSHIP)
			);
		}

		if (array_key_exists(self::CV_FIELD_TRACE_OWNERSHIP, $payload)) {
			$project->setCvTraceOwnership(
				$this->normalizeCardVisibilityAnswer($payload[self::CV_FIELD_TRACE_OWNERSHIP], self::CV_FIELD_TRACE_OWNERSHIP)
			);
		}

		if (array_key_exists(self::CV_FIELD_BUILDING_TYPE, $payload)) {
			$project->setCvBuildingType(
				$this->normalizeCardVisibilityAnswer($payload[self::CV_FIELD_BUILDING_TYPE], self::CV_FIELD_BUILDING_TYPE)
			);
		}

		if (array_key_exists(self::CV_FIELD_AVP_LOCATION, $payload)) {
			$project->setCvAvpLocation(
				$this->normalizeCardVisibilityAnswer($payload[self::CV_FIELD_AVP_LOCATION], self::CV_FIELD_AVP_LOCATION)
			);
		}

		$project = $this->projectMapper->updateProjectDetails($project);

		$answers = $this->extractCardVisibilityAnswers($project);
		$updatedCount = $this->applyCardVisibilityToDeckCards($project, $answers);

		return [
			'project_id' => (int)$project->getId(),
			'project_type' => $projectType,
			'questions' => $this->getCardVisibilityQuestions(),
			'answers' => $answers,
			'enabled_sets' => $this->getEnabledCardVisibilitySets($answers),
			'deck_cards_updated' => $updatedCount,
		];
	}

	/**
	 * @return array<int, array{field: string, category: string, question: string, options: array<int, array{label: string, value: int, show: int}>>>
	 */
	private function getCardVisibilityQuestions(): array {
		return CardVisibility::getQuestions($this->l);
	}

	/**
	 * @return array{cv_object_ownership: ?int, cv_trace_ownership: ?int, cv_building_type: ?int, cv_avp_location: ?int}
	 */
	private function extractCardVisibilityAnswers(Project $project): array {
		return CardVisibility::extractAnswers($project);
	}

	/**
	 * @param array{cv_object_ownership: ?int, cv_trace_ownership: ?int, cv_building_type: ?int, cv_avp_location: ?int} $answers
	 * @return int[]
	 */
	private function getEnabledCardVisibilitySets(array $answers): array {
		return CardVisibility::getEnabledSets($answers);
	}

	/**
	 * @param mixed $value
	 */
	private function normalizeCardVisibilityAnswer(mixed $value, string $field, bool $allowNull = false): ?int {
		return CardVisibility::normalizeAnswer($value, $field, $allowNull, $this->l);
	}

	/**
	 * @param array{cv_object_ownership: ?int, cv_trace_ownership: ?int, cv_building_type: ?int, cv_avp_location: ?int} $answers
	 */
	private function applyCardVisibilityToDeckCards(Project $project, array $answers): int {
		if ($this->boardService === null || $this->changeHelper === null) {
			return 0;
		}

		$boardId = $this->parseIntOrZero($project->getBoardId());
		if ($boardId <= 0) {
			return 0;
		}

		$projectType = (int)($project->getType() ?? -1);
		if ($projectType !== ProjectTypeDeckDefaults::TYPE_COMBI) {
			return 0;
		}

		$enabledSets = $this->getEnabledCardVisibilitySets($answers);
		$isSet1Enabled = in_array(1, $enabledSets, true);
		$isSet2Enabled = in_array(2, $enabledSets, true);

		$nextPriorityCards = ProjectTypeDeckDefaults::getNextPriorityCards($projectType);
		$processStepCards = ProjectTypeDeckDefaults::getProcessStepCards($projectType);
		$defaultTitles = array_values(array_unique(array_filter(array_map(
			static fn (array $item): string => (string)($item['title'] ?? ''),
			array_merge($nextPriorityCards, $processStepCards)
		))));

		$set1Titles = ProjectTypeDeckDefaults::getConditionalSet1Titles();
		$set2Titles = ProjectTypeDeckDefaults::getConditionalSet2Titles();
		$titleTranslators = $this->contentL10n->all();

		$allManagedTitles = [];
		$canonicalByNormalizedTitle = [];
		$groupByCanonicalTitle = [];

		foreach ($defaultTitles as $title) {
			$group = 'always';
			if (in_array($title, $set1Titles, true)) {
				$group = 'set1';
			} elseif (in_array($title, $set2Titles, true)) {
				$group = 'set2';
			}

			$groupByCanonicalTitle[$title] = $group;

			// Canonical title, legacy aliases and translations: a board keeps the
			// titles its cards were created with.
			$aliases = ProjectTypeDeckDefaults::titleVariants($title, $titleTranslators);

			foreach ($aliases as $alias) {
				$alias = trim((string)$alias);
				if ($alias === '') {
					continue;
				}
				$allManagedTitles[] = $alias;
				$canonicalByNormalizedTitle[mb_strtolower($alias)] ??= $title;
			}
		}

		if ($allManagedTitles === []) {
			return 0;
		}

		$allManagedTitles = array_values(array_unique($allManagedTitles));

		$qb = $this->db->getQueryBuilder();
		$qb->select('c.id', 'c.title', 'c.archived')
			->from('deck_cards', 'c')
			->innerJoin('c', 'deck_stacks', 's', 'c.stack_id = s.id')
			->where($qb->expr()->eq('s.board_id', $qb->createNamedParameter($boardId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('c.deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('s.deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('c.title', $qb->createNamedParameter($allManagedTitles, IQueryBuilder::PARAM_STR_ARRAY)));

		$result = $qb->executeQuery();

		$updated = 0;
		while ($row = $result->fetch()) {
			$cardId = (int)($row['id'] ?? 0);
			$title = trim((string)($row['title'] ?? ''));
			if ($cardId <= 0 || $title === '') {
				continue;
			}

			$canonicalTitle = $canonicalByNormalizedTitle[mb_strtolower($title)] ?? null;
			if ($canonicalTitle === null) {
				continue;
			}

			$group = $groupByCanonicalTitle[$canonicalTitle] ?? 'always';
			$targetArchived = false;
			if ($group === 'set1') {
				$targetArchived = !$isSet1Enabled;
			} elseif ($group === 'set2') {
				$targetArchived = !$isSet2Enabled;
			}

			$isArchived = (bool)($row['archived'] ?? false);
			if ($isArchived === $targetArchived) {
				continue;
			}

			$update = $this->db->getQueryBuilder();
			$update->update('deck_cards')
				->set('archived', $update->createNamedParameter($targetArchived, IQueryBuilder::PARAM_BOOL))
				->where($update->expr()->eq('id', $update->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)))
				->executeStatement();

			$this->changeHelper->cardChanged($cardId, true);
			$updated++;
		}
		$result->closeCursor();

		return $updated;
	}

	private function parseIntOrZero(?string $value): int {
		$value = trim((string)($value ?? ''));
		if ($value === '' || !ctype_digit($value)) {
			return 0;
		}

		return (int)$value;
	}

	public function updateProjectDetails(
		int $id,
		?string $name = null,
		?string $number = null,
		?int $type = null,
		?string $description = null,
		?string $client_name = null,
		array|string|null $client_role = null,
		?string $client_phone = null,
		?string $client_email = null,
		?string $client_address = null,
		?string $loc_street = null,
		?string $loc_city = null,
		?string $loc_zip = null,
		?string $external_ref = null,
		?int $status = null,
		?int $required_preparation_weeks = null,
		?string $desired_start_date = null,
		?string $actual_start_date = null,
		mixed $disciplines = null,
	) {
		// 1. Fetch the existing project
		$project = $this->projectMapper->find($id);
		if ($project === null) {
			throw new OCSException($this->l->t('Project Not Found'), 404);
		}

		$oldName = (string)$project->getName();
		$wasArchived = $project->getStatus() === ProjectStatus::ARCHIVED;

		// 2. Update Fields (Only if sent in request)
		if ($name !== null) {
			$project->setName($name);
		}
		if ($number !== null) {
			$project->setNumber($number);
		}
		if ($type !== null) {
			$project->setType($type);
		}
		if ($description !== null) {
			$project->setDescription($description);
		}

		// Client
		if ($client_name !== null) {
			$project->setClientName($client_name);
		}
		if ($client_role !== null) {
			$project->setClientRole(Project::encodeClientRoles($client_role));
		}
		if ($client_phone !== null) {
			$project->setClientPhone($client_phone);
		}
		if ($client_email !== null) {
			$project->setClientEmail($client_email);
		}
		if ($client_address !== null) {
			$project->setClientAddress($client_address);
		}
		if ($disciplines !== null) {
			try {
				$project->setDisciplines(Project::encodeDisciplines($disciplines));
			} catch (\InvalidArgumentException $e) {
				throw new OCSException($e->getMessage(), 400);
			}
		}

		// Location
		if ($loc_street !== null) {
			$project->setLocStreet($loc_street);
		}
		if ($loc_city !== null) {
			$project->setLocCity($loc_city);
		}
		if ($loc_zip !== null) {
			$project->setLocZip($loc_zip);
		}
		if ($external_ref !== null) {
			$project->setExternalRef($external_ref);
		}

		if ($status !== null) {
			if (!ProjectStatus::isValid($status)) {
				throw new OCSException($this->l->t('Unsupported project status.'), 400);
			}

			if ($status === ProjectStatus::DONE) {
				$doneReadiness = $this->projectDeckActivityService->getDoneReadiness($project);
				if (!$doneReadiness['ready']) {
					throw new OCSException($this->l->t(
						'Project can only be marked Done when all active deck cards are in the done stack. Currently %d of %d cards are complete.',
						[(int)$doneReadiness['doneCards'], (int)$doneReadiness['totalCards']],
					), 400);
				}
			}

			$project->setStatus($status);

			if ($status === ProjectStatus::ARCHIVED) {
				if (!$project->getArchivedAt() instanceof \DateTimeInterface) {
					$project->setArchivedAt(new DateTime());
				}
			} else {
				$project->setArchivedAt(null);
			}
		}

		if ($required_preparation_weeks !== null) {
			$project->setRequiredPreparationWeeks(max(0, (int)$required_preparation_weeks));
		}

		try {
			$changed = [];
			if ($desired_start_date !== null) {
				$project->setDesiredStartDate(TimelineDates::parse($desired_start_date, TimelineDates::DESIRED_START));
				$changed[] = TimelineDates::DESIRED_START;
			}
			if ($actual_start_date !== null) {
				$project->setActualStartDate(TimelineDates::parse($actual_start_date, TimelineDates::ACTUAL_START));
				$changed[] = TimelineDates::ACTUAL_START;
			}
			$minimumStart = in_array(TimelineDates::DESIRED_START, $changed, true) && $this->planningService !== null
				? $this->planningService->buildSummary($project)['minimumStartDate'] ?? null
				: null;
			TimelineDates::assertInOrder($project, $changed, $this->l, $minimumStart);
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), 400);
		}

		// 3. Save via Mapper
		$updatedProject = $this->projectMapper->updateProjectDetails($project);
		$this->syncTalkRooms($updatedProject, $oldName, $wasArchived);
		return $updatedProject;

	}

	/**
	 * Carries a rename over to the project's Talk rooms, and makes them
	 * read-only while the project is archived.
	 */
	private function syncTalkRooms(Project $project, string $oldName, bool $wasArchived): void {
		$name = (string)$project->getName();
		$isArchived = $project->getStatus() === ProjectStatus::ARCHIVED;
		$renamed = trim($name) !== trim($oldName);
		if ((!$renamed && $isArchived === $wasArchived) || !$this->projectTalkIntegrationService->isAvailable()) {
			return;
		}

		$rooms = [];
		$token = trim((string)($project->getTalkConversationToken() ?? ''));
		if ($token !== '') {
			$rooms[$token] = ProjectTalkIntegrationService::projectConversationName($name, $this->contentL10n->get());
		}
		foreach ($this->directChatMapper?->findByProject((int)$project->getId()) ?? [] as $chat) {
			$chatToken = trim((string)$chat->getTalkConversationToken());
			if ($chatToken !== '') {
				$rooms[$chatToken] = ProjectTalkIntegrationService::directConversationName(
					$name,
					$this->userDisplayName((string)$chat->getUser1Id()),
					$this->userDisplayName((string)$chat->getUser2Id()),
					$this->contentL10n->get(),
				);
			}
		}

		foreach ($rooms as $roomToken => $roomName) {
			if ($renamed) {
				$this->projectTalkIntegrationService->renameConversation($roomToken, $roomName);
			}
			if ($isArchived !== $wasArchived) {
				$this->projectTalkIntegrationService->setConversationReadOnly($roomToken, $isArchived);
			}
		}
	}

	private function userDisplayName(string $userId): string {
		return $this->userManager->get($userId)?->getDisplayName() ?? $userId;
	}

	/**
	 * A removed member leaves their direct chats in the project. The other
	 * person keeps the history in Talk, read-only; the chat reopens when the
	 * member is back and one of them opens it again. The rows stay so that
	 * purging the project still deletes these rooms.
	 */
	public function releaseDirectChats(Project $project, IUser $user): void {
		if ($this->directChatMapper === null) {
			return;
		}

		foreach ($this->directChatMapper->findByProjectAndUser((int)$project->getId(), $user->getUID()) as $chat) {
			$token = trim((string)$chat->getTalkConversationToken());
			if ($token !== '') {
				$this->projectTalkIntegrationService->removeUserFromConversation($token, $user);
				$this->projectTalkIntegrationService->setConversationReadOnly($token, true);
			}
		}
	}

	/**
	 * Creates a .whiteboard file in the specified shared folder.
	 * Optimized to avoid slow file scanning by using direct filecache insertion.
	 */
	private function createWhiteboardFile(string $folderName, string $projectName, ?int $groupFolderId = 0, ?Folder $fallbackFolder = null): int {
		$fileName = $projectName . '.whiteboard';
		$initialWhiteboardContent = '{"elements":[],"scrollToContent":true}';

		if ($groupFolderId === null || $groupFolderId <= 0) {
			// Group folders app is disabled or not used. Use the fallback folder if available.
			if ($fallbackFolder === null) {
				throw new Exception($this->l->t('Missing fallback folder and missing GroupFolder ID for whiteboard creation.'));
			}
			if ($fallbackFolder->nodeExists($fileName)) {
				$file = $fallbackFolder->get($fileName);
				return (int)$file->getId();
			}
			$file = $fallbackFolder->newFile($fileName, $initialWhiteboardContent);
			return (int)$file->getId();
		}

		$groupFolder = $this->folderManager->getFolder($groupFolderId);
		if ($groupFolder === null) {
			throw new Exception($this->l->t('GroupFolder %1$s not found for shared folder %2$s', [$groupFolderId, $folderName]));
		}

		$storage = $this->folderStorageManager->getBaseStorageForFolder(
			$groupFolderId,
			$groupFolder->useSeparateStorage(),
			$groupFolder,
			null,
			false,
			'files'
		);

		$cache = $storage->getCache();
		$existingId = $cache->getId($fileName);
		if ($existingId !== -1) {
			return (int)$existingId;
		}

		if ($storage->file_put_contents($fileName, $initialWhiteboardContent) === false) {
			throw new Exception($this->l->t('Unable to write whiteboard file %1$s in GroupFolder %2$s', [$fileName, $groupFolderId]));
		}

		$storage->getScanner()->scan($fileName);
		$createdId = $cache->getId($fileName);

		if ($createdId === -1) {
			throw new Exception($this->l->t('Whiteboard file %s was written but not found in filecache', [$fileName]));
		}

		return (int)$createdId;
	}

	/**
	 * Creates a default PDF file in the shared folder for the project's organization.
	 */
	private function createDefaultPdfFile(
		string $folderName,
		?int $organizationId,
		?int $groupFolderId = 0,
		?Folder $fallbackFolder = null,
	): ?int {
		$pdfContent = $this->organizationPdfService->getOrganizationPdfContent($organizationId);
		if ($pdfContent === null || $pdfContent === '') {
			$this->logger->info('No default PDF template available for project creation.', [
				'organizationId' => $organizationId,
			]);
			return null;
		}

		$fileName = $this->organizationPdfService->getOrganizationPdfFileName($organizationId);

		if ($groupFolderId === null || $groupFolderId <= 0) {
			if ($fallbackFolder === null) {
				return null;
			}
			if ($fallbackFolder->nodeExists($fileName)) {
				$file = $fallbackFolder->get($fileName);
				return (int)$file->getId();
			}
			$file = $fallbackFolder->newFile($fileName, $pdfContent);
			return (int)$file->getId();
		}

		if ($this->folderManager === null || $this->folderStorageManager === null) {
			return null;
		}

		$groupFolder = $this->folderManager->getFolder($groupFolderId);
		if ($groupFolder === null) {
			return null;
		}

		$storage = $this->folderStorageManager->getBaseStorageForFolder(
			$groupFolderId,
			$groupFolder->useSeparateStorage(),
			$groupFolder,
			null,
			false,
			'files'
		);

		$cache = $storage->getCache();
		$existingId = $cache->getId($fileName);
		if ($existingId !== -1) {
			return (int)$existingId;
		}

		if ($storage->file_put_contents($fileName, $pdfContent) === false) {
			$this->logger->warning("Unable to write default PDF file {$fileName} in GroupFolder {$groupFolderId}");
			return null;
		}

		$storage->getScanner()->scan($fileName);
		$createdId = $cache->getId($fileName);

		return $createdId !== -1 ? (int)$createdId : null;
	}

	/**
	 * Recalculate the new Team Folder root after all seeded files are written.
	 * Individual file scans create their cache entries but do not update the
	 * aggregate size stored on the Team Folder root.
	 */
	private function refreshTeamFolderSize(int $groupFolderId): void {
		if ($this->folderManager === null || $this->folderStorageManager === null) {
			throw new OCSException($this->l->t('Team Folders is unavailable while finalizing project storage.'), 503);
		}

		$groupFolder = $this->folderManager->getFolder($groupFolderId);
		if ($groupFolder === null) {
			throw new OCSException($this->l->t('The project Team Folder could not be loaded while finalizing storage.'), 500);
		}

		$storage = $this->folderStorageManager->getBaseStorageForFolder(
			$groupFolderId,
			$groupFolder->useSeparateStorage(),
			$groupFolder,
			null,
			false,
			'files'
		);
		$storage->getScanner()->scan('');
	}

	/**
	 * Check if a user is a member of the project (owner or group member).
	 */
	public function isProjectMember(Project $project, string $userId): bool {
		$userId = trim($userId);
		if ($userId === '') {
			return false;
		}

		$ownerId = trim((string)($project->getOwnerId() ?? ''));
		if ($userId === $ownerId) {
			return true;
		}

		$groupGid = trim((string)($project->getProjectGroupGid() ?? ''));
		if ($groupGid !== '' && $this->groupManager->isInGroup($userId, $groupGid)) {
			return true;
		}

		if ($this->projectMemberResolver !== null) {
			$members = $this->projectMemberResolver->getProjectMembers($project);
			foreach ($members as $member) {
				if ($member->getUID() === $userId) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Get or create a 1-to-1 project direct chat between current user and target user.
	 *
	 * @return array{id: int|null, projectId: int, user1Id: string, user2Id: string, otherUser: array{id: string, displayName: string}, talkConversationToken: string, talkUrl: ?string, createdAt: ?string, updatedAt: ?string}
	 */
	public function getOrCreateDirectChat(int $projectId, string $currentUserId, string $targetUserId): array {
		$currentUserId = trim($currentUserId);
		$targetUserId = trim($targetUserId);

		if ($currentUserId === '' || $targetUserId === '') {
			throw new OCSException($this->l->t('User IDs must be provided.'), 400);
		}

		if ($currentUserId === $targetUserId) {
			throw new OCSException($this->l->t('Cannot create a direct chat with yourself.'), 400);
		}

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		$currentUser = $this->userManager->get($currentUserId);
		if ($currentUser === null) {
			throw new OCSException($this->l->t('User "%s" does not exist.', [$currentUserId]), 404);
		}

		$targetUser = $this->userManager->get($targetUserId);
		if ($targetUser === null) {
			throw new OCSException($this->l->t('User "%s" does not exist.', [$targetUserId]), 404);
		}

		if (!$this->isProjectMember($project, $currentUserId)) {
			throw new OCSException($this->l->t('Current user is not a member of this project.'), 403);
		}

		if (!$this->isProjectMember($project, $targetUserId)) {
			throw new OCSException($this->l->t('Target user is not a member of this project.'), 403);
		}

		if (!$this->projectTalkIntegrationService->isAvailable()) {
			throw new OCSException($this->l->t('Talk service is not available.'), 503);
		}

		if ($this->directChatMapper === null) {
			throw new OCSException($this->l->t('Direct chat persistence is unavailable.'), 500);
		}

		$directChat = $this->directChatMapper->findPair($projectId, $currentUserId, $targetUserId);
		if ($directChat !== null) {
			// One of them may have been removed from the project and added back since.
			$this->projectTalkIntegrationService->reopenConversation(
				(string)$directChat->getTalkConversationToken(),
				[$currentUser, $targetUser],
				$project->getStatus() !== ProjectStatus::ARCHIVED,
			);
			return $this->buildDirectChatPayload($directChat, $targetUser);
		}

		$conversation = $this->projectTalkIntegrationService->createProjectDirectConversation(
			(string)$project->getName(),
			$projectId,
			$currentUser,
			$targetUser,
		);

		try {
			$directChat = $this->directChatMapper->createChat(
				$projectId,
				$currentUserId,
				$targetUserId,
				$conversation['token'],
			);
		} catch (\Throwable $e) {
			try {
				$this->projectTalkIntegrationService->deleteConversation($conversation['token']);
			} catch (\Throwable) {
			}
			$concurrentChat = $this->directChatMapper->findPair($projectId, $currentUserId, $targetUserId);
			if ($concurrentChat !== null) {
				return $this->buildDirectChatPayload($concurrentChat, $targetUser);
			}
			throw $e;
		}

		$this->projectActivityService->recordWithActorInfo(
			$project,
			'talk_direct_chat_created',
			'talk',
			$currentUser->getUID(),
			$currentUser->getDisplayName(),
			[
				'targetUserId' => $targetUser->getUID(),
				'targetDisplayName' => $targetUser->getDisplayName(),
				'conversationToken' => $conversation['token'],
			]
		);

		return $this->buildDirectChatPayload($directChat, $targetUser, $conversation['url'] ?? null);
	}

	/**
	 * @return array{id: int|null, projectId: int, user1Id: string, user2Id: string, otherUser: array{id: string, displayName: string}, talkConversationToken: string, talkUrl: ?string, createdAt: ?string, updatedAt: ?string}
	 */
	private function buildDirectChatPayload(ProjectDirectChat $chat, IUser $otherUser, ?string $talkUrl = null): array {
		$token = trim((string)$chat->getTalkConversationToken());
		return [
			'id' => $chat->getId(),
			'projectId' => (int)$chat->getProjectId(),
			'user1Id' => (string)$chat->getUser1Id(),
			'user2Id' => (string)$chat->getUser2Id(),
			'otherUser' => [
				'id' => $otherUser->getUID(),
				'displayName' => $otherUser->getDisplayName(),
			],
			'talkConversationToken' => $token,
			'talkUrl' => $talkUrl ?? $this->projectTalkIntegrationService->buildConversationUrl($token),
			'createdAt' => $chat->getCreatedAt()?->format(\DateTimeInterface::ATOM),
			'updatedAt' => $chat->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
		];
	}

	/**
	 * List all direct chats for a user within a project.
	 *
	 * @return array<int, array{id: int|null, projectId: int, user1Id: string, user2Id: string, otherUser: array{id: string, displayName: string}, talkConversationToken: string, talkUrl: ?string, createdAt: ?string, updatedAt: ?string}>
	 */
	public function listUserDirectChats(int $projectId, string $currentUserId): array {
		$currentUserId = trim($currentUserId);
		if ($currentUserId === '') {
			throw new OCSException($this->l->t('User ID must be provided.'), 400);
		}

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		if (!$this->isProjectMember($project, $currentUserId)) {
			throw new OCSException($this->l->t('Current user is not a member of this project.'), 403);
		}

		if ($this->directChatMapper === null) {
			return [];
		}

		$chats = $this->directChatMapper->findByProjectAndUser($projectId, $currentUserId);
		$result = [];

		foreach ($chats as $chat) {
			$otherUid = $chat->getOtherUserId($currentUserId);
			// Chats with someone removed from the project stay in Talk only.
			if ($otherUid === null || !$this->isProjectMember($project, $otherUid)) {
				continue;
			}

			$otherUser = $this->userManager->get($otherUid);
			$token = trim((string)$chat->getTalkConversationToken());

			$result[] = [
				'id' => $chat->getId(),
				'projectId' => (int)$chat->getProjectId(),
				'user1Id' => (string)$chat->getUser1Id(),
				'user2Id' => (string)$chat->getUser2Id(),
				'otherUser' => [
					'id' => $otherUid,
					'displayName' => $otherUser?->getDisplayName() ?? $otherUid,
				],
				'talkConversationToken' => $token,
				'talkUrl' => $this->projectTalkIntegrationService->buildConversationUrl($token),
				'createdAt' => $chat->getCreatedAt()?->format(\DateTimeInterface::ATOM),
				'updatedAt' => $chat->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
			];
		}

		return $result;
	}

	/**
	 * Fetch messages for a direct chat between two members of a project.
	 *
	 * @return array{messages: list<array<string, mixed>>, hasMore: bool, nextOffset: int}
	 */
	public function getDirectChatMessages(int $projectId, string $currentUserId, string $targetUserId, int $limit = 50, int $offset = 0): array {
		$currentUserId = trim($currentUserId);
		$targetUserId = trim($targetUserId);

		if ($currentUserId === '' || $targetUserId === '') {
			throw new OCSException($this->l->t('User IDs must be provided.'), 400);
		}

		$project = $this->projectMapper->find($projectId);
		if ($project === null) {
			throw new OCSException($this->l->t('Project with ID %s not found', [$projectId]), 404);
		}

		if (!$this->isProjectMember($project, $currentUserId)) {
			throw new OCSException($this->l->t('Current user is not a member of this project.'), 403);
		}

		if (!$this->isProjectMember($project, $targetUserId)) {
			throw new OCSException($this->l->t('Target user is not a member of this project.'), 403);
		}

		if ($this->directChatMapper === null) {
			return ['messages' => [], 'hasMore' => false, 'nextOffset' => 0];
		}

		$directChat = $this->directChatMapper->findPair($projectId, $currentUserId, $targetUserId);
		if ($directChat === null) {
			return ['messages' => [], 'hasMore' => false, 'nextOffset' => 0];
		}

		$token = trim((string)$directChat->getTalkConversationToken());
		if ($token === '') {
			return ['messages' => [], 'hasMore' => false, 'nextOffset' => 0];
		}

		return $this->projectTalkIntegrationService->getConversationMessages($token, $limit, $offset, $currentUserId);
	}
}
