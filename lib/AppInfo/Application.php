<?php

namespace OCA\ProjectCreatorAIO\AppInfo;

use OCA\ProjectCreatorAIO\BackgroundJob\DetectStaleProjectsJob;
use OCA\ProjectCreatorAIO\BackgroundJob\SyncAgendaActivityJob;
use OCA\ProjectCreatorAIO\Listener\CalendarObjectListener;
use OCA\ProjectCreatorAIO\Listener\SignedListener;
use OCA\Libresign\Events\SignedEvent;
use OCP\Calendar\Events\CalendarObjectCreatedEvent;
use OCP\Calendar\Events\CalendarObjectDeletedEvent;
use OCP\Calendar\Events\CalendarObjectMovedToTrashEvent;
use OCP\Calendar\Events\CalendarObjectUpdatedEvent;
use OCA\ProjectCreatorAIO\BackgroundJob\GenerateProjectExportJob;
use OCA\ProjectCreatorAIO\BackgroundJob\ProcessPendingFileProcessingJob;
use OCA\ProjectCreatorAIO\BackgroundJob\PurgeArchivedProjectsJob;
use OCA\ProjectCreatorAIO\BackgroundJob\PurgeOldExportsJob;
use OCA\ProjectCreatorAIO\BackgroundJob\ReconcileChangedProjectQuotasJob;
use OCA\ProjectCreatorAIO\BackgroundJob\ReconcileProjectQuotasJob;
use OCA\ProjectCreatorAIO\BackgroundJob\ReconcileProjectAdministratorAccessJob;
use OCA\ProjectCreatorAIO\BackgroundJob\SendProjectDigestJob;
use OCA\ProjectCreatorAIO\Db\PrivateFolderLinkMapper;
use OCA\ProjectCreatorAIO\Dashboard\ProjectsWidget;
use OCA\Deck\Event\AclCreatedEvent;
use OCA\Deck\Event\AclDeletedEvent;
use OCA\Deck\Event\AclUpdatedEvent;
use OCA\Deck\Event\BoardCreatedEvent;
use OCA\Deck\Event\BoardDeletedEvent;
use OCA\Deck\Event\BoardUpdatedEvent;
use OCA\Deck\Event\CardCreatedEvent;
use OCA\Deck\Event\CardDeletedEvent;
use OCA\Deck\Event\CardUpdatedEvent;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\LabelService;
use OCA\Deck\Service\PermissionService;
use OCA\Deck\Service\StackService;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Listener\DeckEventListener;
use OCA\ProjectCreatorAIO\Listener\FileEventListener;
use OCA\ProjectCreatorAIO\Listener\FileProcessingWrittenListener;
use OCA\ProjectCreatorAIO\Listener\EntitlementsChangedListener;
use OCA\ProjectCreatorAIO\Listener\OrganizationMembershipListener;
use OCA\ProjectCreatorAIO\Listener\TalkEventListener;
use OCA\ProjectCreatorAIO\Listener\WhiteboardWrittenListener;
use OCA\ProjectCreatorAIO\Notification\Notifier;
use OCA\ProjectCreatorAIO\Service\DeckDefaultCardsService;
use OCA\ProjectCreatorAIO\Service\DefaultLanguageL10n;
use OCP\IL10N;
use OCA\ProjectCreatorAIO\Service\DeckCardScheduleService;
use OCA\ProjectCreatorAIO\Service\FileProcessingPipelineService;
use OCA\ProjectCreatorAIO\Service\ProjectDeckActivityService;
use OCA\ProjectCreatorAIO\Service\ProjectDigestService;
use OCA\ProjectCreatorAIO\Service\ProjectDownloadService;
use OCA\ProjectCreatorAIO\Service\ProjectNotificationService;
use OCA\ProjectCreatorAIO\Service\ProjectQuotaService;
use OCA\ProjectCreatorAIO\Service\ProjectAccessService;
use OCA\ProjectCreatorAIO\Service\ProjectOwnershipService;
use OCA\ProjectCreatorAIO\Service\ProjectHandoverStepService;
use OCA\ProjectCreatorAIO\Service\ProjectAdministratorAccessService;
use OCA\ProjectCreatorAIO\Service\ProjectRetentionService;
use OCA\ProjectCreatorAIO\Service\TimelinePlanningService;
use OCA\ProjectCreatorAIO\Service\TimelinePhaseService;
use OCA\Talk\Events\AttendeeRemovedEvent;
use OCA\Talk\Events\AttendeesAddedEvent;
use OCA\Talk\Events\CallEndedEvent;
use OCA\Talk\Events\CallStartedEvent;
use OCA\Talk\Events\ChatMessageSentEvent;
use OCA\Talk\Events\ReactionAddedEvent;
use OCA\Talk\Events\ReactionRemovedEvent;
use OCA\Talk\Events\RoomModifiedEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\ICommentsManager;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

