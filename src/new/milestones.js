// The milestones on Communicatie's Mijlpalen tab: the project's major events
// (ProjectActivityService::isMajor on the server), grouped by month, each in
// one of four topics with its own filter. The sentences are the Activity
// tab's (activity-text.js), plus the project's own steps, which that tab
// leaves to its older component.
import { t, locale } from './l10n.mjs'
import { describeActivity } from './activity-text.js'

// Mirrors ProjectMilestoneService::TOPICS.
export const MILESTONE_TOPICS = {
	progress: ['deck_step_completed', 'deck_step_reopened', 'deck_cards_completed'],
	planning: ['project_created', 'project_handed_over', 'project_archived', 'project_restored', 'planning_updated'],
	documents: ['signing_requested', 'signing_completed', 'signing_finished', 'signing_cancelled'],
	meetings: ['meeting_created', 'meeting_updated', 'meeting_deleted', 'proposal_confirmed', 'talk_call_held'],
}

const TOPIC_LABELS = {
	progress: () => t('Progress'),
	planning: () => t('Planning'),
	documents: () => t('Documents'),
	meetings: () => t('Meetings'),
}

export function milestoneTopic(event) {
	const type = String(event?.eventType || '')
	return Object.keys(MILESTONE_TOPICS).find(topic => MILESTONE_TOPICS[topic].includes(type)) || 'planning'
}

export function milestoneTopicLabel(topic) {
	return (TOPIC_LABELS[topic] || TOPIC_LABELS.planning)()
}

export function milestoneFilters() {
	return [{ value: '', label: t('All') }, ...Object.keys(MILESTONE_TOPICS).map(value => ({ value, label: milestoneTopicLabel(value) }))]
}

// A step reached (done, signed, handed over) rather than a change of plan.
const REACHED = ['deck_step_completed', 'deck_cards_completed', 'signing_finished', 'project_handed_over', 'project_created']
export function isReached(event) {
	return REACHED.includes(String(event?.eventType || ''))
}

const PROJECT_STEPS = {
	project_created: () => t('created the project'),
	project_archived: () => t('archived the project'),
	project_restored: () => t('restored the project'),
}

export function describeMilestone(event) {
	const own = PROJECT_STEPS[String(event?.eventType || '')]
	return own ? own() : (describeActivity(event) ?? t('updated the project'))
}

// Who did it; progress recorded by a background job has no one.
export function milestoneActor(event) {
	return String(event?.actorDisplayName || event?.actorUid || '').trim() || t('Someone')
}

// Newest first, one group per calendar month ("December 2026").
export function groupByMonth(events) {
	const groups = []
	for (const event of events || []) {
		const date = new Date(event?.occurredAt)
		const key = Number.isNaN(date.getTime()) ? '' : `${date.getFullYear()}-${date.getMonth()}`
		let group = groups[groups.length - 1]
		if (!group || group.key !== key) {
			const label = key ? date.toLocaleDateString(locale(), { month: 'long', year: 'numeric' }) : t('Unknown date')
			group = { key, label: label.charAt(0).toLocaleUpperCase(locale()) + label.slice(1), events: [] }
			groups.push(group)
		}
		group.events.push(event)
	}
	return groups
}

export function milestoneDay(value) {
	const date = new Date(value)
	return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString(locale(), { day: 'numeric', month: 'short' })
}

export function milestoneTime(value) {
	const date = new Date(value)
	return Number.isNaN(date.getTime()) ? '' : date.toLocaleString(locale(), { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}
