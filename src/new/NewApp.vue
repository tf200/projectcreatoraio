<template>
 <NcContent app-name="projectcreatoraio">
  <NcAppContent :allow-swipe-navigation="false">
   <main class="pc-new">
    <section v-if="contextLoading" class="pc-state" role="status">{{ t('Loading project workspace…') }}</section>
    <section v-else-if="contextError" class="pc-state" role="alert">
     <h1>{{ t('Project workspace unavailable') }}</h1><p>{{ contextError }}</p>
     <button class="pc-button" @click="initialize">{{ t('Try again') }}</button>
    </section>
    <section v-else-if="!hasAccess" class="pc-state">
     <h1>{{ t('No organization assigned') }}</h1>
     <p>{{ t('Ask your administrator for access to an organization.') }}</p>
    </section>
    <template v-else>
     <p v-if="isExternal" class="pc-guest-banner" role="note">{{ guestOf ? t('Guest of {organizations}', { organizations: guestOf }) : t('Guest') }} · {{ t('You see only the projects you were invited to.') }}</p>
     <ProjectShelf ref="shelf" :projects="projects" :selected-id="route.projectId" :selected-name="project ? project.name : ''" :loading="listLoading" :error="listError" :filters="filters" :base="base" :is-global-admin="context.isGlobalAdmin" :is-organization-admin="context.organizationRole === 'admin' && !context.isGlobalAdmin" :my-project-ids="myProjectIds" :recent-project-ids="recentProjectIds" :can-create="!isExternal" @filter="setFilter" @open="navigate($event, route.tab)" @retry="retryList" @create="openCreate" />
     <TourLauncher v-if="!practice && !isExternal" ref="tour" />
    <p v-if="deletedNotice" class="pc-view__notice pc-view__notice--ok pc-created-notice" role="status">{{ deletedNotice }}</p>
    <NewCreate v-if="route.create" :context="context" :back-label="returnLabel" :back-href="returnHref" @cancel="cancelCreate" @created="onCreated" />
    <template v-else-if="route.projectId">
     <section v-if="projectLoading" class="pc-state" role="status">{{ t('Loading project…') }}</section>
     <section v-else-if="projectError" class="pc-state" role="alert">
      <h1>{{ t('Project unavailable') }}</h1><p>{{ projectError }}</p>
      <button class="pc-button" @click="loadProject">{{ t('Try again') }}</button>
      <button class="pc-secondary" @click="$refs.shelf.openPicker()">{{ t('Choose another project') }}</button>
     </section>
     <template v-else-if="project">
      <p v-if="createdNotice && createdNotice.projectId === route.projectId" class="pc-view__notice pc-view__notice--ok pc-created-notice" role="status">{{ createdNotice.text }}</p>
      <ProjectHeader ref="header" :can-tour="!isExternal" @tour="openTour" @updated="refreshProject" @deleted="onDeleted" :overview="overview" :context="context" :project="project" :tab="route.tab" :base="base" @navigate="navigate(route.projectId, $event)" />
      <NewOverview :overview="overview" :context="context" @retry="reloadOverview" v-if="route.tab === 'overview'" :project="project" @edit-details="$refs.header.openDetails()" @navigate="navigate(route.projectId, $event)" />
      <section v-else class="pc-module" :class="'pc-module--' + route.tab" :aria-label="tabLabel" :aria-busy="projectLoading">
       <div v-if="moduleError" class="pc-state" role="alert"><h2>{{ t('Section unavailable') }}</h2><p>{{ t('This section could not be shown.') }}</p><button class="pc-button" @click="moduleError = false">{{ t('Try again') }}</button></div>
       <ProjectModule v-else :key="route.projectId + ':' + route.tab" :project="project" :context="context" :tab="route.tab" :direct-chat-user="directChatUser" @direct-chat="openDirectChat" />
      </section>
     </template>
    </template>
    <section v-else-if="!listLoading && !listError" class="pc-state">
     <h1>{{ t('Your project workspace') }}</h1>
     <p v-if="isExternal">{{ t('Choose a project from the shelf above.') }}</p>
     <p v-else>{{ t('Create a project to get started. Your projects will appear in the shelf above.') }}</p>
     <a v-if="!isExternal" class="pc-button" :href="base + '/create'" @click.prevent="openCreate">{{ t('New project') }}</a>
     <button v-if="!isExternal" type="button" class="pc-secondary pc-state-tour" @click="openTour"><HelpCircleOutline :size="18" />{{ t('Guided tour') }}</button>
    </section>
    </template>
   </main>
  </NcAppContent>
 </NcContent>