// Imports added for optional apps and dependency injection overrides
use OCP\App\IAppManager;
use OCP\Talk\IBroker;
use OCP\IServerContainer;
use OCP\IURLGenerator;
use OCP\Files\IRootFolder;
use OCP\Share\IManager as IShareManager;
use OCP\L10N\IFactory as IL10NFactory;
use OCP\IUserSession;
use OCP\IGroupManager;
use OCP\IConfig;
use OCA\ProjectCreatorAIO\Service\ProjectService;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCA\ProjectCreatorAIO\Service\NativeDeckActivityReader;
use OCA\ProjectCreatorAIO\Service\ProjectActivityAggregationService;
use OCA\ProjectCreatorAIO\Service\ProjectTalkIntegrationService;
use OCA\ProjectCreatorAIO\Service\OrganizationPdfService;
use OCA\ProjectCreatorAIO\Service\FileTreeService;
use OCA\ProjectCreatorAIO\Db\ProjectNoteMapper;
use OCA\ProjectCreatorAIO\Db\ProjectMemberRoleMapper;
use OCA\ProjectCreatorAIO\Db\ProjectMemberSourceMapper;
use OCA\ProjectCreatorAIO\Db\ProjectDirectChatMapper;
use OCA\ProjectCreatorAIO\Service\ProjectMemberResolver;
use OCA\ProjectCreatorAIO\Db\TimelineItemMapper;
use OCA\ProjectCreatorAIO\Db\ProjectActivityEventMapper;
use OCA\ProjectCreatorAIO\Db\ProjectDigestCursorMapper;
use OCA\Deck\Db\ChangeHelper;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\StackMapper;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCA\Organization\Db\OrganizationMapper;
use OCA\Organization\Db\UserMapper as OrganizationUserMapper;
use OCA\Organization\Service\ExternalCollaboratorService;
use OCA\Organization\Service\TeamService;
use OCA\Organization\Db\SubscriptionMapper;
use OCA\Organization\Db\PlanMapper;
use OCA\Organization\Event\EntitlementsChangedEvent;
use OCA\Organization\Event\ExternalGrantActivatedEvent;
use OCA\Organization\Event\ExternalGrantRevokedEvent;
use OCA\Organization\Event\ExternalPrivateFolderReleaseEvent;
use OCA\Organization\Event\OrganizationMemberRemovedEvent;
use OCA\Organization\Event\ProjectTeamChangedEvent;
use OCA\Organization\Event\TeamDeletedEvent;
use OCA\Organization\Event\TeamMemberAddedEvent;
use OCA\Organization\Event\TeamMemberRemovedEvent;
use OCA\ProjectCreatorAIO\Db\BoardPolicySettingMapper;
use OCA\ProjectCreatorAIO\Db\BoardPolicyRoleMapper;
use OCA\ProjectCreatorAIO\Db\BoardPolicyMembershipMapper;
use OCA\ProjectCreatorAIO\Db\BoardPolicyDefaultRoleMapper;
use OCA\ProjectCreatorAIO\Db\BoardPolicyDefaultDrasciMapper;
use OCA\ProjectCreatorAIO\Db\CardPolicyMapper;
use OCA\ProjectCreatorAIO\Db\CardPolicyOverrideMapper;
use OCA\ProjectCreatorAIO\Db\CardPolicyRoleMapper;
use OCA\ProjectCreatorAIO\Service\CardPolicyService;
use OCA\ProjectCreatorAIO\Controller\ExternalApiController;
use OCA\ProjectCreatorAIO\Controller\PolicyApiController;
use OCA\ProjectCreatorAIO\Controller\BoardPermissionProfileApiController;
use OCA\ProjectCreatorAIO\Db\BoardPermissionProfileMapper;
use OCA\ProjectCreatorAIO\Service\BoardPermissionProfileService;

