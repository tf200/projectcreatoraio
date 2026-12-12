import test from 'node:test'
import assert from 'node:assert/strict'
import { progressSummary, planningSummary, timelineOf, nextMilestoneOf, assignedTasks, openTasks, recentFiles, activityText, dueLabel, lateCount } from './overview.js'

// Dates are formatted in the user's Nextcloud locale; these tests pin British English.
globalThis._nc_l10n_locale = 'en_GB'
test('checklist completion preserves unavailable and missing-card states', () => {
 assert.equal(progressSummary(null).percent, null)
 assert.equal(progressSummary({ processCompleted: { status: 'error', doneCount: 1, totalRequired: 2 } }).percent, null)
 assert.equal(progressSummary({ processCompleted: { status: 'missing_cards', doneCount: 1, totalRequired: 4, missingTitles: ['A'] } }).percent, 25)
})
test('planning does not claim no conflict without a desired date and chooses pending milestones', () => {
 assert.equal(planningSummary({ planningStatus: 'on_track' }).conflict, null)
 const p = planningSummary({ desiredStartDate: '2026-10-01', overallFloatDays: -3, phases: [
 { tasks: [{ isDone: true }], milestone: { date: '2026-09-01', label: 'Done' } },
 { tasks: [{ isDone: false }], milestone: { date: '2026-09-05', label: 'Overdue' } },
 { tasks: [{ isDone: false }], milestone: { date: '2026-10-05', label: 'Later' } },
 ] })
 assert.equal(p.conflict, true); assert.equal(p.milestone.label, 'Overdue')
})
test('my tasks means direct assignment, excludes finished archived deleted cards and group IDs', () => {
 const assignment = [{ type: 0, participant: { uid: 'alice' } }]
 const cards = [{ id: 1, assignedUsers: assignment }, { id: 2, owner: 'alice' }, { id: 3, done: '2026-01-01', assignedUsers: assignment }, { id: 4, assignedUsers: [{ type: 1, participant: 'alice' }] }, { id: 5, archived: true, assignedUsers: assignment }]
 assert.deepEqual(assignedTasks([{ title: 'To do', cards }], 'alice').map(c => c.id), [1])
})
test('recent files flatten authorized roots, exclude generated notes/whiteboards and sort by mtime', () => {
 assert.deepEqual(recentFiles({ shared: [{ type: 'folder', name: 'Public Notes', children: [{ type: 'file', id: 1, name: 'note.md', mtime: 50 }] }, { type: 'file', id: 2, name: 'a.pdf', mtime: 2 }, { type: 'file', id: 3, name: 'board.whiteboard', mtime: 99 }], private: [{ type: 'file', id: 4, name: 'b.pdf', mtime: 4 }] }).map(f => f.id), [4, 2])
})
test('redacted activities never expose payload titles', () => {
 assert.equal(activityText({ eventType: 'note_updated', payload: { redacted: true, title: 'secret' } }).includes('secret'), false)
})
test('open tasks come oldest first, wherever they are on the board', () => {
 const stacks = [
  { title: 'Done', cards: [{ id: 30, createdAt: 1700000300 }] },
  { title: 'To do', cards: [{ id: 12, createdAt: 1700000900 }, { id: 11, createdAt: 1700000100 }, { id: 14, createdAt: 1700000100 }] },
 ]
 assert.deepEqual(openTasks(stacks).map(c => c.id), [11, 14, 30, 12], 'by creation, then by id')
 assert.deepEqual(assignedTasks([{ title: 'To do', cards: [{ id: 2, createdAt: 9, assignedUsers: [{ type: 0, participant: 'a' }] }, { id: 1, createdAt: 5, assignedUsers: [{ type: 0, participant: 'a' }] }] }], 'a').map(c => c.id), [1, 2], 'my tasks too')
})
test('all tasks is every open card on the board, and my tasks is always a subset of it', () => {
 const mine = [{ type: 0, participant: { uid: 'alice' } }]
 const stacks = [
  { title: 'To do', cards: [{ id: 1, assignedUsers: mine }, { id: 2 }, { id: 3, done: '2026-01-01' }] },
  { title: 'Review', cards: [{ id: 4, archived: true }, { id: 5, deletedAt: 1 }, { id: 6, assignedUsers: [{ type: 0, participant: 'bob' }] }] },
  { title: 'Gone', deletedAt: 1, cards: [{ id: 7 }] },
 ]
 assert.deepEqual(openTasks(stacks).map(c => c.id), [1, 2, 6])
 assert.deepEqual(openTasks(stacks).map(c => c.stackTitle), ['To do', 'To do', 'Review'])
 const all = new Set(openTasks(stacks).map(c => c.id))
 assert.ok(assignedTasks(stacks, 'alice').every(c => all.has(c.id)))
 assert.deepEqual(openTasks([]), [])
})

