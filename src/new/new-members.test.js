import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'
import * as l10n from './l10n.mjs'
import * as members from './members.js'

// Dates are formatted in the user's Nextcloud locale; these tests pin British English.
globalThis._nc_l10n_locale = 'en_GB'

// Where a click sends the browser, instead of really leaving the page.
const browser = { visited: [], location: { assign: url => browser.visited.push(url) }, addEventListener() {}, removeEventListener() {} }

function view(api, overrides = {}) {
	const source = readFileSync(new URL('./NewMembers.vue', import.meta.url), 'utf8')
	const script = source.match(/<script>([\s\S]*?)<\/script>/)[1]
		.replace(/^import .*$/gm, '')
		.replace(/^\tcomponents: \{[^\n]*\},$/m, '')
		.replace('export default', 'globalThis.component =')
	const context = {
		...l10n,
		...members,
		api,
		errorMessage: error => error?.response?.status === 403 ? 'You do not have access to this data.' : 'The data could not be loaded. Please try again.',
		actionMessage: (error, fallback) => error?.response?.data?.message || fallback,
		setTimeout,
		clearTimeout,
		Set,
		generateUrl: path => '/index.php' + path,
		window: browser,
	}
	vm.runInNewContext(script, context)
	const options = context.component
	const instance = { ...Object.fromEntries(Object.entries(options.props).map(([k, spec]) => [k, spec.default])), ...options.data(), projectId: 21, ...overrides }
	for (const [key, method] of Object.entries(options.methods)) instance[key] = method.bind(instance)
	for (const [key, getter] of Object.entries(options.computed)) Object.defineProperty(instance, key, { get: getter.bind(instance) })
	instance.$nextTick = fn => fn && fn()
	instance.$el = { querySelector: () => null }
	return instance
}
const team = { members: [{ id: 'emma', displayName: 'Emma de Vries', isOwner: true, drascivsRoles: ['driver'], functionalRoleKeys: ['cpl'] }, { id: 'thomas', displayName: 'Thomas Jansen', drascivsRoles: ['responsible'], functionalRoleKeys: ['cpl'] }], functionalRoles: [{ key: 'cpl', name: 'CPL' }, { key: 'client', name: 'Client/Developer' }] }
const wait = ms => new Promise(resolve => setTimeout(resolve, ms))

test('a failed members read is shown as a failure, not an empty team', async () => {
	const v = view({ members: async () => { const e = new Error('no'); e.response = { status: 403 }; throw e } })
	await v.load()
	assert.equal(v.members.length, 0)
	assert.equal(v.error, 'You do not have access to this data.')
	assert.equal(v.loading, false)
})

test('adding sends the chosen person and roles, reloads, and says what happened', async () => {
	const calls = []
	const v = view({
		members: async () => ({ ...team, members: [...team.members, { id: 'jv', displayName: 'Jeroen Visser' }] }),
		addMember: async (...args) => { calls.push(args); return { alreadyMember: false } },
	})
	v.openAdd()
	assert.equal(v.addProblem, 'Choose a person to add.')
	v.pick({ id: 'jv', label: 'Jeroen Visser', subname: 'jv' })
	v.addDraft.drascivs = v.toggled(v.addDraft.drascivs, 'responsible')
	assert.equal(v.addProblem, 'Choose at least one project role.')
	v.addDraft.functional = ['client']
	assert.equal(v.addProblem, '')
	await v.add()
	assert.equal(JSON.stringify(calls[0]), JSON.stringify([21, 'jv', ['responsible'], ['client']]))
	assert.equal(v.adding, false)
	assert.equal(v.notice, 'Jeroen Visser was added to the project.')
	assert.equal(v.members.length, 3)
})

test('the server’s own reason is shown when adding is refused', async () => {
	const v = view({ addMember: async () => { const e = new Error('no'); e.response = { data: { message: 'The subscription allows 5 members.' } }; throw e } })
	v.openAdd()
	v.pick({ id: 'jv', label: 'Jeroen Visser' })
	v.addDraft = { drascivs: ['driver'], functional: ['cpl'] }
	await v.add()
	assert.equal(v.addError, 'The subscription allows 5 members.')
	assert.equal(v.adding, true, 'the panel stays open with the choices intact')
	assert.equal(v.candidate.id, 'jv')
})

test('someone who is already a member is reported as such', async () => {
	const v = view({ members: async () => team, addMember: async () => ({ alreadyMember: true }) })
	v.openAdd()
	v.pick({ id: 'thomas', label: 'Thomas Jansen' })
	v.addDraft = { drascivs: ['driver'], functional: ['cpl'] }
	await v.add()
	assert.equal(v.notice, 'Thomas Jansen is already on this project.')
})

