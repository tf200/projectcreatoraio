// Sentences for the activity entries the Activity tab of the new layout adds
// to what ProjectActivity.vue already describes: planning, agenda, members,
// documents, card permissions, and entries that hold several repeats
// ("count", recorded once per person per hour). Each sentence follows the
// actor's name. Returns null for an entry this file leaves to ProjectActivity.

import { t, n, locale } from './l10n.mjs'

const NOTE_TYPES = ['note_created', 'note_updated', 'note_deleted', 'project_notes_updated']

// Which filter an entry belongs to. Notes and planning entries recorded before
// those filters existed have the source "internal"; the type tells them apart.
export function topicOf(event) {
	const type = String(event?.eventType || '')
	if (NOTE_TYPES.includes(type)) return 'notes'
	if (type.startsWith('timeline_') || event?.source === 'planning') return 'planning'
	if (event?.source === 'agenda') return 'agenda'
	return event?.source || 'internal'
}

const TOPIC_LABELS = {
	internal: () => t('Project'),
	deck: () => t('Deck'),
	files: () => t('Files'),
	talk: () => t('Talk'),
	whiteboard: () => t('Whiteboard'),
	notes: () => t('Notes'),
	planning: () => t('Planning'),
	agenda: () => t('Calendar'),
}

// Someone without an account (a Talk guest, a proposal voter by email link):
// the name is their own, so it is shown as a guest's.
export function isGuest(event) {
	return event?.payload?.actorType === 'guest'
}

export function topicLabel(topic) {
	return TOPIC_LABELS[topic] ? TOPIC_LABELS[topic]() : String(topic || t('Project'))
}

function day(value) {
	if (!value) return t('not set')
	const date = new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? value + 'T12:00:00' : value)
	return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleDateString(locale(), { day: 'numeric', month: 'short', year: 'numeric' })
}