// The summary of the local PROJECT_TEST01 on 12 Oct 2026, trimmed to what the panel reads.
const fresh = { requestDate: '2026-08-24', requiredPreparationWeeks: 0, processCompleted: { status: 'incomplete', date: null, doneCount: 0, totalRequired: 10, missingTitles: [] }, coordinationPendingPeriod: { weeks: 7 }, minimumStartDate: '2028-05-29', desiredStartDate: null, actualStartDate: null, overallFloatWeeks: null, overallFloatDays: null, planningStatus: 'on_track', actualHandoverDate: null, actualEndDate: null, executionWeeks: null, plannedEndDate: null, handoverWarnings: [] }
test('a fresh project sits in Initiation, on track without a target', () => {
 const t = timelineOf(fresh)
 assert.deepEqual(t.status, { tone: 'danger', label: 'No desired start', text: 'No desired start yet, so there is no float to check.' })
 assert.equal(t.stage, 0)
 assert.deepEqual(t.initiation, { requestDate: '2026-08-24', done: 0, total: 10, configured: true, stepsDone: false, steps: { tone: 'warning', label: 'IN PROGRESS', badge: 'muted' }, note: '7 weeks since the request', warn: false, completedOn: null, handover: null, handoverNote: 'After the process steps', handoverWarn: false })
 assert.equal(t.execution.preparationText, '0 weeks')
 assert.equal(t.execution.float, null)
 assert.deepEqual(t.delivery, { end: null, planned: false, note: 'Set the actual start in Planning to plan it', weeks: null })
})
test('the status and float are the server’s, in words', () => {
 assert.deepEqual(timelineOf({ ...fresh, desiredStartDate: '2026-10-01', overallFloatDays: -4, overallFloatWeeks: -0.6, planningStatus: 'behind_at_risk' }).status, { tone: 'danger', label: 'Behind / at risk', text: 'Desired start is 4 days before the earliest possible start · float -0.6 weeks.' })
 assert.equal(timelineOf({ ...fresh, desiredStartDate: '2026-10-05', overallFloatDays: 0, overallFloatWeeks: 0, planningStatus: 'attention_needed' }).status.label, 'Attention needed')
 assert.equal(timelineOf({ ...fresh, desiredStartDate: '2026-11-02', overallFloatDays: 28, overallFloatWeeks: 4, planningStatus: 'on_track' }).status.text, 'Float of +4 weeks before the desired start.')
 assert.equal(timelineOf({ ...fresh, desiredStartDate: '2026-10-12', overallFloatDays: -1, overallFloatWeeks: -0.1, planningStatus: 'behind_at_risk' }).status.text, 'Desired start is 1 day before the earliest possible start · float -0.1 weeks.')
})
test('the rows carry the Planning tab’s steps: preparation, minimum duration and float', () => {
 const t = timelineOf({ ...fresh, requiredPreparationWeeks: 2, minimumDurationWeeks: 15, kpis: { deckTasksWeeks: 13 }, desiredStartDate: '2026-10-31', overallFloatDays: -79, overallFloatWeeks: -11.3 })
 assert.equal(t.execution.preparationText, '2 weeks')
 assert.equal(t.execution.duration, 'Min. Duration: 15w (Initiation: 13w + Prep: 2w)')
 assert.deepEqual(t.execution.float, { tone: 'danger', text: '-11.3w' })
 assert.deepEqual(timelineOf({ ...fresh, desiredStartDate: '2028-07-03', overallFloatDays: 35, overallFloatWeeks: 5 }).execution.float, { tone: 'success', text: '+5w' })
 assert.equal(timelineOf({ ...fresh, overallFloatWeeks: 5 }).execution.float, null, 'no chip without a desired start')
 assert.deepEqual(timelineOf({ ...fresh, processCompleted: { status: 'missing_cards', doneCount: 2, totalRequired: 4 } }).initiation.steps, { tone: 'muted', label: 'INITIAL', badge: 'progress' })
})
test('the stage follows the timeline: process steps, handover, actual start and end', () => {
 const steps = { ...fresh, processCompleted: { status: 'complete', date: '2026-09-14', doneCount: 10, totalRequired: 10 }, requiredPreparationWeeks: 3 }
 assert.equal(timelineOf({ ...steps, processCompleted: { status: 'incomplete', doneCount: 9, totalRequired: 10 } }).stage, 0, 'initiation while steps are open')
 assert.equal(timelineOf(steps).stage, 1, 'the handover once the steps are done')
 assert.match(timelineOf(steps).initiation.note, /^Completed 14 Sept? 2026$/)
 assert.equal(timelineOf(steps).initiation.completedOn, '2026-09-14')
 assert.deepEqual(timelineOf(steps).initiation.steps, { tone: 'success', label: 'READY', badge: 'success' })
 assert.equal(timelineOf(steps).execution.preparationText, '3 weeks')
 const handedOver = { ...steps, actualHandoverDate: '2026-09-28' }
 assert.equal(timelineOf(handedOver).stage, 2, 'preparation after the handover')
 assert.equal(timelineOf(handedOver).initiation.handover, '2026-09-28')
 assert.equal(timelineOf(handedOver).initiation.handoverNote, 'Handed to the execution team')
 const started = { ...handedOver, actualStartDate: '2026-10-12' }
 assert.equal(timelineOf(started).stage, 3, 'work on site from the actual start')
 assert.equal(timelineOf(started).delivery.note, 'Set weeks on site in Planning to plan it')
 const planned = { ...started, executionWeeks: 6, plannedEndDate: '2026-11-23' }
 assert.deepEqual(timelineOf(planned).delivery, { end: '2026-11-23', planned: true, note: '6 weeks on site from the actual start', weeks: 6 })
 const over = { ...planned, actualEndDate: '2026-11-20', plannedEndDate: '2026-11-20' }
 assert.equal(timelineOf(over).stage, 4, 'every phase done')
 assert.deepEqual(timelineOf(over).delivery, { end: '2026-11-20', planned: false, note: 'Work on site finished', weeks: 6 })
})
test('handover warnings are the server’s, shown on the handover', () => {
 const t = timelineOf({ ...fresh, actualHandoverDate: '2026-10-19', actualStartDate: '2026-10-12', handoverWarnings: ['Handover after the actual start'] })
 assert.equal(t.initiation.handoverNote, 'Handover after the actual start')
 assert.equal(t.initiation.handoverWarn, true)
})
test('start warnings are the server’s, shown under each start', () => {
 const t = timelineOf({ ...fresh, desiredStartDate: '2028-01-03', dateWarnings: { handover: [], desiredStart: ['Desired start before the minimum start'], actualStart: [] } })
 assert.equal(t.execution.desiredNote, 'Desired start before the minimum start')
 assert.equal(t.execution.actualNote, '')
 assert.equal(timelineOf(fresh).execution.desiredNote, '')
})
test('missing or unconfigured process steps are said, not counted as progress', () => {
 const missing = timelineOf({ ...fresh, processCompleted: { status: 'missing_cards', doneCount: 1, totalRequired: 4, missingTitles: ['AVP', 'VO'] } })
 assert.equal(missing.initiation.note, '2 required cards missing from the board')
 assert.equal(missing.initiation.warn, true)
 const none = timelineOf({ ...fresh, processCompleted: { status: 'not_configured', doneCount: 0, totalRequired: 0 } })
 assert.equal(none.initiation.configured, false)
 assert.equal(none.initiation.note, 'No process steps configured')
 assert.equal(timelineOf(null).stage, 0)
})
test('the whole timeline’s percentage is the time passed from request to end', () => {
 const site = { ...fresh, requestDate: '2026-06-01', actualStartDate: '2026-10-12', executionWeeks: 6, plannedEndDate: '2026-11-23' }
 // 1 Jun to 23 Nov is 175 days; 19 Oct is day 140.
 assert.deepEqual(timelineOf({ ...site, kpis: { today: '2026-10-19' } }).overall, { percent: 80, estimate: false, text: 'of the timeline · 1 Jun 2026 → planned end 23 Nov 2026', note: '' })
 assert.equal(timelineOf({ ...site, kpis: { today: '2026-05-20' } }).overall.percent, 0, 'not below 0 before the request')
 assert.equal(timelineOf({ ...site, kpis: { today: '2026-12-10' } }).overall.percent, 100, 'not above 100 past a planned end')
 assert.equal(timelineOf(site, Date.UTC(2026, 9, 19, 23, 30)).overall.percent, 80, 'without the server’s today, the clock’s date')
 const ended = timelineOf({ ...site, actualEndDate: '2026-11-20', kpis: { today: '2026-11-01' } }).overall
 assert.deepEqual(ended, { percent: 100, estimate: false, text: 'of the timeline · 1 Jun 2026 → ended 20 Nov 2026', note: '' }, 'a recorded end is the whole way')
})
test('without an end date the end is estimated from the desired, else minimum, start and weeks on site', () => {
 const early = { ...fresh, requestDate: '2026-06-01', minimumStartDate: '2026-12-07', kpis: { today: '2026-10-25' } }
 // 1 Jun to 15 Mar 2027 (1 Feb + 6 weeks) is 287 days; 25 Oct is day 146.
 assert.deepEqual(timelineOf({ ...early, desiredStartDate: '2027-02-01', executionWeeks: 6 }).overall, { percent: 51, estimate: true, text: 'of the timeline · 1 Jun 2026 → estimated end 15 Mar 2027', note: 'Estimated from the desired start, 1 Feb 2027, + 6 weeks on site. It becomes the planned end once the actual start and weeks on site are set.' })
 // No desired start: 7 Dec + 6 weeks is 18 Jan 2027, 231 days from the request.
 const minimum = timelineOf({ ...early, executionWeeks: 6 }).overall
 assert.equal(minimum.percent, 63)
 assert.equal(minimum.text, 'of the timeline · 1 Jun 2026 → estimated end 18 Jan 2027')
 assert.match(minimum.note, /^Estimated from the minimum start, 7 Dec 2026, \+ 6 weeks on site\./)
 assert.equal(timelineOf({ ...early, executionWeeks: 1 }).overall.note.split('.')[0], 'Estimated from the minimum start, 7 Dec 2026, + 1 week on site')
})
test('with no weeks on site the bar runs to the start, and says so', () => {
 // PROJECT_TEST01 on 25 Oct 2026: 24 Aug 2026 to the minimum start 29 May 2028 is 644 days; day 62.
 assert.deepEqual(timelineOf({ ...fresh, kpis: { today: '2026-10-25' } }).overall, { percent: 10, estimate: true, text: 'of the timeline · 24 Aug 2026 → minimum start 29 May 2028', note: 'Measured to the minimum start, as weeks on site aren’t set yet. It becomes the planned end once the actual start and weeks on site are set.'.replace('’', "'") })
 assert.equal(timelineOf({ ...fresh, desiredStartDate: '2027-01-04', kpis: { today: '2026-10-25' } }).overall.text, 'of the timeline · 24 Aug 2026 → desired start 4 Jan 2027')
 assert.equal(timelineOf({ ...fresh, minimumStartDate: '2026-10-01', kpis: { today: '2026-10-25' } }).overall.percent, 100, 'a start that has passed is the whole way to it')
})
test('the planned and recorded ends win over any estimate', () => {
 const t = timelineOf({ ...fresh, requestDate: '2026-06-01', desiredStartDate: '2027-02-01', executionWeeks: 6, actualStartDate: '2026-10-12', plannedEndDate: '2026-11-23', kpis: { today: '2026-10-25' } }).overall
 assert.equal(t.estimate, false)
 assert.equal(t.percent, 83)
})
test('without any date to measure to the timeline has no percentage', () => {
 assert.deepEqual(timelineOf({ ...fresh, minimumStartDate: null, kpis: { today: '2026-10-19' } }).overall, { percent: null, estimate: false, text: 'of the timeline · no end date planned yet, so there is nothing to measure against', note: '' })
 assert.equal(timelineOf({ ...fresh, requestDate: null, plannedEndDate: '2026-11-23' }).overall.text, 'of the timeline · no request date yet')
 assert.equal(timelineOf(null).overall.percent, null)
})

