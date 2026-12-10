// The practice project of the guided tour: made-up data in the shapes the
// server sends, for one person. Nothing here reaches the server.
//
// The task board, planning and team come from fixtures.js (real responses of a
// test project, with made-up people). Dates there are moved forward to today,
// so the demo looks the same whenever the tour is taken.

import fixtures from './fixtures.js'
import { t } from '../l10n.mjs'

export const DEMO_ID = 9001
export const DEFAULTS = { name: 'Herinrichting Kruiskade', number: 'DEMO-2026-001', type: 0 }

const DAY = 86400000
const DATE = /^(\d{4})-(\d{2})-(\d{2})(.*)$/
// Unix seconds in Deck, file and activity payloads.
const SECONDS = new Set(['lastModified', 'createdAt', 'mtime', 'firstAt'])

/** Whole days from the capture day to `now`'s day (local calendar days). */
export function daysSince(captured, now) {
	const [y, m, d] = captured.split('-').map(Number)
	const today = new Date(now)
	return Math.round((Date.UTC(today.getFullYear(), today.getMonth(), today.getDate()) - Date.UTC(y, m - 1, d)) / DAY)
}

function shiftDate(value, days) {
	const match = DATE.exec(value)
	if (!match) return value
	const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])) + days * DAY)
	if (Number.isNaN(date.getTime())) return value
	return date.toISOString().slice(0, 10) + match[4]
}

/** A copy with every date moved `days` forward and the placeholders filled in. */
export function prepare(value, { days = 0, me = { id: 'me', name: 'me' }, name = DEFAULTS.name } = {}, key = '') {
	if (Array.isArray(value)) return value.map(item => prepare(item, { days, me, name }, key))
	if (value && typeof value === 'object') {
		return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, prepare(v, { days, me, name }, k)]))
	}
	if (typeof value === 'number' && SECONDS.has(key) && value > 1e9) return value + days * 86400
	if (typeof value !== 'string') return value
	if (value === '%ME%') return me.id
	if (value === '%MENAME%') return me.name
	return shiftDate(value.replace('%NAME%', name).replace('%MENAME%', me.name).replace('%ME%', me.id), days)
}

const iso = (now, days, hour = 9, minute = 0) => {
	const date = new Date(now + days * DAY)
	date.setHours(hour, minute, 0, 0)
	return date.toISOString()
}
const stamp = (now, days, hour, minute) => iso(now, days, hour, minute).replace('T', ' ').slice(0, 19)
const seconds = (now, days) => Math.floor((now + days * DAY) / 1000)

/** The project as GET projects/{id} returns it. */
export function projectOf({ name, number, type }, { now, me, organizationId }) {
	const created = { date: stamp(now, -14, 9, 0) + '.000000', timezone_type: 3, timezone: 'UTC' }
	return {
		id: DEMO_ID,
		name,
		label: name,
		number,
		type,
		description: t('Replacing the cables and pipes under Kruiskade, and laying out the pavement again.'),
		client_name: 'Woonstichting Maasoever',
		client_role: ['aanvrager'],
		client_phone: '010 000 00 00',
		client_email: 'projecten@maasoever.example',
		client_address: 'Maaskade 1, Rotterdam',
		disciplines: ['electricity', 'water'],
		loc_street: 'Kruiskade 12',
		loc_city: 'Rotterdam',
		loc_zip: '3012 EH',
		external_ref: null,
		ownerId: me.id,
		boardId: '30',
		project_group_gid: 'proj-demo',
		talk_conversation_token: 'demo',
		folderId: 9101,
		groupFolderId: 0,
		folderPath: name + ' - Shared Files',
		status: 1,
		organization_id: organizationId,
		white_board_id: '9102',
		archived_at: null,
		desired_start_date: null,
		actual_start_date: null,
		actual_handover_date: null,
		actual_end_date: null,
		required_preparation_weeks: 6,
		execution_weeks: 8,
		cv_object_ownership: null,
		cv_trace_ownership: null,
		cv_building_type: null,
		cv_avp_location: null,
		createdAt: created,
		updatedAt: created,
		talk_url: '',
		public_note: '',
		private_note: '',
		private_note_available: true,
	}
}

function file(id, name, mimetype, size, now, days, folder) {
	return { id, name, type: 'file', mimetype, size, mtime: seconds(now, days), path: folder + '/' + name }
}
function folder(id, name, path, children, now) {
	const size = children.reduce((sum, child) => sum + child.size, 0)
	return { id, name, type: 'folder', mimetype: 'httpd/unix-directory', size, mtime: seconds(now, -1), path: path + '/' + name, children }
}