test('editing saves both role sets at once and keeps the rules', async () => {
	const calls = []
	const v = view({ updateMemberRoles: async (...args) => { calls.push(args); return { member: { drascivsRoles: args[2], functionalRoleKeys: args[3] } } } })
	v.members = team.members
	v.startEdit(v.members[1])
	assert.equal(v.editDraft.drascivs.join(), 'responsible')
	v.editDraft.drascivs = v.toggled(v.editDraft.drascivs, 'responsible')
	assert.equal(v.editProblem, 'Choose at least one DRASCIVS role.')
	await v.saveEdit(v.members[1])
	assert.equal(calls.length, 0, 'nothing is sent while a rule is broken')
	v.editDraft.drascivs = ['verifier', 'signer']
	await v.saveEdit(v.members[1])
	assert.equal(JSON.stringify(calls[0]), JSON.stringify([21, 'thomas', ['verifier', 'signer'], ['cpl']]))
	assert.equal(v.members[1].drascivsRoles.join(), 'verifier,signer')
	assert.equal(v.editingId, null)
	assert.equal(v.notice, 'Roles updated for Thomas Jansen.')
})

test('search leaves out members, and an older answer cannot replace a newer one', async () => {
	let call = 0
	const v = view({
		searchUsers: async query => {
			call++
			if (query === 'j') { await wait(200); return { users: [{ id: 'stale', displayName: 'Stale' }] } }
			return { users: [{ id: 'thomas', displayName: 'Thomas Jansen' }, { id: 'jv', displayName: 'Jeroen Visser', subname: 'jeroen.visser@firma.nl' }] }
		},
	}, { organizationId: 4 })
	v.members = team.members
	v.query = 'j'
	v.search()
	await wait(300)
	v.query = 'je'
	v.search()
	await wait(700)
	assert.equal(v.results.map(u => u.id).join(), 'jv', 'Thomas is already a member; the stale answer is dropped')
	assert.equal(v.results[0].subname, 'jeroen.visser@firma.nl')
	assert.equal(v.searching, false)
	assert.equal(call, 2)
})

test('the current user gets no chat button with themselves', () => {
	const v = view({}, { currentUserId: 'emma' })
	assert.equal(v.isSelf({ id: 'emma' }), true)
	assert.equal(v.isSelf({ id: 'thomas' }), false)
	assert.equal(v.memberMeta({ id: 'emma' }), 'emma · you')
})

test('Chat opens this project\'s private chat with the member in Talk', async () => {
	browser.visited = []
	const calls = []
	const v = view({ directChat: async (...args) => { calls.push(args); return { talkConversationToken: 'riq yohke' } } }, { currentUserId: 'emma' })
	const opening = v.openChat({ id: 'thomas', displayName: 'Thomas Jansen' })
	assert.equal(v.chatOpeningId, 'thomas', 'the button says it is opening')
	v.openChat({ id: 'emma2' })
	await opening
	assert.deepEqual(calls, [[21, 'thomas']], 'a second click while one opens is ignored')
	assert.deepEqual(browser.visited, ['/index.php/call/riq%20yohke'])
	assert.equal(v.chatError, null)
	v.onPageShow({ persisted: true })
	assert.equal(v.chatOpeningId, null, 'coming back with Back resets the button')
})

test('a chat that cannot be opened says so on that member and lets them try again', async () => {
	browser.visited = []
	let answer = async () => { const e = new Error('no'); e.response = { data: { message: 'Talk service is not available.' } }; throw e }
	const v = view({ directChat: (...args) => answer(...args) })
	await v.openChat({ id: 'thomas' })
	assert.deepEqual({ ...v.chatError }, { id: 'thomas', message: 'Talk service is not available.' })
	assert.equal(v.chatOpeningId, null)
	answer = async () => ({})
	await v.openChat({ id: 'thomas' })
	assert.deepEqual({ ...v.chatError }, { id: 'thomas', message: 'The chat could not be opened.' }, 'no conversation is not a success')
	assert.deepEqual(browser.visited, [])
})

test('the group chat stays in the toolbar; managing buttons step aside while a form is open', () => {
	const v = view({}, { canManage: true, groupChatUrl: '/index.php/call/rmm9utvt' })
	assert.equal(v.showManageActions, true)
	v.adding = true
	assert.equal(v.showManageActions, false)
	const plain = view({}, { canManage: false })
	assert.equal(plain.showManageActions, false)
	assert.equal(plain.talkEnabled, true, 'Talk is assumed on unless the project says otherwise')
	const source = readFileSync(new URL('./NewMembers.vue', import.meta.url), 'utf8')
	assert.match(source, /<div v-if="groupChatUrl \|\| showManageActions" class="pc-view__head-actions">/)
	assert.match(source, /<button v-if="talkEnabled && !isSelf\(member\)"/)
})

test('removing a member asks first, then drops them from the list', async () => {
	const calls = []
	const v = view({ removeMember: async (...args) => { calls.push(args); return { removed: true } } })
	v.members = team.members.map(member => ({ ...member }))
	v.startRemove(v.members[1])
	assert.equal(v.removingId, 'thomas')
	await v.remove(v.members[1])
	assert.equal(JSON.stringify(calls[0]), JSON.stringify([21, 'thomas']))
	assert.deepEqual(v.members.map(member => member.id), ['emma'])
	assert.equal(v.removingId, null)
	assert.equal(v.notice, 'Thomas Jansen was removed from the project.')
})

