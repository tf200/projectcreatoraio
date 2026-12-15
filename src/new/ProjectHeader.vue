<template>
 <header class="pc-project-header">
  <div class="pc-header-main">
   <div class="pc-project-identity"><h1>{{ project.name }}</h1><div class="pc-project-meta"><span>#{{ project.number }}</span><span>{{ t('{type} project', { type: projectType }) }}</span><span v-if="project.loc_city" ref="location" class="pc-location"><button ref="locationButton" type="button" class="pc-location__btn" :aria-expanded="String(locationOpen)" aria-controls="pc-location-pop" @click="toggleLocation"><MapMarkerOutline :size="17" />{{ project.loc_city }}<ChevronDown :size="14" class="pc-location__caret" /></button><div v-if="locationOpen" id="pc-location-pop" class="pc-location__pop" role="dialog" :aria-label="t('Project location')"><LocationMenu :street="project.loc_street || ''" :city="project.loc_city || ''" :zip="project.loc_zip || ''" :search-url="locationUrl" @edit="editLocation" /></div></span><span>{{ project.client_name }}</span></div></div>
   <ProjectActions ref="actions" class="pc-header-actions" :project="project" :context="context" :can-tour="canTour" @tour="$emit('tour')" @navigate="$emit('navigate', $event)" @updated="$emit('updated')" @deleted="$emit('deleted', $event)" />
  </div>
  <div class="pc-badges">
   <span class="pc-badge" :class="{ 'pc-positive': Number(project.status) === 1 }"><CircleOutline :size="15" />{{ t('Status: {status}', { status: lowerFirst(statusLabel) }) }}</span>
   <button class="pc-badge" @click="$emit('navigate', 'planning')">{{ overview.planning.loading ? t('Loading phase…') : overview.planning.error ? t('Phase unavailable') : planning.currentPhase ? t('Project phase: {phase}', { phase: planning.currentPhase }) : t('Phase not set') }}</button>
   <button class="pc-badge pc-primary-tint" @click="$emit('navigate', 'tasks')"><ChartDonut :size="18" />{{ overview.planning.loading ? t('Loading progress…') : progress.percent === null ? t('Progress unavailable') : t('{percent}% checklist completed', { percent: progress.percent }) }}</button>
   <span v-if="!context.isExternal" ref="attention" class="pc-attention">
    <button ref="attentionButton" type="button" class="pc-badge pc-attention__btn" :class="attentionTone" :aria-expanded="String(attentionOpen)" aria-controls="pc-attention-pop" @click="toggleAttention"><CheckCircleOutline v-if="attentionClear" :size="17" class="pc-attention__ok" /><AlertOutline v-else :size="17" :class="{ 'pc-attention__wait': attention.loading }" />{{ attentionText }}<ChevronDown :size="14" class="pc-attention__caret" /></button>
    <div v-if="attentionOpen" id="pc-attention-pop" class="pc-attention__pop" role="dialog" :aria-label="t('Attention points')"><AttentionMenu :state="attention" @go="goAttention" /></div>
   </span>
   <button class="pc-badge pc-badge--milestone" :class="{ 'pc-tone-danger': milestone && milestone.state === 'overdue', 'pc-tone-warning': milestone && milestone.state === 'today' }" :title="milestoneHint" @click="$emit('navigate', 'tasks')"><AlertCircleOutline v-if="milestone && milestone.state === 'overdue'" :size="17" /><CalendarMonthOutline v-else :size="17" />{{ milestoneText }}<span v-if="milestone && milestone.more" class="pc-badge-more">+{{ milestone.more }}</span></button>
  </div>
  <nav class="pc-tabs" :aria-label="t('Project sections')"><a v-for="item in availableTabs" :key="item.id" :href="tabUrl(item.id)" :aria-current="tab === item.id ? 'page' : null" @click.prevent="$emit('navigate', item.id)"><component :is="item.icon" :size="18" />{{ item.label }}</a></nav>
 </header>
</template>
<script>
import ProjectActions from './ProjectActions.vue'
import LocationMenu from './LocationMenu.vue'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import MapMarkerOutline from 'vue-material-design-icons/MapMarkerOutline.vue'
import CircleOutline from 'vue-material-design-icons/CircleOutline.vue'
import ChartDonut from 'vue-material-design-icons/ChartDonut.vue'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import AttentionMenu from './AttentionMenu.vue'
import { attentionOf } from './attention.js'
import { progressSummary, planningSummary, nextMilestoneOf } from './overview.js'