/** The shared and private file trees. */
export function filesOf(name, { now, me }) {
	const shared = name + ' - Shared Files'
	const root = '/' + me.id + '/files'
	const drawings = root + '/' + shared + '/' + t('Drawings')
	const permits = root + '/' + shared + '/' + t('Permits')
	const own = name + ' - Private Files'
	return {
		shared: [folder(9101, shared, root, [
			folder(9110, t('Drawings'), root + '/' + shared, [
				file(9111, 'Situatietekening Kruiskade.pdf', 'application/pdf', 2202010, now, -2, drawings),
				file(9112, 'Dwarsprofielen.pdf', 'application/pdf', 1310720, now, -6, drawings),
			], now),
			folder(9120, t('Permits'), root + '/' + shared, [
				file(9121, 'KLIC-melding 2026-1187.pdf', 'application/pdf', 901120, now, -9, permits),
			], now),
			file(9131, 'Opdrachtbevestiging.pdf', 'application/pdf', 143360, now, -12, root + '/' + shared),
			file(9132, 'Foto schouw 1.jpg', 'image/jpeg', 3565158, now, -3, root + '/' + shared),
		], now)],
		private: [folder(9150, own, root, [
			file(9151, 'Aantekeningen schouw.pdf', 'application/pdf', 98304, now, -3, root + '/' + own),
		], now)],
	}
}

/** The signing request of a file, if it has one. */
export function signingOf(fileId, { now, me }) {
	if (Number(fileId) !== 9131) return { request: null }
	return {
		request: {
			id: 1,
			project_id: DEMO_ID,
			file_id: 9131,
			file_name: 'Opdrachtbevestiging.pdf',
			status: 'completed',
			signature_flow: 'parallel',
			signers: [{ displayName: 'Woonstichting Maasoever', identifyMethods: [{ method: 'email', value: 'projecten@maasoever.example' }] }],
			libresign_file_id: null,
			created_by: me.id,
			last_error: null,
			created_at: stamp(now, -12, 10, 0),
			updated_at: stamp(now, -11, 15, 30),
			completed_at: stamp(now, -11, 15, 30),
		},
	}
}

/**
 * Shared project notes; the overview reads decisions, risks and action points.
 * The pages show a note's author as its userId, so the demo's are names.
 */
export function notesOf({ now, me }) {
	const note = (id, userId, title, body, noteType, days, hour) => ({
		id,
		projectId: DEMO_ID,
		userId,
		title,
		content: '<p>' + body + '</p>',
		visibility: 'public',
		noteType,
		createdAt: stamp(now, days, hour, 0),
		updatedAt: stamp(now, days, hour, 0),
	})
	return [
		note(1, 'Mehmet Yilmaz', t('Cables are shallow at Kruiskade 12'), t('In trial trench 2 the cables lay at 40 cm. Digging by hand is needed there.'), 'risk_blocker', -1, 15),
		note(2, 'Lotte Bakker', t('Digging starts after the builders’ holiday'), t('Agreed with the client: digging does not start before 18 August.'), 'decision', -2, 11),
		note(3, me.name, t('Request the KLIC notification again'), t('The notification expires before the work starts; request it again two weeks before.'), 'action_point', -3, 9),
		note(4, me.name, t('Kick-off meeting'), t('Agenda: planning of the digging, traffic diversion, access to the shops.'), 'general', -4, 14),
	]
}

