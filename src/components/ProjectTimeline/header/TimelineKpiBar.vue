<template>
	<div class="timeline-kpi-bar" :class="{ 'timeline-kpi-bar--timeline': timelineOrder, 'timeline-kpi-bar--folded': folded }">
		<!-- Top Status Badges Row -->
		<div class="timeline-kpi-bar__status-row">
			<div class="timeline-kpi-bar__title-tag">
				<button
					v-if="foldable"
					type="button"
					class="timeline-kpi-bar__fold"
					:aria-expanded="folded ? 'false' : 'true'"
					:title="folded ? t('Unfold the project timeline') : t('Fold the project timeline')"
					@click="toggleFolded">
					<ChevronDown :size="20" class="timeline-kpi-bar__chevron" />
					<span class="tag-label">{{ t('PROJECT TIMELINE') }}</span>
				</button>
				<span v-else class="tag-label">{{ t('PROJECT TIMELINE') }}</span>
			</div>

			<div class="timeline-kpi-bar__badges">
				<div class="status-pill" :class="[statusPillClass, { 'status-pill--no-target': noTarget }]">
					<span class="status-dot"></span>
					<span class="status-text">{{ t('PLANNING STATUS: {status}', { status: planningStatusLabel }) }}</span>
				</div>

				<div v-if="floatLabel" class="float-pill" :class="floatPillClass">
					<span class="float-text">{{ t('OVERALL FLOAT: {float}', { float: floatLabel }) }}</span>
				</div>
			</div>
		</div>

		<!-- Folded: one line with each phase and its key date -->
		<p v-if="folded" class="timeline-kpi-bar__summary">
			<template v-for="(item, i) in foldedSummary">
				<span
					v-if="i > 0"
					:key="item.key + '-sep'"
					class="timeline-kpi-bar__summary-sep"
					aria-hidden="true">›</span>
				<span :key="item.key" class="timeline-kpi-bar__summary-item">
					<span class="timeline-kpi-bar__summary-phase">{{ item.label }}</span>
					<strong>{{ item.value }}</strong>
				</span>
			</template>
		</p>

		<!-- KPI Metric Cards Row: the phases and their steps come from kpiPhases -->
		<div v-if="!folded" class="timeline-kpi-bar__cards">
			<template v-for="(phase, p) in kpiPhases">
				<!-- Phase Link Connector (hidden on stacked layouts) -->
				<div
					v-if="p > 0"
					:key="phase.key + '-link'"
					class="kpi-connector kpi-connector--group-link"
					:class="{ 'kpi-connector--active': phase.linkActive }"></div>

				<section :key="phase.key" class="kpi-phase" :class="'kpi-phase--' + phase.key">
					<div class="kpi-phase__label">{{ phase.label }}</div>
					<div class="kpi-group" :class="'kpi-group--' + phase.key">
						<template v-for="(step, i) in phase.steps">
							<div
								v-if="i > 0"
								:key="'connector-' + step"
								class="kpi-connector"
								:class="connectorClass(step)"></div>

							<!-- 1. Request Date -->
							<div v-if="step === 1" :key="'card-' + step" class="kpi-card">
								<div class="kpi-card__step">1</div>
								<div class="kpi-card__icon kpi-card__icon--calendar">
									<Calendar :size="18" />
								</div>
								<div class="kpi-card__content">
									<div class="kpi-card__label">{{ t('Request date') }}</div>
									<div class="kpi-card__value">{{ formatDisplayDate(kpis.requestDate) || '—' }}</div>
									<div class="kpi-card__subtext">{{ t('Project kickoff') }}</div>
								</div>
							</div>

							<!-- 2. Process Steps Completion -->
							<div
								v-else-if="step === 2"
								:key="'card-' + step"
								class="kpi-card kpi-card--process"
								:class="{ 'kpi-card--complete': processStatus === 'complete' }">
								<div class="kpi-card__step">2</div>
								<div class="kpi-card__icon" :class="processIconClass">
									<CheckboxMarkedCircleOutline v-if="processStatus === 'complete'" :size="18" />
									<ClockOutline v-else-if="processStatus === 'incomplete'" :size="18" />
									<AlertCircleOutline v-else :size="18" />
								</div>
								<div class="kpi-card__content">
									<div class="kpi-card__header-line">
										<span class="kpi-card__label">{{ t('Process steps') }}</span>
										<span class="kpi-process-pill" :class="processPillClass">
											{{ processStatusLabel }}
										</span>
									</div>

									<div class="process-metrics-row">
										<div class="process-counter-badge" :class="processBadgeClass">
											<span class="process-counter-count">{{ processDoneCount }}</span>
											<span class="process-counter-divider">/</span>
											<span class="process-counter-total">{{ processTotalRequired }}</span>
											<span class="process-counter-suffix">{{ t('done') }}</span>
										</div>
										<span
											v-if="hasMissingTitles"
											class="process-missing-chip"
											:title="t('Missing required checklist cards:\n• {titles}', { titles: missingTitlesList.join('\n• ') })">
											{{ t('Missing {n}', { n: missingTitlesList.length }) }}
										</span>
									</div>

									<div class="kpi-card__subtext process-subtext" :title="processSubtextTitle">
										<template v-if="processStatus === 'complete'">
											{{ t('All steps complete') }}
										</template>
										<template v-else-if="coordinationDurationText">
											{{ t('{duration} pending', { duration: coordinationDurationText }) }}
										</template>
										<template v-else-if="processRemainingCount > 0">
											{{ t('{n} remaining to complete', { n: processRemainingCount }) }}
										</template>
										<template v-else>
											{{ t('Readiness checklist') }}
										</template>
									</div>
								</div>
							</div>

							<!-- 3. Process Completion Date -->
							<div
								v-else-if="step === 3"
								:key="'card-' + step"
								class="kpi-card kpi-card--completion"
								:class="{ 'kpi-card--complete': processStatus === 'complete' }">
								<div class="kpi-card__step">3</div>
								<div class="kpi-card__icon" :class="processStatus === 'complete' ? 'kpi-card__icon--success' : 'kpi-card__icon--calendar'">
									<CheckboxMarkedCircleOutline v-if="processStatus === 'complete'" :size="18" />
									<Calendar v-else :size="18" />
								</div>
								<div class="kpi-card__content">
									<div class="kpi-card__label">{{ t('PROCESS COMPLETION DATE') }}</div>
									<div class="kpi-card__value">{{ formatDisplayDate(processCompletedDate) || t('Pending') }}</div>
									<div class="kpi-card__subtext">
										{{ processStatus === 'complete' ? t('All required steps done') : t('Awaiting completion') }}
									</div>
								</div>
							</div>

							<!-- 4. Handover: after the process steps, before the start -->
							<div
								v-else-if="step === 4"
								:key="'card-' + step"
								class="kpi-card kpi-card--handover"
								:class="{ 'kpi-card--complete': !!kpis.actualHandoverDate && !handoverWarnings.length }">
								<div class="kpi-card__step" :class="{ 'kpi-card__step--success': !!kpis.actualHandoverDate && !handoverWarnings.length }">
									4
								</div>
								<div class="kpi-card__icon" :class="handoverIconClass">
									<AlertCircleOutline v-if="handoverWarnings.length" :size="18" />
									<HandshakeOutline v-else :size="18" />
								</div>
								<div class="kpi-card__content">
									<div class="kpi-card__label">{{ t('Handover') }}</div>

									<div class="start-date-inline-right start-date-inline-right--start">
										<!-- Hidden native date picker triggered directly by click -->
										<input
											ref="handoverDatePicker"
											type="date"
											class="kpi-native-date-hidden"
											:value="isoDateOnly(kpis.actualHandoverDate)"
											:min="dateBounds.handover.min"
											:max="dateBounds.handover.max"
											:disabled="!canEdit || saving"
											:aria-label="t('Select handover date')"
											@change="onHandoverDateChange" />

										<div v-if="kpis.actualHandoverDate" class="desired-date-row">
											<span
												class="kpi-card__value"
												:class="{ 'kpi-card__value--clickable': canEdit && !saving }"
												:title="canEdit ? t('Click to change handover date') : ''"
												@click="openHandoverCalendar">
												{{ formatDisplayDate(kpis.actualHandoverDate) }}
											</span>
											<NcButton
												v-if="canEdit"
												type="tertiary"
												size="small"
												class="kpi-card__mini-btn"
												:title="t('Change handover date')"
												:disabled="saving"
												@click="openHandoverCalendar">
												<template #icon>
													<Pencil :size="11" />
												</template>
											</NcButton>
											<NcButton
												v-if="canEdit"
												type="tertiary"
												size="small"
												class="kpi-card__mini-btn kpi-card__mini-btn--clear"
												:title="t('Clear handover date')"
												:disabled="saving"
												@click.stop="clearHandoverDate">
												<template #icon>
													<Close :size="11" />
												</template>
											</NcButton>
										</div>
										<div v-else class="desired-date-row desired-date-row--empty">
											<span
												class="kpi-card__placeholder"
												:class="{ 'kpi-card__value--clickable': canEdit && !saving }"
												:title="canEdit ? t('Click to set handover date') : ''"
												@click="openHandoverCalendar">
												{{ t('Not set') }}
											</span>
											<NcButton
												v-if="canEdit"
												type="tertiary"
												size="small"
												class="set-date-btn"
												:title="t('Set handover date')"
												:disabled="saving"
												@click="openHandoverCalendar">
												<template #icon>
													<Plus :size="12" />
												</template>
												{{ t('Set') }}
											</NcButton>
										</div>
									</div>

									<NcButton
										v-if="canHandOver"
										type="secondary"
										size="small"
										class="kpi-card__handover-btn"
										:title="t('Hand the project to the people who carry it out')"
										:disabled="saving"
										@click="$emit('open-handover')">
										{{ t('Hand over…') }}
									</NcButton>

									<div v-if="refusalFor('handover')" class="kpi-card__subtext kpi-card__subtext--error" role="alert">
										{{ refusalFor('handover') }}
									</div>
									<div v-if="handoverWarnings.length" class="kpi-card__subtext kpi-card__subtext--warning" role="status">
										{{ handoverWarnings.join(' · ') }}
									</div>
									<div v-else-if="!refusalFor('handover')" class="kpi-card__subtext">
										{{ kpis.actualHandoverDate ? t('Handed to the execution team') : t('After the process steps') }}
									</div>
								</div>
							</div>

							<!-- 5. Preparation Time & Calculated Duration -->
							<div v-else-if="step === 5" :key="'card-' + step" class="kpi-card kpi-card--prep">
								<div class="kpi-card__step">5</div>
								<div class="kpi-card__icon kpi-card__icon--clock">
									<CalendarEdit :size="18" />
								</div>
								<div class="kpi-card__content">
									<div class="kpi-card__label">{{ t('REQUIRED PREPARATION TIME') }}</div>

									<div class="prep-input-row">
										<div class="prep-input-wrap">
											<input
												id="prep-weeks-kpi-input"
												v-model.number="localPrepWeeks"
												type="number"
												min="0"
												max="104"
												class="prep-number-field"
												:disabled="!canEdit || saving"
												@keydown.enter.prevent="savePrepWeeks"
												@keydown.esc.prevent="resetPrepWeeks" />
											<label for="prep-weeks-kpi-input" class="prep-unit-suffix">{{ t('Weeks') }}</label>
										</div>

										<transition name="fade">
											<NcButton
												v-if="canEdit && isPrepWeeksDirty"
												type="primary"
												size="small"
												class="prep-save-btn"
												:title="t('Save preparation weeks')"
												:disabled="saving || localPrepWeeks === null || localPrepWeeks < 0"
												@click="savePrepWeeks">
												{{ saving ? t('...') : t('Save') }}
											</NcButton>
										</transition>
									</div>

									<div
										class="kpi-card__subtext kpi-card__subtext--breakdown"
										:title="t('Minimum Duration: {min}w (Initiation: {init}w + Prep: {prep}w)', durationVars)">
										{{ minDurationParts[0] }}<strong>{{ kpis.minimumDurationWeeks ?? 0 }}</strong>{{ minDurationParts[1] }}
									</div>
								</div>
							</div>

							<!-- 6. Minimum Start Date -->
							<div v-else-if="step === 6" :key="'card-' + step" class="kpi-card">
								<div class="kpi-card__step">6</div>
								<div class="kpi-card__icon kpi-card__icon--diamond">
									<RhombusMedium :size="18" />
								</div>
								<div class="kpi-card__content">
									<div class="kpi-card__label">{{ t('MINIMUM START DATE') }}</div>
									<div class="kpi-card__value">{{ formatDisplayDate(kpis.minimumStartDate) || '—' }}</div>
									<div class="kpi-card__subtext">{{ t('Earliest execution') }}</div>
								</div>
							</div>

							<!-- 7. Start Dates (Interactive Direct Calendar Picker) -->
							<div v-else-if="step === 7" :key="'card-' + step" class="kpi-card kpi-card--desired">
								<div class="kpi-card__step">7</div>
								<div class="kpi-card__icon kpi-card__icon--play">
									<Play :size="18" />
								</div>
								<div class="kpi-card__content">
									<div class="kpi-card__header-line">
										<span class="kpi-card__label">{{ t('START DATES') }}</span>
									</div>

									<div class="start-date-rows">
										<!-- Desired Start Date Sub-row -->
										<div class="start-date-inline-row">
											<div class="start-date-inline-left">
												<span class="subrow-title">{{ t('DESIRED') }}</span>
											</div>

											<div class="start-date-inline-right">
												<!-- Hidden native date picker triggered directly by click -->
												<input
													ref="desiredDatePicker"
													type="date"
													class="kpi-native-date-hidden"
													:value="isoDateOnly(kpis.desiredStartDate)"
													:min="dateBounds.desiredStart.min"
													:max="dateBounds.desiredStart.max"
													:disabled="!canEdit || saving"
													:aria-label="t('Select desired start date')"
													@change="onDesiredDateChange" />

												<div v-if="kpis.desiredStartDate" class="desired-date-row">
													<span
														class="kpi-card__value kpi-card__value--compact"
														:class="{ 'kpi-card__value--clickable': canEdit && !saving }"
														:title="canEdit ? t('Click to change desired start date') : ''"
														@click="openDesiredCalendar">
														{{ formatDisplayDate(kpis.desiredStartDate) }}
													</span>
													<NcButton
														v-if="canEdit"
														type="tertiary"
														size="small"
														class="kpi-card__mini-btn"
														:title="t('Change desired start date')"
														:disabled="saving"
														@click="openDesiredCalendar">
														<template #icon>
															<Pencil :size="11" />
														</template>
													</NcButton>
													<NcButton
														v-if="canEdit"
														type="tertiary"
														size="small"
														class="kpi-card__mini-btn kpi-card__mini-btn--clear"
														:title="t('Clear desired start date')"
														:disabled="saving"
														@click.stop="clearDesiredDate">
														<template #icon>
															<Close :size="11" />
														</template>
													</NcButton>
													<span
														v-if="floatBadgeText"
														class="kpi-card__float-chip"
														:class="floatChipClass"
														:title="floatTooltip">
														{{ floatBadgeText }}
													</span>
												</div>
												<div v-else class="desired-date-row desired-date-row--empty">
													<span
														class="kpi-card__placeholder"
														:class="{ 'kpi-card__value--clickable': canEdit && !saving }"
														:title="canEdit ? t('Click to set desired start date') : ''"
														@click="openDesiredCalendar">
														{{ t('Not set') }}
													</span>
													<NcButton
														v-if="canEdit"
														type="tertiary"
														size="small"
														class="set-date-btn"
														:title="t('Set desired start date')"
														:disabled="saving"
														@click="openDesiredCalendar">
														<template #icon>
															<Plus :size="12" />
														</template>
														{{ t('Set') }}
													</NcButton>
												</div>
											</div>
										</div>

										<!-- Actual Start Date Sub-row -->
										<div class="start-date-inline-row">
											<div class="start-date-inline-left">
												<span class="subrow-title">{{ t('ACTUAL') }}</span>
											</div>

											<div class="start-date-inline-right">
												<!-- Hidden native date picker triggered directly by click -->
												<input
													ref="actualDatePicker"
													type="date"
													class="kpi-native-date-hidden"
													:value="isoDateOnly(kpis.actualStartDate)"
													:min="dateBounds.actualStart.min"
													:max="dateBounds.actualStart.max"
													:disabled="!canEdit || saving"
													:aria-label="t('Select actual start date')"
													@change="onActualDateChange" />

												<div v-if="kpis.actualStartDate" class="desired-date-row">
													<span
														class="kpi-card__value kpi-card__value--compact"
														:class="{ 'kpi-card__value--clickable': canEdit && !saving }"
														:title="canEdit ? t('Click to change actual start date') : ''"
														@click="openActualCalendar">
														{{ formatDisplayDate(kpis.actualStartDate) }}
													</span>
													<NcButton
														v-if="canEdit"
														type="tertiary"
														size="small"
														class="kpi-card__mini-btn"
														:title="t('Change actual start date')"
														:disabled="saving"
														@click="openActualCalendar">
														<template #icon>
															<Pencil :size="11" />
														</template>
													</NcButton>
													<NcButton
														v-if="canEdit"
														type="tertiary"
														size="small"
														class="kpi-card__mini-btn kpi-card__mini-btn--clear"
														:title="dateBounds.canClearStart ? t('Clear actual start date') : t('Clear the end date first')"
														:disabled="saving || !dateBounds.canClearStart"
														@click.stop="clearActualDate">
														<template #icon>
															<Close :size="11" />
														</template>
													</NcButton>
												</div>
												<div v-else class="desired-date-row desired-date-row--empty">
													<span
														class="kpi-card__placeholder"
														:class="{ 'kpi-card__value--clickable': canEdit && !saving }"
														:title="canEdit ? t('Click to set actual start date') : ''"
														@click="openActualCalendar">
														{{ t('Not set') }}
													</span>
													<NcButton
														v-if="canEdit"
														type="tertiary"
														size="small"
														class="set-date-btn"
														:title="t('Set actual start date')"
														:disabled="saving"
														@click="openActualCalendar">
														<template #icon>
															<Plus :size="12" />
														</template>
														{{ t('Set') }}
													</NcButton>
												</div>
											</div>
										</div>
									</div>

									<div v-for="message in startRefusals"
										:key="'r' + message"
										class="kpi-card__subtext kpi-card__subtext--error"
										role="alert">
										{{ message }}
									</div>
									<div v-if="startWarnings.length" class="kpi-card__subtext kpi-card__subtext--warning" role="status">
										{{ startWarnings.join(' · ') }}
									</div>
								</div>
							</div>

							<!-- 8. End Date: the last day on site -->
							<div
								v-else-if="step === 8"
								:key="'card-' + step"
								class="kpi-card kpi-card--end"
								:class="{ 'kpi-card--complete': !!kpis.actualEndDate }">
								<div class="kpi-card__step" :class="{ 'kpi-card__step--success': !!kpis.actualEndDate }">
									8
								</div>
								<div class="kpi-card__icon" :class="kpis.actualEndDate ? 'kpi-card__icon--success' : 'kpi-card__icon--muted'">
									<FlagCheckered :size="18" />
								</div>
								<div class="kpi-card__content">
									<div class="kpi-card__label">{{ timelineOrder ? t('Work on site') : t('End date') }}</div>

									<span v-if="timelineOrder" class="subrow-title kpi-card__end-title">{{ t('End date') }}</span>
									<div class="start-date-inline-right start-date-inline-right--start">
										<!-- Hidden native date picker triggered directly by click -->
										<input
											ref="endDatePicker"
											type="date"
											class="kpi-native-date-hidden"
											:value="isoDateOnly(kpis.actualEndDate)"
											:min="dateBounds.end.min"
											:max="dateBounds.end.max"
											:disabled="!canEdit || saving"
											:aria-label="t('Select end date')"
											@change="onEndDateChange" />

										<div v-if="kpis.actualEndDate" class="desired-date-row">
											<span
												class="kpi-card__value"
												:class="{ 'kpi-card__value--clickable': canEdit && !saving }"
												:title="canEdit ? t('Click to change end date') : ''"
												@click="openEndCalendar">
												{{ formatDisplayDate(kpis.actualEndDate) }}
											</span>
											<NcButton
												v-if="canEdit"
												type="tertiary"
												size="small"
												class="kpi-card__mini-btn"
												:title="t('Change end date')"
												:disabled="saving"
												@click="openEndCalendar">
												<template #icon>
													<Pencil :size="11" />
												</template>
											</NcButton>
											<NcButton
												v-if="canEdit"
												type="tertiary"
												size="small"
												class="kpi-card__mini-btn kpi-card__mini-btn--clear"
												:title="t('Clear end date')"
												:disabled="saving"
												@click.stop="clearEndDate">
												<template #icon>
													<Close :size="11" />
												</template>
											</NcButton>
										</div>
										<div v-else class="desired-date-row desired-date-row--empty">
											<span
												class="kpi-card__placeholder"
												:class="{ 'kpi-card__value--clickable': canEdit && !saving }"
												:title="canEdit ? (dateBounds.canSetEnd ? t('Click to set end date') : t('Set the actual start first')) : ''"
												@click="openEndCalendar">
												{{ kpis.plannedEndDate ? t('Planned {date}', { date: formatDisplayDate(kpis.plannedEndDate) }) : t('Not set') }}
											</span>
											<NcButton
												v-if="canEdit"
												type="tertiary"
												size="small"
												class="set-date-btn"
												:title="dateBounds.canSetEnd ? t('Set end date') : t('Set the actual start first')"
												:disabled="saving || !dateBounds.canSetEnd"
												@click="openEndCalendar">
												<template #icon>
													<Plus :size="12" />
												</template>
												{{ t('Set') }}
											</NcButton>
										</div>
									</div>

									<div v-if="refusalFor('end')" class="kpi-card__subtext kpi-card__subtext--error" role="alert">
										{{ refusalFor('end') }}
									</div>

									<div class="prep-input-row">
										<div class="prep-input-wrap" :title="t('Weeks the team works on site, from the actual start to the end')">
											<input
												id="execution-weeks-kpi-input"
												v-model.number="localExecutionWeeks"
												type="number"
												min="0"
												max="520"
												placeholder="–"
												class="prep-number-field"
												:disabled="!canEdit || saving"
												@keydown.enter.prevent="saveExecutionWeeks"
												@keydown.esc.prevent="resetExecutionWeeks" />
											<label for="execution-weeks-kpi-input" class="prep-unit-suffix">{{ t('Weeks on site') }}</label>
										</div>

										<transition name="fade">
											<NcButton
												v-if="canEdit && isExecutionWeeksDirty"
												type="primary"
												size="small"
												class="prep-save-btn"
												:title="t('Save execution weeks')"
												:disabled="saving || (localExecutionWeeks !== '' && localExecutionWeeks < 0)"
												@click="saveExecutionWeeks">
												{{ saving ? t('...') : t('Save') }}
											</NcButton>
										</transition>
									</div>

									<div class="kpi-card__subtext" :title="endSubtext">
										{{ endSubtext }}
									</div>
								</div>
							</div>
						</template>
					</div>
				</section>
			</template>
		</div>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/dist/Components/NcButton.js'
