// The server of the practice project: answers the requests the project pages
// make, from demo.js, in the browser. Reads get made-up data; creating the
// project "works" (only here); every other change is refused with a message
// that says nothing is saved. Unknown addresses answer 404, so nothing in the
// practice page ever falls through to the real server.

import { t } from '../l10n.mjs'
import { DEMO_ID, DEFAULTS, projectOf, filesOf, signingOf, notesOf, activityOf, milestonesOf, calendarOf, boardOf } from './demo.js'
import { milestoneTopic } from '../milestones.js'

const API = '/apps/projectcreatoraio/api/v1/'

export const NOT_SAVED = () => t('This is the practice project: changes are not saved.')

const ok = data => ({ status: 200, data })
const ocs = data => ok({ ocs: { meta: { status: 'ok', statuscode: 200, message: 'OK' }, data } })
const refuse = () => ({ status: 403, data: { message: NOT_SAVED() } })
const missing = () => ({ status: 404, data: { message: t('Not available in the practice project.') } })

/** The path of a request, without the index.php prefix and the query. */
export function pathOf(url) {
	const path = String(url || '').replace(/^https?:\/\/[^/]+/, '').split('?')[0].split('#')[0]
	return path.replace(/^(\/[^/]*)?\/index\.php(?=\/)/, '').replace(/^\/[^/]+(?=\/(apps|ocs|remote\.php)\/)/, '')
}

/** The query of a request URL and its params, as one object. */
export function queryOf(url, params) {
	const query = Object.fromEntries(new URLSearchParams(String(url || '').split('?')[1]?.split('#')[0] || ''))
	return { ...query, ...(params || {}) }
}

/**
 * @param {object} options
 * @param {number} options.now - the clock, for the demo's dates
 * @param {{id: string, name: string}} options.me - the person taking the tour
 * @param {object} options.context - their own context, as the server gave it
 */
