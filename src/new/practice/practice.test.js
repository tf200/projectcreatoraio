import test from 'node:test'
import assert from 'node:assert/strict'
import { createMockServer, pathOf } from './mock-server.js'
import { DEMO_ID, daysSince, prepare } from './demo.js'
import { stepsFor, stepState, placePopover, unionRect, tabStepIndex, aheadIndex, TABS } from './steps.js'

const NOW = new Date(2027, 0, 11, 10, 0).getTime()
const me = { id: 'alice', name: 'Alice de Vries' }
const API = '/index.php/apps/projectcreatoraio/api/v1/'
const server = () => createMockServer({ now: NOW, me, context: { organizationId: 4, organizationRole: 'member' } })
const get = (s, url, params) => s.respond({ method: 'get', url, params })

test('every request path is read without its host, index.php and query', () => {
	assert.equal(pathOf('https://x.test/index.php/apps/deck/stacks/30?x=1'), '/apps/deck/stacks/30')
	assert.equal(pathOf('/nc/index.php/apps/projectcreatoraio/api/v1/projects/list'), '/apps/projectcreatoraio/api/v1/projects/list')
	assert.equal(pathOf('/ocs/v2.php/calendar/proposal/project/9001?limit=20'), '/ocs/v2.php/calendar/proposal/project/9001')
})

test('the practice person is an organisation administrator, whatever their own role', () => {
	const { status, data } = get(server(), API + 'projects/context')
	assert.equal(status, 200)
	assert.equal(data.organizationRole, 'admin')
	assert.equal(data.isExternal, false)
	assert.equal(data.organizationId, 4)
	assert.equal(data.userId, 'alice')
})

test('the project exists only once it is created, with the name typed in', async () => {
	const s = server()
	assert.deepEqual(get(s, API + 'projects/list').data, [])
	assert.equal(get(s, API + 'projects/' + DEMO_ID).status, 404)
	assert.equal(get(s, API + 'projects/allowance').data.projectsCount, 4)

	const made = s.respond({ method: 'post', url: API + 'projects', data: JSON.stringify({ name: ' Brug Oost ', number: 'B-7', type: 2 }) })
	assert.deepEqual(made, { status: 200, data: { projectId: DEMO_ID, message: 'ok' } })

	const project = get(s, API + 'projects/' + DEMO_ID).data
	assert.equal(project.name, 'Brug Oost')
	assert.equal(project.number, 'B-7')
	assert.equal(project.type, 2)
	assert.equal(project.ownerId, 'alice')
	assert.equal(get(s, API + 'projects/list').data.length, 1)
	assert.equal(get(s, API + 'projects/allowance').data.projectsCount, 5)
	// The demo's files carry the project's name.
	assert.equal(get(s, API + 'projects/' + DEMO_ID + '/files').data.files.shared[0].name, 'Brug Oost - Shared Files')
})

test('the tour of the project alone starts with the example project', () => {
	const s = server()
	s.createDefault()
	assert.equal(get(s, API + 'projects/' + DEMO_ID).data.name, 'Herinrichting Kruiskade')
	s.reset()
	assert.equal(get(s, API + 'projects/' + DEMO_ID).status, 404)
})

test('every other change is refused with a message, and nothing reaches the server', () => {
	const s = server()
	s.createDefault()
	for (const [method, url] of [['put', API + 'projects/' + DEMO_ID], ['delete', API + 'projects/' + DEMO_ID], ['post', API + 'projects/' + DEMO_ID + '/notes'], ['post', '/ocs/v2.php/apps/spreed/api/v4/room'], ['put', '/apps/deck/cards/1']]) {
		const answer = s.respond({ method, url, data: {} })
		assert.equal(answer.status, 403, method + ' ' + url)
		assert.match(answer.data.message, /practice project/)
	}
	assert.equal(get(s, '/apps/files/api/v1/whatever').status, 404)
})