// A board on 29 Oct 2026, noon: three columns in order, with the cards as Deck sends them.
const NOW = new Date(2026, 9, 29, 12).getTime()
const crit = [{ title: 'Kritieke Processtap' }]
const board = (...columns) => columns.map((cards, order) => ({ id: order + 1, title: 'Column ' + order, order, cards }))
test('the next milestone is the open task due first, critical and furthest along first on one date', () => {
 const m = nextMilestoneOf(board(
  [{ id: 1, title: 'Garantie overeenkomst', duedate: '2026-11-18T22:51:32+00:00' }, { id: 2, title: 'Huisnummerbesluit', duedate: '2026-11-18T10:00:00+00:00', labels: crit }],
  [{ id: 3, title: 'Intakeformulier', duedate: '2026-11-18T09:00:00+00:00', labels: crit }, { id: 4, title: 'Quickscan', duedate: '2027-02-19T00:00:00+00:00', labels: crit }],
  [{ id: 5, title: 'Klaar', duedate: '2026-10-01T00:00:00+00:00', done: '2026-10-02' }, { id: 6, title: 'Weg', duedate: '2026-10-01T00:00:00+00:00', archived: true }],
 ), NOW)
 assert.equal(m.title, 'Intakeformulier', 'critical, and in a later column than Huisnummerbesluit')
 assert.equal(m.state, 'upcoming')
 assert.match(m.when, /^18 Nov 2026$/)
 assert.equal(m.more, 2)
 assert.deepEqual(m.tasks, ['Intakeformulier', 'Huisnummerbesluit', 'Garantie overeenkomst'])
})
test('anything overdue comes first, the most overdue leading', () => {
 const m = nextMilestoneOf(board(
  [{ id: 1, title: 'Morgen', duedate: '2026-10-30T09:00:00+00:00' }, { id: 2, title: 'Huisnummerbesluit', duedate: '2026-10-26T09:00:00+00:00' }],
  [{ id: 3, title: 'Gisteren', duedate: '2026-10-28T09:00:00+00:00' }],
 ), NOW)
 assert.deepEqual([m.title, m.state, m.when, m.more], ['Huisnummerbesluit', 'overdue', '3 days late', 1])
 assert.equal(nextMilestoneOf(board([{ id: 3, title: 'Gisteren', duedate: '2026-10-28T09:00:00+00:00' }]), NOW).when, '1 day late')
})
test('a task due today says so', () => {
 const m = nextMilestoneOf(board([{ id: 1, title: 'Intakeformulier', duedate: '2026-10-29T16:00:00+00:00' }, { id: 2, title: 'Later', duedate: '2026-11-02T09:00:00+00:00' }]), NOW)
 assert.deepEqual([m.title, m.state, m.when, m.more], ['Intakeformulier', 'today', 'today', 0])
})
test('no milestone without an open task that has a due date', () => {
 assert.equal(nextMilestoneOf(board([{ id: 1, title: 'Zonder datum' }, { id: 2, title: 'Klaar', duedate: '2026-11-01', done: '2026-10-20' }]), NOW), null)
 assert.equal(nextMilestoneOf([], NOW), null)
 assert.equal(nextMilestoneOf(null, NOW), null)
 assert.equal(nextMilestoneOf([{ order: 0, deletedAt: 5, cards: [{ id: 1, title: 'In a deleted column', duedate: '2026-11-01' }] }], NOW), null)
})

