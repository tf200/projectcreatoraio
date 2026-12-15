import { t, n } from './l10n.mjs'
import { openTasks, dateLabel } from './overview.js'
import { isCriticalLabel } from './tasks-progress.js'
import { roleDisplayName, endsSoon, shortDate } from './members.js'
import { getProjectStatusLabel } from '../constants/project-statuses.js'

// The header's attention points: what is missing, late or stuck on a project,
// worked out from what the overview already reads (planning summary, the task
// board, notes) plus the team and the signing requests. Nothing is stored; the
// list is the project as it is now.
//
// Each point has a level: urgent (late or blocking), attention (needs someone
// soon) or tip (nice to fill in; never counted in the badge). A source that
// could not be read is listed as unchecked, so an empty list never hides a
// failed request.

export const LEVELS = ['urgent', 'attention', 'tip']

// Responsibilities a project needs someone for: they move, verify and sign the
// process steps (CardPolicyService's DRASCIVS defaults).
const NEEDED_DRASCIVS = [['responsible', 'Responsible'], ['accountable', 'Accountable'], ['verifier', 'Verifier'], ['signer', 'Signer']]
// The project roles a Combi project's process steps are seeded for.
const NEEDED_PROJECT_ROLES = ['client_developer', 'grid_operator']
const BLOCKER = 'blokkade'
const QUIET_DAYS = 30
const SIGNING_WAIT_DAYS = 14
const INVITE_WAIT_DAYS = 7
const TYPE_COMBI = 0

const DAY = 86400000
// A calendar day number in the user's time zone, from a date, ISO string or ms.
const localDay = value => { const d = new Date(value); return Number.isNaN(d.getTime()) ? null : Math.round(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()) / DAY) }
// A YYYY-MM-DD date as a day number.
const dayOf = value => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || '')); return m ? Date.UTC(+m[1], +m[2] - 1, +m[3]) / DAY : null }
// The server's "Y-m-d H:i:s" (UTC) as ms.
const stampOf = value => { const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(value || '')); return m ? Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]) : null }
const days = count => n('%n day', '%n days', count)
const blank = value => !String(value ?? '').trim()

function planningPoints(s, today) {
	const points = []
	const desired = s.desiredStartDate || null
	const started = s.actualStartDate || s.actualEndDate
	const float = Number.isFinite(s.overallFloatDays) ? s.overallFloatDays : null
	const process = s.processCompleted || {}
	if (!started) {
		if (!desired) {
			points.push({ id: 'no-desired-start', level: 'attention', area: 'planning', title: t('No desired start date'), detail: t('Without it, the planning cannot tell whether the project is on time.'), action: { tab: 'planning' } })
		} else if (dayOf(desired) !== null && dayOf(desired) < today) {
			points.push({ id: 'desired-start-passed', level: 'urgent', area: 'planning', title: t('The desired start has passed'), detail: t('{date} · {days} ago, and no actual start is recorded', { date: dateLabel(desired), days: days(today - dayOf(desired)) }), action: { tab: 'planning' } })
		} else if (float !== null && float < 0) {
			points.push({ id: 'planning-conflict', level: 'urgent', area: 'planning', title: t('The desired start is too early'), detail: t('{days} before the earliest possible start, {date}', { days: days(-float), date: dateLabel(s.minimumStartDate) }), action: { tab: 'planning' } })
		}
	}
	if (process.status === 'complete' && !s.actualHandoverDate && !started) {
		points.push({ id: 'handover-missing', level: 'attention', area: 'planning', title: t('The process steps are done, but the handover is not recorded'), detail: process.date ? t('Steps completed {date}', { date: dateLabel(process.date) }) : '', action: { tab: 'planning' } })
	}
	if (s.actualStartDate && !s.actualEndDate && !Number.isFinite(s.executionWeeks)) {
		points.push({ id: 'weeks-on-site', level: 'attention', area: 'planning', title: t('Work has started, but the weeks on site are not set'), detail: t('Without them there is no planned end date.'), action: { tab: 'planning' } })
	}
	// The server's own date warnings; desired-start ones repeat the checks above.
	const warnings = [...(s.dateWarnings?.handover || s.handoverWarnings || []), ...(s.dateWarnings?.actualStart || [])].filter(Boolean)
	if (warnings.length) {
		points.push({ id: 'date-warnings', level: 'attention', area: 'planning', title: t('The planning dates do not line up'), list: warnings, action: { tab: 'planning' } })
	}
	const missing = Array.isArray(process.missingTitles) ? process.missingTitles : []
	if (process.status === 'missing_cards' && missing.length) {
		points.push({ id: 'missing-cards', level: 'attention', area: 'tasks', title: n('%n required process step is missing from the board', '%n required process steps are missing from the board', missing.length), list: missing, action: { tab: 'tasks' } })
	}
	return points
}