test('a refused removal keeps the member and shows why', async () => {
	const v = view({ removeMember: async () => { const e = new Error('no'); e.response = { data: { message: 'The project owner cannot be removed.' } }; throw e } })
	v.members = team.members.map(member => ({ ...member }))
	v.startRemove(v.members[0])
	await v.remove(v.members[0])
	assert.equal(v.members.length, 2)
	assert.equal(v.removingId, 'emma')
	assert.equal(v.removeError, 'The project owner cannot be removed.')
})

const klaas = { userId: 'ext_k', displayName: 'Klaas Klant', company: 'Klant BV', email: 'klaas@klant.nl', status: 'active', expiresAt: '2027-01-31T23:59:59+00:00' }
const piet = { userId: 'ext_p', displayName: 'Piet Net', company: null, email: 'piet@net.nl', status: 'pending', invitedAt: '2026-10-01T09:00:00+00:00', expiresAt: null }

test('externals who have not accepted yet are read apart from the team', async () => {
	const v = view({ members: async () => ({ members: [{ id: 'ext_k', displayName: 'Klaas Klant', external: klaas }], invitedExternals: [piet], functionalRoles: [] }) })
	await v.load()
	assert.equal(v.members[0].external.company, 'Klant BV')
	assert.deepEqual(v.invited.map(person => person.userId), ['ext_p'])
	assert.equal(v.memberMeta(v.members[0]), 'klaas@klant.nl')
})

test('inviting needs an email, a name and a DRASCIVS role, and sends the form', async () => {
	const calls = []
	const v = view({
		inviteExternal: async (...args) => { calls.push(args); return { activated: false, emailSent: true, inviteUrl: null } },
		members: async () => ({ members: [], invitedExternals: [piet], functionalRoles: [] }),
	})
	v.openInvite()
	assert.equal(v.inviteProblem, 'Enter the email address of the person to invite.')
	Object.assign(v.inviteDraft, { email: ' piet@net.nl ', name: 'Piet Net', company: '', expiresAt: '2027-02-28' })
	assert.equal(v.inviteProblem, 'Choose at least one DRASCIVS role.')
	v.inviteDraft.drascivs = ['informed']
	assert.equal(v.inviteProblem, '')
	await v.invite()
	assert.equal(JSON.stringify(calls[0]), JSON.stringify([21, { email: 'piet@net.nl', displayName: 'Piet Net', company: null, expiresAt: '2027-02-28', drascivsRoles: ['informed'], functionalRoleKeys: [] }]))
	assert.equal(v.inviting, false)
	assert.equal(v.notice, 'An invitation was sent to Piet Net.')
	assert.equal(v.invited.length, 1)
})

test('when the invitation email fails, the link is offered to pass on', async () => {
	const v = view({
		resendExternal: async () => ({ emailSent: false, inviteUrl: 'https://cloud.test/invite/abc' }),
	})
	v.invited = [piet]
	await v.resend(piet)
	assert.equal(v.notice, '')
	assert.equal(JSON.stringify(v.inviteLink), JSON.stringify({ name: 'Piet Net', url: 'https://cloud.test/invite/abc' }))
})

test('an external is revoked, not removed from the group', async () => {
	const calls = []
	const v = view({
		revokeExternal: async (...args) => { calls.push(['revoke', ...args]); return {} },
		removeMember: async (...args) => { calls.push(['remove', ...args]); return {} },
	})
	v.members = [{ id: 'ext_k', displayName: 'Klaas Klant', external: klaas }]
	assert.equal(v.removeLabel(v.members[0]), 'Revoke the access of Klaas Klant')
	v.startRemove(v.members[0])
	await v.remove(v.members[0])
	assert.equal(JSON.stringify(calls), JSON.stringify([['revoke', 21, 'ext_k']]))
	assert.equal(v.notice, 'The access of Klaas Klant was revoked.')
})

test('changing the end date updates the row it belongs to', async () => {
	const v = view({ changeExternalEndDate: async (id, userId, date) => ({ grant: { expiresAt: date + 'T23:59:59+00:00' } }) })
	v.members = [{ id: 'ext_k', displayName: 'Klaas Klant', external: { ...klaas } }]
	v.startEndDate(v.members[0].external)
	assert.equal(v.endDateDraft, '2027-01-31')
	v.endDateDraft = '2027-03-31'
	await v.saveEndDate(v.members[0].external, 'Klaas Klant')
	assert.equal(v.members[0].external.expiresAt, '2027-03-31T23:59:59+00:00')
	assert.equal(v.endDateId, null)
})

test('every member row shares one actions width, so the responsibility columns line up', () => {
	const source = readFileSync(new URL('./NewMembers.vue', import.meta.url), 'utf8')
	const columns = source.match(/\.pc-members__grid \{ display: grid; grid-template-columns: ([^;]+);/)[1]
	assert.doesNotMatch(columns, /max-content|auto\s*$/, 'a column sized to its own row breaks the alignment')
	assert.match(columns, /\d+px$/)
})
