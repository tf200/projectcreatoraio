// The guided tour's steps, pointing at the real project pages in the practice
// page. Texts are read when shown (t() at call time). A step's `targets` finds
// what it points at; a step the person has to do has `done`, and moves on when
// that becomes true during the step. Pure apart from the `doc` handed in, so it
// can be tested without a browser.

import { t } from '../l10n.mjs'

export const TABS = ['overview', 'tasks', 'notes', 'planning', 'documents', 'whiteboard', 'members', 'activity', 'agenda']

const all = (doc, selector) => Array.from(doc.querySelectorAll(selector))
const one = (doc, selector) => (doc.querySelector(selector) ? [doc.querySelector(selector)] : [])
const shown = el => !el.getClientRects || el.getClientRects().length > 0
// On a narrow screen the projects bar hides its button; the empty page has one too.
const newProjectButton = doc => all(doc, '.pc-shelf-create, .pc-state a[href$="/create"]').filter(shown).slice(0, 1)
const createOpen = doc => !!doc.querySelector('.pc-create')
const projectOpen = doc => !!doc.querySelector('.pc-project-header')
const createOrProject = doc => createOpen(doc) || projectOpen(doc)
const nameInputs = doc => all(doc, '.pc-create__row--name input')

// The tab names as the project header shows them.
const TAB_TITLE = {
	overview: () => t('Overview'),
	tasks: () => t('Tasks'),
	notes: () => t('Notes'),
	planning: () => t('Planning'),
	documents: () => t('Documents'),
	whiteboard: () => t('Whiteboard'),
	members: () => t('Members'),
	activity: () => t('Activity'),
	agenda: () => t('Calendar'),
}
const TAB_TEXT = {
	overview: () => t('The summary of the project: agreements and points of attention, recent activity, your tasks and the timeline.'),
	tasks: () => t('All the project’s tasks, by critical process step: which stage each step is in and when it is due. Under Card permissions you decide who may do what with each task.'),
	notes: () => t('Project notes for agreements, decisions and risks, shared with the team or private. Task notes are the comments on tasks; under Chat are your private chats within this project.'),
	planning: () => t('The project timeline in eight steps, from request date to end date. Fill in the desired start date: without it the planning is a risk.'),
	documents: () => t('Shared files for the whole team and your own private folder. Have a document read by AI, prepare it for signing, or download everything as a ZIP.'),
	whiteboard: () => t('A shared drawing board for the project: import drawings, measure to scale and draw trenches with Vrij Tracé. This is the real board with a sample drawing: try it freely, nothing is saved.'),
	members: () => t('Who works on the project, with their D-RASCI-VS roles and project role. Open the group chat here, or chat with one member. Administrators add members or invite external people.'),
	activity: () => t('Everything that happened in the project, newest first. Filter by source: files, planning, calendar, chat and more.'),
	agenda: () => t('Appointments for this project, and date proposals still waiting for answers.'),
}

export function chapterLabel(chapter) {
	if (chapter === 1) return t('Create a project') + ' · ' + t('for administrators')
	if (chapter === 2) return t('Tour of the project')
	return t('Guided tour')
}

/** Every step, in order; `chapters` picks which ones a tour runs. */
export function allSteps() {
	return [
		{
			id: 'new',
			chapter: 1,
			title: () => t('A new project'),
			text: () => t('Only an administrator of your organisation can create projects; here anyone can practise it. You start a new project with this button, on every page of Projects.'),
			doIt: () => t('Click + New project'),
			targets: newProjectButton,
			done: createOpen,
		},
		{
			id: 'basics',
			chapter: 1,
			title: () => t('Name and number'),
			text: () => t('Only the project name, the project number and the project type are required. You can add the rest later.'),
			doIt: () => t('Fill in a name and a number'),
			form: true,
			targets: doc => one(doc, '.pc-create__form > .pc-create__panel'),
			done: doc => nameInputs(doc).length === 2 && nameInputs(doc).every(input => String(input.value || '').trim() !== ''),
			needs: createOrProject,
		},
		{
			id: 'type',
			chapter: 1,
			title: () => t('Choose the project type'),
			text: () => t('Combi starts with the 20 Combi process tasks. Solo Elektra and Solo Water get the six standard steps; with Custom you set up the steps yourself.'),
			doIt: () => t('Click a project type'),
			targets: doc => one(doc, '.pc-create__types'),
			done: doc => !!doc.querySelector('.pc-create__types input:checked'),
			needs: createOrProject,
		},
		{
			id: 'optional',
			chapter: 1,
			title: () => t('Optional details'),
			text: () => t('Client, location, discipline and description are not required. Fill them in when you know them, also after creating the project.'),
			targets: doc => all(doc, '.pc-create__form > .pc-create__panel').slice(1),
			needs: createOrProject,
		},
		{
			id: 'setup',
			chapter: 1,
			title: () => t('This is set up for you'),
			text: () => t('The project gets a progress monitor with tasks, a shared folder for the team, a private folder for each member, a whiteboard and a project chat. Below you see how many projects your plan still allows.'),
			// What gets set up and the plan, not the buttons: creating is the next step.
			targets: doc => all(doc, '.pc-create__aside > :not(.pc-create__actions)'),
			needs: createOrProject,
		},
		{
			id: 'create',
			chapter: 1,
			title: () => t('Create the project'),
			text: () => t('Everything is ready. In the practice project nothing is really created.'),
			doIt: () => t('Click Create project'),
			targets: doc => one(doc, '.pc-create__buttons .iz-btn--primary'),
			done: projectOpen,
			// Setting up shows on the create page; the step waits for the project.
			needs: createOrProject,
		},
		{
			id: 'head',
			chapter: 2,
			noBack: true,
			title: () => t('Your project'),
			text: () => t('At the top: name, number and type, and at a glance the status, phase, progress, risks and next milestone. The practice project already holds example data.'),
			targets: doc => [...one(doc, '.pc-project-identity'), ...one(doc, '.pc-badges')],
			prepare: ctx => ctx.openProject('overview'),
		},
		{
			id: 'actions',
			chapter: 2,
			title: () => t('Contacts and More'),
			text: () => t('Contacts holds the client, their address and the project location. Under More you change the project details and status, export the project as a ZIP or delete it.'),
			targets: doc => one(doc, '.pc-header-actions'),
			prepare: ctx => ctx.openProject('overview'),
		},
		{
			id: 'tabs',
			chapter: 2,
			title: () => t('Tabs'),
			text: () => t('Each part of the project has its own tab. We go through them briefly; you can also click a tab yourself.'),
			targets: doc => one(doc, '.pc-tabs'),
			prepare: ctx => ctx.openProject('overview'),
		},
		...TABS.map(tab => ({
			id: 'tab-' + tab,
			chapter: 2,
			tab,
			// The board has a guided tour of its own; this step offers it.
			boardTour: tab === 'whiteboard',
			title: TAB_TITLE[tab],
			text: TAB_TEXT[tab],
			// The whole tab bar stays usable, so a person can pick the next tab themselves.
			targets: doc => [...one(doc, '.pc-tabs'), ...one(doc, tab === 'overview' ? '.pc-overview' : '.pc-module')],
			ring: doc => one(doc, '.pc-tabs a[aria-current="page"]'),
			prepare: ctx => ctx.openProject(tab),
		})),
		{
			id: 'final',
			chapter: 0,
			final: true,
			title: () => t('Done!'),
			text: () => t('You now know your way around a project. The practice project disappears when you close; your own projects have not changed. You can always find the tour again in a project, under More.'),
			targets: () => [],
		},
	]
}

