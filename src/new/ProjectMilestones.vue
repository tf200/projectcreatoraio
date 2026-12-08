<template>
	<section class="pc-milestones" :aria-label="t('Milestones')">
		<p class="pc-milestones__lede">
			{{ t('The major events of this project: progress on the process steps, planning, signatures and meetings.') }}
		</p>

		<div class="pc-milestones__filters" role="group" :aria-label="t('Filter milestones')">
			<button v-for="option in filters"
				:key="'topic-' + option.value"
				type="button"
				class="pc-milestones__chip"
				:class="{ 'pc-milestones__chip--active': topic === option.value }"
				:aria-pressed="String(topic === option.value)"
				@click="selectTopic(option.value)">
				<span v-if="option.value" class="pc-milestones__dot" :class="'pc-milestones__dot--' + option.value" />
				{{ option.label }}
			</button>
		</div>

		<div v-if="loading && !events.length" class="pc-milestones__state" role="status">
			<NcLoadingIcon :size="32" />
			<span>{{ t('Loading milestones…') }}</span>
		</div>
		<div v-else-if="error && !events.length" class="pc-milestones__state" role="alert">
			<span>{{ error }}</span>
			<NcButton type="secondary" @click="refresh">
				{{ t('Try again') }}
			</NcButton>
		</div>
		<div v-else-if="!events.length" class="pc-milestones__state">
			{{ topic ? t('No milestones of this kind yet.') : t('No milestones yet. They appear here as the project moves on.') }}
		</div>
		<template v-else>
			<section v-for="group in groups" :key="group.key" class="pc-milestones__month">
				<h3 class="pc-milestones__month-title">
					{{ group.label }}
				</h3>
				<ol class="pc-milestones__list">
					<li v-for="event in group.events"
						:key="event.id"
						class="pc-milestones__item"
						:class="['pc-milestones__item--' + milestoneTopic(event), { 'pc-milestones__item--reached': isReached(event) }]">
						<span class="pc-milestones__marker" aria-hidden="true" />
						<time class="pc-milestones__date" :datetime="event.occurredAt" :title="milestoneTime(event.occurredAt)">{{ milestoneDay(event.occurredAt) }}</time>
						<p class="pc-milestones__text">
							<strong>{{ milestoneActor(event) }}</strong>{{ ' ' }}<span>{{ describeMilestone(event) }}</span>
						</p>
						<span class="pc-milestones__pill" :class="'pc-milestones__pill--' + milestoneTopic(event)">{{ milestoneTopicLabel(milestoneTopic(event)) }}</span>
					</li>
				</ol>
			</section>

			<div class="pc-milestones__footer">
				<span v-if="error" role="alert">{{ error }}</span>
				<NcButton v-if="hasMore"
					type="secondary"
					:disabled="loading"
					@click="loadMore">
					{{ loading ? t('Loading…') : t('Load more') }}
				</NcButton>
			</div>
		</template>
	</section>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { api, errorMessage } from './api.js'
import { t } from './l10n.mjs'
import {
	describeMilestone,
	groupByMonth,
	isReached,
	milestoneActor,
	milestoneDay,
	milestoneFilters,
	milestoneTime,
	milestoneTopic,
	milestoneTopicLabel,
} from './milestones.js'

const PAGE = 30

// Communicatie's Mijlpalen tab: the project's major events, newest first.
export default {
	name: 'ProjectMilestones',
	components: { NcButton, NcLoadingIcon },
	props: {
		projectId: { type: Number, required: true },
	},
	data() {
		return { topic: '', events: [], hasMore: false, nextCursor: null, loading: false, error: '', request: 0 }
	},
	computed: {
		filters: milestoneFilters,
		groups() { return groupByMonth(this.events) },
	},
	watch: {
		projectId: { immediate: true, handler() { this.refresh() } },
	},
	methods: {
		t,
		describeMilestone,
		isReached,
		milestoneActor,
		milestoneDay,
		milestoneTime,
		milestoneTopic,
		milestoneTopicLabel,
		params(extra = {}) {
			return { limit: PAGE, ...(this.topic ? { topic: this.topic } : {}), ...extra }
		},
		// Also called by Communicatie's Refresh button.
		async refresh() {
			const request = ++this.request
			if (!this.projectId) {
				this.events = []
				return
			}
			this.loading = true
			this.error = ''
			try {
				const data = await api.milestones(this.projectId, this.params())
				if (request !== this.request) return
				if (!Array.isArray(data?.events)) throw new Error('Invalid milestones response')
				this.events = data.events
				this.hasMore = !!data.hasMore
				this.nextCursor = data.nextCursor || null
			} catch (e) {
				if (request !== this.request) return
				this.events = []
				this.hasMore = false
				this.error = errorMessage(e)
			} finally {
				if (request === this.request) this.loading = false
			}
		},
		async loadMore() {
			if (this.loading || !this.hasMore || !this.nextCursor) return
			const request = this.request
			this.loading = true
			this.error = ''
			try {
				const data = await api.milestones(this.projectId, this.params({ cursor: this.nextCursor }))
				if (request !== this.request) return
				if (!Array.isArray(data?.events)) throw new Error('Invalid milestones response')
				this.events = [...this.events, ...data.events]
				this.hasMore = !!data.hasMore
				this.nextCursor = data.nextCursor || null
			} catch (e) {
				if (request === this.request) this.error = t('More milestones could not be loaded. Try again.')
			} finally {
				if (request === this.request) this.loading = false
			}
		},
		selectTopic(value) {
			if (this.topic === value) return
			this.topic = value
			this.refresh()
		},
	},
}
</script>

