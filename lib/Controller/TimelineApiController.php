<?php

namespace OCA\ProjectCreatorAIO\Controller;

use DateTime;
use OCA\Deck\NoPermissionException;
use OCA\ProjectCreatorAIO\Db\Project;
use OCA\ProjectCreatorAIO\Db\ProjectMapper;
use OCA\ProjectCreatorAIO\Db\TimelineItemMapper;
use OCA\ProjectCreatorAIO\Service\DeckCardScheduleService;
use OCA\ProjectCreatorAIO\Service\ProjectAccessService;
use OCA\ProjectCreatorAIO\Service\ProjectActivityService;
use OCA\ProjectCreatorAIO\Service\TimelineDates;
use OCA\ProjectCreatorAIO\Service\TimelineImpactService;
use OCA\ProjectCreatorAIO\Service\TimelinePhaseService;
use OCA\ProjectCreatorAIO\Service\TimelinePlanningService;
use OCA\ProjectCreatorAIO\Service\TimelineScenarioApplyService;
use OCA\ProjectCreatorAIO\Service\TimelineScenarioConflictException;
use OCA\ProjectCreatorAIO\Service\TimelineScenarioLibraryService;
use OCA\ProjectCreatorAIO\Service\TimelineScenarioService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\IRequest;
use OCP\IUserSession;
use OCA\ProjectCreatorAIO\Service\DefaultLanguageL10n;
use OCP\IL10N;

class TimelineApiController extends Controller
{
	private IL10N $l;

	private DefaultLanguageL10n $contentL10n;

	public function __construct(
		string $appName,
		IRequest $request,
		private TimelineItemMapper $mapper,
		private ProjectMapper $projectMapper,
		private IUserSession $userSession,
		private ProjectActivityService $projectActivityService,
		private TimelinePlanningService $planningService,
		private TimelinePhaseService $phaseService,
		private TimelineImpactService $impactService,
		private DeckCardScheduleService $deckCardScheduleService,
		private TimelineScenarioService $scenarioService,
		private TimelineScenarioApplyService $scenarioApplyService,
		private TimelineScenarioLibraryService $scenarioLibrary,
		private ProjectAccessService $access,
		?IL10N $l = null,
		?DefaultLanguageL10n $contentL10n = null,
	) {
		parent::__construct($appName, $request);
		$this->l = $l ?? DefaultLanguageL10n::userL10n();
		$this->contentL10n = $contentL10n ?? DefaultLanguageL10n::instance();
	}