function moment(value, allDay) {
	if (!value) return t('no date')
	if (allDay || /^\d{4}-\d{2}-\d{2}$/.test(value)) return day(value)
	const date = new Date(value)
	return Number.isNaN(date.getTime())
		? String(value)
		: date.toLocaleString(locale(), { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

const weeks = value => (value === null || value === undefined || value === '') ? t('not set') : n('%n week', '%n weeks', Number(value))

const PLANNING_FIELDS = {
	desiredStartDate: [() => t('desired start'), day],
	actualStartDate: [() => t('actual start'), day],
	actualHandoverDate: [() => t('handover date'), day],
	actualEndDate: [() => t('end date'), day],
	requiredPreparationWeeks: [() => t('preparation'), weeks],
	executionWeeks: [() => t('weeks on site'), weeks],
}

export function planningChangeText(change) {
	const [label, format] = PLANNING_FIELDS[change?.field] || [() => String(change?.field || ''), value => String(value ?? t('not set'))]
	return t('{field} from {from} to {to}', { field: label(), from: format(change.from), to: format(change.to) })
}

// A call's length: "45 min", "1 h 20 min".
export function durationText(seconds) {
	const minutes = Math.max(1, Math.round(Number(seconds) / 60) || 0)
	const hours = Math.floor(minutes / 60)
	const rest = minutes % 60
	if (!hours) return t('{minutes} min', { minutes: rest })
	return rest ? t('{hours} h {minutes} min', { hours, minutes: rest }) : t('{hours} h', { hours })
}

const range = (start, end) => start && end && start !== end ? t('{start} – {end}', { start: day(start), end: day(end) }) : day(start || end)

const count = payload => Math.max(1, Math.floor(Number(payload?.count)) || 1)

const POLICY_CHANGES = {
	settings_enabled: () => t('turned on card permissions'),
	settings_changed: () => t('changed the card permission settings'),
	defaults_changed: () => t('changed the default card permissions'),
	role_created: p => t('added the project role "{role}"', { role: p.detail || t('Untitled') }),
	role_deleted: () => t('removed a project role'),
	role_member_added: () => t('gave someone a project role'),
	role_member_removed: () => t('took a project role from someone'),
	card_rule: p => t('changed who may work on card "{title}"', { title: p.cardTitle || t('Untitled') }),
	card_rule_cleared: p => t('reset who may work on card "{title}"', { title: p.cardTitle || t('Untitled') }),
}

const ANSWERS = {
	accepted: vars => t('accepted the meeting "{title}" on {date}', vars),
	declined: vars => t('declined the meeting "{title}" on {date}', vars),
	tentative: vars => t('tentatively accepted the meeting "{title}" on {date}', vars),
}

export function describeActivity(event) {
	const type = String(event?.eventType || '')
	const p = event?.payload || {}
	const member = p.memberDisplayName || p.memberUid || t('a member')
	const title = p.title || t('Untitled')

	if (p.redacted === true && p.isDirectChat === true) {
		return type === 'talk_direct_chat_created' ? t('started a private chat') : t('sent a private message')
	}

	switch (type) {
	// Repeats in one entry.
	case 'whiteboard_updated':
		return count(p) > 1 ? n('updated the whiteboard (%n save)', 'updated the whiteboard (%n saves)', count(p)) : null
	case 'talk_message_sent':
		if (count(p) === 1) return null
		return p.messagePreview
			? n('sent %n Talk message, the last: "{preview}"', 'sent %n Talk messages, the last: "{preview}"', count(p), { preview: p.messagePreview })
			: n('sent %n Talk message', 'sent %n Talk messages', count(p))
	case 'talk_direct_message_sent':
		return n('sent %n direct message', 'sent %n direct messages', count(p))
	case 'talk_direct_chat_created':
		return t('started a direct chat')
	case 'talk_reaction_added':
		return count(p) > 1 ? n('reacted %n time to messages', 'reacted %n times to messages', count(p)) : null

	// Planning
	case 'planning_updated': {
		const changes = Array.isArray(p.changes) ? p.changes : []
		return changes.length
			? t('changed the planning: {changes}', { changes: changes.map(planningChangeText).join('; ') })
			: t('changed the planning')
	}
	case 'task_rescheduled':
		return p.fromStart
			? t('moved task "{title}" from {from} to {to}', { title: p.cardTitle || t('Untitled'), from: range(p.fromStart, p.fromEnd), to: range(p.toStart, p.toEnd) })
			: t('planned task "{title}" for {to}', { title: p.cardTitle || t('Untitled'), to: range(p.toStart, p.toEnd) })
	case 'scenario_saved':
		return t('saved the what-if scenario "{name}"', { name: p.scenarioName || t('Untitled') })
	case 'scenario_updated':
		return t('changed the what-if scenario "{name}"', { name: p.scenarioName || t('Untitled') })
	case 'scenario_deleted':
		return t('deleted the what-if scenario "{name}"', { name: p.scenarioName || t('Untitled') })

	// Calendar
	case 'meeting_created':
		return p.fromProposal
			? t('confirmed the date proposal "{title}": meeting on {date}', { title, date: moment(p.start, p.allDay) })
			: t('scheduled the meeting "{title}" on {date}', { title, date: moment(p.start, p.allDay) })
	case 'meeting_updated':
		return p.fromStart && p.fromStart !== p.start
			? t('moved the meeting "{title}" from {from} to {to}', { title, from: moment(p.fromStart, p.allDay), to: moment(p.start, p.allDay) })
			: t('changed the meeting "{title}" on {date}', { title, date: moment(p.start, p.allDay) })
	case 'meeting_deleted':
		return t('cancelled the meeting "{title}" on {date}', { title, date: moment(p.start, p.allDay) })
	case 'meeting_answered':
		return (ANSWERS[p.response] || ANSWERS.accepted)({ title, date: moment(p.start, p.allDay) })
	case 'proposal_created':
		return n('proposed %n date for "{title}"', 'proposed %n dates for "{title}"', Number(p.dateCount) || 0, { title })
	case 'proposal_updated':
		return t('changed the date proposal "{title}"', { title })
	case 'proposal_answered':
		return t('voted on the date proposal "{title}"', { title })
	case 'proposal_confirmed':
		return t('confirmed the date proposal "{title}"', { title })
	case 'proposal_deleted':
		return t('withdrew the date proposal "{title}"', { title })

	// Members
	case 'member_roles_changed': {
		const list = roles => (Array.isArray(roles) && roles.length ? roles.join(', ') : t('no roles'))
		return t('changed the roles of {member} from {from} to {to}', { member, from: list(p.fromRoles), to: list(p.toRoles) })
	}
	case 'external_member_invited':
		return p.company
			? t('invited {member} ({company}) as an external member', { member, company: p.company })
			: t('invited {member} as an external member', { member })
	case 'external_invite_resent':
		return t('sent the invitation to {member} again', { member })
	case 'external_member_updated':
		return t('changed the end of access for {member} to {date}', { member, date: day(p.endDate) })
	case 'external_member_revoked':
		return t('ended the access of {member}', { member })
	case 'owner_changed':
		return t('made {member} the project owner', { member })
	case 'project_handed_over':
		return t('handed the project over')
	case 'project_exported':
		return t('requested an export of the project')
	case 'card_policy_updated':
		return (POLICY_CHANGES[p.change] || POLICY_CHANGES.settings_changed)(p)

	// Documents
	case 'document_type_set':
		return t('set the document type of "{file}" to {type}', { file: p.fileName || t('a file'), type: p.documentType || t('Untitled') })
	case 'document_reprocessed':
		return t('had "{file}" read by AI again', { file: p.fileName || t('a file') })
	case 'document_fields_updated':
		return t('corrected the fields AI read from "{file}"', { file: p.fileName || t('a file') })
	case 'signing_requested':
		return n('sent "{file}" to %n person for signature', 'sent "{file}" to %n people for signature', Number(p.signerCount) || 1, { file: p.fileName || t('a file') })
	case 'signing_completed':
		return t('signed "{file}"', { file: p.fileName || t('a file') })
	case 'signing_finished':
		return t('signed "{file}", the last signature: it is fully signed', { file: p.fileName || t('a file') })
	case 'signing_cancelled': {
		const signers = Array.isArray(p.signers) ? p.signers.filter(Boolean) : []
		return signers.length
			? t('withdrew the signature request on "{file}" for {signers}', { file: p.fileName || t('a file'), signers: signers.join(', ') })
			: t('withdrew a signature request on "{file}"', { file: p.fileName || t('a file') })
	}

	// Progress on the board
	case 'deck_step_completed':
		return t('completed the process step "{title}"', { title: p.cardTitle || t('Untitled') })
	case 'deck_step_reopened':
		return t('reopened the process step "{title}"', { title: p.cardTitle || t('Untitled') })
	case 'deck_cards_completed': {
		const cards = Array.isArray(p.cards) ? p.cards : []
		const total = cards.length || count(p)
		const shown = cards.slice(0, 3).map(card => `"${card?.title || t('Untitled')}"`)
		if (!shown.length) return n('completed %n card', 'completed %n cards', total)
		const list = total > shown.length
			? n('{cards} and %n more', '{cards} and %n more', total - shown.length, { cards: shown.join(', ') })
			: shown.join(', ')
		return n('completed %n card: {cards}', 'completed %n cards: {cards}', total, { cards: list })
	}

	// Calls
	case 'talk_call_held':
		return Number(p.durationSeconds) > 0
			? t('held a call in the project chat ({duration})', { duration: durationText(p.durationSeconds) })
			: t('held a call in the project chat')
	default:
		return null
	}
}
