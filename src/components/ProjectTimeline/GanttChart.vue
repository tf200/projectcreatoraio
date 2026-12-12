<template>
	<div class="timeline-v2">
		<!-- KPI Metric Header Bar (Step 1) -->
		<TimelineKpiBar
			v-if="kpisData"
			:kpis="kpisData"
			:can-edit="isAdmin && !whatIf.active"
			:can-hand-over="canHandOver && !whatIf.active"
			:saving="savingDesiredDate"
			:refusal="dateRefusal"
			:timeline-order="keyDatesTimeline"
			:foldable="keyDatesTimeline"
			@save-desired-date="onSaveDesiredDate"
			@save-actual-date="onSaveActualDate"
			@save-handover-date="onSaveHandoverDate"
			@open-handover="handingOver = true"
			@save-end-date="onSaveEndDate"
			@save-prep-weeks="onSavePrepWeeks"
			@save-execution-weeks="onSaveExecutionWeeks" />

		<header class="timeline-v2__header">
			<div class="timeline-v2__title-group">
				<div class="title-with-badge">
					<h3 class="timeline-v2__title">
						{{ t('Project Timeline') }}
					</h3>
					<span v-if="hasActiveDelays" class="delay-warning-badge" :title="t('Schedule slippage detected')">
						<AlertCircle :size="14" />
						{{ t('Delays Detected') }}
					</span>
				</div>
				<p class="timeline-v2__subtitle">
					{{ t('Plan and track phases, deck card dependencies, and milestones') }}
				</p>
			</div>

			<div class="timeline-v2__controls">
				<div class="control-group">
					<NcButton type="tertiary" :aria-label="t('Previous')" @click="navigatePrev">
						<template #icon>
							<ChevronLeft :size="20" />
						</template>
					</NcButton>
					<NcButton type="tertiary" class="today-btn" @click="navigateToday">
						{{ t('Today') }}
					</NcButton>
					<NcButton type="tertiary" :aria-label="t('Next')" @click="navigateNext">
						<template #icon>
							<ChevronRight :size="20" />
						</template>
					</NcButton>
				</div>

				<div class="control-group">
					<NcButton type="tertiary" :title="t('Zoom out')" :disabled="!canZoomOut" @click="zoomOut">
						<template #icon>
							<MagnifyMinusOutline :size="18" />
						</template>
					</NcButton>
					<span class="zoom-indicator" :title="t('Zoom level')">{{ t('{n}%', { n: zoomPercent }) }}</span>
					<NcButton type="tertiary" :title="t('Zoom in')" :disabled="!canZoomIn" @click="zoomIn">
						<template #icon>
							<MagnifyPlusOutline :size="18" />
						</template>
					</NcButton>
				</div>

				<NcButton
					v-if="!whatIf.active"
					type="secondary"
					class="whatif-btn"
					:title="t('Try delays and fixes on a copy of the plan')"
					@click="startWhatIf()">
					<template #icon>
						<FlaskOutline :size="18" />
					</template>
					{{ t('What-If Mode') }}
				</NcButton>

				<NcButton v-if="isAdmin && !whatIf.active" type="primary" @click="openAddModal">
					<template #icon>
						<Plus :size="18" />
					</template>
					{{ t('Add Item') }}
				</NcButton>
			</div>
		</header>

		<div class="timeline-v2__container">
			<div v-if="loading" class="timeline-v2__loading">
				<NcLoadingIcon :size="32" />
				<p>{{ t('Syncing timeline data...') }}</p>
			</div>

			<div v-else-if="!hasTimelineContent" class="timeline-v2__empty">
				<ChartGantt :size="48" class="empty-icon" />
				<h4>{{ t('No timeline items defined') }}</h4>
				<p>{{ t('Start by adding phases and milestones to visualize the timeline.') }}</p>
				<NcButton v-if="isAdmin" type="primary" @click="openAddModal">
					{{ t('Create first item') }}
				</NcButton>
			</div>

			<div v-else class="timeline-v2__workspace">
				<!-- The grid is its own scroll box, so the date header and side columns stay pinned -->
				<div
					ref="scrollEl"
					class="gantt-v2"
					:class="{ 'gantt-v2--admin': isAdmin, 'gantt-v2--simulating': whatIf.active }">
					<!-- Column 1: Sidebar (WBS Hierarchy) -->
					<div ref="sidebarEl" class="gantt-v2__sidebar">
						<div class="gantt-v2__header-cell" :style="{ height: timelineHeaderHeight + 'px' }">
							{{ t('Timeline details') }}
						</div>

						<!-- Row 1: System Planning (Calculated) -->
						<div v-if="systemPlanningData" class="phase-row phase-row--system-planning" :title="t('System Planning (calculated)')">
							<div class="sp-sidebar-badge">1</div>
							<div class="sp-sidebar-icon">
								<Cog :size="16" />
							</div>
							<div class="phase-row__content">
								<div class="phase-row__top">
									<span class="phase-row__name">{{ t('System Planning') }}</span>
									<span class="phase-row__duration">{{ systemPlanningDurationBadge }}</span>
								</div>
								<div class="phase-row__dates">{{ systemPlanningDatesText }}</div>
							</div>
						</div>

						<!-- Visible Hierarchical Rows -->
						<div
							v-for="row in visibleRows"
							:key="'sidebar-' + row.id"
							class="phase-row"
							:class="{
								'phase-row--phase-header': row.type === 'phase',
								'phase-row--task-child': row.type === 'task',
								'phase-row--custom-item': row.type === 'item',
							}"
							:style="{ height: row.height + 'px', borderLeftColor: row.type === 'phase' ? row.phase.color : undefined }"
							@click="row.type === 'phase' ? togglePhase(row.phase.category || row.phase.id) : null">
							<!-- Phase Header Row -->
							<template v-if="row.type === 'phase'">
								<button
									class="phase-toggle-btn"
									:aria-label="row.isExpanded ? t('Collapse phase') : t('Expand phase')"
									@click.stop="togglePhase(row.phase.category || row.phase.id)">
									<ChevronDown v-if="row.isExpanded" :size="16" />
									<ChevronRight v-else :size="16" />
								</button>
								<div class="phase-order-badge" :style="{ backgroundColor: row.phase.color }">
									{{ row.phase.order }}
								</div>
								<div class="phase-row__content">
									<div class="phase-row__top">
										<span class="phase-row__name" :title="row.phase.name">{{ row.phase.name }}</span>
										<span v-if="hasPhaseSchedule(row.phase)" class="phase-row__duration">{{ formatPhaseDuration(row.phase) }}</span>
									</div>
									<div v-if="hasPhaseSchedule(row.phase)" class="phase-row__dates">
										{{ formatDate(row.phase.startDate) }} – {{ formatDate(row.phase.endDate) }}
									</div>
									<div v-else class="phase-row__dates">
										{{ t('No tasks scheduled') }}
									</div>
								</div>
							</template>

							<!-- Task Child Row -->
							<template v-else-if="row.type === 'task'">
								<div class="task-tree-indicator">
									<div class="tree-line-v" />
									<div class="tree-line-h" />
								</div>
								<div v-if="row.task.deckCardId" class="task-deck-icon" :title="t('Deck Card')">
									<CardsVariant :size="14" />
								</div>
								<div class="phase-row__content">
									<div class="phase-row__top">
										<span
											class="task-name"
											:class="{
												'task-name--done': row.task.isDone,
												'task-name--delayed': row.task.isDelayed,
											}"
											:title="row.task.label">
											{{ row.task.label }}
										</span>
										<span
											v-if="whatIf.active && row.task.whatIf && row.task.whatIf.endShiftDays"
											class="task-shift-tag"
											:class="row.task.whatIf.endShiftDays > 0 ? 'task-shift-tag--later' : 'task-shift-tag--earlier'"
											:title="row.task.whatIf.endShiftDays > 0 ? t('Ends {duration} later than in the live plan', { duration: formatDays(row.task.whatIf.endShiftDays) }) : t('Ends {duration} earlier than in the live plan', { duration: formatDays(row.task.whatIf.endShiftDays) })">
											{{ formatShiftBadge(row.task.whatIf.endShiftDays) }}
										</span>
										<span v-else-if="!whatIf.active && row.task.delayDays > 0" class="task-delay-tag">
											+{{ formatDelayBadge(row.task.delayDays) }}
										</span>
										<span v-else class="phase-row__duration">{{ t('{n}d', { n: row.task.durationDays }) }}</span>
									</div>
									<div class="phase-row__dates">
										{{ formatDate(row.task.startDate) }} – {{ formatDate(row.task.endDate) }}
									</div>
								</div>
							</template>

							<!-- Custom User Item -->
							<template v-else>
								<div v-if="isAdmin" class="drag-handle" :title="t('Custom timeline item')">
									<DragVariant :size="16" />
								</div>
								<div class="phase-row__content">
									<div class="phase-row__top">
										<span class="phase-row__name">{{ row.item.label }}</span>
										<span class="phase-row__duration">{{ formatItemBadge(row.item) }}</span>
									</div>
									<div class="phase-row__dates">{{ formatItemDates(row.item) }}</div>
								</div>
							</template>
						</div>
					</div>

					<!-- Column 2: Timeline Canvas (Bars, Connectors & Grid) -->
					<div
						ref="mainEl"
						class="gantt-v2__main"
						:class="{ 'gantt-v2__main--dragging': isDragging }"
						@pointerdown="onPointerDown"
						@pointermove="onPointerMove"
						@pointerup="onPointerUp"
						@pointercancel="onPointerUp"
						@pointerleave="onPointerLeave">
						<div ref="timelineEl" class="gantt-v2__timeline" :style="{ width: totalTimelineWidth + 'px' }">
							<TimelineHoverGuide
								ref="hoverGuide"
								:timeline-start="timelineRange.start"
								:day-width="dayWidth"
								:total-days="totalDays"
								:header-height="timelineHeaderHeight" />

							<!-- Timeline Header -->
							<div class="gantt-v2__timeline-header" :style="{ height: timelineHeaderHeight + 'px' }">
								<div v-if="spanMultipleYears" class="year-row">
									<span
										v-for="year in visibleYears"
										:key="year.key"
										class="year-label"
										:style="{ width: year.width + 'px' }">{{ year.label }}</span>
								</div>
								<div class="month-row">
									<span
										v-for="month in visibleMonths"
										:key="month.key"
										class="month-label"
										:class="{ compact: month.width < 60 }"
										:style="{ width: month.width + 'px' }">
										{{ month.width < 40 ? '' : month.label }}
									</span>
								</div>
								<div class="week-row">
									<span
										v-for="week in visibleIsoWeeks"
										:key="week.key"
										class="week-label"
										:style="{ width: week.width + 'px' }"
										:title="week.tooltip">
										{{ week.width < 16 ? '' : week.label }}
									</span>
								</div>
							</div>

							<!-- Content Area -->
							<div class="gantt-v2__content">
								<!-- Grid Lines Background -->
								<div v-if="showWeekendShading" class="gantt-v2__weekend-shading" :style="weekendShadingStyle" />
								<div v-if="showWeekGrid" class="gantt-v2__week-lines" :style="weekLinesStyle" />
								<div class="gantt-v2__grid-lines">
									<div
										v-for="month in visibleMonths"
										:key="'grid-' + month.key"
										class="grid-column"
										:style="{ width: month.width + 'px' }" />
								</div>

								<!-- SVG Dependency Connectors Layer -->
								<svg
									class="timeline-dependencies-svg"
									:style="{ width: totalTimelineWidth + 'px', height: canvasRowsHeight + 'px' }">
									<defs>
										<marker
											id="dep-arrow"
											markerWidth="6"
											markerHeight="6"
											refX="5"
											refY="3"
											orient="auto">
											<path d="M 0 0 L 6 3 L 0 6 z" fill="#94a3b8" />
										</marker>
										<marker
											id="dep-arrow-active"
											markerWidth="6"
											markerHeight="6"
											refX="5"
											refY="3"
											orient="auto">
											<path d="M 0 0 L 6 3 L 0 6 z" fill="#3b82f6" />
										</marker>
										<marker
											id="dep-arrow-delayed"
											markerWidth="6"
											markerHeight="6"
											refX="5"
											refY="3"
											orient="auto">
											<path d="M 0 0 L 6 3 L 0 6 z" fill="#ef4444" />
										</marker>
									</defs>
									<path
										v-for="dep in visibleDependencyPaths"
										:key="dep.key"
										:d="dep.d"
										class="dependency-line"
										:class="{
											'dependency-line--active': dep.isActive,
											'dependency-line--delayed': dep.isDelayed,
										}"
										:marker-end="dep.isDelayed ? 'url(#dep-arrow-delayed)' : (dep.isActive ? 'url(#dep-arrow-active)' : 'url(#dep-arrow)')" />
								</svg>

								<!-- Today Marker -->
								<div class="today-marker" :style="{ left: todayOffset + 'px' }">
									<div class="today-line" />
									<div class="today-badge">
										{{ t('Today') }}
									</div>
								</div>

								<!-- Full-Height Guide Lines for System Planning -->
								<div
									v-for="marker in guideMarkers"
									:key="marker.key"
									class="timeline-guide-marker"
									:class="'timeline-guide-marker--' + marker.key"
									:style="{ left: marker.offset + 'px' }">
									<div class="timeline-guide-line" :class="'timeline-guide-line--' + marker.key" />
									<div class="timeline-guide-flag" :style="{ top: (36 + marker.level * 20) + 'px' }">
										{{ marker.label }} · {{ formatDate(marker.date) }}
									</div>
								</div>

								<!-- Row 1: System Planning Row -->
								<SystemPlanningRow
									v-if="systemPlanningData"
									:system-planning="systemPlanningData"
									:timeline-start="timelineRange.start"
									:day-width="dayWidth" />

								<!-- Canvas Visible Rows -->
								<div
									v-for="row in visibleRows"
									:key="'canvas-' + row.id"
									class="timeline-row"
									:class="{
										'timeline-row--phase-header': row.type === 'phase',
										'timeline-row--task-child': row.type === 'task',
										'timeline-row--custom-item': row.type === 'item',
									}"
									:style="{ height: row.height + 'px' }">
									<!-- Phase Row Canvas: Summary Bar & Milestone Diamond -->
									<template v-if="row.type === 'phase'">
										<div
											v-if="hasPhaseSchedule(row.phase)"
											class="phase-summary-bar"
											:style="getPhaseBarStyle(row.phase)"
											:title="t('{phase}: {start} – {end}', { phase: row.phase.name, start: formatDate(row.phase.startDate), end: formatDate(row.phase.endDate) })">
											<span v-if="getPhaseDurationDays(row.phase) * dayWidth > 90" class="phase-summary-bar__label">
												{{ row.phase.name }}
											</span>
										</div>
										<div
											v-if="row.phase.milestone"
											class="phase-milestone-marker"
											:style="getPhaseMilestoneStyle(row.phase)"
											:title="t('Milestone: {label} ({date})', { label: row.phase.milestone.label, date: formatDate(row.phase.milestone.date) })">
											<div class="phase-milestone-diamond" :style="{ backgroundColor: row.phase.color }" />
											<span class="phase-milestone-label">{{ row.phase.milestone.label }}</span>
										</div>
									</template>

									<!-- Task Child Row Canvas: Sequential Task Bar -->
									<template v-else-if="row.type === 'task'">
										<!-- Ghost bar: the planned end, or in What-If where the card sits in the live plan -->
										<div
											v-if="hasGhostBar(row.task)"
											class="timeline-bar timeline-bar--ghost"
											:style="getTaskGhostBarStyle(row.task)"
											:title="whatIf.active ? t('Live plan: {start} – {end}', { start: formatDate(row.task.whatIf.baselineStartDate), end: formatDate(row.task.whatIf.baselineEndDate) }) : t('Original baseline schedule')" />

										<div
											class="timeline-bar timeline-bar--task"
											:class="{
												'timeline-bar--task-done': row.task.isDone,
												'timeline-bar--task-at-risk': !whatIf.active && (row.task.status === 'behind_at_risk' || row.task.isDelayed),
												'timeline-bar--whatif': whatIf.active,
												'timeline-bar--whatif-movable': whatIf.active && !row.task.isDone,
												'timeline-bar--critical': whatIf.active && row.task.whatIf && row.task.whatIf.isCritical,
												'timeline-bar--changed': whatIf.active && row.task.whatIf && row.task.whatIf.changedDirectly,
											}"
											:style="getTaskBarStyle(row.task, row.phase)"
											:title="getTaskBarTitle(row.task)"
											:role="whatIf.active ? 'button' : undefined"
											:tabindex="whatIf.active ? 0 : undefined"
											@click="onTaskClick(row.task)"
											@keydown.enter="onTaskClick(row.task)"
											@pointerdown="onBarPointerDown($event, row.task, 'move')"
											@pointermove="onBarPointerMove"
											@pointerup="onBarPointerUp"
											@pointercancel="barDrag = null">
											<Check v-if="row.task.isDone" :size="14" class="task-done-icon" />
											<span
												v-if="barDrag && barDrag.moved && String(barDrag.taskId) === String(row.task.id)"
												class="timeline-bar__drag-hint">
												{{ barDragHint(row.task) }}
											</span>
											<span
												v-if="whatIf.active && !row.task.isDone"
												class="timeline-bar__resize"
												:title="t('Drag to change the length')"
												@pointerdown.stop="onBarPointerDown($event, row.task, 'resize')" />
											<span v-if="row.task.durationDays * dayWidth > 40" class="timeline-bar__label">
												{{ row.task.label }}
											</span>
											<span
												v-if="whatIf.active && row.task.whatIf && row.task.whatIf.endShiftDays"
												class="task-delay-badge"
												:class="{ 'task-delay-badge--earlier': row.task.whatIf.endShiftDays < 0 }">
												{{ formatShiftBadge(row.task.whatIf.endShiftDays) }}
											</span>
											<span v-else-if="!whatIf.active && row.task.delayDays > 0" class="task-delay-badge" :title="t('Schedule slippage')">
												+{{ formatDelayBadge(row.task.delayDays) }}
											</span>
										</div>
									</template>

									<!-- Custom User Item Canvas -->
									<template v-else>
										<div
											v-if="isMilestone(row.item)"
											class="timeline-milestone"
											:style="getMilestoneStyle(row.item)"
											:title="t('{label}: {date}', { label: row.item.label, date: formatDate(row.item.startDate) })" />
										<div
											v-else
											class="timeline-bar"
											:class="{ 'timeline-bar--ongoing': isOngoing(row.item), 'timeline-bar--readonly': !canEditItem(row.item) }"
											:style="getBarStyle(row.item)"
											:title="barTitle(row.item)"
											@click="isAdmin && canEditItem(row.item) ? openEditModal(row.item) : null">
											<span v-if="getDurationDays(row.item) * dayWidth > 60" class="timeline-bar__label">
												{{ row.item.label }}
											</span>
										</div>
									</template>
								</div>
							</div>
						</div>
					</div>

					<!-- Column 3: STATUS Column (Right-Hand Traffic Light) -->
					<div ref="statusEl" class="gantt-v2__status">
						<div class="gantt-v2__header-cell gantt-v2__header-cell--center" :style="{ height: timelineHeaderHeight + 'px' }">
							{{ t('Status') }}
						</div>

						<!-- System Planning Status Row -->
						<div v-if="systemPlanningData" class="status-row status-row--system-planning">
							<span class="status-pill" :class="getStatusClass(systemPlanningStatus)">
								<span class="status-dot" />
								<span class="status-text">{{ systemPlanningStatusLabel }}</span>
							</span>
						</div>

						<!-- Visible Rows Status -->
						<div
							v-for="row in visibleRows"
							:key="'status-' + row.id"
							class="status-row"
							:class="{
								'status-row--phase-header': row.type === 'phase',
								'status-row--task-child': row.type === 'task',
								'status-row--custom-item': row.type === 'item',
							}"
							:style="{ height: row.height + 'px' }">
							<span
								v-if="row.type === 'phase'"
								class="status-pill status-pill--phase"
								:class="getStatusClass(row.phase.status)">
								<span class="status-dot" />
								<span class="status-text">{{ getStatusLabel(row.phase.status) }}</span>
							</span>
							<span
								v-else-if="row.type === 'task'"
								class="status-pill status-pill--task"
								:class="getStatusClass(row.task.status, row.task.isDone)">
								<span class="status-dot" />
								<span class="status-text">{{ getTaskStatusLabel(row.task) }}</span>
							</span>
							<span
								v-else
								class="status-pill status-pill--item"
								:class="getStatusClass(row.item.status || 'on_track')">
								<span class="status-dot" />
								<span class="status-text">{{ getStatusLabel(row.item.status || 'on_track') }}</span>
							</span>
						</div>
					</div>

					<!-- Column 4: Actions Column (Admin only) -->
					<div v-if="isAdmin" ref="actionsEl" class="gantt-v2__actions">
						<div class="gantt-v2__header-cell" :style="{ height: timelineHeaderHeight + 'px' }">
							{{ t('Actions') }}
						</div>
						<!-- System Planning Action Placeholder -->
						<div v-if="systemPlanningData" class="action-row action-row--system-planning" :title="t('System calculated planning row')">
							<span class="action-row__locked-hint">
								<Lock :size="14" />
							</span>
						</div>
						<div
							v-for="row in visibleRows"
							:key="'actions-' + row.id"
							class="action-row"
							:class="{
								'action-row--phase-header': row.type === 'phase',
								'action-row--task-child': row.type === 'task',
								'action-row--custom-item': row.type === 'item',
							}"
							:style="{ height: row.height + 'px' }">
							<template v-if="row.type === 'phase'">
								<span class="action-row__locked-hint" :title="t('System defined lifecycle phase')">
									<Lock :size="14" />
								</span>
							</template>
							<template v-else-if="row.type === 'task'">
								<NcButton
									v-if="row.task.deckCardId && !row.task.isDone"
									type="tertiary"
									:title="whatIf.active ? t('Change this card in the scenario') : t('Edit Deck card schedule')"
									@click="whatIf.active ? openWhatIfEditor(row.task) : openDeckTaskModal(row.task)">
									<template #icon>
										<Pencil :size="16" />
									</template>
								</NcButton>
								<span v-else-if="row.task.deckCardId" class="action-row__locked-hint" :title="t('Completed Deck card')">
									<Lock :size="14" />
								</span>
								<span v-else class="action-row__locked-hint" :title="t('Phase Task')">
									<Lock :size="14" />
								</span>
							</template>
							<template v-else>
								<NcButton
									v-if="canEditItem(row.item)"
									type="tertiary"
									:title="t('Edit item')"
									@click="openEditModal(row.item)">
									<template #icon>
										<Pencil :size="16" />
									</template>
								</NcButton>
								<NcButton
									v-if="!isSystemItem(row.item)"
									type="error"
									:title="t('Delete item')"
									@click="confirmDelete(row.item)">
									<template #icon>
										<Delete :size="16" />
									</template>
								</NcButton>
							</template>
						</div>
					</div>
				</div>

				<WhatIfPanel
					v-if="whatIf.active"
					:result="whatIf.result"
					:changes="whatIf.changes"
					:fixes="whatIf.fixes"
					:loading="whatIf.loading"
					:suggestions-loading="whatIf.fixesLoading"
					:error="whatIf.error"
					:can-apply="isAdmin"
					:label-of="taskLabel"
					:format-date="formatDate"
					@remove-change="removeWhatIfChange"
					@add-change="addWhatIfChange"
					@add-fix="addWhatIfFix"
					@apply="whatIf.confirmingApply = true"
					@discard="exitWhatIf">
					<template #saved>
						<WhatIfSavedScenarios
							:scenarios="savedScenarios.list"
							:active-id="savedScenarios.activeId"
							:has-changes="whatIf.changes.length > 0"
							:active-modified="whatIfModified"
							:loading="savedScenarios.loading"
							:saving="savedScenarios.saving"
							:format-date="formatDate"
							@save="saveScenario"
							@update="updateSavedScenario"
							@load="openSavedScenario"
							@delete="deleteSavedScenario"
							@compare="savedScenarios.comparing = true" />
					</template>
				</WhatIfPanel>
			</div>

			<!-- Footer: Phase Jumper -->
			<footer v-if="hasTimelineContent" class="timeline-v2__footer">
				<div class="phase-jumper">
					<span class="jumper-label">{{ t('Focus on:') }}</span>
					<div class="jumper-chips">
						<button
							v-if="systemPlanningData"
							class="phase-chip"
							:style="{ '--phase-color': '#3b82f6' }"
							@click="navigateToDate(systemPlanningData.deckTasks?.startDate || systemPlanningData.requestDate)">
							{{ t('System Planning') }}
						</button>
						<button
							v-for="phase in effectivePhases"
							:key="'chip-' + phase.id"
							class="phase-chip"
							:style="{ '--phase-color': phase.color }"
							@click="navigateToDate(phase.startDate)">
							{{ phase.name }}
						</button>
					</div>
				</div>
			</footer>
		</div>

		<WhatIfTaskEditor
			v-if="whatIfEditorTask"
			:key="whatIfEditorTask.id"
			:task="whatIfEditorTask"
			:predecessors="whatIfEditorPredecessors"
			:format-date="formatDate"
			@add-change="addWhatIfChange"
			@close="whatIf.editorTaskId = null" />

		<WhatIfCompareDialog
			v-if="savedScenarios.comparing"
			:live-plan="savedScenarios.livePlan"
			:current="whatIfModified ? whatIfHeadline : null"
			:scenarios="savedScenarios.list"
			:format-date="formatDate"
			@load="openSavedScenario"
			@close="savedScenarios.comparing = false" />

		<WhatIfApplyDialog
			v-if="whatIf.confirmingApply && whatIf.result"
			:changes="whatIf.changes"
			:card-updates="whatIf.result.impact.deckCardUpdates"
			:applying="whatIf.applying"
			:label-of="taskLabel"
			:format-date="formatDate"
			@confirm="applyWhatIf"
			@close="whatIf.confirmingApply = false" />

		<!-- Modal for Add/Edit Timeline Item -->
		<NcModal v-if="showModal" size="normal" @close="closeModal">
			<div class="phase-form">
				<header class="phase-form__header">
					<h3>{{ modalTitle }}</h3>
					<p>{{ modalDescription }}</p>
				</header>

				<div class="phase-form__content">
					<div class="form-field">
						<NcTextField
							v-model="form.label"
							:label="t('Label')"
							:show-label="true"
							:disabled="isEditingSystemItem || isEditingDeckTask"
							:placeholder="t('e.g., Design, Approval')" />
					</div>

					<div v-if="!isEditingDeckTask" class="form-row">
						<div class="form-field form-field--inline">
							<label class="form-label" :for="`timeline-type-${projectId}`">{{ t('Type') }}</label>
							<select
								:id="`timeline-type-${projectId}`"
								v-model="form.itemType"
								class="form-select"
								:disabled="isEditingSystemItem">
								<option value="phase">{{ t('Phase') }}</option>
								<option value="milestone">{{ t('Milestone') }}</option>
							</select>
						</div>
						<div v-if="form.itemType === 'phase'" class="form-field form-field--inline form-field--checkbox">
							<label class="form-checkbox">
								<input v-model="form.isOngoing" type="checkbox" :disabled="isEditingSystemItem">
								<span>{{ t('Ongoing') }}</span>
							</label>
						</div>
					</div>

					<div class="form-row">
						<NcTextField
							v-model="form.startDate"
							type="date"
							:label="form.itemType === 'milestone' ? t('Date') : t('Start Date')"
							:show-label="true" />
						<NcTextField
							v-if="form.itemType === 'phase'"
							v-model="form.endDate"
							type="date"
							:label="t('End Date')"
							:min="form.startDate || undefined"
							:disabled="form.isOngoing"
							:error="!!itemDateProblem"
							:helper-text="itemDateProblem"
							:show-label="true" />
					</div>

					<div v-if="!isEditingDeckTask" class="form-field">
						<label class="form-label">{{ t('Color') }}</label>
						<div class="color-grid">
							<button
								v-for="color in colorOptions"
								:key="color"
								type="button"
								class="color-swatch"
								:class="{ active: form.color === color }"
								:style="{ backgroundColor: color }"
								@click="form.color = color" />
						</div>
					</div>
				</div>

				<footer class="phase-form__footer">
					<NcButton type="secondary" @click="closeModal">
						{{ t('Cancel') }}
					</NcButton>
					<NcButton
						type="primary"
						:disabled="!canSave || saving"
						@click="saveItem">
						{{ saving ? t('Saving...') : (editingItem ? t('Update Item') : t('Create Item')) }}
					</NcButton>
				</footer>
			</div>
		</NcModal>

		<HandoverDialog v-if="handingOver"
			:project-id="projectId"
			:organization-id="organizationId"
			@close="handingOver = false"
			@done="loadItems()" />
	</div>