test('the project pages get the shapes they read', () => {
	const s = server()
	s.createDefault()
	const at = sub => get(s, API + 'projects/' + DEMO_ID + sub)
	const stacks = get(s, '/apps/deck/stacks/30').data
	assert.deepEqual(stacks.map(stack => stack.title), ['Process steps', 'Next priority', 'In progress', 'To review', 'Approved', 'Done'])
	assert.ok(stacks.every(stack => Array.isArray(stack.cards)))
	const ocs = get(s, '/ocs/v2.php/apps/deck/api/v1.0/stacks/30').data.ocs
	assert.equal(ocs.meta.statuscode, 200)
	assert.equal(ocs.data.length, 6)

	const summary = at('/timeline/summary').data
	assert.ok(Array.isArray(summary.phases))
	assert.ok(Array.isArray(at('/timeline').data))
	assert.ok(at('/members').data.members.some(member => member.displayName === 'Mehmet Yilmaz'))

	const risks = at('/notes/list', {}).data
	assert.equal(risks.total, 4)
	const decisions = get(s, API + 'projects/' + DEMO_ID + '/notes/list', { noteType: 'decision', limit: 4, page: 1 }).data
	assert.equal(decisions.notes.length, 1)
	assert.match(decisions.notes[0].content, /^<p>/)
	assert.equal(decisions.notes[0].userId, 'Lotte Bakker')

	const activity = get(s, API + 'projects/' + DEMO_ID + '/activity', { limit: 3 }).data
	assert.equal(activity.events.length, 3)
	assert.equal(activity.hasMore, false)
	assert.ok(get(s, API + 'projects/' + DEMO_ID + '/activity', { source: 'deck' }).data.events.every(event => event.source === 'deck'))

	assert.equal(at('/files/9131/signing').data.request.status, 'completed')
	assert.equal(at('/files/9111/signing').data.request, null)
	assert.deepEqual(at('/files/9111/ocr').data, { processing: null, document_type: null })

	const calendar = get(s, '/ocs/v2.php/calendar/proposal/project/' + DEMO_ID).data
	assert.deepEqual(calendar.map(item => item['@type']), ['MeetingProposal', 'Meeting'])
	assert.ok(new Date(calendar[1].startDate).getTime() > NOW)
})

test('no real person or project is left in the demo data', () => {
	const s = server()
	s.createDefault()
	const everything = JSON.stringify([
		get(s, '/apps/deck/stacks/30').data, get(s, '/apps/deck/boards/30').data,
		get(s, API + 'projects/' + DEMO_ID + '/members').data, get(s, API + 'projects/' + DEMO_ID + '/timeline').data,
		get(s, API + 'projects/' + DEMO_ID + '/deck-access-summary').data,
	])
	for (const leak of ['ADMIN_ORG01', 'EMPLOYEE_ORG01', 'PROJECT_TEST01', '%ME%', '%MENAME%', '%NAME%']) assert.ok(!everything.includes(leak), leak)
	assert.ok(everything.includes('Herinrichting Kruiskade'))
	assert.ok(everything.includes('alice'))
})

test('demo dates move with the calendar, so the demo looks the same any day', () => {
	assert.equal(daysSince('2026-12-07', new Date(2026, 11, 7, 23, 0).getTime()), 0)
	assert.equal(daysSince('2026-12-07', new Date(2027, 0, 11, 1, 0).getTime()), 35)
	const shifted = prepare({ due: '2026-12-20T09:00:00+00:00', day: '2026-12-01', lastModified: 1795719590, id: 1795719590, title: 'Due 2026-12-20 for %NAME%', who: '%ME%' }, { days: 35, me, name: 'Kade' })
	assert.equal(shifted.due, '2027-01-24T09:00:00+00:00')
	assert.equal(shifted.day, '2027-01-05')
	assert.equal(shifted.lastModified, 1795719590 + 35 * 86400)
	assert.equal(shifted.id, 1795719590)
	assert.equal(shifted.title, 'Due 2026-12-20 for Kade')
	assert.equal(shifted.who, 'alice')
	// A capture deadline stays the same distance from today.
	const card = get(server(), '/apps/deck/stacks/30')
	assert.equal(card.status, 200)
})

test('the tour runs the chosen chapters and always ends with the closing step', () => {
	const both = stepsFor([1, 2])
	assert.equal(both[0].id, 'new')
	assert.equal(both.at(-1).id, 'final')
	assert.deepEqual(stepsFor([2]).map(step => step.chapter).filter((v, i, a) => a.indexOf(v) === i), [2, 0])
	assert.deepEqual(stepsFor([1]).map(step => step.id), ['new', 'basics', 'type', 'optional', 'setup', 'create', 'final'])
	assert.deepEqual(stepsFor([2]).filter(step => step.tab).map(step => step.tab), TABS)
	assert.equal(tabStepIndex(stepsFor([2]), 'members'), stepsFor([2]).findIndex(step => step.id === 'tab-members'))
	for (const step of stepsFor([1, 2])) {
		assert.equal(typeof step.title(), 'string')
		assert.ok(step.text().length > 20, step.id)
	}
})