class Application extends App implements IBootstrap {
    public const APP_ID = 'projectcreatoraio';
    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }
	
	public function register(IRegistrationContext $context): void {
		$context->registerDashboardWidget(ProjectsWidget::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerEventListener(NodeWrittenEvent::class, WhiteboardWrittenListener::class);
		$context->registerEventListener(NodeWrittenEvent::class, FileProcessingWrittenListener::class);
		$context->registerEventListener(EntitlementsChangedEvent::class, EntitlementsChangedListener::class);
		// No class_exists() guard: apps register one by one, so the organization
		// app's classes may not be autoloadable yet. Listening by name is harmless
		// when the organization app is absent.
		$context->registerEventListener(OrganizationMemberRemovedEvent::class, OrganizationMembershipListener::class);
		$context->registerEventListener(ProjectTeamChangedEvent::class, OrganizationMembershipListener::class);
		$context->registerEventListener(TeamMemberAddedEvent::class, OrganizationMembershipListener::class);
		$context->registerEventListener(TeamMemberRemovedEvent::class, OrganizationMembershipListener::class);
		$context->registerEventListener(TeamDeletedEvent::class, OrganizationMembershipListener::class);
		$context->registerEventListener(ExternalGrantActivatedEvent::class, OrganizationMembershipListener::class);
		$context->registerEventListener(ExternalGrantRevokedEvent::class, OrganizationMembershipListener::class);
		$context->registerEventListener(ExternalPrivateFolderReleaseEvent::class, OrganizationMembershipListener::class);

		// Only register Deck event listeners if Deck app is active
		if (class_exists(BoardCreatedEvent::class)) {
			$context->registerEventListener(BoardCreatedEvent::class, DeckEventListener::class);
			$context->registerEventListener(BoardUpdatedEvent::class, DeckEventListener::class);
			$context->registerEventListener(BoardDeletedEvent::class, DeckEventListener::class);
			$context->registerEventListener(CardCreatedEvent::class, DeckEventListener::class);
			$context->registerEventListener(CardUpdatedEvent::class, DeckEventListener::class);
			$context->registerEventListener(CardDeletedEvent::class, DeckEventListener::class);
			$context->registerEventListener(AclCreatedEvent::class, DeckEventListener::class);
			$context->registerEventListener(AclUpdatedEvent::class, DeckEventListener::class);
			$context->registerEventListener(AclDeletedEvent::class, DeckEventListener::class);
		}

		// Files event listeners
		$context->registerEventListener(NodeCreatedEvent::class, FileEventListener::class);
		$context->registerEventListener(NodeWrittenEvent::class, FileEventListener::class);
		$context->registerEventListener(NodeDeletedEvent::class, FileEventListener::class);
		$context->registerEventListener(NodeRenamedEvent::class, FileEventListener::class);
		$context->registerEventListener(NodeCopiedEvent::class, FileEventListener::class);

		// Project meetings in the calendar.
		$context->registerEventListener(CalendarObjectCreatedEvent::class, CalendarObjectListener::class);
		$context->registerEventListener(CalendarObjectUpdatedEvent::class, CalendarObjectListener::class);
		$context->registerEventListener(CalendarObjectMovedToTrashEvent::class, CalendarObjectListener::class);
		$context->registerEventListener(CalendarObjectDeletedEvent::class, CalendarObjectListener::class);

		// A signature on a file the project sent out (Signatures app, by name).
		$context->registerEventListener(SignedEvent::class, SignedListener::class);

		// Talk's events, by name. Talk ("spreed") registers after this app, so
		// its classes can't be loaded yet here; a class_exists() check would
		// always fail and leave Talk unrecorded. Without Talk they never fire.
		// Joining a room is left out: Talk fires it each time someone opens the
		// chat.
		$context->registerEventListener(ChatMessageSentEvent::class, TalkEventListener::class);
		$context->registerEventListener(AttendeesAddedEvent::class, TalkEventListener::class);
		$context->registerEventListener(AttendeeRemovedEvent::class, TalkEventListener::class);
		$context->registerEventListener(CallStartedEvent::class, TalkEventListener::class);
		$context->registerEventListener(CallEndedEvent::class, TalkEventListener::class);
		$context->registerEventListener(RoomModifiedEvent::class, TalkEventListener::class);
		$context->registerEventListener(ReactionAddedEvent::class, TalkEventListener::class);
		$context->registerEventListener(ReactionRemovedEvent::class, TalkEventListener::class);

        $context->registerService(ProjectMapper::class, function (ContainerInterface $c) {
            return new ProjectMapper(
                $c->get(IDBConnection::class),
                $c->get(PrivateFolderLinkMapper::class),
            );
        });

		$context->registerService(DeckDefaultCardsService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			if (!$appManager->isEnabledForAnyone('deck') || !class_exists(BoardService::class)) {
				return null;
			}
			return new DeckDefaultCardsService(
				$c->get(CardService::class),
				$c->get(LabelService::class),
				$c->get(StackService::class),
				$c->get(BoardService::class),
				$c->get(LoggerInterface::class),
				$c->get(IDBConnection::class),
				$c->get(DefaultLanguageL10n::class),
			);
		});

		$context->registerService(DeckCardScheduleService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(CardService::class);
			return new DeckCardScheduleService(
				$deckEnabled ? $c->get(CardMapper::class) : null,
				$deckEnabled ? $c->get(CardService::class) : null,
				$c->get(IL10N::class),
			);
		});

		$context->registerService(ProjectTalkIntegrationService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$talkEnabled = $appManager->isEnabledForAnyone('spreed') && interface_exists(IBroker::class);
			return new ProjectTalkIntegrationService(
				$talkEnabled ? $c->get(IBroker::class) : null,
				$c->get(IServerContainer::class),
				$c->get(IUserManager::class),
				$c->get(IURLGenerator::class),
				$c->get(IRootFolder::class),
				$c->get(IShareManager::class),
				$c->get(ICommentsManager::class),
				$c->get(IL10NFactory::class),
				$c->get(LoggerInterface::class),
				$c->get(IL10N::class),
				$c->get(DefaultLanguageL10n::class),
			);
		});

		$context->registerService(ProjectService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(BoardService::class);
			$groupfoldersEnabled = $appManager->isEnabledForAnyone('groupfolders') && class_exists(FolderManager::class);
			$organizationEnabled = $appManager->isEnabledForAnyone('organization') && class_exists(OrganizationMapper::class);

			return new ProjectService(
				$c->get(IUserSession::class),
				$c->get(IShareManager::class),
				$deckEnabled ? $c->get(BoardService::class) : null,
				$deckEnabled ? $c->get(DeckDefaultCardsService::class) : null,
				$c->get(IRootFolder::class),
				$c->get(ProjectMapper::class),
				$c->get(ProjectNoteMapper::class),
				$c->get(FileTreeService::class),
				$organizationEnabled ? $c->get(OrganizationMapper::class) : null,
				$organizationEnabled ? $c->get(OrganizationUserMapper::class) : null,
				$organizationEnabled ? $c->get(SubscriptionMapper::class) : null,
				$organizationEnabled ? $c->get(PlanMapper::class) : null,
				$c->get(IGroupManager::class),
				$groupfoldersEnabled ? $c->get(FolderManager::class) : null,
				$c->get(IDBConnection::class),
				$c->get(IUserManager::class),
				$groupfoldersEnabled ? $c->get(FolderStorageManager::class) : null,
				$deckEnabled ? $c->get(ChangeHelper::class) : null,
				$c->get(ProjectNotificationService::class),
				$c->get(ProjectActivityService::class),
				$c->get(ProjectDeckActivityService::class),
				$c->get(ProjectTalkIntegrationService::class),
				$deckEnabled ? $c->get(CardMapper::class) : null,
				$deckEnabled ? $c->get(StackService::class) : null,
				$deckEnabled ? $c->get(PermissionService::class) : null,
				$c->get(LoggerInterface::class),
				$c->get(ProjectMemberRoleMapper::class),
				$c->get(BoardPolicyRoleMapper::class),
				$c->get(BoardPolicyMembershipMapper::class),
				$c->get(CardPolicyService::class),
				$c->get(OrganizationPdfService::class),
				$c->get(ProjectAccessService::class),
				$c->get(ProjectAdministratorAccessService::class),
				$c->get(ProjectDirectChatMapper::class),
				$c->get(ProjectMemberResolver::class),
				$c->get(ProjectMemberSourceMapper::class),
				$c->get(IL10N::class),
				$c->get(DefaultLanguageL10n::class),
				$c->get(TimelinePlanningService::class),
			);
		});

		$context->registerService(NativeDeckActivityReader::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$activityConnection = null;
			if ($appManager->isEnabledForAnyone('activity')) {
				$config = $c->get(IConfig::class);
				$externalActivityDatabase = false;
				foreach (['dbuser', 'dbpassword', 'dbname', 'dbhost', 'dbport', 'dbdriveroptions'] as $key) {
					if ($config->getSystemValue('activity_' . $key, null) !== null) {
						$externalActivityDatabase = true;
						break;
					}
				}

				try {
					$activityConnection = $externalActivityDatabase
						? \OC::$server->getRegisteredAppContainer('activity')->get('ActivityConnectionAdapter')
						: $c->get(IDBConnection::class);
				} catch (\Throwable $e) {
					$c->get(LoggerInterface::class)->warning('Native Activity database connection is unavailable', [
						'exception' => $e,
					]);
					$activityConnection = null;
				}
			}

			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(CardMapper::class);
			return new NativeDeckActivityReader(
				$activityConnection,
				$deckEnabled ? $c->get(CardMapper::class) : null,
				$deckEnabled ? $c->get(BoardMapper::class) : null,
				$deckEnabled ? $c->get(PermissionService::class) : null,
				$c->get(IUserManager::class),
				$c->get(LoggerInterface::class),
				$c->get(IL10N::class),
			);
		});

		$context->registerService(ProjectActivityAggregationService::class, function (ContainerInterface $c) {
			return new ProjectActivityAggregationService(
				$c->get(ProjectActivityEventMapper::class),
				$c->get(NativeDeckActivityReader::class),
				$c->get(IL10N::class),
			);
		});

		$context->registerService(ProjectAccessService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$organizationEnabled = $appManager->isEnabledForAnyone('organization') && class_exists(OrganizationUserMapper::class);

			$externalsEnabled = $organizationEnabled && class_exists(ExternalCollaboratorService::class);

			return new ProjectAccessService(
				$c->get(ProjectMapper::class),
				$c->get(IGroupManager::class),
				$organizationEnabled ? $c->get(OrganizationUserMapper::class) : null,
				$externalsEnabled ? $c->get(ExternalCollaboratorService::class) : null,
				$c->get(IL10N::class),
				$c->get(ProjectActivityService::class),
				$c->get(IUserManager::class),
			);
		});

		$context->registerService(ProjectOwnershipService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(BoardService::class);
			return new ProjectOwnershipService(
				$c->get(ProjectMapper::class),
				$c->get(ProjectAccessService::class),
				$c->get(ProjectMemberSourceMapper::class),
				$c->get(ProjectTalkIntegrationService::class),
				$c->get(ProjectActivityService::class),
				$c->get(IGroupManager::class),
				$c->get(IUserManager::class),
				$c->get(IUserSession::class),
				$c->get(LoggerInterface::class),
				$deckEnabled ? $c->get(BoardService::class) : null,
				$c->get(IL10N::class),
			);
		});

		$context->registerService(ProjectHandoverStepService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$organizationEnabled = $appManager->isEnabledForAnyone('organization');
			return new ProjectHandoverStepService(
				$c->get(ProjectMapper::class),
				$c->get(ProjectService::class),
				$c->get(ProjectAccessService::class),
				$c->get(ProjectOwnershipService::class),
				$c->get(ProjectMemberSourceMapper::class),
				$c->get(TimelinePlanningService::class),
				$c->get(ProjectActivityService::class),
				$c->get(IUserManager::class),
				$c->get(LoggerInterface::class),
				$organizationEnabled && class_exists(TeamService::class) ? $c->get(TeamService::class) : null,
				$organizationEnabled && class_exists(ExternalCollaboratorService::class) ? $c->get(ExternalCollaboratorService::class) : null,
				$c->get(IL10N::class),
			);
		});

		$context->registerService(ExternalApiController::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$externalsEnabled = $appManager->isEnabledForAnyone('organization') && class_exists(ExternalCollaboratorService::class);

			return new ExternalApiController(
				self::APP_ID,
				$c->get(\OCP\IRequest::class),
				$c->get(IUserSession::class),
				$c->get(ProjectMapper::class),
				$c->get(ProjectService::class),
				$c->get(ProjectAccessService::class),
				$externalsEnabled ? $c->get(ExternalCollaboratorService::class) : null,
				$c->get(IL10N::class),
			);
		});

		$context->registerService(ProjectAdministratorAccessService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$groupfoldersEnabled = $appManager->isEnabledForAnyone('groupfolders') && class_exists(FolderManager::class);
			$organizationEnabled = $appManager->isEnabledForAnyone('organization') && class_exists(OrganizationUserMapper::class);
			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(ChangeHelper::class);

			return new ProjectAdministratorAccessService(
				$c->get(ProjectMapper::class),
				$c->get(IGroupManager::class),
				$c->get(IUserManager::class),
				$c->get(IRootFolder::class),
				$c->get(IShareManager::class),
				$c->get(IDBConnection::class),
				$groupfoldersEnabled ? $c->get(FolderManager::class) : null,
				$deckEnabled ? $c->get(ChangeHelper::class) : null,
				$organizationEnabled ? $c->get(OrganizationUserMapper::class) : null,
				$c->get(LoggerInterface::class),
			);
		});

		$context->registerService(ProjectQuotaService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$groupfoldersEnabled = $appManager->isEnabledForAnyone('groupfolders') && class_exists(FolderManager::class);
			$organizationEnabled = $appManager->isEnabledForAnyone('organization') && class_exists(SubscriptionMapper::class);

			return new ProjectQuotaService(
				$c->get(ProjectMapper::class),
				$groupfoldersEnabled ? $c->get(FolderManager::class) : null,
				$organizationEnabled ? $c->get(SubscriptionMapper::class) : null,
				$organizationEnabled ? $c->get(PlanMapper::class) : null,
				$c->get(LoggerInterface::class),
			);
		});

		$context->registerService(TimelinePlanningService::class, function (ContainerInterface $c) {
			return new TimelinePlanningService(
				$c->get(IDBConnection::class),
				$c->get(LoggerInterface::class),
				$c->get(TimelinePhaseService::class),
				$c->get(IL10N::class),
				$c->get(DefaultLanguageL10n::class),
			);
		});

		$context->registerService(BoardPolicySettingMapper::class, function (ContainerInterface $c) {
			return new BoardPolicySettingMapper($c->get(IDBConnection::class));
		});
		$context->registerService(BoardPolicyRoleMapper::class, function (ContainerInterface $c) {
			return new BoardPolicyRoleMapper($c->get(IDBConnection::class));
		});
		$context->registerService(BoardPolicyMembershipMapper::class, function (ContainerInterface $c) {
			return new BoardPolicyMembershipMapper($c->get(IDBConnection::class));
		});
		$context->registerService(BoardPolicyDefaultRoleMapper::class, function (ContainerInterface $c) {
			return new BoardPolicyDefaultRoleMapper($c->get(IDBConnection::class));
		});
		$context->registerService(BoardPolicyDefaultDrasciMapper::class, function (ContainerInterface $c) {
			return new BoardPolicyDefaultDrasciMapper($c->get(IDBConnection::class));
		});
		$context->registerService(CardPolicyMapper::class, function (ContainerInterface $c) {
			return new CardPolicyMapper($c->get(IDBConnection::class));
		});
		$context->registerService(CardPolicyOverrideMapper::class, function (ContainerInterface $c) {
			return new CardPolicyOverrideMapper($c->get(IDBConnection::class));
		});
		$context->registerService(CardPolicyRoleMapper::class, function (ContainerInterface $c) {
			return new CardPolicyRoleMapper($c->get(IDBConnection::class));
		});

		$context->registerService(CardPolicyService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(CardMapper::class);
			$organizationEnabled = $appManager->isEnabledForAnyone('organization') && class_exists(OrganizationMapper::class);

			return new CardPolicyService(
				$c->get(BoardPolicySettingMapper::class),
				$c->get(BoardPolicyRoleMapper::class),
				$c->get(BoardPolicyMembershipMapper::class),
				$c->get(BoardPolicyDefaultDrasciMapper::class),
				$c->get(BoardPolicyDefaultRoleMapper::class),
				$c->get(CardPolicyMapper::class),
				$c->get(CardPolicyOverrideMapper::class),
				$c->get(CardPolicyRoleMapper::class),
				$c->get(ProjectMapper::class),
				$c->get(ProjectMemberRoleMapper::class),
				$c->get(IDBConnection::class),
				$c->get(IGroupManager::class),
				$c->get(IUserManager::class),
				$deckEnabled ? $c->get(CardMapper::class) : null,
				$deckEnabled ? $c->get(StackMapper::class) : null,
				$c->get(ProjectAccessService::class),
				$c->get(IL10N::class),
				$c->get(DefaultLanguageL10n::class),
			);
		});
		$context->registerService(BoardPermissionProfileMapper::class, fn(ContainerInterface $c) => new BoardPermissionProfileMapper($c->get(IDBConnection::class)));
		$context->registerService(BoardPermissionProfileService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class); $deck = $appManager->isEnabledForAnyone('deck') && class_exists(StackService::class);
			return new BoardPermissionProfileService($c->get(IDBConnection::class), $c->get(BoardPermissionProfileMapper::class),
				$c->get(BoardPolicySettingMapper::class), $c->get(BoardPolicyRoleMapper::class), $c->get(BoardPolicyDefaultDrasciMapper::class),
				$c->get(CardPolicyMapper::class), $c->get(CardPolicyOverrideMapper::class), $c->get(CardPolicyRoleMapper::class),
				$deck ? $c->get(StackService::class) : null, $deck ? $c->get(CardService::class) : null, $deck ? $c->get(StackMapper::class) : null,
				$c->get(IL10N::class));
		});
		$context->registerService(BoardPermissionProfileApiController::class, function (ContainerInterface $c) {
			return new BoardPermissionProfileApiController(self::APP_ID, $c->get(\OCP\IRequest::class),
				$c->get(BoardPermissionProfileMapper::class), $c->get(BoardPermissionProfileService::class), $c->get(ProjectMapper::class),
				$c->get(CardPolicyService::class), $c->get(IUserSession::class), $c->get(ProjectAccessService::class),
				$c->get(IL10N::class));
		});

		$context->registerService(PolicyApiController::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(CardMapper::class);
			return new PolicyApiController(
				self::APP_ID,
				$c->get(\OCP\IRequest::class),
				$c->get(BoardPolicySettingMapper::class),
				$c->get(BoardPolicyRoleMapper::class),
				$c->get(BoardPolicyMembershipMapper::class),
				$c->get(BoardPolicyDefaultDrasciMapper::class),
				$c->get(BoardPolicyDefaultRoleMapper::class),
				$c->get(CardPolicyMapper::class),
				$c->get(CardPolicyOverrideMapper::class),
				$c->get(CardPolicyRoleMapper::class),
				$c->get(CardPolicyService::class),
				$c->get(IUserSession::class),
				$c->get(IDBConnection::class),
				$deckEnabled ? $c->get(CardMapper::class) : null,
				$c->get(IL10N::class),
				$c->get(DefaultLanguageL10n::class),
				$c->get(ProjectMapper::class),
				$c->get(ProjectActivityService::class),
			);
		});

		$context->registerService(ProjectDeckActivityService::class, function (ContainerInterface $c) {
			return new ProjectDeckActivityService(
				$c->get(ProjectMapper::class),
				$c->get(ProjectNotificationService::class),
				$c->get(IDBConnection::class),
				$c->get(LoggerInterface::class),
				$c->get(ProjectNoteMapper::class),
				$c->get(DefaultLanguageL10n::class),
			);
		});

		$context->registerService(DetectStaleProjectsJob::class, function (ContainerInterface $c) {
			return new DetectStaleProjectsJob(
				$c->get(ITimeFactory::class),
				$c->get(ProjectDeckActivityService::class),
			);
		});

		$context->registerService(ReconcileProjectQuotasJob::class, function (ContainerInterface $c) {
			return new ReconcileProjectQuotasJob(
				$c->get(ITimeFactory::class),
				$c->get(ProjectQuotaService::class),
			);
		});

		$context->registerService(ReconcileProjectAdministratorAccessJob::class, function (ContainerInterface $c) {
			return new ReconcileProjectAdministratorAccessJob(
				$c->get(ITimeFactory::class),
				$c->get(ProjectAdministratorAccessService::class),
			);
		});

		$context->registerService(ReconcileChangedProjectQuotasJob::class, function (ContainerInterface $c) {
			return new ReconcileChangedProjectQuotasJob(
				$c->get(ITimeFactory::class),
				$c->get(ProjectQuotaService::class),
			);
		});

		$context->registerService(SendProjectDigestJob::class, function (ContainerInterface $c) {
			return new SendProjectDigestJob(
				$c->get(ITimeFactory::class),
				$c->get(ProjectDigestService::class),
			);
		});

		$context->registerService(ProjectRetentionService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(BoardMapper::class);
			$groupfoldersEnabled = $appManager->isEnabledForAnyone('groupfolders') && class_exists(FolderManager::class);

			return new ProjectRetentionService(
				$c->get(ProjectMapper::class),
				$c->get(ProjectNoteMapper::class),
				$c->get(TimelineItemMapper::class),
				$c->get(PrivateFolderLinkMapper::class),
				$c->get(ProjectActivityEventMapper::class),
				$c->get(ProjectDigestCursorMapper::class),
				$c->get(ProjectMemberRoleMapper::class),
				$deckEnabled ? $c->get(BoardMapper::class) : null,
				$groupfoldersEnabled ? $c->get(FolderManager::class) : null,
				$groupfoldersEnabled ? $c->get(FolderStorageManager::class) : null,
				$c->get(IRootFolder::class),
				$c->get(IGroupManager::class),
				$c->get(IDBConnection::class),
				$c->get(LoggerInterface::class),
				$c->get(ProjectDirectChatMapper::class),
				$c->get(ProjectTalkIntegrationService::class),
			);
		});

		$context->registerService(PurgeArchivedProjectsJob::class, function (ContainerInterface $c) {
			return new PurgeArchivedProjectsJob(
				$c->get(ITimeFactory::class),
				$c->get(ProjectRetentionService::class),
			);
		});

		$context->registerService(ProcessPendingFileProcessingJob::class, function (ContainerInterface $c) {
			return new ProcessPendingFileProcessingJob(
				$c->get(ITimeFactory::class),
				$c->get(FileProcessingPipelineService::class),
			);
		});

		$context->registerService(ProjectDownloadService::class, function (ContainerInterface $c) {
			$appManager = $c->get(IAppManager::class);
			$deckEnabled = $appManager->isEnabledForAnyone('deck') && class_exists(StackMapper::class);

			return new ProjectDownloadService(
				$c->get(ProjectNoteMapper::class),
				$c->get(TimelineItemMapper::class),
				$c->get(ProjectActivityEventMapper::class),
				$deckEnabled ? $c->get(StackMapper::class) : null,
				$deckEnabled ? $c->get(CardMapper::class) : null,
				$c->get(IRootFolder::class),
				$c->get(IUserManager::class),
				$c->get(LoggerInterface::class),
				$c->get(IL10NFactory::class),
			);
		});

		$context->registerService(GenerateProjectExportJob::class, function (ContainerInterface $c) {
			return new GenerateProjectExportJob(
				$c->get(ITimeFactory::class),
				$c->get(ProjectMapper::class),
				$c->get(ProjectDownloadService::class),
				$c->get(ProjectNotificationService::class),
				$c->get(IUserManager::class),
				$c->get(LoggerInterface::class),
			);
		});

		$context->registerService(PurgeOldExportsJob::class, function (ContainerInterface $c) {
			return new PurgeOldExportsJob(
				$c->get(ITimeFactory::class),
				$c->get(ProjectDownloadService::class),
				$c->get(IUserManager::class),
				$c->get(LoggerInterface::class),
			);
		});

	}

	public function boot(IBootContext $context): void {
		$context->injectFn(function (IJobList $jobList): void {
			if (!$jobList->has(SyncAgendaActivityJob::class, null)) {
				$jobList->add(SyncAgendaActivityJob::class);
			}
			if (!$jobList->has(DetectStaleProjectsJob::class, null)) {
				$jobList->add(DetectStaleProjectsJob::class);
			}
			if (!$jobList->has(SendProjectDigestJob::class, null)) {
				$jobList->add(SendProjectDigestJob::class);
			}
			if (!$jobList->has(PurgeArchivedProjectsJob::class, null)) {
				$jobList->add(PurgeArchivedProjectsJob::class);
			}
			if (!$jobList->has(ProcessPendingFileProcessingJob::class, null)) {
				$jobList->add(ProcessPendingFileProcessingJob::class);
			}
			if (!$jobList->has(PurgeOldExportsJob::class, null)) {
				$jobList->add(PurgeOldExportsJob::class);
			}
			if (!$jobList->has(ReconcileProjectQuotasJob::class, null)) {
				$jobList->add(ReconcileProjectQuotasJob::class);
			}
			if (!$jobList->has(ReconcileProjectAdministratorAccessJob::class, null)) {
				$jobList->add(ReconcileProjectAdministratorAccessJob::class);
			}
		});
	}
}