test('tasks are listed by deadline, overdue first, and each says when it is due', () => {
 const now = new Date('2026-12-01T10:00:00').getTime()
 const at = d => new Date(d).toISOString()
 const cards = [
  { id: 1, title: 'No date', createdAt: 1 },
  { id: 2, title: 'Later', createdAt: 2, duedate: at('2027-02-24T00:00:00') },
  { id: 3, title: 'Late', createdAt: 3, duedate: at('2026-11-23T00:00:00') },
  { id: 4, title: 'Today', createdAt: 4, duedate: at('2026-12-01T08:00:00') },
  { id: 5, title: 'Soon', createdAt: 5, duedate: at('2026-12-04T09:00:00') },
  { id: 6, title: 'Tomorrow', createdAt: 6, duedate: at('2026-12-02T23:30:00') },
 ]
 const tasks = openTasks([{ title: 'To do', cards }])
 assert.deepEqual(tasks.map(c => c.id), [3, 4, 6, 5, 2, 1])
 assert.deepEqual(tasks.map(c => [dueLabel(c, now).tone, dueLabel(c, now).text]), [
  ['late', '8 days late'], ['today', 'Due today'], ['soon', 'Due tomorrow'], ['soon', 'Due in 3 days'], ['later', 'Due 24 Feb 2027'], ['none', 'No deadline'],
 ])
 // Due earlier today still reads "due today", not late.
 assert.equal(dueLabel({ duedate: at('2026-12-01T00:30:00') }, now).tone, 'today')
 assert.equal(lateCount(tasks, now), 1)
})

test('Deck’s own activity reads as words, not its internal code', () => {
 assert.equal(activityText({ eventType: 'deck_card_update_description', payload: { cardTitle: 'DO' } }), 'DO · task description updated')
 assert.equal(activityText({ eventType: 'deck_card_update_stackId', payload: { cardTitle: 'VO' } }), 'VO · task moved to another step')
 assert.equal(activityText({ eventType: 'deck_board_create', payload: {} }), 'Task board created')
})