function taskPoints(stacks, project, today) {
	const points = []
	const open = openTasks(stacks)
	const late = card => { const day = card.duedate ? localDay(card.duedate) : null; return day !== null && day < today ? today - day : 0 }
	const lateLine = card => t('{title} · {late}', { title: card.title, late: n('%n day late', '%n days late', late(card)) })
	const blocked = open.filter(card => (card.labels || []).some(label => String(label?.title ?? '').trim().toLowerCase() === BLOCKER))
	if (blocked.length) {
		points.push({ id: 'blocked', level: 'urgent', area: 'tasks', title: n('%n task is blocked', '%n tasks are blocked', blocked.length), list: blocked.map(card => card.title), action: { tab: 'tasks' } })
	}
	const overdue = open.filter(card => late(card) > 0)
	const critical = overdue.filter(card => (card.labels || []).some(isCriticalLabel))
	if (critical.length) {
		points.push({ id: 'critical-overdue', level: 'urgent', area: 'tasks', title: n('%n critical process step is overdue', '%n critical process steps are overdue', critical.length), list: critical.map(lateLine), action: { tab: 'tasks' } })
	}
	const other = overdue.filter(card => !critical.includes(card))
	if (other.length) {
		points.push({ id: 'overdue', level: 'attention', area: 'tasks', title: n('%n task is overdue', '%n tasks are overdue', other.length), list: other.map(lateLine), action: { tab: 'tasks' } })
	}
	// A board nobody touches: the project moves to "waiting on customer" by itself after 90 days.
	const touched = stacks.filter(stack => !stack.deletedAt).flatMap(stack => stack.cards || []).filter(card => !card.deletedAt).map(card => Number(card.lastModified) || 0)
	const last = touched.length ? Math.max(...touched) : 0
	if (Number(project.status) === 1 && open.length && last > 0) {
		const idle = today - localDay(last * 1000)
		if (idle >= QUIET_DAYS) {
			points.push({ id: 'quiet-board', level: 'attention', area: 'tasks', title: t('Nothing has changed on the board for {days}', { days: days(idle) }), detail: t('After 90 days without movement the project is set to “{status}”.', { status: getProjectStatusLabel(2) }), action: { tab: 'tasks' } })
		}
	}
	return points
}

function teamPoints(data, project, now) {
	const points = []
	const members = Array.isArray(data.members) ? data.members : []
	const roles = member => member.drascivsRoles || member.drasciRoles || []
	const empty = []
	if (Number(project.type) === TYPE_COMBI) {
		for (const role of (data.functionalRoles || []).filter(role => NEEDED_PROJECT_ROLES.includes(role.key))) {
			if (!members.some(member => (member.functionalRoleKeys || []).includes(role.key))) empty.push(roleDisplayName(role.key, role.name))
		}
	}
	for (const [value, label] of NEEDED_DRASCIVS) {
		if (!members.some(member => roles(member).includes(value))) empty.push(label)
	}
	if (empty.length) {
		points.push({ id: 'roles-empty', level: 'attention', area: 'team', title: n('%n role has no one assigned', '%n roles have no one assigned', empty.length), list: empty, action: { tab: 'members' } })
	}
	const ending = members.filter(member => member.external?.expiresAt && endsSoon(member.external, now))
	if (ending.length) {
		points.push({ id: 'access-ending', level: 'attention', area: 'team', title: n('Access of %n external collaborator ends within a week', 'Access of %n external collaborators ends within a week', ending.length), list: ending.map(member => t('{name} · {date}', { name: member.displayName || member.id, date: shortDate(member.external.expiresAt, new Date(now)) })), action: { tab: 'members' } })
	}
	const waiting = (Array.isArray(data.invitedExternals) ? data.invitedExternals : []).filter(person => { const at = Date.parse(person.invitedAt); return Number.isFinite(at) && now - at >= INVITE_WAIT_DAYS * DAY })
	if (waiting.length) {
		points.push({ id: 'invites-waiting', level: 'tip', area: 'team', title: n('%n invitation has not been accepted for over a week', '%n invitations have not been accepted for over a week', waiting.length), list: waiting.map(person => person.displayName || person.email || person.userId), action: { tab: 'members' } })
	}
	return points
}