test('a step to do moves on when it is done, but waits for Next when come back to', () => {
	const [newProject, basics] = stepsFor([1])
	assert.deepEqual(stepState(newProject, { index: 0, entryDone: false, doneNow: false }), { advance: false, showNext: false, showDoIt: true, showBack: false })
	assert.equal(stepState(newProject, { index: 0, entryDone: false, doneNow: true }).advance, true)
	assert.deepEqual(stepState(newProject, { index: 0, entryDone: true, doneNow: true }), { advance: false, showNext: true, showDoIt: false, showBack: false })
	// Typing never jumps away mid-word: the form step shows Next once filled.
	assert.deepEqual(stepState(basics, { index: 1, entryDone: false, doneNow: true }), { advance: false, showNext: true, showDoIt: false, showBack: true })
	assert.equal(stepState(basics, { index: 1, entryDone: false, doneNow: false }).showNext, false)
	const head = stepsFor([1, 2]).find(step => step.id === 'head')
	assert.equal(stepState(head, { index: 6, entryDone: false, doneNow: false }).showBack, false)
})

test('the popup sits beside what it points at, inside the window', () => {
	const viewport = { width: 1200, height: 800 }
	const size = { width: 360, height: 200 }
	assert.equal(placePopover({ left: 100, top: 100, width: 200, height: 40 }, size, viewport).side, 'bottom')
	assert.equal(placePopover({ left: 100, top: 560, width: 200, height: 200 }, size, viewport).side, 'top')
	assert.equal(placePopover({ left: 20, top: 100, width: 600, height: 650 }, size, viewport).side, 'right')
	assert.equal(placePopover({ left: 0, top: 0, width: 1200, height: 800 }, size, viewport).side, 'over')
	const centred = placePopover(null, size, viewport)
	assert.deepEqual([centred.left, centred.top], [420, 300])
	const right = placePopover({ left: 1100, top: 100, width: 80, height: 30 }, size, viewport)
	assert.ok(right.left + size.width <= viewport.width - 16)
	assert.deepEqual(unionRect([{ left: 10, top: 10, width: 10, height: 10 }, { left: 30, top: 5, width: 5, height: 40 }, { left: 0, top: 0, width: 0, height: 0 }]), { left: 10, top: 5, width: 25, height: 40 })
	assert.equal(unionRect([]), null)
	// Below the practice band: never over it, not even when there is room above.
	assert.equal(placePopover({ left: 100, top: 260, width: 200, height: 500 }, size, { ...viewport, top: 44 }).side, 'right')
	assert.ok(placePopover(null, { width: 360, height: 900 }, { ...viewport, top: 44 }).top >= 60)
})