<style scoped>
.pc-milestones {
	--pc-ms-progress: var(--color-success, #2d7b41);
	--pc-ms-planning: var(--color-warning-text, #8a5a00);
	--pc-ms-documents: var(--color-primary-element, #0082c9);
	--pc-ms-meetings: var(--color-info, #6b4ea0);
	padding: 0 4px 16px;
}
.pc-milestones__lede { margin: 0 0 12px; color: var(--color-text-maxcontrast); }
.pc-milestones__filters { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 16px; }
.pc-milestones__chip {
	display: inline-flex; align-items: center; gap: 6px;
	min-height: 34px; padding: 4px 12px; margin: 0;
	border: 1px solid var(--color-border-dark); border-radius: var(--border-radius-pill, 999px);
	background: var(--color-main-background); color: var(--color-main-text); cursor: pointer;
}
.pc-milestones__chip:hover { background: var(--color-background-hover); }
.pc-milestones__chip--active { border-color: var(--color-primary-element); background: var(--color-primary-element-light); color: var(--color-primary-element-light-text, var(--color-main-text)); font-weight: 600; }
.pc-milestones__dot { width: 8px; height: 8px; border-radius: 50%; background: currentColor; }
.pc-milestones__dot--progress { color: var(--pc-ms-progress); }
.pc-milestones__dot--planning { color: var(--pc-ms-planning); }
.pc-milestones__dot--documents { color: var(--pc-ms-documents); }
.pc-milestones__dot--meetings { color: var(--pc-ms-meetings); }
.pc-milestones__state { display: flex; flex-direction: column; align-items: center; gap: 12px; padding: 48px 16px; color: var(--color-text-maxcontrast); text-align: center; }
.pc-milestones__month + .pc-milestones__month { margin-top: 20px; }
.pc-milestones__month-title { margin: 0 0 8px; font-size: 1em; font-weight: 600; color: var(--color-text-maxcontrast); }
.pc-milestones__list { position: relative; margin: 0; padding: 0; list-style: none; }
/* The line the markers sit on. */
.pc-milestones__list::before { content: ''; position: absolute; left: 7px; top: 8px; bottom: 8px; width: 2px; background: var(--color-border); }
.pc-milestones__item { position: relative; display: grid; grid-template-columns: 16px 64px minmax(0, 1fr) auto; align-items: baseline; gap: 4px 12px; padding: 8px 0; }
.pc-milestones__marker { position: relative; top: 2px; width: 12px; height: 12px; margin-left: 2px; border: 2px solid var(--pc-ms-color); border-radius: 50%; background: var(--color-main-background); }
.pc-milestones__item--reached .pc-milestones__marker { background: var(--pc-ms-color); }
.pc-milestones__item--progress { --pc-ms-color: var(--pc-ms-progress); }
.pc-milestones__item--planning { --pc-ms-color: var(--pc-ms-planning); }
.pc-milestones__item--documents { --pc-ms-color: var(--pc-ms-documents); }
.pc-milestones__item--meetings { --pc-ms-color: var(--pc-ms-meetings); }
.pc-milestones__date { color: var(--color-text-maxcontrast); font-variant-numeric: tabular-nums; white-space: nowrap; }
.pc-milestones__text { margin: 0; overflow-wrap: anywhere; }
.pc-milestones__pill { padding: 2px 8px; border-radius: var(--border-radius-pill, 999px); font-size: .85em; white-space: nowrap; color: var(--pc-ms-color); background: var(--color-background-dark); }
.pc-milestones__pill--progress { --pc-ms-color: var(--pc-ms-progress); }
.pc-milestones__pill--planning { --pc-ms-color: var(--pc-ms-planning); }
.pc-milestones__pill--documents { --pc-ms-color: var(--pc-ms-documents); }
.pc-milestones__pill--meetings { --pc-ms-color: var(--pc-ms-meetings); }
.pc-milestones__footer { display: flex; align-items: center; justify-content: center; gap: 12px; margin-top: 16px; }
@media (max-width: 600px) {
	.pc-milestones__item { grid-template-columns: 16px minmax(0, 1fr); }
	.pc-milestones__marker { grid-row: span 3; }
	.pc-milestones__date { grid-column: 2; }
	.pc-milestones__text { grid-column: 2; }
	.pc-milestones__pill { grid-column: 2; justify-self: start; }
}
</style>