// Requests on the shared folder's files show to everyone; any other file (a
// member's private folder) only to whoever sent it. The shared folder keeps the
// name it got at creation, in English or Dutch (folder-names.mjs).
const isShared = request => / - (Shared Files|Gedeelde bestanden)( \(\d+\))?(\/|$)/.test(String(request.file_path || ''))

function signingPoints(requests, now, userId) {
	// The latest request per file says where that file stands.
	const latest = new Map()
	for (const request of requests.filter(request => isShared(request) || (userId && request.created_by === userId))) {
		const known = latest.get(request.file_id)
		if (!known || Number(request.id) > Number(known.id)) latest.set(request.file_id, request)
	}
	const points = []
	const files = [...latest.values()]
	const failed = files.filter(request => request.status === 'failed')
	if (failed.length) {
		points.push({ id: 'signing-failed', level: 'urgent', area: 'documents', title: n('%n signing request failed', '%n signing requests failed', failed.length), list: failed.map(request => request.file_name), action: { tab: 'documents' } })
	}
	const waiting = files.filter(request => request.status === 'pending' && stampOf(request.created_at) !== null && now - stampOf(request.created_at) >= SIGNING_WAIT_DAYS * DAY)
	if (waiting.length) {
		points.push({ id: 'signing-waiting', level: 'attention', area: 'documents', title: n('%n document has waited over two weeks for signatures', '%n documents have waited over two weeks for signatures', waiting.length), list: waiting.map(request => request.file_name), action: { tab: 'documents' } })
	}
	return points
}

function detailPoints(project) {
	const missing = []
	if (blank(project.client_name)) missing.push(t('Client'))
	if (blank(project.client_email) && blank(project.client_phone)) missing.push(t('Client contact details'))
	if (blank(project.loc_street) || blank(project.loc_city)) missing.push(t('Address'))
	if (!Array.isArray(project.disciplines) || !project.disciplines.length) missing.push(t('Disciplines'))
	if (blank(project.description)) missing.push(t('Project purpose'))
	return missing.length ? [{ id: 'project-details', level: 'tip', area: 'project', title: t('Project details are incomplete'), list: missing, action: { open: 'details' } }] : []
}

/**
 * @param {object} input
 * @param {object} input.project - the project as GET projects/{id} returns it
 * @param {object} input.overview - the overview sections ({ loading, error, data } each)
 * @param {string} [input.userId] - who is looking
 * @param {number} [now]
 * @return {{ loading: boolean, items: object[], count: number, levels: object, unchecked: string[] }}
 */
export function attentionOf({ project, overview, userId = '' }, now = Date.now()) {
	const sources = {
		planning: [overview.planning, () => t('Planning')],
		tasks: [overview.tasks, () => t('Tasks')],
		notes: [overview.notes, () => t('Notes')],
		members: [overview.members, () => t('Members')],
		signing: [overview.signing, () => t('Documents')],
	}
	const loading = Object.values(sources).some(([section]) => section?.loading)
	const unchecked = Object.values(sources).filter(([section]) => section && !section.loading && section.error).map(([, label]) => label())
	const ready = key => { const section = sources[key][0]; return section && !section.loading && !section.error && section.data ? section.data : null }
	const planning = ready('planning')
	const today = dayOf(planning?.kpis?.today) ?? localDay(now)
	const risks = Number(ready('notes')?.risks) || 0
	const items = [
		...(planning ? planningPoints(planning, today) : []),
		...(ready('tasks') ? taskPoints(ready('tasks'), project, today) : []),
		...(risks > 0 ? [{ id: 'risk-notes', level: 'attention', area: 'notes', title: n('%n risk note', '%n risk notes', risks), detail: t('Recorded by the team as a risk or blocker'), action: { tab: 'notes' } }] : []),
		...(ready('members') ? teamPoints(ready('members'), project, now) : []),
		...(ready('signing') ? signingPoints(ready('signing'), now, userId) : []),
		...detailPoints(project),
	]
	// Most serious first; within a level, in the order above (planning, tasks, notes, team, documents).
	items.sort((a, b) => LEVELS.indexOf(a.level) - LEVELS.indexOf(b.level))
	const levels = Object.fromEntries(LEVELS.map(level => [level, items.filter(item => item.level === level).length]))
	return { loading, items, count: levels.urgent + levels.attention, levels, unchecked }
}