</template>

<script>
import { showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { NcButton, NcLoadingIcon, NcModal, NcTextField } from '@nextcloud/vue'
import { t, n, tc, formatNumber, locale } from '../../new/l10n.mjs'

import AlertCircle from 'vue-material-design-icons/AlertCircle.vue'

import CardsVariant from 'vue-material-design-icons/CardsVariant.vue'
import ChartGantt from 'vue-material-design-icons/ChartGantt.vue'
import Check from 'vue-material-design-icons/Check.vue'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import ChevronLeft from 'vue-material-design-icons/ChevronLeft.vue'
import ChevronRight from 'vue-material-design-icons/ChevronRight.vue'
import Cog from 'vue-material-design-icons/Cog.vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import DragVariant from 'vue-material-design-icons/DragVariant.vue'
import FlaskOutline from 'vue-material-design-icons/FlaskOutline.vue'
import Lock from 'vue-material-design-icons/Lock.vue'
import MagnifyMinusOutline from 'vue-material-design-icons/MagnifyMinusOutline.vue'
import MagnifyPlusOutline from 'vue-material-design-icons/MagnifyPlusOutline.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import Plus from 'vue-material-design-icons/Plus.vue'

import TimelineKpiBar from './header/TimelineKpiBar.vue'
import HandoverDialog from '../../new/HandoverDialog.vue'
import SystemPlanningRow from './rows/SystemPlanningRow.vue'
import TimelineHoverGuide from './overlays/TimelineHoverGuide.vue'
import WhatIfApplyDialog from './whatIf/WhatIfApplyDialog.vue'
import WhatIfCompareDialog from './whatIf/WhatIfCompareDialog.vue'
import WhatIfPanel from './whatIf/WhatIfPanel.vue'
import WhatIfSavedScenarios from './whatIf/WhatIfSavedScenarios.vue'
import WhatIfTaskEditor from './whatIf/WhatIfTaskEditor.vue'
import { addChange, changeForResize, changesForMove, formatDays, formatShiftBadge, shiftDate } from './whatIf/whatIfChanges.js'
import { DAY_MS, daysSinceMonday, formatShortDate, getIsoWeekInfo } from './timelineDates.js'

const DRAG_THRESHOLD_PX = 4
// The zoom the planning opens at; the toolbar shows other zooms relative to it (100%).
const DEFAULT_DAY_WIDTH = 4
// The zoom steps, in pixels per day: 50% · 75% · 100% · 150% · 200% · 300% · 400%.
const ZOOM_LEVELS = [2, 3, 4, 6, 8, 12, 16]

export default {
	name: 'GanttChart',
	components: {
		NcButton,
		NcLoadingIcon,
		NcModal,
		NcTextField,
		AlertCircle,
		CardsVariant,
		ChartGantt,
		Check,
		ChevronDown,
		ChevronLeft,
		ChevronRight,
		Cog,
		Delete,
		DragVariant,
		FlaskOutline,
		Lock,
		MagnifyMinusOutline,
		MagnifyPlusOutline,
		Pencil,
		Plus,
		TimelineKpiBar,
		HandoverDialog,
		SystemPlanningRow,
		TimelineHoverGuide,
		WhatIfApplyDialog,
		WhatIfCompareDialog,
		WhatIfPanel,
		WhatIfSavedScenarios,
		WhatIfTaskEditor,
	},
	props: {
		projectId: {
			type: Number,
			required: true,
		},
		isAdmin: {
			type: Boolean,
			default: false,
		},
		// The project owner and organization admins may hand a project over.
		canHandOver: {
			type: Boolean,
			default: false,
		},
		organizationId: {
			type: Number,
			default: null,
		},
		// The new interface: key dates in timeline order, folded from their title.
		keyDatesTimeline: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			handingOver: false,
			loading: true,
			saving: false,
			allItems: [],
			timelineSummary: null,
			savingDesiredDate: false,
			dateRefusal: null,
			showModal: false,
			editingItem: null,
			form: {
				label: '',
				itemType: 'phase',
				startDate: '',
				endDate: '',
				isOngoing: false,
				color: '#3b82f6',
			},
			colorOptions: [
				'#3b82f6', '#10b981', '#f59e0b', '#ef4444',
				'#8b5cf6', '#ec4899', '#06b6d4', '#84cc16',
				'#27272a', '#71717a',
			],
			// The zoom chosen with the magnifiers; dayWidth is this or wider, to fill the space.
			zoomDayWidth: DEFAULT_DAY_WIDTH,
			// Width the dates can use, kept up to date by fitTimeline().
			availableWidth: 0,
			isDragging: false,
			dragPointerId: null,
			dragStartX: 0,
			dragStartScrollLeft: 0,
			expandedPhases: {
				initiation: true,
				preparation: true,
				execution: true,
				handover: true,
			},
			// What-If: a list of changes the server lays over the live plan; nothing is saved until applied
			whatIf: {
				active: false,
				changes: [],
				result: null,
				loading: false,
				error: '',
				fixes: null,
				fixesLoading: false,
				editorTaskId: null,
				confirmingApply: false,
				applying: false,
			},
			whatIfRequest: 0,
			// Named scenarios saved on the project, with their headline numbers next to the live plan's
			savedScenarios: { list: [], livePlan: null, loading: false, saving: false, activeId: null, comparing: false },
			// A card being dragged in What-If: { taskId, mode: 'move' | 'resize', pointerId, startX, deltaDays, moved }
			barDrag: null,
			suppressTaskClick: false,
		}
	},
	computed: {
		/** The zoom as a share of the zoom the planning opens at: 4 px per day is 100%. */
		zoomPercent() {
			return Math.round((this.dayWidth / DEFAULT_DAY_WIDTH) * 100)
		},
		/** The day width at which the whole plan fills the space, so a short plan leaves no empty band. */
		fitDayWidth() {
			if (!(this.availableWidth > 0) || !(this.totalDays > 0)) return 0
			return Math.floor((this.availableWidth / this.totalDays) * 100) / 100
		},
		/** Pixels per day on screen: the chosen zoom, or wider when that would not fill the space. */
		dayWidth() {
			return Math.max(this.zoomDayWidth, this.fitDayWidth)
		},
		canZoomIn() {
			return this.dayWidth < ZOOM_LEVELS[ZOOM_LEVELS.length - 1]
		},
		// Zooming out below the fitted zoom would only bring the empty band back.
		canZoomOut() {
			return this.dayWidth > Math.max(ZOOM_LEVELS[0], this.fitDayWidth)
		},
		/** The planning summary on screen: the scenario's while in What-If */
		activeSummary() {
			if (this.whatIf.active && this.whatIf.result?.summary) {
				return this.whatIf.result.summary
			}
			return this.timelineSummary
		},
		systemPlanningData() {
			return this.activeSummary?.systemPlanning || null
		},
		kpisData() {
			if (!this.activeSummary) {
				return null
			}
			const kpis = this.activeSummary.kpis || {}
			const processCompleted = this.activeSummary.processCompleted || kpis.processCompleted || {
				status: 'incomplete',
				date: null,
				doneCount: 0,
				totalRequired: 0,
				missingTitles: [],
			}
			const coordinationPendingPeriod = this.activeSummary.coordinationPendingPeriod || kpis.coordinationPendingPeriod || null
			return {
				...kpis,
				processCompleted,
				coordinationPendingPeriod,
			}
		},
		phases() {
			return this.timelineSummary?.phases || []
		},
		effectivePhases() {
			if (this.whatIf.active && this.whatIf.result?.phases) {
				return this.whatIf.result.phases
			}
			return this.phases
		},
		effectiveTasks() {
			return this.effectivePhases.flatMap(phase => phase.tasks || [])
		},
		/** Whether the open changes differ from the saved scenario they were opened from */
		whatIfModified() {
			const saved = this.savedScenarios.list.find(scenario => scenario.id === this.savedScenarios.activeId)
			return !saved || JSON.stringify(saved.changes) !== JSON.stringify(this.whatIf.changes)
		},
		/** The open scenario's headline numbers, in the shape the comparison uses for saved ones */
		whatIfHeadline() {
			const result = this.whatIf.result
			if (!result || !this.whatIf.changes.length) return null
			const planning = result.impact.planning
			return {
				minimumStartDate: planning.minimumStartDate,
				minimumStartShiftDays: planning.minimumStartShiftDays,
				desiredStartDate: planning.desiredStartDate,
				preparationWeeks: planning.preparationWeeks,
				floatDays: planning.floatDays,
				desiredStartAchievable: planning.desiredStartAchievable,
				movedTaskCount: result.impact.movedTaskCount,
				deckCardUpdateCount: result.impact.deckCardUpdates.length,
				changeCount: result.changes.length,
			}
		},
		whatIfEditorTask() {
			if (this.whatIf.editorTaskId === null) return null
			return this.effectiveTasks.find(task => String(task.id) === String(this.whatIf.editorTaskId)) || null
		},
		whatIfEditorPredecessors() {
			const task = this.whatIfEditorTask
			if (!task) return []
			const dependencies = this.whatIf.result?.dependencies || []
			return dependencies
				.filter(dep => String(dep.successorId) === String(task.id))
				.map(dep => ({ id: dep.predecessorId, label: this.taskLabel(dep.predecessorId), overlapDays: dep.overlapDays || 0 }))
		},
		hasActiveDelays() {
			return !!(this.timelineSummary?.delayAnalysis?.hasActiveDelays)
		},
		activeDelayedTasks() {
			return this.timelineSummary?.delayAnalysis?.delayedTasks || []
		},
		hasTimelineContent() {
			return (this.effectivePhases && this.effectivePhases.length > 0) || this.items.length > 0 || !!this.systemPlanningData
		},
		items() {
			return (this.allItems || [])
				.filter((item) => {
					if (item.itemType === 'schedule_override' || String(item.systemKey || '').startsWith('schedule_override:')) {
						return false
					}
					if (this.systemPlanningData && this.isLegacySystemItem(item)) {
						return false
					}
					return item.systemKey !== 'process_completed'
				})
				.slice()
				.sort((a, b) => (Number(a.orderIndex) || 0) - (Number(b.orderIndex) || 0))
		},
		nonPhaseItems() {
			const phaseDeckCardIds = new Set()
			for (const phase of (this.effectivePhases || [])) {
				for (const task of (phase.tasks || [])) {
					if (task.deckCardId) {
						phaseDeckCardIds.add(Number(task.deckCardId))
					}
				}
			}
			return this.items.filter((item) => {
				if (item.deckCardId && phaseDeckCardIds.has(Number(item.deckCardId))) {
					return false
				}
				return true
			})
		},
		visibleRows() {
			const rows = []
			if (this.effectivePhases && this.effectivePhases.length > 0) {
				for (const phase of this.effectivePhases) {
					const phaseKey = phase.category || String(phase.id)
					const isExpanded = this.isPhaseExpanded(phaseKey)
					rows.push({
						type: 'phase',
						id: `phase-${phase.id}`,
						phase,
						isExpanded,
						height: 56,
					})
					if (isExpanded && phase.tasks && phase.tasks.length > 0) {
						for (const task of phase.tasks) {
							rows.push({
								type: 'task',
								id: `task-${task.id}`,
								phase,
								task,
								height: 44,
							})
						}
					}
				}
			}
			// Custom user items (if any exist outside of phase deck cards)
			for (const item of this.nonPhaseItems) {
				rows.push({
					type: 'item',
					id: `item-${item.id}`,
					item,
					height: 52,
				})
			}
			return rows
		},
		canvasRowsHeight() {
			let total = this.systemPlanningData ? 76 : 0
			for (const row of this.visibleRows) {
				total += row.height
			}
			return Math.max(200, total)
		},
		visibleDependencyPaths() {
			const deps = this.whatIf.active && this.whatIf.result ? this.whatIf.result.dependencies : this.timelineSummary?.dependencies
			if (!deps || deps.length === 0) {
				return []
			}
			const { start } = this.timelineRange
			if (!start) return []

			const taskMap = {}
			let currentY = this.systemPlanningData ? 76 : 0

			for (const row of this.visibleRows) {
				if (row.type === 'task' && row.task) {
					const task = row.task
					const taskStart = this.parseDateOnly(task.startDate)
					const taskEnd = this.parseDateOnly(task.endDate)
					const offsetDays = Math.floor((taskStart - start) / (1000 * 60 * 60 * 24))
					const durationDays = Math.max(1, Math.floor((taskEnd - taskStart) / (1000 * 60 * 60 * 24)) + 1)
					const xStart = offsetDays * this.dayWidth
					const xEnd = xStart + durationDays * this.dayWidth
					const yMid = currentY + (row.height / 2)

					taskMap[String(task.id)] = {
						xStart,
						xEnd,
						yMid,
						task,
					}
					if (task.deckCardId) {
						taskMap[String(task.deckCardId)] = taskMap[String(task.id)]
					}
				}
				currentY += row.height
			}

			const paths = []
			for (const dep of deps) {
				const pred = taskMap[String(dep.predecessorId)]
				const succ = taskMap[String(dep.successorId)]
				if (!pred || !succ) {
					continue
				}

				const x1 = pred.xEnd
				const y1 = pred.yMid
				const x2 = succ.xStart
				const y2 = succ.yMid

				let d = ''
				if (x2 >= x1 + 10) {
					const midX = x1 + Math.max(6, Math.min(16, (x2 - x1) / 2))
					d = `M ${x1} ${y1} L ${midX} ${y1} L ${midX} ${y2} L ${x2} ${y2}`
				} else {
					const exitX = x1 + 10
					const entryX = Math.max(0, x2 - 10)
					const midY = (y1 + y2) / 2
					d = `M ${x1} ${y1} L ${exitX} ${y1} L ${exitX} ${midY} L ${entryX} ${midY} L ${entryX} ${y2} L ${x2} ${y2}`
				}

				paths.push({
					key: `dep-${dep.predecessorId}-${dep.successorId}`,
					d,
					// In What-If the critical chain is highlighted and links into a card that moved later are flagged
					isActive: this.whatIf.active ? !!(pred.task.whatIf?.isCritical && succ.task.whatIf?.isCritical) : !pred.task.isDone,
					isDelayed: this.whatIf.active ? (succ.task.whatIf?.startShiftDays || 0) > 0 : !!pred.task.isDelayed,
				})
			}
			return paths
		},
		systemPlanningStatus() {
			return this.systemPlanningData?.float?.status || 'on_track'
		},
		systemPlanningStatusLabel() {
			return this.getStatusLabel(this.systemPlanningStatus)
		},
		systemPlanningDurationBadge() {
			const d = this.systemPlanningData
			if (!d) return ''
			const totalWeeks = (Number(d.deckTasks?.weeks) || 0) + (Number(d.preparation?.weeks) || 0)
			return t('{n}w', { n: formatNumber(totalWeeks) })
		},
		systemPlanningDatesText() {
			const d = this.systemPlanningData
			if (!d) return t('Automatically calculated')
			const start = this.formatDate(d.deckTasks?.startDate || d.requestDate)
			const end = this.formatDate(d.desiredStart?.date || d.minimumStart?.date)
			return t('{start} – {end}', { start, end })
		},
		itemDateProblem() {
			if (this.form.itemType !== 'phase' || this.form.isOngoing || !this.form.startDate || !this.form.endDate) return ''
			return this.form.endDate < this.form.startDate ? t('The end can’t be before the start.') : ''
		},
		canSave() {
			const labelOk = this.form.label.trim() !== ''
			const startOk = String(this.form.startDate || '').trim() !== ''
			const type = String(this.form.itemType || 'phase')
			if (!labelOk || !startOk) return false
			if (type === 'milestone') return true
			if (this.form.isOngoing) return true
			const endOk = String(this.form.endDate || '').trim() !== ''
			if (!endOk) return false
			const start = new Date(`${this.form.startDate}T00:00:00`)
			const end = new Date(`${this.form.endDate}T00:00:00`)
			if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) return false
			return end.getTime() >= start.getTime()
		},
		isEditingSystemItem() {
			return !!(this.editingItem && this.editingItem.systemKey)
		},
		isEditingDeckTask() {
			return !!this.editingItem?.deckCardId
		},
		modalTitle() {
			if (this.isEditingDeckTask) return t('Edit Deck Card Schedule')
			return this.editingItem ? t('Edit Item') : t('Add New Item')
		},
		modalDescription() {
			if (this.isEditingDeckTask) return t('Update the card schedule. Starts before a predecessor finishes are moved to the first valid day, and dependent cards are updated in Deck.')
			return this.editingItem
				? t('Update the details for this timeline item.')
				: t('Add a phase or milestone to your project timeline.')
		},
		timelineRange() {
			let minDate = null
			let maxDate = null
			const today = this.toDateOnly(new Date())

			for (const item of this.items) {
				const start = this.parseDateOnly(item.startDate)
				const end = this.isMilestone(item)
					? start
					: (item.endDate ? this.parseDateOnly(item.endDate) : (today < start ? start : today))
				if (!minDate || start < minDate) minDate = start
				if (!maxDate || end > maxDate) maxDate = end
			}

			if (this.systemPlanningData) {
				const planningDates = [
					this.systemPlanningData.requestDate,
					this.systemPlanningData.deckTasks?.startDate,
					this.systemPlanningData.deckTasks?.endDate,
					this.systemPlanningData.minimumStart?.date,
					this.systemPlanningData.desiredStart?.date,
					this.systemPlanningData.actualHandover?.date,
					this.endDate,
				].filter(Boolean)
				for (const dateStr of planningDates) {
					const d = this.parseDateOnly(dateStr)
					if (!minDate || d < minDate) minDate = d
					if (!maxDate || d > maxDate) maxDate = d
				}
			}

			if (this.effectivePhases && this.effectivePhases.length > 0) {
				for (const phase of this.effectivePhases) {
					if (phase.startDate) {
						const ps = this.parseDateOnly(phase.startDate)
						if (!minDate || ps < minDate) minDate = ps
					}
					if (phase.endDate) {
						const pe = this.parseDateOnly(phase.endDate)
						if (!maxDate || pe > maxDate) maxDate = pe
					}
					if (phase.milestone?.date) {
						const md = this.parseDateOnly(phase.milestone.date)
						if (!maxDate || md > maxDate) maxDate = md
					}
					if (phase.tasks && phase.tasks.length > 0) {
						for (const task of phase.tasks) {
							if (task.startDate) {
								const ts = this.parseDateOnly(task.startDate)
								if (!minDate || ts < minDate) minDate = ts
							}
							if (task.endDate) {
								const te = this.parseDateOnly(task.endDate)
								if (!maxDate || te > maxDate) maxDate = te
							}
						}
					}
				}
			}

			if (!minDate || !maxDate) {
				const now = new Date()
				return { start: new Date(now.getFullYear(), now.getMonth(), 1), end: new Date(now.getFullYear(), now.getMonth() + 6, 0) }
			}
			if (today < minDate) minDate = today
			if (today > maxDate) maxDate = today
			const paddedStart = new Date(minDate)
			paddedStart.setMonth(paddedStart.getMonth() - 1)
			paddedStart.setDate(1)
			const paddedEnd = new Date(maxDate)
			paddedEnd.setMonth(paddedEnd.getMonth() + 2)
			paddedEnd.setDate(0)
			return { start: paddedStart, end: paddedEnd }
		},
		totalDays() {
			const { start, end } = this.timelineRange
			return Math.ceil((end - start) / (1000 * 60 * 60 * 24))
		},
		totalTimelineWidth() {
			return this.totalDays * this.dayWidth
		},
		visibleMonths() {
			const months = []
			const { start, end } = this.timelineRange
			let cursor = new Date(start)
			while (cursor.getTime() <= end.getTime()) {
				const monthStart = new Date(cursor.getFullYear(), cursor.getMonth(), 1)
				const monthEnd = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0)
				const effectiveStart = monthStart < start ? start : monthStart
				const effectiveEnd = monthEnd > end ? end : monthEnd
				const days = Math.ceil((effectiveEnd - effectiveStart) / (1000 * 60 * 60 * 24)) + 1
				const width = days * this.dayWidth
				const labelFormat = this.spanMultipleYears ? { month: 'short' } : { month: 'short', year: 'numeric' }
				months.push({
					key: `${cursor.getFullYear()}-${cursor.getMonth()}`,
					label: cursor.toLocaleDateString(locale(), labelFormat),
					width,
					year: cursor.getFullYear(),
				})
				cursor = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 1)
			}
			return months
		},
		spanMultipleYears() {
			const { start, end } = this.timelineRange
			return start.getFullYear() !== end.getFullYear()
		},
		timelineHeaderHeight() {
			return this.spanMultipleYears ? 80 : 54
		},
		visibleYears() {
			if (!this.spanMultipleYears) return []
			const years = []
			const { start, end } = this.timelineRange
			for (let year = start.getFullYear(); year <= end.getFullYear(); year++) {
				const yearStart = new Date(Math.max(start.getTime(), new Date(year, 0, 1).getTime()))
				const yearEnd = new Date(Math.min(end.getTime(), new Date(year, 11, 31).getTime()))
				const days = Math.ceil((yearEnd - yearStart) / (1000 * 60 * 60 * 24)) + 1
				years.push({ key: `year-${year}`, label: year.toString(), width: days * this.dayWidth })
			}
			return years
		},
		visibleIsoWeeks() {
			const weeks = []
			const { start, end } = this.timelineRange
			let cursor = this.toDateOnly(start)
			while (cursor.getTime() <= end.getTime()) {
				const weekInfo = this.getIsoWeekInfo(cursor)
				// Segments end on Sunday so they line up with ISO weeks (the first one may be partial)
				const daysToNextMonday = 7 - daysSinceMonday(cursor)
				const spanDays = Math.min(daysToNextMonday, Math.floor((end - cursor) / DAY_MS) + 1)
				const monday = new Date(cursor)
				monday.setDate(monday.getDate() - daysSinceMonday(cursor))
				const sunday = new Date(monday)
				sunday.setDate(sunday.getDate() + 6)
				weeks.push({
					key: `${weekInfo.isoYear}-W${weekInfo.isoWeek}`,
					label: t('W{week}', { week: weekInfo.isoWeek }),
					tooltip: t('Week {week} · {start} – {end}', { week: weekInfo.isoWeek, start: formatShortDate(monday, false), end: formatShortDate(sunday) }),
					width: spanDays * this.dayWidth,
				})
				cursor = new Date(cursor)
				cursor.setDate(cursor.getDate() + spanDays)
			}
			return weeks
		},
		firstMondayOffsetPx() {
			return ((7 - daysSinceMonday(this.timelineRange.start)) % 7) * this.dayWidth
		},
		showWeekGrid() {
			return this.dayWidth >= 3
		},
		showWeekendShading() {
			return this.dayWidth >= 8
		},
		weekLinesStyle() {
			const weekPx = 7 * this.dayWidth
			return {
				backgroundImage: 'linear-gradient(to right, var(--color-border) 0 1px, transparent 1px)',
				backgroundSize: `${weekPx}px 100%`,
				backgroundPosition: `${this.firstMondayOffsetPx}px 0`,
			}
		},
		weekendShadingStyle() {
			const weekPx = 7 * this.dayWidth
			const saturdayPx = 5 * this.dayWidth
			return {
				backgroundImage: `linear-gradient(to right, transparent ${saturdayPx}px, var(--color-background-darker) ${saturdayPx}px)`,
				backgroundSize: `${weekPx}px 100%`,
				backgroundPosition: `${this.firstMondayOffsetPx}px 0`,
			}
		},
		/** The last day on site: the recorded end, else actual start + weeks on site */
		endDate() {
			const d = this.systemPlanningData
			return d?.actualEnd?.date || d?.execution?.endDate || null
		},
		guideMarkers() {
			const d = this.systemPlanningData
			if (!d) return []
			const candidates = [
				{ key: 'min-start', label: t('Min start'), date: d.minimumStart?.date, offset: this.minStartOffset },
				{ key: 'desired-start', label: t('Desired start'), date: d.desiredStart?.date, offset: this.desiredStartOffset },
				{ key: 'actual-start', label: t('Actual start'), date: d.actualStart?.date, offset: this.actualStartOffset },
				{ key: 'handover', label: t('Handover'), date: d.actualHandover?.date, offset: this.actualHandoverOffset },
				{ key: 'end', label: d.actualEnd?.date ? t('End') : t('End (planned)'), date: this.endDate, offset: this.dateOffset(this.endDate) },
				{ key: 'min-start-plan', label: t('Min start (live plan)'), date: this.whatIfBaselineMinStart, offset: this.dateOffset(this.whatIfBaselineMinStart) },
			].filter(m => m.offset !== null)
				.sort((a, b) => a.offset - b.offset)
			// Stack flags that would overlap their left neighbour
			const flagWidth = 150
			const levelEnds = []
			return candidates.map(marker => {
				let level = levelEnds.findIndex(endPx => endPx <= marker.offset)
				if (level === -1) level = levelEnds.length
				levelEnds[level] = marker.offset + flagWidth
				return { ...marker, level }
			})
		},
		/** Where the minimum start sits in the live plan, while a scenario moves it */
		whatIfBaselineMinStart() {
			const planning = this.whatIf.active ? this.whatIf.result?.impact?.planning : null
			return planning && planning.minimumStartShiftDays ? planning.baselineMinimumStartDate : null
		},
		todayOffset() {
			const { start } = this.timelineRange
			const today = this.toDateOnly(new Date())
			const days = Math.floor((today - start) / (1000 * 60 * 60 * 24))
			return days * this.dayWidth
		},
		minStartOffset() {
			const dateStr = this.systemPlanningData?.minimumStart?.date
			if (!dateStr) return null
			const { start } = this.timelineRange
			const d = this.parseDateOnly(dateStr)
			const days = Math.floor((d - start) / (1000 * 60 * 60 * 24))
			return days * this.dayWidth
		},
		desiredStartOffset() {
			const dateStr = this.systemPlanningData?.desiredStart?.date
			if (!dateStr) return null
			const { start } = this.timelineRange
			const d = this.parseDateOnly(dateStr)
			const days = Math.floor((d - start) / (1000 * 60 * 60 * 24))
			return days * this.dayWidth
		},
		actualHandoverOffset() {
			const date = this.systemPlanningData?.actualHandover?.date
			if (!date) return null
			return Math.floor((this.parseDateOnly(date) - this.timelineRange.start) / (1000 * 60 * 60 * 24)) * this.dayWidth
		},
		actualStartOffset() {
			const dateStr = this.systemPlanningData?.actualStart?.date
			if (!dateStr) return null
			const { start } = this.timelineRange
			const d = this.parseDateOnly(dateStr)
			const days = Math.floor((d - start) / (1000 * 60 * 60 * 24))
			return days * this.dayWidth
		},
	},
	watch: {
		projectId: {
			handler(val) {
				if (val) this.loadItems()
			},
			immediate: true,
		},
		// The chart appears after loading and its length changes with the plan.
		loading() { this.$nextTick(this.fitTimeline) },
		totalDays() { this.$nextTick(this.fitTimeline) },
	},
	mounted() {
		if (typeof ResizeObserver === 'function') {
			this.resizeObserver = new ResizeObserver(() => this.fitTimeline())
			this.resizeObserver.observe(this.$el)
		} else {
			window.addEventListener('resize', this.fitTimeline)
		}
		this.$nextTick(this.fitTimeline)
	},
	beforeDestroy() {
		this.resizeObserver?.disconnect()
		window.removeEventListener('resize', this.fitTimeline)
	},
	methods: {
		// Own t/n/tc so the template works under both entry points (the legacy mixin has another signature).
		t,
		n,
		tc,
		isPhaseExpanded(phaseKey) {
			if (this.expandedPhases[phaseKey] !== undefined) {
				return !!this.expandedPhases[phaseKey]
			}
			return true
		},
		togglePhase(phaseKey) {
			const current = this.isPhaseExpanded(phaseKey)
			this.expandedPhases = {
				...this.expandedPhases,
				[phaseKey]: !current,
			}
		},
		hasGhostBar(task) {
			if (this.whatIf.active) {
				return !!(task?.whatIf && (task.whatIf.startShiftDays || task.whatIf.endShiftDays))
			}
			if (!task?.plannedEndDate || !task?.endDate) return false
			return task.plannedEndDate !== task.endDate
		},
		getTaskGhostBarStyle(task) {
			const { start } = this.timelineRange
			const tStart = this.parseDateOnly(this.whatIf.active ? task.whatIf.baselineStartDate : task.startDate)
			const tPlannedEnd = this.parseDateOnly(this.whatIf.active ? task.whatIf.baselineEndDate : task.plannedEndDate)
			const offsetDays = Math.floor((tStart - start) / (1000 * 60 * 60 * 24))
			const durationDays = Math.max(1, Math.floor((tPlannedEnd - tStart) / (1000 * 60 * 60 * 24)) + 1)
			const leftPx = offsetDays * this.dayWidth
			const widthPx = durationDays * this.dayWidth
			return {
				left: `${leftPx}px`,
				width: `${widthPx}px`,
			}
		},
		formatDelayBadge(days) {
			const w = Math.round(days / 7)
			return w >= 1 ? t('{n}w', { n: w }) : t('{n}d', { n: days })
		},
		formatDays,
		formatShiftBadge,
		dateOffset(dateStr) {
			if (!dateStr) return null
			return Math.floor((this.parseDateOnly(dateStr) - this.timelineRange.start) / (1000 * 60 * 60 * 24)) * this.dayWidth
		},
		taskLabel(id) {
			const task = this.effectiveTasks.find(candidate => String(candidate.id) === String(id))
			return task ? task.label : `#${id}`
		},
		whatIfUrl(path = '') {
			return generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline/scenario${path}`)
		},
		startWhatIf() {
			this.whatIf = { ...this.whatIf, active: true, changes: [], result: null, error: '', fixes: null, editorTaskId: null, confirmingApply: false }
			this.savedScenarios = { ...this.savedScenarios, activeId: null, comparing: false }
			this.runWhatIf()
			this.loadSavedScenarios()
		},
		savedScenariosUrl(id = null) {
			return generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline/scenarios${id === null ? '' : `/${id}`}`)
		},
		async loadSavedScenarios() {
			this.savedScenarios.loading = true
			try {
				const { data } = await axios.get(this.savedScenariosUrl())
				this.savedScenarios.list = data.scenarios || []
				this.savedScenarios.livePlan = data.livePlan || null
			} catch (error) {
				showError(error.response?.data?.error || t('Saved scenarios could not be loaded.'))
			} finally {
				this.savedScenarios.loading = false
			}
		},
		async saveScenario(name) {
			this.savedScenarios.saving = true
			try {
				const { data } = await axios.post(this.savedScenariosUrl(), { name, changes: this.whatIf.changes })
				this.savedScenarios.activeId = data.id
				showSuccess(t('Saved “{name}”', { name: data.name }))
				await this.loadSavedScenarios()
			} catch (error) {
				showError(error.response?.data?.error || t('The scenario could not be saved.'))
			} finally {
				this.savedScenarios.saving = false
			}
		},
		async updateSavedScenario(scenario) {
			this.savedScenarios.saving = true
			try {
				await axios.put(this.savedScenariosUrl(scenario.id), { changes: this.whatIf.changes })
				showSuccess(t('Saved changes to “{name}”', { name: scenario.name }))
				await this.loadSavedScenarios()
			} catch (error) {
				showError(error.response?.data?.error || t('The scenario could not be saved.'))
			} finally {
				this.savedScenarios.saving = false
			}
		},
		openSavedScenario(scenario) {
			this.savedScenarios.comparing = false
			this.savedScenarios.activeId = scenario.id
			this.setWhatIfChanges(scenario.changes.slice())
		},
		async deleteSavedScenario(scenario) {
			try {
				await axios.delete(this.savedScenariosUrl(scenario.id))
				if (this.savedScenarios.activeId === scenario.id) {
					this.savedScenarios.activeId = null
				}
				await this.loadSavedScenarios()
			} catch (error) {
				showError(error.response?.data?.error || t('The scenario could not be deleted.'))
			}
		},
		exitWhatIf() {
			this.whatIfRequest++
			this.whatIf = { ...this.whatIf, active: false, changes: [], result: null, loading: false, error: '', fixes: null, fixesLoading: false, editorTaskId: null, confirmingApply: false }
		},
		onTaskClick(task) {
			if (this.suppressTaskClick) {
				this.suppressTaskClick = false
				return
			}
			if (this.whatIf.active) {
				this.openWhatIfEditor(task)
			}
		},
		onBarPointerDown(e, task, mode) {
			if (!this.whatIf.active || task.isDone || (e.button !== undefined && e.button !== 0)) return
			// The card takes the pointer, so the timeline does not scroll underneath it
			e.stopPropagation()
			this.barDrag = { taskId: task.id, mode, pointerId: e.pointerId, startX: e.clientX, deltaDays: 0, moved: false }
			try {
				e.currentTarget.setPointerCapture(e.pointerId)
			} catch (err) {
				// ignore
			}
		},
		onBarPointerMove(e) {
			const drag = this.barDrag
			if (!drag || drag.pointerId !== e.pointerId) return
			const dx = e.clientX - drag.startX
			if (!drag.moved && Math.abs(dx) < DRAG_THRESHOLD_PX) return
			drag.moved = true
			drag.deltaDays = Math.round(dx / this.dayWidth)
		},
		onBarPointerUp(e) {
			const drag = this.barDrag
			if (!drag || drag.pointerId !== e.pointerId) return
			this.barDrag = null
			if (!drag.moved) return
			// A drag is not a click: keep the editor closed
			this.suppressTaskClick = true
			setTimeout(() => { this.suppressTaskClick = false }, 0)

			const task = this.effectiveTasks.find(candidate => String(candidate.id) === String(drag.taskId))
			if (!task || !drag.deltaDays) return
			let changes = []
			if (drag.mode === 'resize') {
				const change = changeForResize(task, drag.deltaDays)
				changes = change ? [change] : []
			} else {
				const result = changesForMove(task, drag.deltaDays, this.incomingDependencies(task))
				if (result.reason) {
					showWarning(result.reason)
					return
				}
				changes = result.changes
			}
			if (changes.length) {
				this.setWhatIfChanges(changes.reduce((list, change) => addChange(list, change), this.whatIf.changes))
			}
		},
		incomingDependencies(task) {
			return (this.whatIf.result?.dependencies || [])
				.filter(dep => String(dep.successorId) === String(task.id))
				.map(dep => {
					const predecessor = this.effectiveTasks.find(candidate => String(candidate.id) === String(dep.predecessorId))
					return predecessor ? { predecessorId: dep.predecessorId, predecessorEndDate: predecessor.endDate, overlapDays: dep.overlapDays || 0 } : null
				})
				.filter(Boolean)
		},
		barDragHint(task) {
			const drag = this.barDrag
			if (drag.mode === 'resize') {
				const length = Math.max(1, task.durationDays + drag.deltaDays)
				return t('Ends {date} · {duration}', { date: this.formatDate(shiftDate(task.startDate, length - 1)), duration: formatDays(length) })
			}
			return t('Starts {date} ({shift})', { date: this.formatDate(shiftDate(task.startDate, drag.deltaDays)), shift: formatShiftBadge(drag.deltaDays) })
		},
		openWhatIfEditor(task) {
			this.whatIf.editorTaskId = task.id
		},
		addWhatIfChange(change) {
			this.setWhatIfChanges(addChange(this.whatIf.changes, change))
		},
		addWhatIfFix(fix) {
			let changes = this.whatIf.changes
			for (const change of fix.changes) {
				changes = addChange(changes, change, { mergeDelays: false })
			}
			this.setWhatIfChanges(changes)
		},
		removeWhatIfChange(index) {
			this.setWhatIfChanges(this.whatIf.changes.filter((_, i) => i !== index))
		},
		setWhatIfChanges(changes) {
			const previous = this.whatIf.changes
			this.whatIf.changes = changes
			this.runWhatIf(previous)
		},
		/**
		 * Recalculate the scenario. A change the server rejects is taken back, so the list
		 * always matches what is shown. Only the latest request updates the screen.
		 * @param {Array|null} previousChanges the list to go back to when the server rejects the new one
		 */
		async runWhatIf(previousChanges = null) {
			const request = ++this.whatIfRequest
			this.whatIf.loading = true
			this.whatIf.error = ''
			try {
				const { data } = await axios.post(this.whatIfUrl(), { changes: this.whatIf.changes })
				if (request !== this.whatIfRequest) return
				this.whatIf.result = data
				this.loadWhatIfFixes(request, data)
			} catch (error) {
				if (request !== this.whatIfRequest) return
				const message = error.response?.data?.error || t('The scenario could not be calculated.')
				if (error.response?.status === 400 && previousChanges) {
					this.whatIf.changes = previousChanges
					showError(message)
				} else {
					this.whatIf.error = message
				}
			} finally {
				if (request === this.whatIfRequest) {
					this.whatIf.loading = false
				}
			}
		},
		async loadWhatIfFixes(request, result) {
			const slip = result.impact?.planning?.minimumStartShiftDays || 0
			if (slip <= 0) {
				this.whatIf.fixes = { slipDays: slip, suggestions: [] }
				return
			}
			this.whatIf.fixesLoading = true
			try {
				const { data } = await axios.post(this.whatIfUrl('/suggestions'), { changes: this.whatIf.changes })
				if (request === this.whatIfRequest) {
					this.whatIf.fixes = data
				}
			} catch (error) {
				if (request === this.whatIfRequest) {
					this.whatIf.fixes = { slipDays: slip, suggestions: [] }
				}
			} finally {
				if (request === this.whatIfRequest) {
					this.whatIf.fixesLoading = false
				}
			}
		},
		async applyWhatIf() {
			this.whatIf.applying = true
			try {
				const { data } = await axios.post(this.whatIfUrl('/apply'), {
					changes: this.whatIf.changes,
					expectedDeckCardUpdates: this.whatIf.result.impact.deckCardUpdates,
				})
				this.whatIf.confirmingApply = false
				this.exitWhatIf()
				if (data.mismatches?.length) {
					showWarning(n('Scenario applied, but %n card does not match the preview. Please check the timeline.', 'Scenario applied, but %n cards do not match the preview. Please check the timeline.', data.mismatches.length))
				} else {
					showSuccess(data.deckCardsUpdated
						? n('Scenario applied: %n Deck card updated', 'Scenario applied: %n Deck cards updated', data.deckCardsUpdated)
						: t('Scenario applied'))
				}
				await this.loadItems()
			} catch (error) {
				this.whatIf.confirmingApply = false
				showError(error.response?.data?.error || t('The scenario could not be applied.'))
				if (error.response?.status === 409) {
					this.runWhatIf()
				}
			} finally {
				this.whatIf.applying = false
			}
		},
		getStatusLabel(status) {
			switch (status) {
			case 'behind_at_risk':
				return t('At risk')
			case 'attention_needed':
				return t('Attention')
			case 'completed':
				return t('Done')
			case 'not_started':
				return t('Not started')
			case 'on_track':
			default:
				return t('On track')
			}
		},
		getStatusClass(status, isDone = false) {
			if (isDone) return 'status-pill--completed'
			switch (status) {
			case 'behind_at_risk':
				return 'status-pill--at-risk'
			case 'attention_needed':
				return 'status-pill--attention'
			case 'not_started':
				return 'status-pill--not-started'
			case 'on_track':
			default:
				return 'status-pill--on-track'
			}
		},
		getTaskStatusLabel(task) {
			if (task.isDone) return t('Done')
			return this.getStatusLabel(task.status)
		},
		hasPhaseSchedule(phase) {
			return Boolean(phase?.startDate && phase?.endDate)
		},
		getPhaseDurationDays(phase) {
			if (!this.hasPhaseSchedule(phase)) return 0
			const s = this.parseDateOnly(phase.startDate)
			const e = this.parseDateOnly(phase.endDate)
			return Math.max(1, Math.floor((e - s) / (1000 * 60 * 60 * 24)) + 1)
		},
		formatPhaseDuration(phase) {
			const days = this.getPhaseDurationDays(phase)
			const weeks = days / 7
			if (weeks < 1) return t('{n}d', { n: days })
			const fixed = Math.abs(weeks - Math.round(weeks)) < 1e-9 ? String(Math.round(weeks)) : weeks.toFixed(1)
			return t('{n}w', { n: formatNumber(Number(fixed)) })
		},
		getPhaseBarStyle(phase) {
			const { start } = this.timelineRange
			const pStart = this.parseDateOnly(phase.startDate)
			const pEnd = this.parseDateOnly(phase.endDate)
			const offsetDays = Math.floor((pStart - start) / (1000 * 60 * 60 * 24))
			const durationDays = Math.max(1, Math.floor((pEnd - pStart) / (1000 * 60 * 60 * 24)) + 1)
			const leftPx = offsetDays * this.dayWidth
			const widthPx = durationDays * this.dayWidth
			const color = phase.color || '#3b82f6'
			return {
				left: `${leftPx}px`,
				width: `${widthPx}px`,
				borderColor: color,
				backgroundColor: `${color}25`,
			}
		},
		getPhaseMilestoneStyle(phase) {
			const { start } = this.timelineRange
			const dateStr = phase.milestone?.date || phase.endDate
			const mDate = this.parseDateOnly(dateStr)
			const offsetDays = Math.floor((mDate - start) / (1000 * 60 * 60 * 24))
			const leftPx = offsetDays * this.dayWidth
			return {
				left: `${leftPx}px`,
			}
		},
		getTaskBarStyle(task, phase) {
			const { start } = this.timelineRange
			const tStart = this.parseDateOnly(task.startDate)
			const tEnd = this.parseDateOnly(task.endDate)
			let offsetDays = Math.floor((tStart - start) / (1000 * 60 * 60 * 24))
			let durationDays = Math.max(1, Math.floor((tEnd - tStart) / (1000 * 60 * 60 * 24)) + 1)
			// Follow the pointer while the card is dragged; the scenario recalculates on release
			if (this.barDrag && String(this.barDrag.taskId) === String(task.id)) {
				if (this.barDrag.mode === 'move') {
					offsetDays += this.barDrag.deltaDays
				} else {
					durationDays = Math.max(1, durationDays + this.barDrag.deltaDays)
				}
			}
			const leftPx = offsetDays * this.dayWidth
			const widthPx = durationDays * this.dayWidth
			const color = phase?.color || '#3b82f6'
			return {
				left: `${leftPx}px`,
				width: `${widthPx}px`,
				backgroundColor: color,
				'--bar-color': color,
			}
		},
		getTaskBarTitle(task) {
			const vars = { label: task.label, start: this.formatDate(task.startDate), end: this.formatDate(task.endDate), n: task.durationDays }
			if (this.whatIf.active && task.whatIf) {
				const info = task.whatIf
				const parts = [t('{label}: {start} – {end} ({n}d)', vars)]
				if (info.startShiftDays || info.endShiftDays) {
					parts.push(t('Live plan: {start} – {end}', { start: this.formatDate(info.baselineStartDate), end: this.formatDate(info.baselineEndDate) }))
				}
				if (info.isCritical) {
					parts.push(t('On the critical path'))
				} else if (info.floatDays !== null) {
					parts.push(t('Can slip {duration}', { duration: formatDays(info.floatDays) }))
				}
				if (!task.isDone) {
					parts.push(t('Click to change it in the scenario'))
				}
				return parts.join(' • ')
			}
			const status = this.getTaskStatusLabel(task)
			const delay = task.delayDays > 0 ? ' ' + t('• Delayed by +{delay}', { delay: this.formatDelayBadge(task.delayDays) }) : ''
			return t('{label}: {start} – {end} ({n}d) • {status}{delay}', { ...vars, status, delay })
		},
		isSystemItem(item) {
			return !!(item && item.systemKey)
		},
		isLegacySystemItem(item) {
			const key = String(item?.systemKey || '').trim()
			return ['request_date', 'process_completed', 'prep_time', 'deck_schedule'].includes(key)
		},
		itemKey(item) {
			const sys = String(item?.systemKey || '').trim()
			if (sys) return `sys-${sys}`
			return `id-${item?.id}`
		},
		canEditItem(item) {
			return !this.isSystemItem(item) && typeof item?.id === 'number'
		},
		isMilestone(item) {
			return String(item?.itemType || 'phase') === 'milestone'
		},
		isOngoing(item) {
			if (this.isMilestone(item)) return false
			return !String(item?.endDate || '').trim()
		},
		async loadItems() {
			this.loading = true
			try {
				const timelineUrl = generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline`)
				const summaryUrl = generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline/summary`)
				const [timelineRes, summaryRes] = await Promise.all([
					axios.get(timelineUrl).catch(() => ({ data: [] })),
					axios.get(summaryUrl).catch(() => ({ data: null })),
				])
				this.allItems = timelineRes.data || []
				this.timelineSummary = summaryRes.data || null
			} catch (error) {
				console.error('Error loading timeline data:', error)
			} finally {
				this.loading = false
			}
		},
		onSaveDesiredDate(dateStr) {
			return this.saveTimelineDate('desiredStart', 'desired_start_date', dateStr, 'desired start date')
		},
		onSaveActualDate(dateStr) {
			return this.saveTimelineDate('actualStart', 'actual_start_date', dateStr, 'actual start date')
		},
		onSaveHandoverDate(dateStr) {
			return this.saveTimelineDate('handover', 'actual_handover_date', dateStr, 'handover date')
		},
		onSaveEndDate(dateStr) {
			return this.saveTimelineDate('end', 'actual_end_date', dateStr, 'end date')
		},
		/**
		 * Saves one typed timeline date. A refusal (400) shows under that
		 * date's card; anything else is a toast.
		 */
		async saveTimelineDate(field, param, dateStr, label) {
			this.savingDesiredDate = true
			try {
				const url = generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline/planning`)
				const response = await axios.put(url, { [param]: dateStr || null })
				this.dateRefusal = null
				if (response.data?.summary) {
					this.timelineSummary = response.data.summary
				} else {
					await this.loadItems()
				}
			} catch (error) {
				console.error(`Error updating ${label}:`, error)
				const message = error.response?.data?.error
				if (error.response?.status === 400 && message) {
					this.dateRefusal = { field, message }
				} else {
					const failed = {
						desiredStart: t('Could not save the desired start date. Please try again.'),
						actualStart: t('Could not save the actual start date. Please try again.'),
						handover: t('Could not save the handover date. Please try again.'),
						end: t('Could not save the end date. Please try again.'),
					}
					showError(message || failed[field])
				}
			} finally {
				this.savingDesiredDate = false
			}
		},
		async onSaveExecutionWeeks(weeks) {
			this.savingDesiredDate = true
			try {
				const url = generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline/planning`)
				await axios.put(url, { execution_weeks: weeks })
				await this.loadItems()
			} catch (error) {
				console.error('Error updating execution weeks:', error)
				showError(error.response?.data?.error || t('Could not save weeks on site. Please try again.'))
			} finally {
				this.savingDesiredDate = false
			}
		},
		async onSavePrepWeeks(weeks) {
			this.savingDesiredDate = true
			try {
				const url = generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline/planning`)
				const response = await axios.put(url, {
					required_preparation_weeks: weeks,
				})
				if (response.data?.summary) {
					this.timelineSummary = response.data.summary
				}
				await this.loadItems()
			} catch (error) {
				console.error('Error updating preparation weeks:', error)
				showError(error.response?.data?.error || t('Could not save the preparation weeks. Please try again.'))
			} finally {
				this.savingDesiredDate = false
			}
		},
		formatDate(dateStr) {
			if (!dateStr) return '-'
			const date = this.parseDateOnly(dateStr)
			const day = date.getDate().toString().padStart(2, '0')
			const month = (date.getMonth() + 1).toString().padStart(2, '0')
			const year = date.getFullYear().toString().slice(-2)
			return t('{day}/{month}/{year}', { day, month, year })
		},
		formatItemDates(item) {
			if (!item) return '-'
			const futureHint = this.formatFutureStartHint(item)
			if (this.isMilestone(item)) {
				return futureHint
					? t('{span} • {hint}', { span: this.formatDate(item.startDate), hint: futureHint })
					: this.formatDate(item.startDate)
			}
			const start = this.formatDate(item.startDate)
			const end = this.isOngoing(item) ? t('Ongoing') : this.formatDate(item.endDate)
			const span = t('{start} – {end}', { start, end })
			return futureHint
				? t('{span} • {hint}', { span, hint: futureHint })
				: span
		},
		formatItemBadge(item) {
			if (this.isMilestone(item)) return t('Milestone')
			return this.formatWeeks(item)
		},
		parseDateOnly(value) {
			if (!value) return this.toDateOnly(new Date())
			return new Date(`${value}T00:00:00`)
		},
		toDateOnly(date) {
			const d = new Date(date)
			d.setHours(0, 0, 0, 0)
			return d
		},
		getDaysUntilStart(item) {
			if (!item?.startDate) return null
			const today = this.toDateOnly(new Date())
			const start = this.parseDateOnly(item.startDate)
			const diff = Math.floor((start - today) / (1000 * 60 * 60 * 24))
			return diff > 0 ? diff : null
		},
		formatWeekCountFromDays(days) {
			const weeks = days / 7
			const fixed = Math.abs(weeks - Math.round(weeks)) < 1e-9 ? String(Math.round(weeks)) : weeks.toFixed(1)
			return n('%n week', '%n weeks', Number(fixed))
		},
		formatFutureStartHint(item) {
			const days = this.getDaysUntilStart(item)
			if (!days) return ''
			return t('Starts in {weeks}', { weeks: this.formatWeekCountFromDays(days) })
		},
		getIsoWeekInfo(date) {
			return getIsoWeekInfo(date)
		},
		getBarStyle(item) {
			const { start } = this.timelineRange
			const itemStart = this.parseDateOnly(item.startDate)
			const today = this.toDateOnly(new Date())
			const rawEnd = String(item?.endDate || '').trim()
			const itemEnd = rawEnd ? this.parseDateOnly(rawEnd) : (today < itemStart ? itemStart : today)
			const offsetDays = Math.floor((itemStart - start) / (1000 * 60 * 60 * 24))
			const durationDays = Math.floor((itemEnd - itemStart) / (1000 * 60 * 60 * 24)) + 1
			const leftPx = offsetDays * this.dayWidth
			const color = item.color || '#3b82f6'
			return {
				left: `${leftPx}px`,
				width: `${Math.max(1, durationDays) * this.dayWidth}px`,
				backgroundColor: color,
				'--bar-color': color,
			}
		},
		getMilestoneStyle(item) {
			const { start } = this.timelineRange
			const itemDate = this.parseDateOnly(item.startDate)
			const offsetDays = Math.floor((itemDate - start) / (1000 * 60 * 60 * 24))
			const leftPx = offsetDays * this.dayWidth
			const color = item.color || '#0f172a'
			return {
				left: `${leftPx}px`,
				'--marker-color': color,
			}
		},
		getDurationDays(item) {
			const start = this.parseDateOnly(item.startDate)
			if (this.isMilestone(item)) return 1
			const today = this.toDateOnly(new Date())
			const rawEnd = String(item?.endDate || '').trim()
			const end = rawEnd ? this.parseDateOnly(rawEnd) : (today < start ? start : today)
			return Math.max(1, Math.floor((end - start) / (1000 * 60 * 60 * 24)) + 1)
		},
		formatWeeks(item) {
			const days = this.getDurationDays(item)
			const weeks = days / 7
			if (weeks < 1) return t('{n}d', { n: days })
			const fixed = Math.abs(weeks - Math.round(weeks)) < 1e-9 ? String(Math.round(weeks)) : weeks.toFixed(1)
			return t('{n}w', { n: formatNumber(Number(fixed)) })
		},
		formatWeeksLabel(item) {
			const days = this.getDurationDays(item)
			const weeks = days / 7
			const fixed = Math.abs(weeks - Math.round(weeks)) < 1e-9 ? String(Math.round(weeks)) : weeks.toFixed(1)
			return n('{weeks} (%n day)', '{weeks} (%n days)', days, { weeks: n('%n week', '%n weeks', Number(fixed)) })
		},
		barTitle(item) {
			const futureHint = this.formatFutureStartHint(item)
			if (this.isMilestone(item)) {
				return futureHint
					? t('{label}: {start} ({hint})', { label: item.label, start: this.formatDate(item.startDate), hint: futureHint })
					: t('{label}: {date}', { label: item.label, date: this.formatDate(item.startDate) })
			}
			const vars = {
				label: item.label,
				start: this.formatDate(item.startDate),
				end: this.isOngoing(item) ? t('Ongoing') : this.formatDate(item.endDate),
				duration: this.formatWeeksLabel(item),
			}
			return futureHint
				? t('{label}: {start} - {end} ({duration}) ({hint})', { ...vars, hint: futureHint })
				: t('{label}: {start} - {end} ({duration})', vars)
		},
		openAddModal() {
			this.editingItem = null
			this.form = { label: '', itemType: 'phase', startDate: '', endDate: '', isOngoing: false, color: '#3b82f6' }
			this.showModal = true
		},
		openEditModal(item) {
			if (!this.canEditItem(item)) {
				return
			}
			this.editingItem = item
			const type = String(item?.itemType || 'phase')
			this.form = {
				label: item.label,
				itemType: type === 'milestone' ? 'milestone' : 'phase',
				startDate: item.startDate,
				endDate: item.endDate || '',
				isOngoing: type !== 'milestone' && !String(item?.endDate || '').trim(),
				color: item.color || '#3b82f6',
			}
			this.showModal = true
		},
		openDeckTaskModal(task) {
			if (!task?.deckCardId || task.isDone) {
				return
			}
			this.editingItem = task
			this.form = {
				label: task.label,
				itemType: 'phase',
				startDate: task.startDate,
				endDate: task.endDate,
				isOngoing: false,
				color: '#3b82f6',
			}
			this.showModal = true
		},
		closeModal() {
			this.showModal = false
			this.editingItem = null
		},
		async saveItem() {
			if (!this.canSave) return
			if (this.form.itemType === 'phase' && this.form.isOngoing) {
				this.form.endDate = ''
			}
			this.saving = true
			try {
				const baseUrl = generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline`)
				const payload = {
					label: this.form.label,
					itemType: this.form.itemType,
					startDate: this.form.startDate,
					endDate: this.form.itemType === 'milestone' ? this.form.startDate : (this.form.isOngoing ? '' : this.form.endDate),
					color: this.form.color,
				}
				if (this.isEditingDeckTask) {
					await axios.put(`${baseUrl}/cards/${this.editingItem.deckCardId}`, {
						startDate: this.form.startDate,
						endDate: this.form.endDate,
					})
				} else if (this.editingItem) {
					await axios.put(`${baseUrl}/${this.editingItem.id}`, payload)
				} else {
					await axios.post(baseUrl, payload)
				}
				this.closeModal()
				await this.loadItems()
			} catch (error) {
				console.error('Error saving timeline item:', error)
				showError(error.response?.data?.error || t('Could not save the timeline item. Please try again.'))
			} finally {
				this.saving = false
			}
		},
		async confirmDelete(item) {
			if (this.isSystemItem(item)) return
			if (!confirm(t('Are you sure you want to delete "{label}"?', { label: item.label }))) return
			try {
				const url = generateUrl(`/apps/projectcreatoraio/api/v1/projects/${this.projectId}/timeline/${item.id}`)
				await axios.delete(url)
				await this.loadItems()
			} catch (error) {
				console.error('Error deleting timeline item:', error)
			}
		},
		navigatePrev() {
			const monthPx = 30 * this.dayWidth
			this.scrollBy(-monthPx)
		},
		navigateNext() {
			const monthPx = 30 * this.dayWidth
			this.scrollBy(monthPx)
		},
		/**
		 * The element that scrolls the dates sideways, and the width of the date
		 * area that is visible between the pinned columns.
		 */
		getTimelineScroller() {
			const grid = this.$refs.scrollEl
			const main = this.$refs.mainEl
			if (!grid || !main) return null
			// Narrow screens stack the columns and the date column scrolls by itself
			if (getComputedStyle(main).overflowX === 'auto') {
				return { el: main, width: main.clientWidth }
			}
			const pinned = ['sidebarEl', 'statusEl', 'actionsEl']
				.reduce((sum, ref) => sum + (this.$refs[ref]?.offsetWidth || 0), 0)
			return { el: grid, width: Math.max(0, grid.clientWidth - pinned) }
		},
		navigateToday() {
			const scroller = this.getTimelineScroller()
			if (!scroller) return
			const containerWidth = scroller.width || 400
			const target = Math.max(0, this.todayOffset - containerWidth / 2)
			scroller.el.scrollLeft = target
		},
		navigateToDate(dateStr) {
			if (!dateStr) return
			const { start } = this.timelineRange
			const d = this.parseDateOnly(dateStr)
			const offsetDays = Math.floor((d - start) / (1000 * 60 * 60 * 24))
			const offsetPx = offsetDays * this.dayWidth
			const el = this.getTimelineScroller()?.el
			if (!el) return
			try {
				el.scrollTo({ left: Math.max(0, offsetPx - 60), behavior: 'smooth' })
			} catch (e) {
				el.scrollLeft = Math.max(0, offsetPx - 60)
			}
		},
		scrollBy(px) {
			const el = this.getTimelineScroller()?.el
			if (!el) return
			el.scrollLeft = Math.max(0, el.scrollLeft + px)
		},
		// Measure the width the dates can use; dayWidth follows through fitDayWidth.
		fitTimeline() {
			const width = this.getTimelineScroller()?.width || 0
			if (Math.abs(width - this.availableWidth) >= 1) this.availableWidth = width
		},
		setZoom(nextDayWidth) {
			const scroller = this.getTimelineScroller()
			if (!scroller) {
				this.zoomDayWidth = nextDayWidth
				return
			}
			const { el, width } = scroller
			const oldDayWidth = this.dayWidth
			const centerPx = el.scrollLeft + width / 2
			const centerDays = oldDayWidth > 0 ? centerPx / oldDayWidth : 0
			this.zoomDayWidth = nextDayWidth
			this.$nextTick(() => {
				const target = Math.max(0, centerDays * this.dayWidth - width / 2)
				el.scrollLeft = target
			})
		},
		zoomIn() {
			this.setZoom(ZOOM_LEVELS.find(level => level > this.dayWidth) ?? ZOOM_LEVELS[ZOOM_LEVELS.length - 1])
		},
		zoomOut() {
			const step = [...ZOOM_LEVELS].reverse().find(level => level < this.dayWidth) ?? ZOOM_LEVELS[0]
			// Below the fitted zoom means back to fitting, as when the page opens, so a narrower window fits again.
			this.setZoom(step < this.fitDayWidth ? Math.min(DEFAULT_DAY_WIDTH, this.fitDayWidth) : step)
		},
		onPointerDown(e) {
			if (e.button !== undefined && e.button !== 0) return
			const el = this.getTimelineScroller()?.el
			if (!el) return
			// Dragging starts once the pointer moves, so a plain click still reaches the bar under it
			this.dragPointerId = e.pointerId
			this.dragStartX = e.clientX
			this.dragStartScrollLeft = el.scrollLeft
		},
		onPointerMove(e) {
			this.updateHoverGuide(e)
			if (this.dragPointerId !== e.pointerId) return
			const el = this.getTimelineScroller()?.el
			if (!el) return
			const dx = e.clientX - this.dragStartX
			if (!this.isDragging) {
				if (Math.abs(dx) < DRAG_THRESHOLD_PX) return
				this.isDragging = true
				this.$refs.hoverGuide?.clear()
				try {
					e.currentTarget.setPointerCapture(e.pointerId)
				} catch (err) {
					// ignore
				}
			}
			e.preventDefault()
			el.scrollLeft = Math.max(0, this.dragStartScrollLeft - dx)
		},
		onPointerUp() {
			this.isDragging = false
			this.dragPointerId = null
		},
		onPointerLeave() {
			this.onPointerUp()
			this.$refs.hoverGuide?.clear()
		},
		updateHoverGuide(e) {
			const guide = this.$refs.hoverGuide
			const timelineEl = this.$refs.timelineEl
			if (!guide || !timelineEl) return
			// Touch has no hover, and the guide would just jitter while panning
			if (e.pointerType !== 'mouse' || this.isDragging) {
				guide.clear()
				return
			}
			guide.setPointerX(e.clientX - timelineEl.getBoundingClientRect().left)
		},
	},
}
</script>