import Calendar from 'vue-material-design-icons/Calendar.vue'
import CalendarEdit from 'vue-material-design-icons/CalendarEdit.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import RhombusMedium from 'vue-material-design-icons/RhombusMedium.vue'
import Play from 'vue-material-design-icons/Play.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Close from 'vue-material-design-icons/Close.vue'
import CheckboxMarkedCircleOutline from 'vue-material-design-icons/CheckboxMarkedCircleOutline.vue'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import FlagCheckered from 'vue-material-design-icons/FlagCheckered.vue'
import HandshakeOutline from 'vue-material-design-icons/HandshakeOutline.vue'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import { t, n, tc, formatNumber } from '../../../new/l10n.mjs'
import { dateRefusal, plannedDateBounds } from '../timelineDates.js'

const FOLDED_KEY = 'projectcreatoraio.planningTimelineFolded'
function readFolded() {
	try {
		return window.localStorage.getItem(FOLDED_KEY) === '1'
	} catch (e) {
		return false
	}
}
function writeFolded(folded) {
	try {
		window.localStorage.setItem(FOLDED_KEY, folded ? '1' : '0')
	} catch (e) {
		// Private windows may refuse storage; the bar still folds for this visit.
	}
}

export default {
	name: 'TimelineKpiBar',
	components: {
		NcButton,
		Calendar,
		CalendarEdit,
		ClockOutline,
		RhombusMedium,
		Play,
		Pencil,
		Plus,
		Close,
		CheckboxMarkedCircleOutline,
		AlertCircleOutline,
		FlagCheckered,
		HandshakeOutline,
		ChevronDown,
	},
	props: {
		kpis: {
			type: Object,
			required: true,
			default: () => ({
				requestDate: '',
				processCompleted: {
					status: 'incomplete',
					date: null,
					doneCount: 0,
					totalRequired: 0,
					missingTitles: [],
				},
				coordinationPendingPeriod: null,
				minimumDurationWeeks: 0,
				minimumDurationRange: '',
				minimumStartDate: '',
				desiredStartDate: null,
				actualStartDate: null,
				actualHandoverDate: null,
				handoverWarnings: [],
				dateWarnings: { handover: [], desiredStart: [], actualStart: [] },
				executionWeeks: null,
				actualEndDate: null,
				plannedEndDate: null,
				deckTasksWeeks: 0,
				preparationWeeks: 0,
				overallFloatWeeks: null,
				overallFloatDays: null,
				planningStatus: 'on_track',
			}),
		},
		canEdit: {
			type: Boolean,
			default: true,
		},
		canHandOver: {
			type: Boolean,
			default: false,
		},
		saving: {
			type: Boolean,
			default: false,
		},
		// The server's refusal of the last date saved: { field, message }
		refusal: {
			type: Object,
			default: null,
		},
		// The new interface: four phases in the order of the timeline, step 8 is the work on site.
		timelineOrder: {
			type: Boolean,
			default: false,
		},
		// The new interface: the title folds the bar to one line; the choice is kept in this browser.
		foldable: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			// A picked day refused here before it was sent: { field, message }
			localRefusal: null,
			localPrepWeeks: Number(this.kpis?.preparationWeeks ?? 0),
			localExecutionWeeks: this.kpis?.executionWeeks ?? '',
			foldedState: this.foldable && readFolded(),
		}
	},
	watch: {
		'kpis.preparationWeeks': {
			immediate: true,
			handler(newVal) {
				if (!this.isPrepWeeksDirty) {
					this.localPrepWeeks = Number(newVal ?? 0)
				}
			},
		},
		'kpis.executionWeeks'(newVal) {
			this.localExecutionWeeks = newVal ?? ''
		},
	},
	computed: {
		folded() {
			return this.foldable && this.foldedState
		},
		// Each phase with its steps, in the order they are shown.
		kpiPhases() {
			const complete = this.processStatus === 'complete'
			if (this.timelineOrder) {
				return [
					{ key: 'initiation', label: t('Initiation'), steps: [1, 2, 3] },
					{ key: 'handover', label: t('Handover'), steps: [4], linkActive: complete },
					{ key: 'preparation', label: t('Preparation'), steps: [5, 6], linkActive: !!this.kpis.actualHandoverDate },
					{ key: 'site', label: t('Work on site'), steps: [7, 8], linkActive: !!this.kpis.actualEndDate },
				]
			}
			return [
				{ key: 'initiation', label: t('Initiation'), steps: [1, 2, 3, 4] },
				{ key: 'execution', label: t('Execution'), steps: [5, 6, 7], linkActive: complete },
				{ key: 'delivery', label: t('Delivery'), steps: [8], linkActive: !!this.kpis.actualEndDate },
			]
		},
		// The folded line: each phase with the date it ends on.
		foldedSummary() {
			const kpis = this.kpis || {}
			const end = this.formatDisplayDate(kpis.actualEndDate)
				|| (kpis.plannedEndDate ? t('Planned {date}', { date: this.formatDisplayDate(kpis.plannedEndDate) }) : t('Not set'))
			const values = {
				initiation: this.formatDisplayDate(this.processCompletedDate) || t('Pending'),
				handover: this.formatDisplayDate(kpis.actualHandoverDate) || t('Not set'),
				preparation: this.formatDisplayDate(kpis.minimumStartDate) || '—',
				execution: this.formatDisplayDate(kpis.minimumStartDate) || '—',
				site: end,
				delivery: end,
			}
			return this.kpiPhases.map(phase => ({ key: phase.key, label: phase.label, value: values[phase.key] }))
		},
		dateBounds() {
			return plannedDateBounds(this.kpis)
		},
		startRefusals() {
			return ['desiredStart', 'actualStart'].map(field => this.refusalFor(field)).filter(Boolean)
		},
		startWarnings() {
			const warnings = this.kpis?.dateWarnings || {}
			return [...(warnings.desiredStart || []), ...(warnings.actualStart || [])]
		},
		isPrepWeeksDirty() {
			const current = Number(this.kpis?.preparationWeeks ?? 0)
			return this.localPrepWeeks !== null && this.localPrepWeeks !== undefined && Number(this.localPrepWeeks) !== current
		},
		isExecutionWeeksDirty() {
			const current = this.kpis?.executionWeeks ?? ''
			return String(this.localExecutionWeeks ?? '') !== String(current)
		},
		processCompletedData() {
			return this.kpis?.processCompleted || {}
		},
		processStatus() {
			return this.processCompletedData?.status || 'incomplete'
		},
		processDoneCount() {
			return Number(this.processCompletedData?.doneCount ?? 0)
		},
		processTotalRequired() {
			return Number(this.processCompletedData?.totalRequired ?? 0)
		},
		processRemainingCount() {
			return Math.max(0, this.processTotalRequired - this.processDoneCount)
		},
		missingTitlesList() {
			return Array.isArray(this.processCompletedData?.missingTitles)
				? this.processCompletedData.missingTitles
				: []
		},
		hasMissingTitles() {
			return this.missingTitlesList.length > 0
		},
		processCompletedDate() {
			return this.processCompletedData?.date || null
		},
		processStatusLabel() {
			const status = this.processStatus
			if (status === 'complete') return t('READY')
			if (status === 'incomplete') return t('IN PROGRESS')
			if (status === 'missing_cards') return t('INITIAL')
			if (status === 'not_configured') return t('N/A')
			return t('PENDING')
		},
		processPillClass() {
			const status = this.processStatus
			if (status === 'complete') return 'kpi-process-pill--success'
			if (status === 'incomplete') return 'kpi-process-pill--warning'
			return 'kpi-process-pill--neutral'
		},
		processBadgeClass() {
			if (this.processStatus === 'complete') return 'process-counter-badge--complete'
			if (this.processDoneCount > 0) return 'process-counter-badge--progress'
			return 'process-counter-badge--idle'
		},
		processIconClass() {
			if (this.processStatus === 'complete') return 'kpi-card__icon--success'
			if (this.processStatus === 'incomplete') return 'kpi-card__icon--clock'
			return 'kpi-card__icon--warning'
		},
		coordinationDurationText() {
			const period = this.kpis?.coordinationPendingPeriod
			if (!period) return ''
			const weeks = Number(period.weeks)
			if (!Number.isFinite(weeks) || weeks <= 0) return ''
			const rounded = Math.round(weeks * 10) / 10
			return n('%n week', '%n weeks', rounded)
		},
		processSubtextTitle() {
			if (this.processStatus === 'complete') {
				return t('All required process steps completed')
			}
			if (this.hasMissingTitles) {
				return t('Missing required cards:\n• {titles}', { titles: this.missingTitlesList.join('\n• ') })
			}
			return t('{done} of {total} checklist cards completed', { done: this.processDoneCount, total: this.processTotalRequired })
		},
		// On track only because there is no desired start to check against.
		// A marker class only: the new layout shows it as a risk.
		noTarget() {
			return !['behind_at_risk', 'attention_needed'].includes(this.kpis.planningStatus) && !this.kpis.desiredStartDate
		},
		planningStatusLabel() {
			const status = this.kpis.planningStatus
			if (status === 'behind_at_risk') {
				return t('BEHIND / AT RISK')
			}
			if (status === 'attention_needed') {
				return t('ATTENTION NEEDED')
			}
			if (this.noTarget) {
				return t('ON TRACK (NO TARGET)')
			}
			return t('ON TRACK')
		},
		statusPillClass() {
			const status = this.kpis.planningStatus
			if (status === 'behind_at_risk') {
				return 'status-pill--danger'
			}
			if (status === 'attention_needed') {
				return 'status-pill--warning'
			}
			return 'status-pill--success'
		},
		floatLabel() {
			const float = this.kpis.overallFloatWeeks
			if (float === null || float === undefined) {
				return null
			}
			const sign = float > 0 ? '+' : (float < 0 ? '-' : '')
			return n('{sign}%n WEEK', '{sign}%n WEEKS', Math.abs(float), { sign })
		},
		floatPillClass() {
			const float = this.kpis.overallFloatWeeks
			if (float === null || float === undefined) {
				return ''
			}
			if (float < 0) {
				return 'float-pill--danger'
			}
			return 'float-pill--neutral'
		},
		floatBadgeText() {
			const float = this.kpis.overallFloatWeeks
			if (float === null || float === undefined) {
				return ''
			}
			if (float > 0) {
				return '+' + t('{n}w', { n: formatNumber(float) })
			}
			return t('{n}w', { n: formatNumber(float) })
		},
		floatTooltip() {
			const float = this.kpis.overallFloatWeeks
			if (float === null || float === undefined) {
				return ''
			}
			if (float > 0) {
				return n('+%n week float', '+%n weeks float', float)
			}
			if (float === 0) {
				return t('0 float')
			}
			return n('%n week behind schedule', '%n weeks behind schedule', Math.abs(float))
		},
		handoverWarnings() {
			return Array.isArray(this.kpis?.handoverWarnings) ? this.kpis.handoverWarnings : []
		},
		handoverIconClass() {
			if (this.handoverWarnings.length) return 'kpi-card__icon--warning'
			return this.kpis?.actualHandoverDate ? 'kpi-card__icon--success' : 'kpi-card__icon--muted'
		},
		endSubtext() {
			const end = this.kpis?.actualEndDate
			const start = this.kpis?.actualStartDate
			if (!end) {
				if (this.kpis?.plannedEndDate) {
					return n('%n week on site from the actual start', '%n weeks on site from the actual start', Number(this.kpis.executionWeeks))
				}
				return start ? t('Set weeks on site to plan the end') : t('Set the actual start to plan the end')
			}
			if (!start) {
				return t('Work on site finished')
			}
			const days = Math.round((Date.parse(this.isoDateOnly(end)) - Date.parse(this.isoDateOnly(start))) / 86400000)
			if (!Number.isFinite(days) || days < 0) {
				return t('Ends before the actual start')
			}
			const weeks = Math.round(days / 7 * 10) / 10
			return n('%n week after the actual start', '%n weeks after the actual start', weeks)
		},
		durationVars() {
			return {
				min: this.kpis.minimumDurationWeeks ?? 0,
				init: this.kpis.deckTasksWeeks ?? 0,
				prep: this.kpis.preparationWeeks ?? 0,
			}
		},
		// The minimum stays in <strong>: fill everything but {min}, then split the translated sentence there.
		minDurationParts() {
			const { init, prep } = this.durationVars
			const [before, after = ''] = t('Min. Duration: {min}w (Initiation: {init}w + Prep: {prep}w)', { init, prep }).split('{min}')
			return [before, after]
		},
		floatChipClass() {
			const float = this.kpis.overallFloatWeeks
			if (float < 0) {
				return 'kpi-card__float-chip--danger'
			}
			return 'kpi-card__float-chip--success'
		},
	},
	methods: {
		// Own t/n/tc so the template works under both entry points (the legacy mixin has another signature).
		t,
		n,
		tc,
		// The connector drawn before a step, inside its phase.
		connectorClass(step) {
			if (step === 2 || step === 3) return { 'kpi-connector--active': this.processStatus === 'complete' }
			if (step === 4) return { 'kpi-connector--active': !!this.kpis.actualHandoverDate }
			if (step === 7) return { 'kpi-connector--dashed': true }
			return {}
		},
		// A date input; refs inside the phase loop come as one-item arrays.
		picker(name) {
			const ref = this.$refs[name]
			return Array.isArray(ref) ? ref[0] : ref
		},
		toggleFolded() {
			this.foldedState = !this.foldedState
			writeFolded(this.foldedState)
		},
		openDesiredCalendar() {
			if (!this.canEdit || this.saving) return
			const input = this.picker('desiredDatePicker')
			if (!input) return
			if (typeof input.showPicker === 'function') {
				try {
					input.showPicker()
					return
				} catch (e) {
					console.warn('showPicker failed', e)
				}
			}
			input.focus()
			input.click()
		},
		onDesiredDateChange(e) {
			this.pickDate('desiredStart', 'save-desired-date', e)
		},
		clearDesiredDate() {
			if (!this.canEdit || this.saving) return
			this.localRefusal = null
			this.$emit('save-desired-date', null)
			const picker = this.picker('desiredDatePicker')
			if (picker) {
				picker.value = ''
			}
		},
		openActualCalendar() {
			if (!this.canEdit || this.saving) return
			const input = this.picker('actualDatePicker')
			if (!input) return
			if (typeof input.showPicker === 'function') {
				try {
					input.showPicker()
					return
				} catch (e) {
					console.warn('showPicker failed', e)
				}
			}
			input.focus()
			input.click()
		},
		onActualDateChange(e) {
			this.pickDate('actualStart', 'save-actual-date', e)
		},
		clearActualDate() {
			if (!this.canEdit || this.saving || !this.dateBounds.canClearStart) return
			this.localRefusal = null
			this.$emit('save-actual-date', null)
			const picker = this.picker('actualDatePicker')
			if (picker) {
				picker.value = ''
			}
		},
		openHandoverCalendar() {
			if (!this.canEdit || this.saving) return
			const input = this.picker('handoverDatePicker')
			if (!input) return
			if (typeof input.showPicker === 'function') {
				try {
					input.showPicker()
					return
				} catch (e) {
					console.warn('showPicker failed', e)
				}
			}
			input.focus()
			input.click()
		},
		onHandoverDateChange(e) {
			this.pickDate('handover', 'save-handover-date', e)
		},
		clearHandoverDate() {
			if (!this.canEdit || this.saving) return
			this.localRefusal = null
			this.$emit('save-handover-date', null)
			const picker = this.picker('handoverDatePicker')
			if (picker) {
				picker.value = ''
			}
		},
		openEndCalendar() {
			if (!this.canEdit || this.saving || !this.dateBounds.canSetEnd) return
			const input = this.picker('endDatePicker')
			if (!input) return
			if (typeof input.showPicker === 'function') {
				try {
					input.showPicker()
					return
				} catch (e) {
					console.warn('showPicker failed', e)
				}
			}
			input.focus()
			input.click()
		},
		onEndDateChange(e) {
			this.pickDate('end', 'save-end-date', e)
		},
		clearEndDate() {
			if (!this.canEdit || this.saving) return
			this.localRefusal = null
			this.$emit('save-end-date', null)
			const picker = this.picker('endDatePicker')
			if (picker) {
				picker.value = ''
			}
		},
		/**
		 * Saves a picked day, or says right away why it would be refused.
		 * The picker goes back to the saved day; the summary moves it on save.
		 * @param {string} field desiredStart, actualStart, handover or end
		 * @param {string} event the save event to emit
		 * @param {Event} e the picker's change event
		 */
		pickDate(field, event, e) {
			const val = e?.target?.value ? e.target.value.trim() : ''
			const current = { desiredStart: 'desiredStartDate', actualStart: 'actualStartDate', handover: 'actualHandoverDate', end: 'actualEndDate' }[field]
			e.target.value = this.isoDateOnly(this.kpis[current])
			if (!val) return
			const message = dateRefusal(this.kpis, field, val)
			this.localRefusal = message ? { field, message } : null
			if (!message) this.$emit(event, val)
		},
		refusalFor(field) {
			if (this.localRefusal?.field === field) return this.localRefusal.message
			return this.refusal?.field === field ? this.refusal.message : ''
		},
		isoDateOnly(isoDate) {
			if (!isoDate || typeof isoDate !== 'string') return ''
			return isoDate.split('T')[0]
		},
		savePrepWeeks() {
			if (this.localPrepWeeks === null || this.localPrepWeeks === undefined || this.localPrepWeeks < 0) return
			this.$emit('save-prep-weeks', Math.round(this.localPrepWeeks))
		},
		saveExecutionWeeks() {
			const value = this.localExecutionWeeks
			if (value === '' || value === null || value === undefined) {
				this.$emit('save-execution-weeks', null)
				return
			}
			if (value < 0) return
			this.$emit('save-execution-weeks', Math.round(value))
		},
		resetExecutionWeeks() {
			this.localExecutionWeeks = this.kpis?.executionWeeks ?? ''
		},
		resetPrepWeeks() {
			this.localPrepWeeks = Number(this.kpis?.preparationWeeks ?? 0)
		},
		formatDisplayDate(isoDate) {
			if (!isoDate || typeof isoDate !== 'string') {
				return ''
			}
			const parts = isoDate.split('T')[0].split('-')
			if (parts.length === 3) {
				return t('{day}/{month}/{year}', { day: parts[2], month: parts[1], year: parts[0] })
			}
			return isoDate
		},
	},
}
</script>