    #[NoAdminRequired]
    public function index(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

            $this->syncSystemTimelineItems($project);

            $items = $this->mapper->findByProject($projectId);
            return new JSONResponse($items);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function summary(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

			$hierarchy = $this->phaseService->getProjectPhaseHierarchy($project);
			$this->deckCardScheduleService->syncCalculatedSchedules($project, $hierarchy['phases']);
			$summary = $this->planningService->buildSummary($project, $hierarchy['phases']);
            $summary['phases'] = $hierarchy['phases'];
            $summary['dependencies'] = $hierarchy['dependencies'];
            $summary['delayAnalysis'] = $this->impactService->analyzeProjectDelays($project, $hierarchy['phases']);

            return new JSONResponse($summary);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function phases(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

			$hierarchy = $this->phaseService->getProjectPhaseHierarchy($project);
			$this->deckCardScheduleService->syncCalculatedSchedules($project, $hierarchy['phases']);
			return new JSONResponse($hierarchy);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function delays(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

            return new JSONResponse($this->impactService->analyzeProjectDelays($project));
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function scenario(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

            return new JSONResponse($this->scenarioService->simulate($project, $this->scenarioChanges()));
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function scenarioSuggestions(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

            return new JSONResponse($this->scenarioService->suggestFixes($project, $this->scenarioChanges()));
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function applyScenario(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanManageTimelineProject($project);

            $expected = $this->request->getParam('expectedDeckCardUpdates');
            if ($expected !== null && !is_array($expected)) {
                throw new \InvalidArgumentException($this->l->t('Expected Deck card updates must be a list'));
            }

            $result = $this->scenarioApplyService->apply($project, $this->scenarioChanges(), $expected, $this->userSession->getUser());
            if ($result['planningChanged']) {
                $this->syncSystemTimelineItems($project);
            }
            $result['summary'] = $this->planningService->buildSummary($project);

            return new JSONResponse($result);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function savedScenarios(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

            return new JSONResponse($this->scenarioLibrary->list($project, $this->userSession->getUser()));
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function saveScenario(int $projectId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

            $saved = $this->scenarioLibrary->save($project, $this->requireUser(), $this->request->getParam('name'), $this->scenarioChanges());
            $this->projectActivityService->recordScenario($project, $this->requireUser(), ProjectActivityService::EVENT_SCENARIO_SAVED, self::scenarioName($saved));

            return new JSONResponse($saved, Http::STATUS_CREATED);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function updateSavedScenario(int $projectId, int $scenarioId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

            $changes = $this->request->getParam('changes');
            if ($changes !== null && !is_array($changes)) {
                throw new \InvalidArgumentException($this->l->t('Scenario changes must be a list'));
            }

            $updated = $this->scenarioLibrary->update($project, $this->requireUser(), $scenarioId, $this->request->getParam('name'), $changes);
            $this->projectActivityService->recordScenario($project, $this->requireUser(), ProjectActivityService::EVENT_SCENARIO_UPDATED, self::scenarioName($updated));

            return new JSONResponse($updated);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function deleteSavedScenario(int $projectId, int $scenarioId): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanAccessProject($project);

            $name = $this->scenarioLibrary->delete($project, $this->requireUser(), $scenarioId);
            $this->projectActivityService->recordScenario($project, $this->requireUser(), ProjectActivityService::EVENT_SCENARIO_DELETED, $name);
            return new JSONResponse(['deleted' => true]);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    private static function scenarioName(mixed $scenario): string
    {
        if (is_object($scenario) && method_exists($scenario, 'jsonSerialize')) {
            $scenario = $scenario->jsonSerialize();
        }
        return is_array($scenario) ? trim((string)($scenario['name'] ?? '')) : '';
    }

    private function requireUser(): \OCP\IUser
    {
        $user = $this->userSession->getUser();
        if ($user === null) {
            throw new OCSForbiddenException($this->l->t('Not logged in'));
        }
        return $user;
    }

    /** @return array<int, mixed> */
    private function scenarioChanges(): array
    {
        $changes = $this->request->getParam('changes', []);
        if (!is_array($changes)) {
            throw new \InvalidArgumentException($this->l->t('Scenario changes must be a list'));
        }
        return $changes;
    }

    #[NoAdminRequired]
    public function updatePlanning(int $projectId, ?string $desiredStartDate = null, ?int $requiredPreparationWeeks = null, ?string $actualStartDate = null): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanManageTimelineProject($project);
            $before = $this->planningValues($project);

            $params = $this->request->getParams();
            if (array_key_exists('desired_start_date', $params)) {
                $desiredStartDate = (string) $params['desired_start_date'];
            } elseif (array_key_exists('desiredStartDate', $params)) {
                $desiredStartDate = (string) $params['desiredStartDate'];
            }

            if (array_key_exists('actual_start_date', $params)) {
                $actualStartDate = (string) $params['actual_start_date'];
            } elseif (array_key_exists('actualStartDate', $params)) {
                $actualStartDate = (string) $params['actualStartDate'];
            }

            if (array_key_exists('required_preparation_weeks', $params)) {
                $requiredPreparationWeeks = (int) $params['required_preparation_weeks'];
            } elseif (array_key_exists('requiredPreparationWeeks', $params)) {
                $requiredPreparationWeeks = (int) $params['requiredPreparationWeeks'];
            }

            if (array_key_exists('execution_weeks', $params)) {
                $value = $params['execution_weeks'];
                if ($value === null || $value === '') {
                    $project->setExecutionWeeks(null);
                } elseif (is_numeric($value) && (int) $value == $value && (int) $value >= 0 && (int) $value <= 520) {
                    $project->setExecutionWeeks((int) $value);
                } else {
                    throw new \InvalidArgumentException($this->l->t('Execution weeks must be a whole number between 0 and 520'));
                }
            }

            if ($requiredPreparationWeeks !== null) {
                if ($requiredPreparationWeeks < 0 || $requiredPreparationWeeks > 520) {
                    throw new \InvalidArgumentException($this->l->t('Preparation weeks must be a whole number between 0 and 520'));
                }
                $project->setRequiredPreparationWeeks($requiredPreparationWeeks);
            }

            $changed = [];
            if (array_key_exists('actual_handover_date', $params)) {
                $project->setActualHandoverDate(TimelineDates::parse($params['actual_handover_date'], TimelineDates::HANDOVER, $this->l));
                $changed[] = TimelineDates::HANDOVER;
            }

            if (array_key_exists('actual_end_date', $params)) {
                $project->setActualEndDate(TimelineDates::parse($params['actual_end_date'], TimelineDates::ACTUAL_END, $this->l));
                $changed[] = TimelineDates::ACTUAL_END;
            }

            if ($desiredStartDate !== null) {
                $project->setDesiredStartDate(TimelineDates::parse($desiredStartDate, TimelineDates::DESIRED_START, $this->l));
                $changed[] = TimelineDates::DESIRED_START;
            }

            if ($actualStartDate !== null) {
                $project->setActualStartDate(TimelineDates::parse($actualStartDate, TimelineDates::ACTUAL_START, $this->l));
                $changed[] = TimelineDates::ACTUAL_START;
            }

            // The desired start can't be planned before the work can start.
            $minimumStart = in_array(TimelineDates::DESIRED_START, $changed, true)
                ? $this->planningService->buildSummary($project)['minimumStartDate'] ?? null
                : null;
            TimelineDates::assertInOrder($project, $changed, $this->l, $minimumStart);

            $this->projectMapper->updateProjectDetails($project);
            $this->syncSystemTimelineItems($project);
            $this->projectActivityService->recordPlanningUpdated(
                $project,
                $this->userSession->getUser(),
                self::planningChanges($before, $this->planningValues($project)),
            );

            return new JSONResponse($this->planningService->buildSummary($project));
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

	#[NoAdminRequired]
	public function updateCardSchedule(int $projectId, int $cardId, string $startDate, string $endDate): JSONResponse
	{
		try {
			$project = $this->requireProject($projectId);
			$this->assertCanManageTimelineProject($project);

			$start = TimelineDates::parse($startDate, $this->l->t('start date'), $this->l) ?? throw new \InvalidArgumentException($this->l->t('Missing start date'));
			$end = TimelineDates::parse($endDate, $this->l->t('end date'), $this->l) ?? throw new \InvalidArgumentException($this->l->t('Missing end date'));
			if ($end < $start) {
				throw new \InvalidArgumentException($this->l->t('End date cannot be before start date'));
			}
			$durationDays = (int)$start->diff($end)->days + 1;
			$this->deckCardScheduleService->assertCardCanBeRescheduled($project, $cardId);
			$current = $this->phaseService->getProjectPhaseHierarchy($project);
			try {
				$previousTask = $this->findDeckTask($current['phases'] ?? [], $cardId);
			} catch (\InvalidArgumentException) {
				$previousTask = [];
			}
			$target = $this->phaseService->getProjectPhaseHierarchy($project, [
				'taskOverrides' => [
					(string)$cardId => [
						'startDate' => $start->format('Y-m-d'),
						'durationDays' => $durationDays,
					],
				],
			]);
			$updatedCards = $this->deckCardScheduleService->syncCalculatedSchedules($project, $target['phases']);
			$targetTask = $this->findDeckTask($target['phases'], $cardId);
			$this->projectActivityService->recordTaskRescheduled(
				$project,
				$this->userSession->getUser(),
				$cardId,
				(string)($targetTask['label'] ?? $previousTask['label'] ?? ''),
				isset($previousTask['startDate']) ? (string)$previousTask['startDate'] : null,
				isset($previousTask['endDate']) ? (string)$previousTask['endDate'] : null,
				(string)$targetTask['startDate'],
				(string)$targetTask['endDate'],
			);

			return new JSONResponse([
				'id' => $cardId,
				'startDate' => $targetTask['startDate'],
				'endDate' => $targetTask['endDate'],
				'adjusted' => $targetTask['startDate'] !== $start->format('Y-m-d') || $targetTask['endDate'] !== $end->format('Y-m-d'),
				'updatedCards' => $updatedCards,
			]);
		} catch (\Throwable $e) {
			return $this->errorResponse($e);
		}
	}

	/**
	 * The planning fields a save can change, as the activity entry names them.
	 *
	 * @return array<string, string|int|null>
	 */
	private function planningValues(Project $project): array
	{
		$day = static fn (?\DateTimeInterface $date): ?string => $date?->format('Y-m-d');
		return [
			'desiredStartDate' => $day($project->getDesiredStartDate()),
			'actualStartDate' => $day($project->getActualStartDate()),
			'actualHandoverDate' => $day($project->getActualHandoverDate()),
			'actualEndDate' => $day($project->getActualEndDate()),
			'requiredPreparationWeeks' => $project->getRequiredPreparationWeeks(),
			'executionWeeks' => $project->getExecutionWeeks(),
		];
	}

	/**
	 * @param array<string, string|int|null> $before
	 * @param array<string, string|int|null> $after
	 * @return list<array{field: string, from: string|int|null, to: string|int|null}>
	 */
	public static function planningChanges(array $before, array $after): array
	{
		$changes = [];
		foreach ($after as $field => $value) {
			$previous = $before[$field] ?? null;
			if ($previous !== $value) {
				$changes[] = ['field' => $field, 'from' => $previous, 'to' => $value];
			}
		}
		return $changes;
	}

	/** @param array<int, array<string, mixed>> $phases */
	private function findDeckTask(array $phases, int $cardId): array
	{
		foreach ($phases as $phase) {
			foreach ($phase['tasks'] ?? [] as $task) {
				if ((int)($task['deckCardId'] ?? 0) === $cardId) {
					return $task;
				}
			}
		}
		throw new \InvalidArgumentException($this->l->t('Deck card is not part of this timeline'));
	}

	#[NoAdminRequired]
	public function create(
		int $projectId,
		string $label,
        ?string $startDate = null,
        ?string $endDate = null,
        string $color = '#3b82f6',
        string $itemType = 'phase',
    ): JSONResponse {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanManageTimelineProject($project);

            // Ensure derived/system items exist so order indices don't collide.
            $this->syncSystemTimelineItems($project);

            $label = trim($label);
            if ($label === '') {
                return new JSONResponse(['error' => $this->l->t('Missing label')], Http::STATUS_BAD_REQUEST);
            }

            $startDate = $this->normalizeDateParamToNull($startDate, $this->l->t('start date'));
            $endDate = $this->normalizeDateParamToNull($endDate, $this->l->t('end date'));

            $itemType = strtolower(trim((string) $itemType));
            if ($itemType === '') {
                $itemType = 'phase';
            }
            if (!in_array($itemType, ['phase', 'milestone'], true)) {
                return new JSONResponse(['error' => $this->l->t('Invalid item type')], Http::STATUS_BAD_REQUEST);
            }

            if ($startDate === null) {
                return new JSONResponse(['error' => $this->l->t('Missing start date')], Http::STATUS_BAD_REQUEST);
            }

            if ($itemType === 'milestone') {
                $endDate = $startDate;
            }

            if ($endDate !== null) {
                $start = new DateTime($startDate);
                $end = new DateTime($endDate);
                if ($end < $start) {
                    return new JSONResponse(['error' => $this->l->t('End date cannot be before start date')], Http::STATUS_BAD_REQUEST);
                }
            }

            $item = $this->mapper->createItem(
                $projectId,
                $label,
                $startDate,
                $endDate,
                $color,
                $this->mapper->getNextOrderIndex($projectId),
                null,
                $itemType,
            );

            $this->projectActivityService->recordTimelineItemCreated($project, $item, $this->userSession->getUser());

            return new JSONResponse($item, Http::STATUS_CREATED);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function update(
        int $projectId,
        int $id,
        ?string $label = null,
        ?string $startDate = null,
        ?string $endDate = null,
        ?string $color = null,
        ?string $itemType = null,
        ?int $orderIndex = null,
    ): JSONResponse {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanManageTimelineProject($project);

            $item = $this->mapper->find($id);
            if ($item === null) {
                return new JSONResponse(['error' => $this->l->t('Timeline item not found')], Http::STATUS_NOT_FOUND);
            }

            if ($item->getProjectId() !== $projectId) {
                return new JSONResponse(['error' => $this->l->t('Item does not belong to this project')], Http::STATUS_FORBIDDEN);
            }

            $isSystemItem = (string) ($item->getSystemKey() ?? '') !== '';

            if (!$isSystemItem && $label !== null) {
                $nextLabel = trim($label);
                if ($nextLabel === '') {
                    return new JSONResponse(['error' => $this->l->t('Missing label')], Http::STATUS_BAD_REQUEST);
                }
                $item->setLabel($nextLabel);
            }

            $clearStart = $startDate !== null && trim($startDate) === '';
            $clearEnd = $endDate !== null && trim($endDate) === '';

            $startDate = $this->normalizeDateParamToNull($startDate, $this->l->t('start date'));
            $endDate = $this->normalizeDateParamToNull($endDate, $this->l->t('end date'));

            if ($startDate !== null) {
                $item->setStartDate(new DateTime($startDate));
            } elseif ($clearStart) {
                $item->setStartDate(null);
            }

            if ($endDate !== null) {
                $item->setEndDate(new DateTime($endDate));
            } elseif ($clearEnd) {
                $item->setEndDate(null);
            }
            if ($color !== null) {
                $item->setColor($color);
            }

            if (!$isSystemItem && $itemType !== null) {
                $nextType = strtolower(trim((string) $itemType));
                if ($nextType === '') {
                    $nextType = 'phase';
                }
                if (!in_array($nextType, ['phase', 'milestone'], true)) {
                    return new JSONResponse(['error' => $this->l->t('Invalid item type')], Http::STATUS_BAD_REQUEST);
                }
                $item->setItemType($nextType);
            }

            if (!$isSystemItem && $orderIndex !== null) {
                $item->setOrderIndex($orderIndex);
            }

            $effectiveType = strtolower(trim((string) ($item->getItemType() ?? 'phase')));
            if ($effectiveType === 'milestone') {
                $start = $item->getStartDate();
                if ($start instanceof DateTime) {
                    $item->setEndDate(clone $start);
                }
            }

            $start = $item->getStartDate();
            $end = $item->getEndDate();
            if ($start instanceof DateTime && $end instanceof DateTime && $end < $start) {
                return new JSONResponse(['error' => $this->l->t('End date cannot be before start date')], Http::STATUS_BAD_REQUEST);
            }

            $updatedItem = $this->mapper->updateItem($item);
            $this->projectActivityService->recordTimelineItemUpdated($project, $updatedItem, $this->userSession->getUser());

            return new JSONResponse($updatedItem);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /** A YYYY-MM-DD day, or null when empty. */
    private function normalizeDateParamToNull(?string $value, string $label): ?string
    {
        return TimelineDates::parse($value, $label, $this->l)?->format('Y-m-d');
    }

    /**
     * Batch reorder timeline items to avoid N API calls on drag-and-drop.
     */
    #[NoAdminRequired]
    public function reorder(int $projectId, array $ids = []): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanManageTimelineProject($project);

            if ($ids === []) {
                return new JSONResponse(['error' => $this->l->t('Missing ids')], Http::STATUS_BAD_REQUEST);
            }

            $items = $this->mapper->reorderItems($projectId, $ids);
            $this->projectActivityService->recordTimelineReordered($project, count($items), $this->userSession->getUser());
            return new JSONResponse($items);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

	private function syncSystemTimelineItems(Project $project): void
	{
		try {
			$summary = $this->planningService->buildSummary($project);
			$deckDateBounds = $this->planningService->getDeckDateBounds($project);
			$projectId = (int) $project->getId();

			$requestDate = trim((string) ($summary['requestDate'] ?? ''));
			$process = $summary['processCompleted'] ?? [];
			$processStatus = trim((string) ($process['status'] ?? ''));
			$processDate = trim((string) ($process['date'] ?? ''));
			$earliest = trim((string) ($summary['earliestExecutionDate'] ?? ''));

			if ($requestDate !== '') {
				// Stored timeline items are shared by the project: labels in the server default language.
				$this->upsertSystemItem(
					$projectId,
					'request_date',
					$this->contentL10n->get()->t('Request Date'),
					$requestDate,
					$requestDate,
					'#0f172a',
					'milestone',
					0,
				);
			}

			if ($requestDate !== '') {
				$isComplete = $processStatus === 'complete' && $processDate !== '';
				$this->upsertSystemItem(
					$projectId,
					'process_completed',
					$this->contentL10n->get()->t('Process Completed'),
					$requestDate,
					$isComplete ? $processDate : null,
					$isComplete ? '#10b981' : '#f59e0b',
					'phase',
					1,
				);
			}

			if ($processStatus === 'complete' && $processDate !== '' && $earliest !== '') {
				$this->upsertSystemItem(
					$projectId,
					'prep_time',
					$this->contentL10n->get()->t('Prep Time'),
					$processDate,
					$earliest,
					'#3b82f6',
					'phase',
					2,
				);
			} else {
				$this->mapper->deleteByProjectAndSystemKey($projectId, 'prep_time');
			}

			if ($deckDateBounds !== null) {
				$this->upsertSystemItem(
					$projectId,
					'deck_schedule',
					$this->contentL10n->get()->t('Project Timeline'),
					$deckDateBounds['startDate'],
					$deckDateBounds['endDate'],
					'#8b5cf6',
					'phase',
					3,
				);
			} else {
				$this->mapper->deleteByProjectAndSystemKey($projectId, 'deck_schedule');
			}
		} catch (\Throwable $e) {
			// Non-blocking: timeline should still load even if derived system items fail.
		}
	}

	private function upsertSystemItem(
		int $projectId,
		string $systemKey,
		string $label,
		?string $startDate,
		?string $endDate,
		string $color,
		string $itemType,
		int $defaultOrderIndex,
	): void {
		$existing = $this->mapper->findByProjectAndSystemKey($projectId, $systemKey);
		if ($existing === null) {
			$this->mapper->createItem(
				$projectId,
				$label,
				$startDate,
				$endDate,
				$color,
				$defaultOrderIndex,
				$systemKey,
				$itemType,
			);
			return;
		}

		$existing->setLabel($label);
		$existing->setItemType($itemType);
		if ($startDate !== null) {
			$existing->setStartDate(new DateTime($startDate));
		} else {
			$existing->setStartDate(null);
		}
		if ($endDate !== null) {
			$existing->setEndDate(new DateTime($endDate));
		} else {
			$existing->setEndDate(null);
		}
		$existing->setColor($color);
		$this->mapper->updateItem($existing);
	}

    #[NoAdminRequired]
    public function destroy(int $projectId, int $id): JSONResponse
    {
        try {
            $project = $this->requireProject($projectId);
            $this->assertCanManageTimelineProject($project);

            $item = $this->mapper->find($id);
            if ($item === null) {
                return new JSONResponse(['error' => $this->l->t('Timeline item not found')], Http::STATUS_NOT_FOUND);
            }

            if ($item->getProjectId() !== $projectId) {
                return new JSONResponse(['error' => $this->l->t('Item does not belong to this project')], Http::STATUS_FORBIDDEN);
            }

            if ((string) ($item->getSystemKey() ?? '') !== '') {
                return new JSONResponse(['error' => $this->l->t('System timeline items cannot be deleted')], Http::STATUS_FORBIDDEN);
            }

            $this->mapper->delete($item);
            $this->projectActivityService->recordTimelineItemDeleted($project, $item, $this->userSession->getUser());
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    private function requireProject(int $projectId): Project
    {
        $project = $this->projectMapper->find($projectId);
        if ($project === null) {
            throw new OCSNotFoundException($this->l->t('Project not found'));
        }

        return $project;
    }

    private function assertCanAccessProject(Project $project): void
    {
        $currentUser = $this->userSession->getUser();
        if ($currentUser === null) {
            throw new OCSForbiddenException($this->l->t('Authentication required'));
        }

        $this->access->assertCanView($currentUser->getUID(), $project);
    }

    private function assertCanManageTimelineProject(Project $project): void
    {
        $this->assertCanAccessProject($project);
    }

    private function errorResponse(\Throwable $e): JSONResponse
    {
        if ($e instanceof OCSForbiddenException || $e instanceof NoPermissionException) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
        }

        if ($e instanceof OCSNotFoundException) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
        }

		if ($e instanceof TimelineScenarioConflictException) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_CONFLICT);
		}

		if ($e instanceof \InvalidArgumentException) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

        return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
    }
}
