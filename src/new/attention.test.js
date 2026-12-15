import test from 'node:test'
import assert from 'node:assert/strict'
import { attentionOf } from './attention.js'

// Dates are formatted in the user's Nextcloud locale; these tests pin British English.
globalThis._nc_l10n_locale = 'en_GB'

const NOW = Date.UTC(2026, 11, 15, 12)
const ready = data => ({ loading: false, error: '', data })
const sec = Date.UTC(2026, 11, 14) / 1000
const project = { id: 1, type: 0, status: 1, client_name: 'Woonstichting', client_email: 'a@b.nl', loc_street: 'Kade 1', loc_city: 'Rotterdam', disciplines: ['electricity'], description: 'Purpose' }
const team = { members: [{ id: 'a', displayName: 'Ann', drascivsRoles: ['responsible', 'accountable', 'verifier', 'signer'], functionalRoleKeys: ['cpl', 'client_developer', 'grid_operator'] }], invitedExternals: [], functionalRoles: [{ key: 'cpl', name: 'CPL' }, { key: 'client_developer', name: 'Client/Developer' }, { key: 'grid_operator', name: 'Grid operator (Elektra)' }] }
const summary = extra => ({ desiredStartDate: '2027-06-01', minimumStartDate: '2027-03-01', overallFloatDays: 92, processCompleted: { status: 'incomplete', missingTitles: [] }, dateWarnings: { handover: [], desiredStart: [], actualStart: [] }, kpis: { today: '2026-12-15' }, ...extra })
const healthy = (overrides = {}) => ({ planning: ready(summary()), tasks: ready([{ id: 1, cards: [{ id: 1, title: 'VO', duedate: '2027-01-10T00:00:00+00:00', lastModified: sec, labels: [] }] }]), notes: ready({ notes: [], risks: 0 }), members: ready(team), signing: ready([]), activity: ready([]), files: ready({}), ...overrides })
const ids = state => state.items.map(item => item.id)

test('a healthy project has no attention points', () => {
	const state = attentionOf({ project, overview: healthy() }, NOW)
	assert.deepEqual(ids(state), [])
	assert.equal(state.count, 0)
	assert.equal(state.loading, false)
})

test('while a source loads, the state says so; a failed source is listed as unchecked', () => {
	const loading = attentionOf({ project, overview: healthy({ members: { loading: true, error: '', data: null } }) }, NOW)
	assert.equal(loading.loading, true)
	const failed = attentionOf({ project, overview: healthy({ signing: { loading: false, error: 'x', data: null } }) }, NOW)
	assert.deepEqual(failed.unchecked, ['Documents'])
	assert.equal(failed.count, 0)
})

test('planning: no desired start, a passed desired start and a conflict', () => {
	assert.deepEqual(ids(attentionOf({ project, overview: healthy({ planning: ready(summary({ desiredStartDate: null, overallFloatDays: null })) }) }, NOW)), ['no-desired-start'])
	const passed = attentionOf({ project, overview: healthy({ planning: ready(summary({ desiredStartDate: '2026-12-01' })) }) }, NOW)
	assert.deepEqual(ids(passed), ['desired-start-passed'])
	assert.equal(passed.items[0].level, 'urgent')
	assert.match(passed.items[0].detail, /14 days ago/)
	const conflict = attentionOf({ project, overview: healthy({ planning: ready(summary({ overallFloatDays: -21 })) }) }, NOW)
	assert.deepEqual(ids(conflict), ['planning-conflict'])
	assert.match(conflict.items[0].detail, /^21 days before the earliest possible start/)
	// Once work has started, the desired start no longer matters.
	assert.deepEqual(ids(attentionOf({ project, overview: healthy({ planning: ready(summary({ desiredStartDate: '2026-12-01', actualStartDate: '2026-12-02', executionWeeks: 10 })) }) }, NOW)), [])
})

test('planning: handover not recorded, weeks on site missing, server date warnings, missing cards', () => {
	const done = summary({ processCompleted: { status: 'complete', date: '2026-12-01', missingTitles: [] } })
	assert.deepEqual(ids(attentionOf({ project, overview: healthy({ planning: ready(done) }) }, NOW)), ['handover-missing'])
	assert.deepEqual(ids(attentionOf({ project, overview: healthy({ planning: ready(summary({ actualStartDate: '2026-12-01' })) }) }, NOW)), ['weeks-on-site'])
	const warned = attentionOf({ project, overview: healthy({ planning: ready(summary({ dateWarnings: { handover: ['Handover before the process steps are done'], desiredStart: ['Desired start before the handover'], actualStart: [] } })) }) }, NOW)
	assert.deepEqual(warned.items[0].list, ['Handover before the process steps are done'])
	const missing = attentionOf({ project, overview: healthy({ planning: ready(summary({ processCompleted: { status: 'missing_cards', missingTitles: ['AVP', 'VO'] } })) }) }, NOW)
	assert.equal(missing.items[0].title, '2 required process steps are missing from the board')
	assert.equal(missing.items[0].action.tab, 'tasks')
})