<style scoped>
.timeline-kpi-bar {
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: 12px;
	padding: 12px 16px;
	margin-bottom: 16px;
	box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
	container-type: inline-size;
	container-name: kpi-bar;
}

.timeline-kpi-bar__status-row {
	display: flex;
	justify-content: space-between;
	align-items: center;
	margin-bottom: 12px;
	padding-bottom: 8px;
	border-bottom: 1px solid var(--color-border-dark);
	flex-wrap: wrap;
	gap: 8px;
}

.timeline-kpi-bar__title-tag {
	font-weight: 700;
	font-size: 13px;
	letter-spacing: 0.5px;
	color: var(--color-text-maxcontrast);
}

.timeline-kpi-bar__badges {
	display: flex;
	align-items: center;
	gap: 8px;
	flex-wrap: wrap;
}

.status-pill {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	padding: 3px 10px;
	border-radius: 9999px;
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.4px;
}

.status-pill--success {
	background: rgba(16, 185, 129, 0.12);
	color: #059669;
	border: 1px solid rgba(16, 185, 129, 0.3);
}

.status-pill--warning {
	background: rgba(245, 158, 11, 0.12);
	color: #d97706;
	border: 1px solid rgba(245, 158, 11, 0.3);
}

.status-pill--danger {
	background: rgba(239, 68, 68, 0.12);
	color: #dc2626;
	border: 1px solid rgba(239, 68, 68, 0.3);
}