<style scoped>
.timeline-v2 {
	display: flex;
	flex-direction: column;
	gap: 20px;
	padding: 8px 0;
}

.timeline-v2__header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 20px;
	flex-wrap: wrap;
}

.title-with-badge {
	display: flex;
	align-items: center;
	gap: 12px;
}

.timeline-v2__title {
	margin: 0;
	font-size: 22px;
	font-weight: 700;
}

.delay-warning-badge {
	display: inline-flex;
	align-items: center;
	gap: 5px;
	background: rgba(239, 68, 68, 0.12);
	color: #dc2626;
	border: 1px solid rgba(239, 68, 68, 0.3);
	padding: 3px 10px;
	border-radius: 99px;
	font-size: 11px;
	font-weight: 800;
}

.timeline-v2__subtitle {
	margin: 4px 0 0;
	font-size: 14px;
	color: var(--color-text-maxcontrast);
}

.timeline-v2__controls {
	display: flex;
	align-items: center;
	gap: 10px;
	flex-wrap: wrap;
}

.whatif-btn {
	font-weight: 700;
	color: #3b82f6 !important;
}

.control-group {
	display: flex;
	align-items: center;
	gap: 2px;
	padding: 4px;
	background: var(--color-background-dark);
	border: 1px solid var(--color-border);
	border-radius: 14px;
}