</template>
<script>
import overviewState from './overview-state.js'
import { t } from './l10n.mjs'

import NcContent from './nc-content.mjs'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import { generateUrl } from '@nextcloud/router'
import { api, errorMessage } from './api.js'
import { readRoute, interfaceUrl, normalizeTab } from './navigation.js'
import ProjectShelf from './ProjectShelf.vue'
import ProjectHeader from './ProjectHeader.vue'
import NewOverview from './NewOverview.vue'
import ProjectModule from './ProjectModule.vue'
import NewCreate from './NewCreate.vue'
import TourLauncher from './TourLauncher.vue'
import HelpCircleOutline from 'vue-material-design-icons/HelpCircleOutline.vue'
import { isPractice } from './practice/mode.js'

export default {
 mixins: [overviewState],
 name: 'NewProjectApp',
 components: { NcContent, NcAppContent, ProjectShelf, ProjectHeader, NewOverview, ProjectModule, NewCreate, TourLauncher, HelpCircleOutline },
 data() {
  return { practice: isPractice(), base: generateUrl('/apps/projectcreatoraio'), route: readRoute(location.pathname, location.search), context: null, contextLoading: true, contextError: '', projects: [], myProjectIds: [], recentProjectIds: [], listLoaded: false, listLoading: false, listError: '', project: null, projectLoading: false, projectError: '', filters: { query: '', status: 'all', sort: 'recent', organization: 'all', scope: 'all', client: '' }, moduleError: false, directChatUser: null, returnRoute: null, createdNotice: null, deletedNotice: '', requestVersion: 0, listVersion: 0, contextVersion: 0 }
 },
 computed: {
  hasAccess() { return !!(this.context?.isGlobalAdmin || this.context?.organizationId || this.context?.isExternal) },
  isExternal() { return !!this.context?.isExternal },
  // External collaborators see whose guest they are, and cannot create projects.
  guestOf() { return (this.context?.hostOrganizations || []).map(o => o.name).filter(Boolean).join(', ') },
  // The open section's name, as the header's tabs say it.
  tabLabel() { return { tasks: t('Tasks'), notes: t('Notes'), planning: t('Planning'), documents: t('Documents'), intake: t('Intake form'), whiteboard: t('Whiteboard'), members: t('Members'), activity: t('Activity'), agenda: t('Calendar') }[this.route.tab] || this.route.tab },
  // The New project page leads back to the project it was opened from.
  returnLabel() { return this.returnRoute ? (this.projects.find(p => Number(p.id) === this.returnRoute.projectId)?.name || '') : '' },
  returnHref() { return interfaceUrl(this.base, this.returnRoute || {}, true) },
 },
 mounted() { window.addEventListener('popstate', this.onPopState); this.initialize() },
 beforeDestroy() { this.requestVersion++; this.listVersion++; this.contextVersion++; window.removeEventListener('popstate', this.onPopState) },
 errorCaptured(error) { console.error('New project module failed', error); this.moduleError = true; return false },
 methods: {
  async initialize() {
   const version = ++this.contextVersion
   this.contextLoading = true; this.contextError = ''
   try {
    const context = await api.context()
    if (version !== this.contextVersion) return
    this.context = context
    if (this.hasAccess) await this.loadRoute()
   } catch (error) { if (version === this.contextVersion) this.contextError = errorMessage(error) }
   finally { if (version === this.contextVersion) this.contextLoading = false }
  },
  setFilter({ key, value }) { this.$set(this.filters, key, value) },
  // The Guided tour button: the tour over this page, or, on the practice page, its start card.
  openTour() { if (this.practice) this.$emit('tour'); else this.$refs.tour?.open() },
  async loadList() {
   const version = ++this.listVersion
   this.listLoading = true; this.listError = ''
   try {
    const scoped = this.context.organizationRole === 'admin' && !this.context.isGlobalAdmin
    const [rows, mine] = await Promise.all([api.list(), scoped ? api.myProjects(this.context.userId) : Promise.resolve([])])
    if (!Array.isArray(rows) || !Array.isArray(mine)) throw new Error('Invalid project list response')
    if (version === this.listVersion) { this.projects = rows; this.myProjectIds = mine.map(p => Number(p.id)); this.listLoaded = true }
   }
   catch (error) { if (version === this.listVersion) { this.projects = []; this.listError = errorMessage(error) } }
   finally { if (version === this.listVersion) this.listLoading = false }
  },
  async loadProject() {
   const version = ++this.requestVersion
   const id = this.route.projectId
   this.project = null; this.projectLoading = true; this.projectError = ''; this.moduleError = false
   try {
    const project = await api.project(id)
    if (version !== this.requestVersion) return
    if (!project || Number(project.id) !== id) throw new Error('Unexpected project response')
    this.project = project
    this.recentProjectIds = [id, ...this.recentProjectIds.filter(value => value !== id)].slice(0, 30)
    try { localStorage.setItem(this.base + ':last-project:' + this.context.userId, String(id)) } catch { /* Storage can be unavailable. */ }
    this.loadOverview()
   } catch (error) { if (version === this.requestVersion) this.projectError = errorMessage(error) }
   finally { if (version === this.requestVersion) this.projectLoading = false }
  },
  async loadRoute() {
   if (!this.listLoaded) await this.loadList()
   if (!this.route.projectId && !this.route.create && this.projects.length) {
    let remembered = null
    try { remembered = Number(localStorage.getItem(this.base + ':last-project:' + this.context.userId)) } catch { /* Default to an accessible project. */ }
    const first = this.projects.find(p => Number(p.id) === remembered) || this.projects[0]
    this.route = { projectId: Number(first.id), tab: 'overview' }
    history.replaceState(null, '', interfaceUrl(this.base, this.route, true))
   }
   if (this.route.projectId) await this.loadProject()
   else { this.requestVersion++; this.project = null; this.projectLoading = false; this.projectError = '' }
  },
  async retryList() { await this.loadList(); if (!this.route.projectId && !this.listError) await this.loadRoute() },
  scrollContainer() { return this.$el.querySelector('.app-content') || this.$el },
  async navigate(projectId, tab = 'overview') {
   const sameProject = projectId && projectId === this.route.projectId && this.project && !this.route.create
   if (!sameProject) this.directChatUser = null
   if (this.createdNotice && Number(projectId) !== this.createdNotice.projectId) this.createdNotice = null
   if (this.deletedNotice && projectId) this.deletedNotice = ''
   this.route = { projectId: projectId ? Number(projectId) : null, tab: normalizeTab(tab) }
   this.moduleError = false
   history.pushState(null, '', interfaceUrl(this.base, this.route, true))
   if (!sameProject) await this.loadRoute()
   else if (this.route.tab === 'overview') this.loadOverview()
   await this.$nextTick()
   this.scrollContainer().scrollTop = 0
  },
  async openCreate() {
   this.returnRoute = this.route.projectId ? { projectId: this.route.projectId, tab: this.route.tab } : null
   this.route = { projectId: null, tab: 'overview', create: true }
   this.createdNotice = null
   history.pushState(null, '', interfaceUrl(this.base, this.route, true))
   await this.$nextTick()
   this.scrollContainer().scrollTop = 0
  },
  cancelCreate() {
   const back = this.returnRoute
   this.returnRoute = null
   this.navigate(back ? back.projectId : null, back ? back.tab : 'overview')
  },
  // The header changed the project: read it and the shelf again.
  async refreshProject() {
   const id = this.route.projectId
   try {
    const project = await api.project(id)
    if (this.route.projectId === id && Number(project?.id) === id) this.project = project
   } catch (error) { /* The project on screen stays; the next visit reads it again. */ }
   this.loadList()
  },
  async onDeleted({ projectId, name }) {
   this.recentProjectIds = this.recentProjectIds.filter(id => id !== projectId)
   try { if (Number(localStorage.getItem(this.base + ':last-project:' + this.context.userId)) === projectId) localStorage.removeItem(this.base + ':last-project:' + this.context.userId) } catch { /* Storage can be unavailable. */ }
   this.listLoaded = false
   this.deletedNotice = t('{name} was deleted.', { name })
   await this.navigate(null, 'overview')
  },
  // A new project opens on its overview, with the list read again to hold it.
  async onCreated({ projectId, name }) {
   this.returnRoute = null
   this.listLoaded = false
   this.createdNotice = { projectId, text: t('{name} is ready: board, folders, whiteboard and chat are set up.', { name }) }
   await this.navigate(projectId, 'overview')
  },
  // Chat on a member opens Notes on a direct conversation with them, as the
  // current interface does; Notes clears it once the conversation is open.
  openDirectChat(member) {
   this.directChatUser = member || null
   if (member) this.navigate(this.route.projectId, 'notes')
  },
  async onPopState() {
   this.route = readRoute(location.pathname, location.search); this.moduleError = false
   await this.loadRoute()
   await this.$nextTick()
   this.scrollContainer().scrollTop = 0
  },
 },
}
</script>