/** The steps of a tour over the chosen chapters, closing step included. */
export function stepsFor(chapters) {
	return allSteps().filter(step => step.chapter === 0 || chapters.includes(step.chapter))
}

/**
 * What a step shows and does now. `entryDone` is whether it was already done
 * when the step began (a step come back to): it then waits for Next instead of
 * moving on, so it can be done again.
 */
export function stepState(step, { index, entryDone, doneNow }) {
	const doing = !!step.done && !step.form
	return {
		advance: doing && !entryDone && doneNow,
		showNext: !step.final && (!step.done || (step.form ? doneNow : entryDone)),
		showDoIt: !!step.doIt && !(step.form ? doneNow : entryDone),
		showBack: index > 0 && !step.noBack && !step.final,
	}
}

/**
 * Where the tour goes when the person is ahead of it: once the project is
 * created (from any step of the creation chapter), the step after creating.
 * -1 when they are not ahead.
 */
export function aheadIndex(steps, index, doc) {
	const step = steps[index]
	if (!step || step.chapter !== 1 || step.id === 'create' || !projectOpen(doc)) return -1
	return steps.findIndex(other => other.id === 'create') + 1
}

/** The step a tab click leads to, during the tour's tab steps; -1 if none. */
export function tabStepIndex(steps, tab) {
	return steps.findIndex(step => step.tab === tab)
}

/** One box around several, in viewport coordinates. */
export function unionRect(rects) {
	const list = rects.filter(r => r && r.width + r.height > 0)
	if (!list.length) return null
	const left = Math.min(...list.map(r => r.left))
	const top = Math.min(...list.map(r => r.top))
	const right = Math.max(...list.map(r => r.left + r.width))
	const bottom = Math.max(...list.map(r => r.top + r.height))
	return { left, top, width: right - left, height: bottom - top }
}

/**
 * Where the popover goes: below the target, else above, right, left; a target
 * too big for any of those keeps the popover in the lower right corner, over it.
 * No target: centred.
 */
export function placePopover(target, size, viewport, gap = 14, margin = 16) {
	// viewport.top: a band along the top that the popup stays below.
	const ceiling = (viewport.top || 0) + margin
	const clampX = x => Math.max(margin, Math.min(x, viewport.width - size.width - margin))
	const clampY = y => Math.max(ceiling, Math.min(y, viewport.height - size.height - margin))
	if (!target) return { left: clampX((viewport.width - size.width) / 2), top: clampY((viewport.height - size.height) / 2), side: 'center' }
	const below = viewport.height - (target.top + target.height) - gap - margin
	const above = target.top - gap - ceiling
	const right = viewport.width - (target.left + target.width) - gap - margin
	const left = target.left - gap - margin
	if (below >= size.height) return { left: clampX(target.left), top: target.top + target.height + gap, side: 'bottom' }
	if (above >= size.height) return { left: clampX(target.left), top: target.top - gap - size.height, side: 'top' }
	if (right >= size.width) return { left: target.left + target.width + gap, top: clampY(target.top), side: 'right' }
	if (left >= size.width) return { left: target.left - gap - size.width, top: clampY(target.top), side: 'left' }
	return { left: viewport.width - size.width - margin, top: viewport.height - size.height - margin, side: 'over' }
}
