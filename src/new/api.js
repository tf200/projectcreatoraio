import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { t } from './l10n.mjs'

// Keep errors visible in the new UI without changing legacy service semantics.
async function get(path, params) {
	const response = await axios.get(generateUrl('/apps/projectcreatoraio/api/v1/' + path), params ? { params } : undefined)
	return response.data
}
async function send(method, path, data) {
	const response = await axios[method](generateUrl('/apps/projectcreatoraio/api/v1/' + path), data)
	return response.data
}
export const api = {
	context: () => get('projects/context'),
	list: () => get('projects/list'),
	myProjects: userId => get(`users/${encodeURIComponent(userId)}/projects`),
	project: id => get(`projects/${id}`),
	whiteboardActivity: (id, limit, offset) => get(`projects/${id}/whiteboard/activity?limit=${limit}&offset=${offset}`),
	activity: (id, params) => get(`projects/${id}/activity`, params),
	milestones: (id, params) => get(`projects/${id}/milestones`, params),
	members: id => get(`projects/${id}/members`),
	addMember: (id, userId, drascivsRoles, functionalRoleKeys) => send('post', `projects/${id}/members`, { userId, drascivsRoles, functionalRoleKeys }),
	updateMemberRoles: (id, userId, drascivsRoles, functionalRoleKeys) => send('put', `projects/${id}/members/${encodeURIComponent(userId)}/role`, { drascivsRoles, functionalRoleKeys }),
	removeMember: (id, userId) => send('delete', `projects/${id}/members/${encodeURIComponent(userId)}`),
	// This project's private chat with one member in Talk; made the first time.
	directChat: (id, userId) => send('post', `projects/${id}/direct-chats/${encodeURIComponent(userId)}`, {}),
	// External collaborators: invite, send the link again, move the end date, revoke.
	inviteExternal: (id, payload) => send('post', `projects/${id}/externals`, payload),
	resendExternal: (id, userId) => send('post', `projects/${id}/externals/${encodeURIComponent(userId)}/resend`, {}),
	changeExternalEndDate: (id, userId, expiresAt) => send('put', `projects/${id}/externals/${encodeURIComponent(userId)}`, { expiresAt }),
	revokeExternal: (id, userId) => send('delete', `projects/${id}/externals/${encodeURIComponent(userId)}`),
	// The handover step: what it starts from, and applying it.
	handoverPreview: id => get(`projects/${id}/handover`),
	handover: (id, payload) => send('post', `projects/${id}/handover`, payload),
	searchUsers: (search, organizationId) => get('users/search', organizationId ? { search, organizationId } : { search }),
	// The plan limit a new project counts against, and the create request itself.
	allowance: organizationId => get('projects/allowance', organizationId ? { organizationId } : undefined),
	createProject: payload => send('post', 'projects', payload),
	// The header's More menu: edit, export and delete, as the current interface does them.
	updateProject: (id, payload) => send('put', `projects/${id}`, payload),
	requestExport: id => send('post', `projects/${id}/download`, {}),
	deleteProject: async id => (await axios.delete(generateUrl(`/apps/projectcreatoraio/api/v1/projects/${id}`))).data,
	// How many of the board's cards each member may view, move, verify and sign.
	boardAccess: id => get(`projects/${id}/deck-access-summary`),
	// Deck's own read of a board's columns with their cards (labels, dates, dependencies).
	deckStacks: async boardId => (await axios.get(generateUrl(`/apps/deck/stacks/${boardId}`))).data,
}
// A mutation's own message (a role rule, a membership limit) beats a generic one.
export function actionMessage(error, fallback) {
	const message = error?.response?.data?.message
	return typeof message === 'string' && message.trim() ? message : fallback
}
export function errorMessage(error) {
	if (error?.response?.status === 403) return t('You do not have access to this data.')
	if (error?.response?.status === 404) return t('This project is unavailable or you do not have access.')
	return t('The data could not be loaded. Please try again.')
}