.zoom-indicator {
	font-size: 11px;
	font-weight: 700;
	color: var(--color-text-maxcontrast);
	padding: 0 8px;
	min-width: 50px;
	text-align: center;
}

.timeline-v2__container {
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: 20px;
	overflow: hidden;
	box-shadow: 0 4px 24px rgba(0, 0, 0, 0.05);
}

.timeline-v2__loading,
.timeline-v2__empty {
	padding: 80px 40px;
	text-align: center;
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16px;
	color: var(--color-text-maxcontrast);
}

.timeline-v2__empty h4 {
	margin: 0;
	font-size: 18px;
	color: var(--color-main-text);
}

.timeline-v2__empty p {
	margin: 0 0 8px;
	max-width: 300px;
	line-height: 1.5;
}

.empty-icon {
	color: var(--color-background-darker);
}

/* The grid, with the What-If panel beside it while a scenario is open */
.timeline-v2__workspace {
	display: flex;
	align-items: stretch;
}

.timeline-v2__workspace > .gantt-v2 {
	flex: 1;
	min-width: 0;
}

/* Gantt V2 Grid Layout */
.gantt-v2 {
	display: grid;
	/* The date column is as wide as the timeline; the grid scrolls in both directions */
	grid-template-columns: 280px minmax(max-content, 1fr) 110px;
	max-height: calc(100vh - var(--header-height, 50px) - 24px);
	overflow: auto;
	border-bottom: 1px solid var(--color-border);
	transition: background 0.2s ease;
}