test('tasks: blocked, critical overdue and overdue tasks, most serious first', () => {
	const card = (id, title, duedate, labels = []) => ({ id, title, duedate, labels, lastModified: sec })
	const stacks = [{
		id: 1,
		cards: [
			card(1, 'Bodemrapport', '2026-12-10T00:00:00+00:00'),
			card(2, 'DO', '2026-12-01T00:00:00+00:00', [{ title: 'Kritieke processtap' }]),
			card(3, 'Quickscan', null, [{ title: 'Blokkade' }]),
			{ ...card(4, 'Done one', '2026-11-01T00:00:00+00:00'), done: '2026-11-02' },
		],
	}]
	const state = attentionOf({ project, overview: healthy({ tasks: ready(stacks) }) }, NOW)
	assert.deepEqual(ids(state), ['blocked', 'critical-overdue', 'overdue'])
	assert.deepEqual(state.items.map(item => item.level), ['urgent', 'urgent', 'attention'])
	assert.deepEqual(state.items[1].list, ['DO · 14 days late'])
	assert.equal(state.count, 3)
})

test('tasks: a board untouched for 30 days on an active project', () => {
	const old = Date.UTC(2026, 9, 1) / 1000
	const stacks = [{ id: 1, cards: [{ id: 1, title: 'VO', lastModified: old, labels: [] }] }]
	const state = attentionOf({ project, overview: healthy({ tasks: ready(stacks) }) }, NOW)
	assert.deepEqual(ids(state), ['quiet-board'])
	assert.match(state.items[0].title, /75 days/)
	assert.deepEqual(ids(attentionOf({ project: { ...project, status: 2 }, overview: healthy({ tasks: ready(stacks) }) }, NOW)), [])
})

test('risk notes are one point that leads to Notes', () => {
	const state = attentionOf({ project, overview: healthy({ notes: ready({ notes: [], risks: 2 }) }) }, NOW)
	assert.equal(state.items[0].title, '2 risk notes')
	assert.equal(state.items[0].action.tab, 'notes')
})

test('team: empty roles, ending external access and old invitations', () => {
	const members = [{ id: 'a', displayName: 'Ann', drascivsRoles: ['accountable'], functionalRoleKeys: ['cpl'] }, { id: 'x', displayName: 'Ext', drascivsRoles: ['informed'], functionalRoleKeys: [], external: { expiresAt: '2026-12-18T00:00:00Z' } }]
	const invitedExternals = [{ userId: 'y', displayName: 'Yara', invitedAt: '2026-12-01T10:00:00Z' }, { userId: 'z', displayName: 'Zoe', invitedAt: '2026-12-14T10:00:00Z' }]
	const state = attentionOf({ project, overview: healthy({ members: ready({ ...team, members, invitedExternals }) }) }, NOW)
	assert.deepEqual(ids(state), ['roles-empty', 'access-ending', 'invites-waiting'])
	assert.deepEqual(state.items[0].list, ['Client/Developer', 'Grid operator (Elektra)', 'Responsible', 'Verifier', 'Signer'])
	assert.equal(state.items[2].level, 'tip')
	assert.deepEqual(state.items[2].list, ['Yara'])
	assert.equal(state.count, 2)
	// Only Combi projects are seeded for the client and grid operator roles.
	const solo = attentionOf({ project: { ...project, type: 1 }, overview: healthy({ members: ready({ ...team, members: [members[0]] }) }) }, NOW)
	assert.deepEqual(solo.items[0].list, ['Responsible', 'Verifier', 'Signer'])
})

test('signing: failed and long-waiting requests on shared files; private ones only for their sender', () => {
	const request = (id, fileId, status, created, path = '/Kruiskade - Shared Files/x.pdf', by = 'ann') => ({ id, file_id: fileId, file_name: 'File ' + fileId + '.pdf', file_path: path, status, created_at: created, created_by: by })
	const requests = [
		request(1, 10, 'failed', '2026-12-01 10:00:00'),
		request(2, 10, 'pending', '2026-12-10 10:00:00'), // newer request on the same file: not failed any more
		request(3, 11, 'failed', '2026-12-10 10:00:00', '/Kruiskade - Gedeelde bestanden (2)/y.pdf'),
		request(4, 12, 'pending', '2026-11-20 10:00:00'),
		request(5, 13, 'failed', '2026-12-10 10:00:00', '/Kruiskade - Private Files/z.pdf', 'bob'),
	]
	const state = attentionOf({ project, overview: healthy({ signing: ready(requests) }), userId: 'ann' }, NOW)
	assert.deepEqual(ids(state), ['signing-failed', 'signing-waiting'])
	assert.deepEqual(state.items[0].list, ['File 11.pdf'])
	assert.deepEqual(state.items[1].list, ['File 12.pdf'])
	const bob = attentionOf({ project, overview: healthy({ signing: ready(requests) }), userId: 'bob' }, NOW)
	assert.deepEqual(bob.items[0].list, ['File 11.pdf', 'File 13.pdf'])
})

test('incomplete project details are a tip that is never counted', () => {
	const state = attentionOf({ project: { ...project, client_email: '', client_phone: null, loc_street: '', disciplines: [], description: ' ' }, overview: healthy() }, NOW)
	assert.deepEqual(ids(state), ['project-details'])
	assert.deepEqual(state.items[0].list, ['Client contact details', 'Address', 'Disciplines', 'Project purpose'])
	assert.equal(state.count, 0)
	assert.equal(state.items[0].action.open, 'details')
})