import ViewDashboardOutline from 'vue-material-design-icons/ViewDashboardOutline.vue'
import ClipboardCheckOutline from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import NoteTextOutline from 'vue-material-design-icons/NoteTextOutline.vue'
import CalendarMonthOutline from 'vue-material-design-icons/CalendarMonthOutline.vue'
import FolderOutline from 'vue-material-design-icons/FolderOutline.vue'
import Draw from 'vue-material-design-icons/Draw.vue'
import AccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import History from 'vue-material-design-icons/History.vue'
import { t, n } from './l10n.mjs'
import { PROJECT_TYPES } from '../macros/project-types.js'
import { getProjectStatusLabel } from '../constants/project-statuses.js'
import { interfaceUrl } from './navigation.js'
export default {
 components: { ProjectActions, LocationMenu, AttentionMenu, ChevronDown, MapMarkerOutline, CircleOutline, ChartDonut, AlertCircleOutline, AlertOutline, CheckCircleOutline, CalendarMonthOutline, AccountGroupOutline },
 props: { context: { type: Object, required: true }, overview: { type: Object, required: true }, project: { type: Object, required: true }, tab: { type: String, required: true }, base: { type: String, required: true }, canTour: { type: Boolean, default: false } },
 data: () => ({ locationOpen: false, attentionOpen: false }),
 computed: {
  progress() { return progressSummary(this.overview.planning.data) },
  planning() { return planningSummary(this.overview.planning.data) },
  // The open task whose due date comes up first (overview.js, nextMilestoneOf).
  milestone() { return this.overview.tasks?.data ? nextMilestoneOf(this.overview.tasks.data) : null },
  milestoneText() {
   if (this.overview.tasks?.loading) return t('Loading milestone…')
   if (this.overview.tasks?.error) return t('Milestone unavailable')
   return this.milestone ? t('Next milestone: {title} · {when}', { title: this.milestone.title, when: this.milestone.when }) : t('Next milestone not scheduled')
  },
  // Hovering lists the tasks the number counts.
  milestoneHint() {
   if (!this.milestone || !this.milestone.more) return t('Open Tasks')
   const heading = this.milestone.state === 'overdue' ? t('Overdue') : this.milestone.state === 'today' ? t('Due today') : t('Due {date}', { date: this.milestone.when })
   return heading + ':\n' + this.milestone.tasks.map(title => '• ' + title).join('\n')
  },
  // What is missing, late or stuck (attention.js); the planning conflict and risk notes are points in it.
  attention() { return attentionOf({ project: this.project, overview: this.overview, userId: this.context.userId }) },
  attentionClear() { return !this.attention.loading && this.attention.count === 0 && !this.attention.unchecked.length },
  attentionTone() { return this.attention.loading ? '' : this.attention.count ? 'pc-tone-warning' : '' },
  attentionText() {
   if (this.attention.loading && !this.attention.count) return t('Checking…')
   return this.attention.count ? n('%n attention point', '%n attention points', this.attention.count) : t('No attention points')
  },
  statusLabel() { return getProjectStatusLabel(this.project.status) },
  projectType() { return PROJECT_TYPES.find(p => p.id === Number(this.project.type))?.label || '' },
  locationUrl() { return 'https://www.openstreetmap.org/search?query=' + encodeURIComponent([this.project.loc_street, this.project.loc_zip, this.project.loc_city].filter(Boolean).join(' ')) },
  availableTabs() {
   return [
    { id: 'overview', label: t('Overview'), icon: ViewDashboardOutline },
    { id: 'tasks', label: t('Tasks'), icon: ClipboardCheckOutline },
    { id: 'notes', label: t('Notes'), icon: NoteTextOutline },
    { id: 'planning', label: t('Planning'), icon: CalendarMonthOutline },
    { id: 'documents', label: t('Documents'), icon: FolderOutline },
    { id: 'whiteboard', label: t('Whiteboard'), icon: Draw },
    { id: 'members', label: t('Members'), icon: AccountGroupOutline },
    { id: 'activity', label: t('Activity'), icon: History },
    { id: 'agenda', label: t('Calendar'), icon: CalendarMonthOutline },
   ].filter(item => !this.disabledTabs.includes(item.id))
  },
  // Sections whose app this person cannot use, e.g. Calendar for an external collaborator.
  disabledTabs() {
   const features = this.context.features || {}
   return Object.entries({ tasks: 'deck', intake: 'deck', agenda: 'calendar', whiteboard: 'whiteboard' })
    .filter(([, feature]) => features[feature] === false).map(([tab]) => tab)
  },
 },
 watch: { 'project.id'() { this.locationOpen = false; this.attentionOpen = false } },
 mounted() {
  document.addEventListener('click', this.onOutside, true)
  document.addEventListener('keydown', this.onKey)
 },
 beforeDestroy() {
  document.removeEventListener('click', this.onOutside, true)
  document.removeEventListener('keydown', this.onKey)
 },
 methods: {
  // "Actief" reads "Status: actief" after the label.
  lowerFirst(text) { const value = String(text || ''); return value.charAt(0).toLocaleLowerCase() + value.slice(1) },
  t,
  n,
  tabUrl(tab) { return interfaceUrl(this.base, { projectId: this.project.id, tab }) },
  // The city opens the location menu; a keyboard user lands on its first link.
  toggleLocation(event) {
   this.locationOpen = !this.locationOpen
   if (this.locationOpen && event?.detail === 0) this.$nextTick(() => this.$refs.location?.querySelector('.pc-location__pop a, .pc-location__pop button')?.focus())
  },
  // The attention badge opens its list under it; a keyboard user lands on its first link.
  toggleAttention(event) {
   this.attentionOpen = !this.attentionOpen
   if (this.attentionOpen) this.locationOpen = false
   if (this.attentionOpen && event?.detail === 0) this.$nextTick(() => this.$refs.attention?.querySelector('.pc-attention__pop button')?.focus())
  },
  // A point leads to where it is fixed: a tab, or the project details dialog.
  goAttention(action) {
   this.attentionOpen = false
   if (action?.open === 'details') this.$refs.actions.openDetails()
   else if (action?.tab) this.$emit('navigate', action.tab)
  },
  onKey(event) {
   if (event.key === 'Escape' && this.locationOpen) { this.locationOpen = false; this.$refs.locationButton?.focus() }
   if (event.key === 'Escape' && this.attentionOpen) { this.attentionOpen = false; this.$refs.attentionButton?.focus() }
  },
  onOutside(event) {
   if (this.locationOpen && !this.$refs.location?.contains(event.target)) this.locationOpen = false
   if (this.attentionOpen && !this.$refs.attention?.contains(event.target)) this.attentionOpen = false
  },
  editLocation() { this.locationOpen = false; this.$refs.actions.openClient() },
  // The overview's "View project details".
  openDetails() { this.$refs.actions.openDetails() },
 },
}
</script>