.gantt-v2--admin {
	grid-template-columns: 280px minmax(max-content, 1fr) 110px 80px;
}

/* Side columns stay pinned while the dates scroll sideways */
.gantt-v2__sidebar,
.gantt-v2__status,
.gantt-v2__actions {
	position: sticky;
	z-index: 30;
}

.gantt-v2__sidebar {
	left: 0;
}

.gantt-v2__status {
	right: 0;
}

.gantt-v2--admin .gantt-v2__status {
	right: 80px;
}

.gantt-v2__actions {
	right: 0;
}

.gantt-v2--simulating {
	background: rgba(59, 130, 246, 0.02);
}

.gantt-v2__header-cell {
	position: sticky;
	top: 0;
	z-index: 1;
	display: flex;
	align-items: center;
	padding: 0 16px;
	background: var(--color-background-dark);
	border-bottom: 1px solid var(--color-border);
	font-size: 12px;
	font-weight: 800;
	text-transform: uppercase;
	letter-spacing: 0.05em;
	color: var(--color-text-maxcontrast);
}

.gantt-v2__header-cell--center {
	justify-content: center;
}

/* Sidebar / Phase List */
.gantt-v2__sidebar {
	border-right: 1px solid var(--color-border);
	background: var(--color-main-background);
}

.phase-row {
	display: flex;
	align-items: center;
	padding: 0 16px;
	border-bottom: 1px solid var(--color-border);
	background: var(--color-main-background);
	box-sizing: border-box;
	transition: background 0.15s ease;
}