.status-dot {
	width: 8px;
	height: 8px;
	border-radius: 50%;
	background: currentColor;
}

.float-pill {
	display: inline-flex;
	align-items: center;
	padding: 3px 10px;
	border-radius: 9999px;
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.4px;
	background: #0f172a;
	color: #f8fafc;
}

.float-pill--danger {
	background: #dc2626;
	color: #fff;
}

/* Fold control and the folded line (only with the foldable prop) */
.timeline-kpi-bar__fold {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	margin: 0;
	padding: 2px 6px 2px 0;
	border: 0;
	border-radius: 6px;
	background: none;
	font: inherit;
	color: inherit;
	letter-spacing: inherit;
	cursor: pointer;
}

.timeline-kpi-bar__chevron {
	display: inline-flex;
	color: var(--color-text-maxcontrast);
	transition: transform 0.15s ease;
}

.timeline-kpi-bar--folded .timeline-kpi-bar__chevron {
	transform: rotate(-90deg);
}

.timeline-kpi-bar__summary {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px 10px;
	margin: 0;
	padding-left: 26px;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}

.timeline-kpi-bar__summary-phase {
	margin-right: 4px;
	font-size: 10px;
	font-weight: 700;
	letter-spacing: 0.5px;
	text-transform: uppercase;
}