/** Recent activity, newest first. */
export function activityOf(name, { now, me }) {
	const event = (id, actorUid, actorDisplayName, eventType, source, payload, minutes) => ({
		id,
		projectId: DEMO_ID,
		actorUid,
		actorDisplayName,
		eventType,
		source,
		payload: { projectName: name, ...payload },
		occurredAt: new Date(now - minutes * 60000).toISOString(),
	})
	const board = { nativeActivity: true, boardId: 30, boardTitle: name + ' - Main Board' }
	return [
		event(8, 'demo-lotte', 'Lotte Bakker', 'file_created', 'files', { fileName: 'Situatietekening Kruiskade.pdf', mimeType: 'application/pdf' }, 25),
		event(7, 'demo-mehmet', 'Mehmet Yilmaz', 'deck_card_update_stackId', 'deck', { ...board, nativeSubject: 'card_update_stackId', cardId: 415, cardTitle: 'Quickscan', stackTitle: 'In progress', previousStackTitle: 'Next priority' }, 95),
		event(6, 'demo-pieter', 'Pieter Jansen', 'proposal_created', 'agenda', { title: t('Site inspection Kruiskade'), dateCount: 3 }, 160),
		event(5, 'demo-mehmet', 'Mehmet Yilmaz', 'talk_message_sent', 'talk', { messagePreview: t('Trial trench 2 is done, photos are in the shared files.'), messageLength: 54, count: 1 }, 190),
		event(4, me.id, me.name, 'deck_card_update_done', 'deck', { ...board, nativeSubject: 'card_update_done', cardId: 414, cardTitle: 'Intakeformulier', stackTitle: 'Done' }, 60 * 26),
		event(3, me.id, me.name, 'member_added', 'internal', { memberUid: 'demo-lotte', memberDisplayName: 'Lotte Bakker' }, 60 * 50),
		event(2, me.id, me.name, 'member_added', 'internal', { memberUid: 'demo-mehmet', memberDisplayName: 'Mehmet Yilmaz' }, 60 * 50 + 2),
		event(1, me.id, me.name, 'project_created', 'internal', {}, 60 * 24 * 14),
	]
}

/** The project's milestones (Communicatie → Milestones), newest first, one or more per topic. */
export function milestonesOf(name, { now, me }) {
	const event = (id, actorUid, actorDisplayName, eventType, source, payload, minutes) => ({
		id,
		projectId: DEMO_ID,
		actorUid,
		actorDisplayName,
		eventType,
		source,
		payload: { projectName: name, ...payload },
		occurredAt: new Date(now - minutes * 60000).toISOString(),
	})
	return [
		event(105, me.id, me.name, 'deck_step_completed', 'deck', { cardId: 414, cardTitle: 'Intakeformulier', boardId: 30 }, 60 * 26),
		event(104, 'demo-pieter', 'Pieter Jansen', 'meeting_created', 'agenda', { title: t('Kick-off meeting'), start: iso(now, 5, 10), allDay: false }, 60 * 24 * 3),
		event(103, me.id, me.name, 'planning_updated', 'planning', { changes: [{ field: 'executionWeeks', from: 6, to: 8 }] }, 60 * 24 * 4),
		event(102, me.id, me.name, 'signing_finished', 'signing', { fileName: 'Opdrachtbevestiging.pdf' }, 60 * 24 * 11),
		event(101, me.id, me.name, 'project_created', 'internal', {}, 60 * 24 * 14),
	]
}

/** Calendar items: a date proposal that waits for answers, and a meeting. */
export function calendarOf({ now }) {
	return [
		{
			'@type': 'MeetingProposal',
			id: 1,
			projectId: DEMO_ID,
			title: t('Site inspection Kruiskade'),
			description: '',
			location: 'Kruiskade 12, Rotterdam',
			duration: 60,
			participants: [
				{ name: 'Mehmet Yilmaz', address: 'mehmet@demo.example', status: 'responded' },
				{ name: 'Lotte Bakker', address: 'lotte@demo.example', status: 'needs-action' },
				{ name: 'Pieter Jansen', address: 'pieter@demo.example', status: 'responded' },
			],
			dates: [
				{ '@type': 'MeetingProposalDate', id: 1, date: iso(now, 3, 9) },
				{ '@type': 'MeetingProposalDate', id: 2, date: iso(now, 4, 13, 30) },
				{ '@type': 'MeetingProposalDate', id: 3, date: iso(now, 6, 10) },
			],
		},
		{
			'@type': 'Meeting',
			id: 2,
			projectId: DEMO_ID,
			title: t('Kick-off meeting'),
			description: '',
			location: t('Site office Kruiskade'),
			startDate: iso(now, 5, 10),
			endDate: iso(now, 5, 11),
			participants: [
				{ name: 'Mehmet Yilmaz', address: 'mehmet@demo.example', status: 'accepted' },
				{ name: 'Lotte Bakker', address: 'lotte@demo.example', status: 'accepted' },
				{ name: 'Pieter Jansen', address: 'pieter@demo.example', status: 'tentative' },
			],
		},
	]
}

/** Board, planning and team from the fixtures, for this person and project. */
export function boardOf(name, { now, me }) {
	const data = prepare(fixtures, { days: daysSince(fixtures.capturedOn, now), me, name })
	// The board's columns carry the default names; say them in the person's language.
	data.stacks = data.stacks.map(stack => ({ ...stack, title: t(stack.title) }))
	return data
}