.phase-row:hover {
	background: var(--color-background-hover);
}

/* System Planning Row */
.phase-row--system-planning {
	min-height: 76px;
	height: 76px;
	box-sizing: border-box;
	background: rgba(59, 130, 246, 0.05);
	border-left: 3px solid #3b82f6;
	cursor: default;
}

.sp-sidebar-badge {
	width: 20px;
	height: 20px;
	border-radius: 50%;
	background: #3b82f6;
	color: #ffffff;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 11px;
	font-weight: 800;
	margin-right: 8px;
	flex-shrink: 0;
}

.sp-sidebar-icon {
	display: flex;
	align-items: center;
	color: #3b82f6;
	margin-right: 8px;
	flex-shrink: 0;
}

/* Phase Header Row in Sidebar */
.phase-row--phase-header {
	border-left: 4px solid #3b82f6;
	background: var(--color-background-hover);
	cursor: pointer;
	user-select: none;
}

.phase-row--phase-header:hover {
	background: var(--color-background-dark);
}

.phase-toggle-btn {
	background: none;
	border: none;
	padding: 4px;
	margin-right: 4px;
	cursor: pointer;
	color: var(--color-text-maxcontrast);
	display: flex;
	align-items: center;
	justify-content: center;
	border-radius: 4px;
	transition: background 0.15s ease;
}