export function createMockServer({ now = Date.now(), me, context = {} }) {
	const state = { project: null }
	const world = { now, me, organizationId: Number(context.organizationId) > 0 ? Number(context.organizationId) : 1 }
	const project = () => projectOf(state.project || DEFAULTS, world)
	const name = () => (state.project || DEFAULTS).name

	// Everyone practises as an organisation administrator: creating a project is
	// part of the tour, whatever their own role.
	const demoContext = {
		userId: me.id,
		isGlobalAdmin: false,
		organizationRole: 'admin',
		organizationId: world.organizationId,
		isExternal: false,
		hostOrganizations: [],
		features: { deck: true, talk: true, calendar: true, libresign: true, signatures: true },
	}

	function get(path, query) {
		if (path === API + 'projects/context') return ok(demoContext)
		if (path === API + 'projects/list') return ok(state.project ? [project()] : [])
		if (/^users\/[^/]+\/projects$/.test(path.slice(API.length)) && path.startsWith(API)) return ok(state.project ? [project()] : [])
		if (path === API + 'projects/allowance') return ok({ organizationId: world.organizationId, organizationName: '', maxProjects: 5, projectsCount: state.project ? 5 : 4, sharedStoragePerProject: 10737418240 })
		if (path === API + 'users/search') return ok({ users: [{ id: 'demo-pieter', displayName: 'Pieter Jansen', subname: 'pieter@demo.example' }] })

		const match = path.match(/^\/apps\/projectcreatoraio\/api\/v1\/projects\/(\d+)(\/.*)?$/)
		if (match) {
			if (Number(match[1]) !== DEMO_ID || !state.project) return missing()
			return projectRead(match[2] || '', query)
		}
		if (/^\/apps\/deck\/stacks\/\d+$/.test(path)) return ok(boardOf(name(), world).stacks)
		if (/^\/apps\/deck\/boards\/\d+$/.test(path)) return ok(boardOf(name(), world).board)
		if (/^\/apps\/deck\/boards\/\d+\/permissions$/.test(path)) return ok(boardOf(name(), world).permissions)
		if (/^\/ocs\/v2\.php\/apps\/deck\/api\/v1\.0\/board\/\d+$/.test(path)) return ocs(boardOf(name(), world).board)
		if (/^\/ocs\/v2\.php\/apps\/deck\/api\/v1\.0\/stacks\/\d+$/.test(path)) return ocs(boardOf(name(), world).stacks)
		if (/^\/ocs\/v2\.php\/calendar\/proposal\/project\/\d+$/.test(path)) return ok(calendarOf(world))
		return missing()
	}

	function projectRead(sub, query) {
		const board = () => boardOf(name(), world)
		switch (sub) {
		case '': return ok(project())
		case '/members': return ok(board().members)
		case '/signing/requests': return ok({ requests: [signingOf(9131, world).request].filter(Boolean) })
		case '/deck-access-summary': return ok(board().access)
		case '/timeline': return ok(board().timeline)
		case '/timeline/summary': return ok(board().summary)
		case '/files': return ok({ files: filesOf(name(), world) })
		case '/ocr/document-types': return ok({ document_types: [] })
		case '/direct-chats': return ok([])
		case '/card-comments': return ok({ comments: [], total: 0, page: 1, limit: Number(query.limit) || 20 })
		case '/whiteboard': return ok({ fileId: 9102, name: name() + '.whiteboard', mimetype: 'application/vnd.excalidraw+json', size: 0, mtime: Math.floor(now / 1000), path: '/' + name() + ' - Shared Files/' + name() + '.whiteboard' })
		case '/whiteboard/activity': return ok({ events: [], hasMore: false })
		case '/notes/list': {
			const limit = Number(query.limit) > 0 ? Number(query.limit) : 20
			const page = Number(query.page) > 0 ? Number(query.page) : 1
			const all = query.visibility === 'private' ? [] : notesOf(world).filter(note => !query.noteType || note.noteType === query.noteType)
			return ok({ notes: all.slice((page - 1) * limit, page * limit), total: all.length, page, limit, private_available: true })
		}
		case '/milestones': {
			const events = milestonesOf(name(), world).filter(event => !query.topic || milestoneTopic(event) === query.topic)
			return ok({ events, hasMore: false, nextCursor: null })
		}
		case '/activity': {
			const events = activityOf(name(), world).filter(event => !query.source || event.source === query.source)
			const limit = Number(query.limit) > 0 ? Number(query.limit) : 50
			return ok({ events: events.slice(0, limit), hasMore: false, nextCursor: null })
		}
		}
		const fileMatch = sub.match(/^\/files\/(\d+)\/(ocr|signing)$/)
		if (fileMatch) return ok(fileMatch[2] === 'ocr' ? { processing: null, document_type: null } : signingOf(fileMatch[1], world))
		return missing()
	}

	function create(data) {
		const body = typeof data === 'string' ? safeJson(data) : (data || {})
		const type = [0, 1, 2, 3].includes(Number(body.type)) ? Number(body.type) : DEFAULTS.type
		state.project = {
			name: String(body.name || '').trim() || DEFAULTS.name,
			number: String(body.number || '').trim() || DEFAULTS.number,
			type,
		}
		return ok({ projectId: DEMO_ID, message: 'ok' })
	}

	return {
		state,
		/** Start with the project already made (the tour's second chapter on its own). */
		createDefault() { state.project = { ...DEFAULTS } },
		reset() { state.project = null },
		get project() { return state.project ? project() : null },
		/** One request: { method, url, params, data } → { status, data }. */
		respond({ method = 'get', url, params, data }) {
			const verb = String(method).toLowerCase()
			const path = pathOf(url)
			if (verb === 'get') return get(path, queryOf(url, params))
			if (verb === 'post' && path === API + 'projects') return create(data)
			return refuse()
		},
	}
}

function safeJson(text) {
	try { return JSON.parse(text) } catch { return {} }
}