<style scoped>
.pc-location { position: relative; display: inline-flex; }
.pc-location__btn { display: inline-flex; align-items: center; gap: 5px; min-height: 0; margin: 0; padding: 2px 4px; border: 0; border-radius: var(--iz-radius); background: transparent; color: var(--color-primary-element); font: inherit; cursor: pointer; }
.pc-location__btn:hover { background: var(--iz-surface-subtle); }
.pc-location__btn[aria-expanded="true"] { background: var(--iz-accent-bg); color: var(--iz-accent-bg-text); }
.pc-location__caret { display: inline-flex; opacity: 0.7; }
.pc-location__pop { position: absolute; z-index: 60; inset-block-start: calc(100% + 6px); inset-inline-start: 0; width: 320px; max-width: calc(100vw - 32px); padding: 6px; border: 1px solid var(--iz-border); border-radius: var(--iz-radius-lg); background: var(--iz-surface); box-shadow: var(--iz-shadow-lift, 0 12px 32px rgba(0, 0, 0, 0.16)); font-size: var(--iz-fs-md); color: var(--iz-text); }
/* On a phone the city can sit mid-row; the menu then spans the row under it. */
@media (max-width: 700px) {
 .pc-project-meta { position: relative; }
 .pc-location { position: static; }
 .pc-location__pop { inset-inline: 0; width: auto; }
}

/* The attention badge and its list. */
.pc-attention { position: relative; display: inline-flex; }
.pc-new .pc-badges .pc-attention__btn { transition: background var(--iz-transition), box-shadow var(--iz-transition); }
.pc-new .pc-badges .pc-attention__btn:hover { box-shadow: inset 0 0 0 1px var(--iz-border-strong); }
.pc-new .pc-badges .pc-attention__btn[aria-expanded="true"] { box-shadow: inset 0 0 0 1px var(--iz-warning-text); }
.pc-new .pc-badges .pc-attention__btn:not(.pc-tone-warning)[aria-expanded="true"] { box-shadow: inset 0 0 0 1px var(--iz-border-strong); }
.pc-attention__ok { display: inline-flex; color: var(--iz-success-text); }
.pc-attention__wait { opacity: 0.45; }
.pc-attention__caret { display: inline-flex; margin-inline-start: -2px; opacity: 0.7; transition: transform var(--iz-transition); }
.pc-attention__btn[aria-expanded="true"] .pc-attention__caret { transform: rotate(180deg); }
.pc-attention__pop { position: absolute; z-index: 60; inset-block-start: calc(100% + 8px); inset-inline-start: 0; width: 440px; max-width: calc(100vw - 32px); max-height: min(72vh, 620px); overflow: auto; overscroll-behavior: contain; padding: 6px; border: 1px solid var(--iz-border); border-radius: var(--iz-radius-lg); background: var(--iz-surface); box-shadow: var(--iz-shadow-lift, 0 12px 32px rgba(0, 0, 0, 0.16)); transform-origin: top left; animation: pc-attention-in 180ms cubic-bezier(0.16, 1, 0.3, 1); }
@keyframes pc-attention-in { from { opacity: 0; transform: translateY(-4px) scale(0.985); } }
@media (max-width: 700px) {
 .pc-badges { position: relative; }
 .pc-attention { position: static; }
 .pc-attention__pop { inset-inline: 0; width: auto; }
}
@media (prefers-reduced-motion: reduce) {
 .pc-attention__pop { animation: none; }
 .pc-attention__caret { transition: none; }
}
</style>