.phase-toggle-btn:hover {
	background: rgba(0, 0, 0, 0.08);
	color: var(--color-main-text);
}

.phase-order-badge {
	width: 20px;
	height: 20px;
	border-radius: 50%;
	color: #ffffff;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 11px;
	font-weight: 800;
	margin-right: 8px;
	flex-shrink: 0;
}

/* Task Child Row in Sidebar */
.phase-row--task-child {
	padding-left: 32px;
	background: var(--color-main-background);
}

.phase-row--task-child:hover {
	background: var(--color-background-hover);
}

.task-tree-indicator {
	position: relative;
	width: 20px;
	height: 100%;
	margin-right: 4px;
	flex-shrink: 0;
}

.tree-line-v {
	position: absolute;
	left: 8px;
	top: 0;
	bottom: 0;
	width: 1px;
	background: var(--color-border);
}

.tree-line-h {
	position: absolute;
	left: 8px;
	top: 50%;
	width: 10px;
	height: 1px;
	background: var(--color-border);
}

.task-deck-icon {
	display: flex;
	align-items: center;
	color: var(--color-primary-element);
	margin-right: 6px;
	flex-shrink: 0;
	opacity: 0.85;
}

.task-name {
	font-size: 13px;
	font-weight: 600;
	color: var(--color-main-text);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.task-name--done {
	text-decoration: line-through;
	opacity: 0.7;
}

.task-name--delayed {
	color: #dc2626;
	font-weight: 700;
}

.task-delay-tag,
.task-shift-tag {
	font-size: 10px;
	font-weight: 800;
	background: #ef4444;
	color: #ffffff;
	padding: 1px 6px;
	border-radius: 99px;
	white-space: nowrap;
}

.task-shift-tag--earlier {
	background: #059669;
}

.drag-handle {
	cursor: grab;
	padding: 8px 4px;
	margin-right: 8px;
	color: var(--color-text-lighter);
	display: flex;
	align-items: center;
}

.phase-row__content {
	flex: 1;
	min-width: 0;
}

.phase-row__top {
	display: flex;
	justify-content: space-between;
	align-items: baseline;
	gap: 8px;
}

.phase-row__name {
	font-weight: 700;
	font-size: 13px;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	color: var(--color-main-text);
}

.phase-row__duration {
	font-size: 10px;
	font-weight: 800;
	background: var(--color-background-darker);
	padding: 2px 6px;
	border-radius: 99px;
	color: var(--color-text-maxcontrast);
}

.phase-row__dates {
	font-size: 11px;
	color: var(--color-text-maxcontrast);
	margin-top: 2px;
}

/* Timeline / Main Area */
.gantt-v2__main {
	cursor: grab;
	background-color: var(--color-main-background);
}

.gantt-v2__main--dragging {
	cursor: grabbing;
	user-select: none;
}

.gantt-v2__timeline {
	position: relative;
	min-height: 100%;
}

.gantt-v2__timeline-header {
	position: sticky;
	top: 0;
	z-index: 20;
	background: var(--color-background-dark);
	border-bottom: 1px solid var(--color-border);
}

.year-row, .month-row, .week-row {
	display: flex;
	border-bottom: 1px solid var(--color-border);
}

.year-label, .month-label, .week-label {
	display: flex;
	align-items: center;
	justify-content: center;
	border-right: 1px solid var(--color-border);
	white-space: nowrap;
	overflow: hidden;
}

.year-label { font-size: 13px; font-weight: 800; height: 32px; background: rgba(0,0,0,0.02); }
.month-label { font-size: 11px; font-weight: 600; height: 26px; }
.week-label { font-size: 9px; font-weight: 700; height: 22px; color: var(--color-text-lighter); }

.gantt-v2__content {
	position: relative;
	padding-bottom: 1px;
}

.gantt-v2__grid-lines {
	position: absolute;
	top: 0;
	left: 0;
	right: 0;
	bottom: 0;
	display: flex;
	pointer-events: none;
}

.grid-column {
	border-right: 1px solid var(--color-border);
	opacity: 0.3;
	height: 100%;
}

/* Week start lines and weekend columns, drawn as repeating backgrounds */
.gantt-v2__week-lines,
.gantt-v2__weekend-shading {
	position: absolute;
	inset: 0;
	background-repeat: repeat-x;
	pointer-events: none;
}

.gantt-v2__week-lines {
	opacity: 0.35;
}

.gantt-v2__weekend-shading {
	opacity: 0.5;
}

/* SVG Dependency Lines */
.timeline-dependencies-svg {
	position: absolute;
	top: 0;
	left: 0;
	pointer-events: none;
	z-index: 4;
}

.dependency-line {
	fill: none;
	stroke: #94a3b8;
	stroke-width: 1.5;
	stroke-linejoin: round;
	stroke-linecap: round;
	opacity: 0.8;
	transition: stroke 0.2s ease;
}

.dependency-line--active {
	stroke: #3b82f6;
	stroke-width: 2;
}

.dependency-line--delayed {
	stroke: #ef4444;
	stroke-dasharray: 4 2;
	stroke-width: 2;
}

/* Canvas Rows */
.timeline-row {
	display: flex;
	align-items: center;
	border-bottom: 1px solid var(--color-border);
	position: relative;
	box-sizing: border-box;
}

.timeline-row--phase-header {
	background: rgba(0, 0, 0, 0.015);
}

.timeline-row--task-child {
	background: var(--color-main-background);
}

/* Phase Summary Bar & Milestone */
.phase-summary-bar {
	position: absolute;
	top: 50%;
	transform: translateY(-50%);
	height: 18px;
	border-radius: 6px;
	border: 2px solid #3b82f6;
	display: flex;
	align-items: center;
	padding: 0 8px;
	box-sizing: border-box;
	z-index: 5;
	box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
}

.phase-summary-bar__label {
	font-size: 10px;
	font-weight: 800;
	text-transform: uppercase;
	letter-spacing: 0.04em;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	color: var(--color-main-text);
}

.phase-milestone-marker {
	position: absolute;
	top: 50%;
	transform: translateY(-50%);
	display: flex;
	align-items: center;
	z-index: 8;
	pointer-events: auto;
}

.phase-milestone-diamond {
	width: 14px;
	height: 14px;
	transform: rotate(45deg);
	border-radius: 2px;
	border: 2px solid #ffffff;
	box-shadow: 0 2px 6px rgba(0, 0, 0, 0.25);
	flex-shrink: 0;
	transition: transform 0.2s ease;
	cursor: pointer;
}

.phase-milestone-diamond:hover {
	transform: rotate(45deg) scale(1.25);
}

.phase-milestone-label {
	margin-left: 8px;
	font-size: 11px;
	font-weight: 700;
	white-space: nowrap;
	color: var(--color-main-text);
	background: var(--color-main-background);
	padding: 1px 6px;
	border-radius: 4px;
	border: 1px solid var(--color-border);
	box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
}

/* Ghost Bar for Original Baseline */
.timeline-bar--ghost {
	position: absolute;
	top: 50%;
	transform: translateY(-50%);
	height: 26px;
	border-radius: 6px;
	border: 1.5px dashed #94a3b8;
	background: rgba(148, 163, 184, 0.12);
	pointer-events: none;
	z-index: 3;
}

/* Task Bar */
.timeline-bar {
	position: absolute;
	top: 50%;
	height: 26px;
	border-radius: 6px;
	display: flex;
	align-items: center;
	padding: 0 10px;
	box-shadow: 0 2px 6px rgba(0, 0, 0, 0.1);
	border: 1px solid rgba(255, 255, 255, 0.2);
	cursor: pointer;
	transition: filter 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
	z-index: 5;
	transform: translateY(-50%);
}

.timeline-bar:hover {
	filter: brightness(1.08);
	transform: translateY(-50%) scale(1.01);
	box-shadow: 0 4px 12px rgba(0, 0, 0, 0.18);
	z-index: 10;
}

.timeline-bar--readonly {
	cursor: default;
}

.timeline-bar--readonly:hover {
	filter: none;
	transform: translateY(-50%);
	box-shadow: 0 2px 6px rgba(0, 0, 0, 0.1);
}

.timeline-bar--task {
	gap: 6px;
}

.timeline-bar--task-done {
	opacity: 0.85;
}

.timeline-bar--task-at-risk {
	border: 2px solid #ef4444;
	box-shadow: 0 0 6px rgba(239, 68, 68, 0.4);
}

/* What-If: cards can be clicked to change them; the critical path and changed cards stand out */
.timeline-bar--whatif:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.timeline-bar--whatif-movable {
	cursor: grab;
	touch-action: none;
}

.timeline-bar__resize {
	position: absolute;
	top: 0;
	right: -3px;
	bottom: 0;
	width: 10px;
	cursor: ew-resize;
}

.timeline-bar__drag-hint {
	position: absolute;
	bottom: calc(100% + 6px);
	left: 0;
	padding: 2px 8px;
	border-radius: 6px;
	background: var(--color-main-text);
	color: var(--color-main-background);
	font-size: 11px;
	font-weight: 700;
	white-space: nowrap;
	pointer-events: none;
}

.timeline-bar--critical {
	box-shadow: 0 0 0 2px #f59e0b, 0 2px 8px rgba(0, 0, 0, 0.15);
}

.timeline-bar--changed {
	outline: 2px dashed #2563eb;
	outline-offset: 2px;
}

.task-delay-badge--earlier {
	background: #059669;
	box-shadow: 0 1px 3px rgba(5, 150, 105, 0.4);
}

.task-delay-badge {
	background: #ef4444;
	color: #ffffff;
	font-size: 9px;
	font-weight: 800;
	padding: 1px 5px;
	border-radius: 99px;
	margin-left: auto;
	box-shadow: 0 1px 3px rgba(239, 68, 68, 0.4);
	flex-shrink: 0;
}

.task-done-icon {
	color: #ffffff;
	flex-shrink: 0;
}

.timeline-bar__label {
	font-size: 11px;
	font-weight: 700;
	color: #ffffff;
	text-shadow: 0 1px 2px rgba(0, 0, 0, 0.2);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.timeline-milestone {
	position: absolute;
	top: 50%;
	width: 16px;
	height: 16px;
	background: var(--marker-color, #0f172a);
	transform: translate(-50%, -50%) rotate(45deg);
	border-radius: 3px;
	box-shadow: 0 2px 6px rgba(0, 0, 0, 0.2);
	border: 2px solid #fff;
	z-index: 8;
	transition: transform 0.2s ease;
}

.today-marker {
	position: absolute;
	top: 0;
	bottom: 0;
	z-index: 15;
	pointer-events: none;
}

.today-line {
	width: 2px;
	height: 100%;
	background: #ef4444;
	box-shadow: 0 0 8px rgba(239, 68, 68, 0.4);
	position: relative;
}

.today-line::before {
	content: '';
	position: absolute;
	top: 0;
	left: 50%;
	transform: translateX(-50%);
	width: 8px;
	height: 8px;
	background: #ef4444;
	border-radius: 50%;
	box-shadow: 0 0 8px rgba(239, 68, 68, 0.6);
}

.today-badge {
	position: absolute;
	top: 12px;
	left: 50%;
	transform: translateX(-50%);
	background: #ef4444;
	color: #fff;
	font-size: 10px;
	font-weight: 800;
	text-transform: uppercase;
	padding: 3px 8px;
	border-radius: 12px;
	white-space: nowrap;
	box-shadow: 0 2px 6px rgba(239, 68, 68, 0.4);
}

/* Guide Lines */
.timeline-guide-marker {
	position: absolute;
	top: 0;
	bottom: 0;
	z-index: 6;
	pointer-events: none;
}

.timeline-guide-line {
	width: 2px;
	height: 100%;
}

.timeline-guide-line--handover {
	border-left: 2px solid var(--color-success);
}

.timeline-guide-line--end {
	border-left: 2px solid #8b5cf6;
}

.timeline-guide-line--min-start {
	border-left: 2px dashed #7c3aed;
	opacity: 0.7;
}

.timeline-guide-line--desired-start {
	border-left: 2px dashed #4f46e5;
	opacity: 0.7;
}

.timeline-guide-line--actual-start {
	border-left: 2px dashed #059669;
	opacity: 0.8;
}

.timeline-guide-line--min-start-plan {
	border-left: 2px dotted #64748b;
	opacity: 0.8;
}

.timeline-guide-flag {
	--guide-color: var(--color-success);
	position: absolute;
	left: 3px;
	padding: 1px 6px;
	border-radius: 0 8px 8px 0;
	border-left: 2px solid var(--guide-color);
	background: var(--color-main-background);
	color: var(--guide-color);
	font-size: 10px;
	font-weight: 700;
	white-space: nowrap;
	box-shadow: 0 1px 3px rgba(0, 0, 0, 0.12);
}

.timeline-guide-marker--min-start .timeline-guide-flag { --guide-color: #7c3aed; }
.timeline-guide-marker--desired-start .timeline-guide-flag { --guide-color: #4f46e5; }
.timeline-guide-marker--actual-start .timeline-guide-flag { --guide-color: #059669; }
.timeline-guide-marker--min-start-plan .timeline-guide-flag { --guide-color: #64748b; }

/* Column 3: Status Column */
.gantt-v2__status {
	border-left: 1px solid var(--color-border);
	background: var(--color-main-background);
}

.status-row {
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 0 10px;
	border-bottom: 1px solid var(--color-border);
	box-sizing: border-box;
}

.status-row--system-planning {
	height: 76px;
	background: rgba(59, 130, 246, 0.03);
}

.status-row--phase-header {
	background: var(--color-background-hover);
}

.status-pill {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	padding: 3px 8px;
	border-radius: 99px;
	font-size: 11px;
	font-weight: 700;
	border: 1px solid transparent;
	white-space: nowrap;
}

.status-dot {
	width: 7px;
	height: 7px;
	border-radius: 50%;
	flex-shrink: 0;
}

.status-pill--on-track {
	background: rgba(16, 185, 129, 0.12);
	color: #059669;
	border-color: rgba(16, 185, 129, 0.25);
}

.status-pill--on-track .status-dot {
	background: #10b981;
}

.status-pill--attention {
	background: rgba(245, 158, 11, 0.12);
	color: #d97706;
	border-color: rgba(245, 158, 11, 0.25);
}

.status-pill--attention .status-dot {
	background: #f59e0b;
}

.status-pill--at-risk {
	background: rgba(239, 68, 68, 0.12);
	color: #dc2626;
	border-color: rgba(239, 68, 68, 0.25);
}

.status-pill--at-risk .status-dot {
	background: #ef4444;
}

.status-pill--not-started {
	background: rgba(148, 163, 184, 0.12);
	color: #64748b;
	border-color: rgba(148, 163, 184, 0.25);
}

.status-pill--not-started .status-dot {
	background: #94a3b8;
}

.status-pill--completed {
	background: rgba(5, 150, 105, 0.15);
	color: #047857;
	border-color: rgba(5, 150, 105, 0.3);
}

.status-pill--completed .status-dot {
	background: #059669;
}

/* Column 4: Actions Column */
.gantt-v2__actions {
	border-left: 1px solid var(--color-border);
	/* Opaque, so bars scrolling underneath don't show through */
	background: linear-gradient(rgba(0, 0, 0, 0.01), rgba(0, 0, 0, 0.01)), var(--color-main-background);
}

.action-row {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 4px;
	border-bottom: 1px solid var(--color-border);
	box-sizing: border-box;
}

.action-row--system-planning {
	height: 76px;
	background: rgba(59, 130, 246, 0.03);
}

.action-row--phase-header {
	background: var(--color-background-hover);
}

.action-row__locked-hint,
.action-row__deck-hint {
	color: var(--color-text-lighter);
	display: flex;
	align-items: center;
	justify-content: center;
	opacity: 0.7;
}

.action-row__deck-hint {
	color: var(--color-primary-element);
}

/* Footer / Phase Jumper */
.timeline-v2__footer {
	padding: 16px 24px;
	background: var(--color-background-dark);
}

.phase-jumper {
	display: flex;
	align-items: center;
	gap: 16px;
}

.jumper-label {
	font-size: 13px;
	font-weight: 700;
	color: var(--color-text-maxcontrast);
}

.jumper-chips {
	display: flex;
	gap: 8px;
	flex-wrap: wrap;
}

.phase-chip {
	padding: 6px 14px;
	border-radius: 12px;
	font-size: 12px;
	font-weight: 600;
	border: 1px solid var(--color-border);
	background: var(--color-main-background);
	color: var(--color-main-text);
	cursor: pointer;
	transition: all 0.2s ease;
}

.phase-chip:hover {
	border-color: var(--phase-color);
	background: var(--color-background-hover);
}

/* Phase Form / Modal */
.phase-form {
	padding: 32px;
}

.phase-form__header {
	margin-bottom: 24px;
}

.phase-form__header h3 {
	margin: 0;
	font-size: 22px;
}

.phase-form__header p {
	margin: 4px 0 0;
	color: var(--color-text-maxcontrast);
}

.phase-form__content {
	display: flex;
	flex-direction: column;
	gap: 20px;
}

.form-select {
	width: 100%;
	height: 44px;
	border-radius: var(--border-radius-large);
	border: 1px solid var(--color-border);
	background: var(--color-main-background);
	color: var(--color-main-text);
	padding: 0 12px;
	font-size: 14px;
}

.form-field--checkbox {
	display: flex;
	align-items: flex-end;
}

.form-checkbox {
	display: inline-flex;
	align-items: center;
	gap: 10px;
	height: 44px;
	padding: 0 10px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
}

.form-checkbox input {
	width: 16px;
	height: 16px;
}

.form-label {
	display: block;
	font-size: 13px;
	font-weight: 700;
	margin-bottom: 8px;
	color: var(--color-text-maxcontrast);
}

.form-row {
	display: grid;
	grid-template-columns: 1fr 1fr;
	gap: 16px;
}

.color-grid {
	display: flex;
	gap: 10px;
	flex-wrap: wrap;
}

.color-swatch {
	width: 36px;
	height: 36px;
	border-radius: 10px;
	border: 2px solid transparent;
	cursor: pointer;
	transition: transform 0.2s ease;
}

.color-swatch:hover {
	transform: scale(1.1);
}

.color-swatch.active {
	border-color: var(--color-main-text);
	box-shadow: 0 0 0 2px var(--color-main-background), 0 0 0 4px var(--color-primary-element);
}

.phase-form__footer {
	margin-top: 32px;
	display: flex;
	justify-content: flex-end;
	gap: 12px;
}

@media (max-width: 900px) {
	.timeline-v2__workspace {
		flex-direction: column;
	}
	.gantt-v2, .gantt-v2--admin {
		grid-template-columns: 1fr;
		max-height: none;
		overflow: visible;
	}
	.gantt-v2__main { overflow-x: auto; }
	.gantt-v2__sidebar,
	.gantt-v2__status,
	.gantt-v2__actions,
	.gantt-v2__header-cell { position: static; }
	.gantt-v2__sidebar { border-right: none; }
	.gantt-v2__status { border-left: none; }
	.gantt-v2__actions { border-left: none; }
}

@media print {
	.gantt-v2 {
		max-height: none;
		overflow: visible;
	}
}
</style>