.timeline-kpi-bar__summary-item strong {
	color: var(--color-main-text);
	font-weight: 600;
}

/* Cards Row */
.timeline-kpi-bar__cards {
	display: flex;
	align-items: stretch;
	justify-content: space-between;
	gap: 6px;
}

.kpi-phase {
	display: flex;
	flex-direction: column;
	flex: 3 1 0;
	min-width: 0;
}

.kpi-phase--delivery {
	flex: 1.15 1 0;
}

.kpi-phase__label {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 6px;
	font-size: 9px;
	font-weight: 700;
	line-height: 14px;
	letter-spacing: 0.8px;
	text-transform: uppercase;
	color: var(--color-text-maxcontrast);
}

.kpi-phase__label::after {
	content: '';
	flex: 1;
	height: 1px;
	background: var(--color-border);
}

.kpi-group {
	display: flex;
	align-items: stretch;
	flex: 1 1 auto;
	min-width: 0;
	gap: 6px;
}

.kpi-card {
	display: flex;
	align-items: center;
	gap: 8px;
	flex: 1 1 0;
	min-width: 0;
	background: var(--color-background-hover);
	padding: 8px 10px;
	border-radius: 8px;
	border: 1px solid var(--color-border);
	box-sizing: border-box;
	transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.kpi-card:hover {
	border-color: var(--color-border-dark);
}

.kpi-card__step {
	width: 20px;
	height: 20px;
	min-width: 20px;
	border-radius: 50%;
	background: #4f46e5;
	color: #ffffff;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 11px;
	font-weight: 700;
	flex-shrink: 0;
}

.kpi-card__icon {
	display: flex;
	align-items: center;
	justify-content: center;
	color: var(--color-text-maxcontrast);
	flex-shrink: 0;
}

.kpi-card__icon--calendar {
	color: #3b82f6;
}

.kpi-card__icon--clock {
	color: #f59e0b;
}

.kpi-card__icon--diamond {
	color: #8b5cf6;
}

.kpi-card__icon--play {
	color: #4f46e5;
}

.kpi-card__icon--success {
	color: #10b981;
}

.kpi-card__icon--warning {
	color: #f59e0b;
}

.kpi-card__icon--muted {
	color: var(--color-text-maxcontrast);
}

.kpi-card__step--success {
	background: #10b981;
}

.kpi-card__content {
	display: flex;
	flex-direction: column;
	justify-content: center;
	min-width: 0;
	flex: 1;
}

.kpi-card__header-line {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 4px;
}

.kpi-card__label {
	font-size: 10px;
	font-weight: 700;
	color: var(--color-text-maxcontrast);
	letter-spacing: 0.5px;
	text-transform: uppercase;
	margin-bottom: 2px;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.kpi-card__value {
	font-size: 13px;
	font-weight: 700;
	color: var(--color-main-text);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.kpi-card__value--compact {
	font-size: 11px !important;
	font-weight: 700;
	line-height: 16px;
}

.kpi-card__value--clickable {
	cursor: pointer;
}

.kpi-card__value--clickable:hover {
	color: var(--color-primary-element);
	text-decoration: underline;
}

.kpi-card__subtext {
	font-size: 10px;
	color: var(--color-text-maxcontrast);
	margin-top: 1px;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.kpi-connector {
	flex: 0 1 14px;
	min-width: 6px;
	height: 2px;
	background: var(--color-border-dark);
	align-self: center;
}

.kpi-connector--dashed {
	border-top: 2px dashed var(--color-border-dark);
	background: none;
	height: 0;
}

.kpi-connector--active {
	background: #10b981;
}

.kpi-connector--group-link {
	flex: 0 1 14px;
	min-width: 6px;
	/* Phase label height: keeps the link centred on the cards, not the label */
	margin-top: 20px;
}

/* Process Card specifics */
.kpi-card--process {
	border-color: rgba(59, 130, 246, 0.25);
}

.kpi-card--process.kpi-card--complete {
	border-color: rgba(16, 185, 129, 0.35);
}

.kpi-card--completion.kpi-card--complete {
	border-color: rgba(16, 185, 129, 0.35);
}

/* Handover and End Card specifics: dashed until the date is recorded */
.kpi-card--handover,
.kpi-card--end {
	border-style: dashed;
}

.kpi-card__handover-btn {
	align-self: flex-start;
	margin: 4px 0 2px;
}

.kpi-card__subtext--warning {
	color: var(--color-warning-text, #b45309);
	white-space: normal;
}

.kpi-card__subtext--error {
	color: var(--color-error-text, #c9302c);
	white-space: normal;
}

.kpi-card--handover.kpi-card--complete,
.kpi-card--end.kpi-card--complete {
	border-style: solid;
	border-color: rgba(16, 185, 129, 0.35);
	background: linear-gradient(135deg, rgba(16, 185, 129, 0.08), var(--color-background-hover) 60%);
}

.start-date-inline-right--start {
	justify-content: flex-start;
	flex: 0 1 auto;
	min-height: 20px;
}

.kpi-process-pill {
	display: inline-flex;
	align-items: center;
	padding: 1px 6px;
	border-radius: 9999px;
	font-size: 9px;
	font-weight: 700;
	letter-spacing: 0.3px;
	line-height: 14px;
	flex-shrink: 0;
}

.kpi-process-pill--success {
	background: rgba(16, 185, 129, 0.14);
	color: #059669;
}

.kpi-process-pill--warning {
	background: rgba(245, 158, 11, 0.14);
	color: #d97706;
}

.kpi-process-pill--neutral {
	background: rgba(100, 116, 139, 0.14);
	color: var(--color-text-maxcontrast);
}

.process-metrics-row {
	display: flex;
	align-items: center;
	gap: 4px;
	margin: 1px 0;
	flex-wrap: wrap;
}

.process-counter-badge {
	display: inline-flex;
	align-items: center;
	gap: 2px;
	padding: 1px 6px;
	border-radius: 5px;
	font-weight: 700;
	font-size: 11px;
	line-height: 15px;
}

.process-counter-badge--complete {
	background: rgba(16, 185, 129, 0.12);
	color: #059669;
	border: 1px solid rgba(16, 185, 129, 0.3);
}

.process-counter-badge--progress {
	background: rgba(79, 70, 229, 0.10);
	color: #4f46e5;
	border: 1px solid rgba(79, 70, 229, 0.25);
}

.process-counter-badge--idle {
	background: var(--color-background-hover);
	color: var(--color-text-maxcontrast);
	border: 1px solid var(--color-border);
}

.process-counter-count {
	font-size: 12px;
	font-weight: 800;
}

.process-counter-divider {
	font-size: 10px;
	opacity: 0.6;
	margin: 0 1px;
}

.process-counter-total {
	font-size: 11px;
	font-weight: 700;
}

.process-counter-suffix {
	font-size: 9px;
	font-weight: 600;
	margin-left: 2px;
	opacity: 0.85;
}

.process-missing-chip {
	font-size: 9px;
	font-weight: 700;
	padding: 1px 5px;
	border-radius: 4px;
	background: rgba(239, 68, 68, 0.12);
	color: #dc2626;
	border: 1px solid rgba(239, 68, 68, 0.25);
	cursor: help;
	line-height: 13px;
}

.process-subtext {
	max-width: 100%;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

/* Preparation Time Card specifics */
.prep-input-row {
	display: flex;
	align-items: center;
	gap: 6px;
	margin: 1px 0;
}

.prep-input-wrap {
	display: inline-flex;
	align-items: center;
	background: var(--color-background-hover);
	border: 1px solid var(--color-border);
	border-radius: 5px;
	padding: 1px 6px 1px 3px;
	transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.prep-input-wrap:focus-within {
	border-color: var(--color-primary-element);
	box-shadow: 0 0 0 2px var(--color-primary-element-light);
}

.prep-number-field {
	width: 38px;
	background: transparent;
	border: none;
	outline: none;
	font-size: 13px;
	font-weight: 700;
	color: var(--color-main-text);
	text-align: right;
	padding: 1px 2px;
}

.prep-unit-suffix {
	font-size: 11px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	margin-left: 2px;
	cursor: pointer;
}

.prep-save-btn {
	height: 22px !important;
	padding: 0 8px !important;
	font-weight: 600;
	font-size: 11px !important;
}

.kpi-card__subtext--breakdown {
	color: var(--color-primary-element);
	font-weight: 600;
	margin-top: 2px;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

/* Start Dates Card specifics */
.kpi-card--desired {
	border-color: rgba(79, 70, 229, 0.3);
}

.start-date-rows {
	display: flex;
	flex-direction: column;
	gap: 2px;
	margin-top: 1px;
}

.start-date-inline-row {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 6px;
	min-height: 20px;
}

.start-date-inline-left {
	display: inline-flex;
	align-items: center;
	gap: 3px;
	flex-shrink: 0;
	min-width: 46px;
}

.subrow-title {
	font-size: 9px;
	font-weight: 700;
	letter-spacing: 0.4px;
	color: var(--color-text-maxcontrast);
	text-transform: uppercase;
}

.start-date-inline-right {
	position: relative;
	display: inline-flex;
	align-items: center;
	justify-content: flex-end;
	gap: 4px;
	min-width: 0;
	flex: 1;
}

.kpi-native-date-hidden {
	position: absolute;
	right: 0;
	bottom: 0;
	width: 1px;
	height: 1px;
	padding: 0;
	margin: 0;
	border: 0;
	opacity: 0;
	pointer-events: none;
}

.desired-date-row {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	min-width: 0;
	white-space: nowrap;
}

.desired-date-row--empty {
	display: inline-flex;
	align-items: center;
	gap: 6px;
}

.kpi-card__placeholder {
	font-size: 11px;
	color: var(--color-text-maxcontrast);
	font-style: italic;
	white-space: nowrap;
}

.set-date-btn {
	padding: 0 6px !important;
	height: 18px !important;
	font-size: 10px !important;
	line-height: 16px !important;
	border-radius: 4px;
	font-weight: 600;
	display: inline-flex !important;
	align-items: center !important;
	gap: 2px !important;
}

.kpi-card__mini-btn {
	padding: 0 !important;
	height: 18px !important;
	width: 18px !important;
	min-width: 18px !important;
	display: inline-flex !important;
	align-items: center !important;
	justify-content: center !important;
	border-radius: 3px;
}

.kpi-card__mini-btn--clear:hover {
	color: var(--color-error);
}

.kpi-card__float-chip {
	font-size: 9px;
	font-weight: 700;
	padding: 1px 4px;
	border-radius: 4px;
	line-height: 13px;
	white-space: nowrap;
	flex-shrink: 0;
}

.kpi-card__float-chip--success {
	background: rgba(16, 185, 129, 0.15);
	color: #059669;
}

.kpi-card__float-chip--danger {
	background: rgba(239, 68, 68, 0.15);
	color: #dc2626;
}

/* Container Queries for responsive adaptation */
/* < 1400px: Initiation on its own row, Execution + Delivery below */
@container kpi-bar (max-width: 1399px) {
	.timeline-kpi-bar__cards {
		flex-wrap: wrap;
		row-gap: 10px;
	}
	.kpi-phase--initiation {
		flex-basis: 100%;
	}
	.timeline-kpi-bar__cards > .kpi-connector--group-link:nth-child(2) {
		display: none;
	}
}

/* < 980px: every phase on its own row */
@container kpi-bar (max-width: 979px) {
	.kpi-phase {
		flex-basis: 100%;
	}
	.kpi-connector--group-link {
		display: none;
	}
}

/* < 720px: cards stack vertically */
@container kpi-bar (max-width: 719px) {
	.kpi-group {
		flex-direction: column;
		gap: 8px;
	}
	.kpi-connector {
		display: none;
	}
	.timeline-kpi-bar__status-row {
		flex-direction: column;
		align-items: flex-start;
		gap: 8px;
	}
	.timeline-kpi-bar__badges {
		width: 100%;
		justify-content: flex-start;
	}
}

/* Fallback media queries for browsers that do not support container queries */
@supports not (container-type: inline-size) {
	@media (max-width: 1399px) {
		.timeline-kpi-bar__cards {
			flex-wrap: wrap;
			row-gap: 10px;
		}
		.kpi-phase--initiation {
			flex-basis: 100%;
		}
		.timeline-kpi-bar__cards > .kpi-connector--group-link:nth-child(2) {
			display: none;
		}
	}

	@media (max-width: 979px) {
		.kpi-phase {
			flex-basis: 100%;
		}
		.kpi-connector--group-link {
			display: none;
		}
	}

	@media (max-width: 719px) {
		.kpi-group {
			flex-direction: column;
			gap: 8px;
		}
		.kpi-connector {
			display: none;
		}
		.timeline-kpi-bar__status-row {
			flex-direction: column;
			align-items: flex-start;
			gap: 8px;
		}
		.timeline-kpi-bar__badges {
			width: 100%;
			justify-content: flex-start;
		}
	}
}
</style>
