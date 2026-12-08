import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describeMilestone, groupByMonth, isReached, milestoneActor, milestoneFilters, milestoneTopic, MILESTONE_TOPICS } from './milestones.js'
import { durationText } from './activity-text.js'

// Dates are formatted in the user's Nextcloud locale; these tests pin British English.
globalThis._nc_l10n_locale = 'en_GB'

const read = path => readFileSync(new URL(path, import.meta.url), 'utf8')

test('the topics match the server’s', () => {
	const php = read('../../lib/Service/ProjectMilestoneService.php')
	const constName = type => 'EVENT_' + type.toUpperCase()
	for (const [topic, types] of Object.entries(MILESTONE_TOPICS)) {
		const block = php.match(new RegExp(`'${topic}' => \\[([\\s\\S]*?)\\]`))[1]
		const server = [...block.matchAll(/ProjectActivityService::(\w+)/g)].map(m => m[1])
		assert.deepEqual(server, types.map(constName), topic)
	}
	assert.deepEqual(milestoneFilters().map(f => f.value), ['', 'progress', 'planning', 'documents', 'meetings'])
})

test('each milestone lands under its topic', () => {
	assert.equal(milestoneTopic({ eventType: 'deck_step_completed' }), 'progress')
	assert.equal(milestoneTopic({ eventType: 'planning_updated' }), 'planning')
	assert.equal(milestoneTopic({ eventType: 'signing_finished' }), 'documents')
	assert.equal(milestoneTopic({ eventType: 'talk_call_held' }), 'meetings')
	assert.equal(isReached({ eventType: 'deck_step_completed' }), true)
	assert.equal(isReached({ eventType: 'deck_step_reopened' }), false)
})

test('progress on the board reads as steps and cards done', () => {
	assert.equal(describeMilestone({ eventType: 'deck_step_completed', payload: { cardTitle: 'Quickscan' } }), 'completed the process step "Quickscan"')
	assert.equal(describeMilestone({ eventType: 'deck_step_reopened', payload: { cardTitle: 'VO' } }), 'reopened the process step "VO"')
	const cards = titles => ({ eventType: 'deck_cards_completed', payload: { cards: titles.map((title, id) => ({ id, title })) } })
	assert.equal(describeMilestone(cards(['A'])), 'completed 1 card: "A"')
	assert.equal(describeMilestone(cards(['A', 'B', 'C', 'D', 'E'])), 'completed 5 cards: "A", "B", "C" and 2 more')
})

test('signatures, meetings and calls', () => {
	assert.equal(describeMilestone({ eventType: 'signing_finished', payload: { fileName: 'Offerte.pdf' } }), 'signed "Offerte.pdf", the last signature: it is fully signed')
	assert.equal(describeMilestone({ eventType: 'signing_cancelled', payload: { fileName: 'Offerte.pdf', signers: ['Klaas', 'Anna'] } }), 'withdrew the signature request on "Offerte.pdf" for Klaas, Anna')
	assert.equal(describeMilestone({ eventType: 'meeting_updated', payload: { title: 'Intake', start: '2026-12-10', fromStart: '2026-12-08', allDay: true } }), 'moved the meeting "Intake" from 8 Dec 2026 to 10 Dec 2026')
	assert.equal(describeMilestone({ eventType: 'meeting_updated', payload: { title: 'Intake', start: '2026-12-10', allDay: true } }), 'changed the meeting "Intake" on 10 Dec 2026')
	assert.equal(describeMilestone({ eventType: 'talk_call_held', payload: { durationSeconds: 4800 } }), 'held a call in the project chat (1 h 20 min)')
	assert.equal(durationText(30), '1 min')
	assert.equal(durationText(2700), '45 min')
	assert.equal(durationText(7200), '2 h')
})

test('the project’s own steps and who did them', () => {
	assert.equal(describeMilestone({ eventType: 'project_created' }), 'created the project')
	assert.equal(describeMilestone({ eventType: 'project_handed_over' }), 'handed the project over')
	assert.equal(milestoneActor({ actorDisplayName: 'Jan' }), 'Jan')
	assert.equal(milestoneActor({}), 'Someone')
})

test('milestones are grouped by month, newest first', () => {
	const groups = groupByMonth([
		{ id: 3, occurredAt: '2026-12-02T10:00:00Z' },
		{ id: 2, occurredAt: '2026-12-01T10:00:00Z' },
		{ id: 1, occurredAt: '2026-11-20T10:00:00Z' },
	])
	assert.deepEqual(groups.map(g => [g.label, g.events.map(e => e.id)]), [['December 2026', [3, 2]], ['November 2026', [1]]])
})

test('Communicatie has the Milestones tab, in Dutch Mijlpalen', () => {
	const notes = read('../components/ProjectNotesList.vue')
	assert.match(notes, /@click="switchMainTab\('milestones'\)"/)
	assert.match(notes, /<ProjectMilestones v-if="mainTab === 'milestones'"/)
	const nl = JSON.parse(read('../../l10n/nl.json')).translations
	assert.equal(nl.Milestones, 'Mijlpalen')
	assert.match(read('../../l10n/nl.js'), /"Milestones": "Mijlpalen"/)
	for (const key of ['completed the process step "{title}"', 'held a call in the project chat ({duration})', '_completed %n card: {cards}_::_completed %n cards: {cards}_']) {
		assert.ok(nl[key], key)
	}
})
