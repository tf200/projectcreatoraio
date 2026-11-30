import test from 'node:test'
import assert from 'node:assert/strict'
import { describeActivity, topicOf, topicLabel, planningChangeText, isGuest } from './activity-text.js'
import { activityText } from './overview.js'

// Dates are formatted in the user's Nextcloud locale; these tests pin British English.
globalThis._nc_l10n_locale = 'en_GB'

test('each entry lands under its filter, older notes and phases included', () => {
	assert.equal(topicOf({ eventType: 'note_created', source: 'internal' }), 'notes')
	assert.equal(topicOf({ eventType: 'timeline_item_updated', source: 'internal' }), 'planning')
	assert.equal(topicOf({ eventType: 'planning_updated', source: 'planning' }), 'planning')
	assert.equal(topicOf({ eventType: 'meeting_created', source: 'agenda' }), 'agenda')
	assert.equal(topicOf({ eventType: 'member_added', source: 'internal' }), 'internal')
	assert.equal(topicLabel('agenda'), 'Calendar')
	assert.equal(topicLabel('notes'), 'Notes')
})

test('a planning save names each date that changed, from and to', () => {
	const text = describeActivity({ eventType: 'planning_updated', payload: { changes: [
		{ field: 'desiredStartDate', from: '2026-10-31', to: '2027-01-18' },
		{ field: 'executionWeeks', from: null, to: 14 },
	] } })
	assert.equal(text, 'changed the planning: desired start from 31 Oct 2026 to 18 Jan 2027; weeks on site from not set to 14 weeks')
	assert.equal(planningChangeText({ field: 'actualEndDate', from: '2027-03-01', to: null }), 'end date from 1 Mar 2027 to not set')
})

test('a task dragged in the chart says where it was and where it is', () => {
	assert.equal(describeActivity({ eventType: 'task_rescheduled', payload: { cardTitle: 'Fundering', fromStart: '2026-12-01', fromEnd: '2026-12-05', toStart: '2026-12-08', toEnd: '2026-12-12' } }),
		'moved task "Fundering" from 1 Dec 2026 – 5 Dec 2026 to 8 Dec 2026 – 12 Dec 2026')
})

test('meetings, proposals, members and documents get their own sentences', () => {
	assert.match(describeActivity({ eventType: 'meeting_created', payload: { title: 'Bouwoverleg', start: '2026-12-03', allDay: true } }), /^scheduled the meeting "Bouwoverleg" on 3 Dec 2026$/)
	assert.match(describeActivity({ eventType: 'meeting_created', payload: { title: 'Kick-off', start: '2026-12-03', allDay: true, fromProposal: true } }), /^confirmed the date proposal "Kick-off"/)
	assert.match(describeActivity({ eventType: 'meeting_answered', payload: { title: 'Kick-off', start: '2026-12-03', allDay: true, response: 'declined' } }), /^declined the meeting/)
	assert.equal(describeActivity({ eventType: 'proposal_created', payload: { title: 'Kick-off', dateCount: 3 } }), 'proposed 3 dates for "Kick-off"')
	assert.equal(describeActivity({ eventType: 'member_roles_changed', payload: { memberDisplayName: 'Bob', fromRoles: ['Informed'], toRoles: ['Driver', 'CPL'] } }),
		'changed the roles of Bob from Informed to Driver, CPL')
	assert.equal(describeActivity({ eventType: 'external_member_revoked', payload: { memberDisplayName: 'Kees' } }), 'ended the access of Kees')
	assert.equal(describeActivity({ eventType: 'document_type_set', payload: { fileName: 'offerte.pdf', documentType: 'Offerte' } }), 'set the document type of "offerte.pdf" to Offerte')
	assert.equal(describeActivity({ eventType: 'card_policy_updated', payload: { change: 'card_rule', cardTitle: 'Schouw' } }), 'changed who may work on card "Schouw"')
})

test('repeats in one entry are counted; a single one is left to the old sentence', () => {
	assert.equal(describeActivity({ eventType: 'whiteboard_updated', payload: { count: 240 } }), 'updated the whiteboard (240 saves)')
	assert.equal(describeActivity({ eventType: 'whiteboard_updated', payload: { count: 1 } }), null)
	assert.equal(describeActivity({ eventType: 'talk_message_sent', payload: { count: 5, messagePreview: 'tot morgen' } }), 'sent 5 Talk messages, the last: "tot morgen"')
	assert.equal(describeActivity({ eventType: 'talk_message_sent', payload: { messagePreview: 'hoi' } }), null)
	assert.equal(describeActivity({ eventType: 'note_created', payload: {} }), null)
})

test('someone else’s direct chat stays private', () => {
	const text = describeActivity({ eventType: 'talk_direct_message_sent', payload: { redacted: true, isDirectChat: true } })
	assert.equal(text, 'sent a private message')
})

test('the overview names the new entries too', () => {
	assert.equal(activityText({ eventType: 'planning_updated', payload: {} }), 'Planning changed')
	assert.equal(activityText({ eventType: 'meeting_created', payload: { title: 'Bouwoverleg' } }), 'Bouwoverleg · meeting scheduled')
})

test('a name someone without an account chose is marked as a guest’s', () => {
	assert.equal(isGuest({ actorDisplayName: 'Jan de Vries', payload: { actorType: 'guest' } }), true)
	assert.equal(isGuest({ actorUid: 'jan', actorDisplayName: 'Jan de Vries', payload: {} }), false)
})