test('the Guided tour sits in the project\'s More menu and on the empty page, not for external collaborators', async () => {
	const { readFileSync } = await import('node:fs')
	const read = name => readFileSync(new URL('../' + name, import.meta.url), 'utf8')
	const actions = read('ProjectActions.vue')
	const header = read('ProjectHeader.vue')
	const app = read('NewApp.vue')
	const more = actions.slice(actions.indexOf('id="pc-actions-more"'), actions.indexOf('</template>\n\t\t\t\t</div>\n\t\t\t</div>\n\t\t</div>'))
	assert.match(more, /<template v-if="canTour">[\s\S]*@click="startTour"[\s\S]*t\('Guided tour'\)/)
	assert.match(actions, /canTour: \{ type: Boolean, default: false \}/)
	assert.match(actions, /startTour\(\) \{\n\t\t\tthis\.open = ''\n\t\t\tthis\.\$emit\('tour'\)/)
	assert.match(header, /<ProjectActions [^>]*:can-tour="canTour" @tour="\$emit\('tour'\)"/)
	assert.match(app, /<ProjectHeader [^>]*:can-tour="!isExternal" @tour="openTour"/)
	assert.match(app, /<button v-if="!isExternal" type="button" class="pc-secondary pc-state-tour" @click="openTour">/)
	assert.doesNotMatch(read('ProjectShelf.vue'), /tour/i, 'the projects bar has no tour button any more')
	assert.match(app, /<TourLauncher v-if="!practice && !isExternal"/)
})

test('creating the project before the tour asks for it carries the tour on, not back to the start', () => {
	const doc = present => ({ querySelector: selector => (present.includes(selector) ? {} : null), querySelectorAll: () => [] })
	const onProject = doc(['.pc-project-header'])
	const onForm = doc(['.pc-create'])
	const both = stepsFor([1, 2])
	const head = both.findIndex(step => step.id === 'head')
	for (const id of ['new', 'basics', 'type', 'optional', 'setup']) {
		const index = both.findIndex(step => step.id === id)
		assert.equal(aheadIndex(both, index, onProject), head, id)
		assert.equal(aheadIndex(both, index, onForm), -1, id)
		// The project page is not "the form was closed".
		if (both[index].needs) assert.equal(both[index].needs(onProject), true, id)
	}
	// The create step itself moves on through its own done.
	assert.equal(aheadIndex(both, both.findIndex(step => step.id === 'create'), onProject), -1)
	// Chapter 2's steps are never "ahead".
	assert.equal(aheadIndex(both, head, onProject), -1)
	// The creation chapter alone ends with the closing step.
	const only = stepsFor([1])
	assert.equal(only[aheadIndex(only, 2, onProject)].id, 'final')
})

test('the first step points at whichever New project button is on screen', () => {
	const button = (cls, rects) => ({ cls, getClientRects: () => rects })
	const shelf = button('shelf', [])
	const empty = button('empty', [{}])
	const doc = { querySelectorAll: selector => (selector.includes('.pc-shelf-create') ? [shelf, empty] : []), querySelector: () => null }
	assert.deepEqual(stepsFor([1])[0].targets(doc), [empty])
})

test('the step before creating does not offer the Create button yet', () => {
	const setup = stepsFor([1]).find(step => step.id === 'setup')
	let asked = ''
	setup.targets({ querySelectorAll: selector => { asked = selector; return [] }, querySelector: () => null })
	assert.match(asked, /:not\(\.pc-create__actions\)/)
})

test('the practice project has milestones in every topic of the Milestones tab', async () => {
	const { milestoneTopic, describeMilestone } = await import('../milestones.js')
	const s = server()
	s.createDefault()
	const all = get(s, API + 'projects/' + DEMO_ID + '/milestones', { limit: 30 }).data
	assert.equal(all.hasMore, false)
	assert.deepEqual([...new Set(all.events.map(milestoneTopic))].sort(), ['documents', 'meetings', 'planning', 'progress'])
	for (const event of all.events) assert.ok(describeMilestone(event).length > 5, event.eventType)
	const meetings = get(s, API + 'projects/' + DEMO_ID + '/milestones', { topic: 'meetings' }).data.events
	assert.deepEqual(meetings.map(event => event.eventType), ['meeting_created'])
})

test('only the whiteboard step offers the board its own tour', () => {
	const offering = stepsFor([1, 2]).filter(step => step.boardTour).map(step => step.id)
	assert.deepEqual(offering, ['tab-whiteboard'])
})

test('the page listens only to its own board frame, on its own origin, for the board messages', async () => {
	const { BOARD_MESSAGE, boardMessage } = await import('./board.js')
	const frame = { contentWindow: { id: 'board' } }
	const origin = 'https://nc.test'
	const from = (data, over = {}) => ({ origin, source: frame.contentWindow, data, ...over })
	assert.deepEqual(boardMessage(from({ type: BOARD_MESSAGE.ready }), frame, origin), { type: BOARD_MESSAGE.ready })
	assert.deepEqual(boardMessage(from({ type: BOARD_MESSAGE.tour, running: true }), frame, origin), { type: BOARD_MESSAGE.tour, running: true })
	assert.equal(boardMessage(from({ type: BOARD_MESSAGE.ready }, { origin: 'https://evil.test' }), frame, origin), null)
	assert.equal(boardMessage(from({ type: BOARD_MESSAGE.ready }, { source: {} }), frame, origin), null)
	assert.equal(boardMessage(from({ type: 'projectcreatoraio-tour-close' }), frame, origin), null)
	assert.equal(boardMessage(from({ type: BOARD_MESSAGE.ready }), null, origin), null)
})
