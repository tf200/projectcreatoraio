<template>
	<div class="pc-attention-menu">
		<header class="pc-attention-menu__head">
			<h2 class="pc-attention-menu__title">
				{{ t('Attention points') }}
			</h2>
			<p v-if="state.levels.urgent || state.levels.attention" class="pc-attention-menu__tally">
				<span v-if="state.levels.urgent" class="pc-attention-menu__tally-item pc-attention-menu__tally-item--urgent">{{ n('%n urgent', '%n urgent', state.levels.urgent) }}</span>
				<span v-if="state.levels.attention" class="pc-attention-menu__tally-item pc-attention-menu__tally-item--attention">{{ n('%n needs attention', '%n need attention', state.levels.attention) }}</span>
			</p>
		</header>

		<p v-if="state.loading && !counted.length" class="pc-attention-menu__status" role="status">
			{{ t('Checking the project…') }}
		</p>

		<div v-else-if="!counted.length" class="pc-attention-menu__clear">
			<CheckCircleOutline :size="22" class="pc-attention-menu__clear-icon" />
			<div>
				<p class="pc-attention-menu__clear-title">
					{{ state.unchecked.length ? t('Nothing found in what could be checked') : t('Nothing needs attention right now') }}
				</p>
				<p class="pc-attention-menu__clear-text">
					{{ t('The planning, tasks, team and documents are checked each time the project opens.') }}
				</p>
			</div>
		</div>

		<ol v-if="counted.length" class="pc-attention-menu__list">
			<li v-for="item in counted"
				:key="item.id"
				class="pc-attention-item"
				:class="'pc-attention-item--' + item.level">
				<span class="pc-attention-item__icon" :title="levelLabel(item.level)">
					<AlertOctagonOutline v-if="item.level === 'urgent'" :size="18" />
					<AlertOutline v-else :size="18" />
				</span>
				<div class="pc-attention-item__body">
					<p class="pc-attention-item__title">
						<span class="pc-visually-hidden">{{ levelLabel(item.level) }}: </span>{{ item.title }}
					</p>
					<p v-if="item.detail" class="pc-attention-item__detail">
						{{ item.detail }}
					</p>
					<ul v-if="item.list && item.list.length" class="pc-attention-item__things">
						<li v-for="(thing, index) in shown(item)" :key="index">
							{{ thing }}
						</li>
						<li v-if="item.list.length > LIST_LIMIT" class="pc-attention-item__more">
							{{ n('and %n more', 'and %n more', item.list.length - LIST_LIMIT) }}
						</li>
					</ul>
					<button type="button" class="pc-attention-item__go" @click="$emit('go', item.action)">
						{{ actionLabel(item.action) }}<ArrowRight :size="16" />
					</button>
				</div>
			</li>
		</ol>

		<section v-if="tips.length" class="pc-attention-menu__tips" :aria-label="t('Tips')">
			<p class="pc-attention-menu__tips-label">
				{{ t('Tips · not counted') }}
			</p>
			<ol class="pc-attention-menu__list">
				<li v-for="item in tips" :key="item.id" class="pc-attention-item pc-attention-item--tip">
					<span class="pc-attention-item__icon">
						<LightbulbOutline :size="18" />
					</span>
					<div class="pc-attention-item__body">
						<p class="pc-attention-item__title">
							{{ item.title }}
						</p>
						<p v-if="item.list && item.list.length" class="pc-attention-item__detail">
							{{ item.list.join(', ') }}
						</p>
						<button type="button" class="pc-attention-item__go" @click="$emit('go', item.action)">
							{{ actionLabel(item.action) }}<ArrowRight :size="16" />
						</button>
					</div>
				</li>
			</ol>
		</section>

		<p v-if="state.unchecked.length" class="pc-attention-menu__unchecked">
			<InformationOutline :size="16" />{{ t('Could not be checked: {sections}', { sections: state.unchecked.join(', ') }) }}
		</p>
	</div>
</template>

<script>
// The list behind the header's attention badge (attention.js works out the
// points). Urgent points first, then the ones to look at; tips sit apart and
// never count. Every point leads to where it is fixed.
import { t, n } from './l10n.mjs'
import AlertOctagonOutline from 'vue-material-design-icons/AlertOctagonOutline.vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import ArrowRight from 'vue-material-design-icons/ArrowRight.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'
import LightbulbOutline from 'vue-material-design-icons/LightbulbOutline.vue'

const SECTIONS = { planning: () => t('Planning'), tasks: () => t('Tasks'), notes: () => t('Notes'), members: () => t('Members'), documents: () => t('Documents') }

export default {
	name: 'AttentionMenu',
	components: { AlertOctagonOutline, AlertOutline, ArrowRight, CheckCircleOutline, InformationOutline, LightbulbOutline },
	props: {
		state: { type: Object, required: true },
	},
	emits: ['go'],
	data: () => ({ LIST_LIMIT: 3 }),
	computed: {
		counted() { return this.state.items.filter(item => item.level !== 'tip') },
		tips() { return this.state.items.filter(item => item.level === 'tip') },
	},
	methods: {
		t,
		n,
		shown(item) { return item.list.slice(0, this.LIST_LIMIT) },
		levelLabel(level) { return level === 'urgent' ? t('Urgent') : level === 'attention' ? t('Needs attention') : t('Tip') },
		actionLabel(action) {
			if (action?.open === 'details') return t('Edit details')
			const section = SECTIONS[action?.tab]
			return section ? t('Open {section}', { section: section() }) : t('Open')
		},
	},
}
</script>

<style scoped>
.pc-attention-menu { display: flex; flex-direction: column; color: var(--iz-text); font-size: var(--iz-fs-md); }
.pc-attention-menu__head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 12px; padding: 10px 12px 12px; border-bottom: 1px solid var(--iz-border); }
.pc-new .pc-attention-menu__title { margin: 0; font-size: var(--iz-fs-lg); font-weight: 650; line-height: 1.3; }
.pc-attention-menu__tally { display: flex; flex-wrap: wrap; gap: 6px; margin: 0; }
.pc-attention-menu__tally-item { padding: 2px 8px; border-radius: var(--iz-radius-pill); font-size: var(--iz-fs-xs); font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
.pc-attention-menu__tally-item--urgent { background: var(--iz-danger-bg); color: var(--iz-danger-text); }
.pc-attention-menu__tally-item--attention { background: var(--iz-warning-bg); color: var(--iz-warning-text); }
.pc-attention-menu__status { margin: 0; padding: 22px 12px; color: var(--iz-text-secondary); text-align: center; }

.pc-attention-menu__clear { display: flex; gap: 12px; align-items: flex-start; padding: 18px 12px 16px; }
.pc-attention-menu__clear-icon { display: inline-flex; color: var(--iz-success-text); flex-shrink: 0; }
.pc-attention-menu__clear-title { margin: 0 0 3px; font-weight: 600; }
.pc-attention-menu__clear-text { margin: 0; font-size: var(--iz-fs-sm); color: var(--iz-text-secondary); line-height: 1.5; }

.pc-attention-menu__list { list-style: none; margin: 0; padding: 4px 0; }
.pc-attention-item { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 4px 12px; align-items: start; padding: 11px 12px; border-radius: var(--iz-radius); }
.pc-attention-item + .pc-attention-item { border-top: 1px solid var(--iz-border); border-radius: 0; }
.pc-attention-item__icon { display: inline-flex; align-items: center; justify-content: center; width: 30px; height: 30px; border-radius: var(--iz-radius); }
.pc-attention-item--urgent .pc-attention-item__icon { background: var(--iz-danger-bg); color: var(--iz-danger-text); }
.pc-attention-item--attention .pc-attention-item__icon { background: var(--iz-warning-bg); color: var(--iz-warning-text); }
.pc-attention-item--tip .pc-attention-item__icon { background: var(--iz-surface-inset); color: var(--iz-text-secondary); }
.pc-attention-item__body { min-width: 0; padding-top: 5px; }
.pc-attention-item__title { margin: 0; font-weight: 600; line-height: 1.4; overflow-wrap: anywhere; }
.pc-attention-item--tip .pc-attention-item__title { font-weight: 500; }
.pc-attention-item__detail { margin: 3px 0 0; font-size: var(--iz-fs-sm); color: var(--iz-text-secondary); line-height: 1.45; overflow-wrap: anywhere; }
.pc-attention-item__things { margin: 6px 0 0; padding: 0; list-style: none; font-size: var(--iz-fs-sm); color: var(--iz-text-secondary); line-height: 1.5; }
.pc-attention-item__things > li { position: relative; padding-inline-start: 12px; overflow-wrap: anywhere; }
.pc-attention-item__things > li::before { content: ''; position: absolute; inset-inline-start: 2px; top: 0.62em; width: 4px; height: 4px; border-radius: 50%; background: currentColor; opacity: 0.6; }
.pc-attention-item__things > .pc-attention-item__more { color: var(--iz-text-muted); }
.pc-attention-item__things > .pc-attention-item__more::before { content: none; }
.pc-attention-item__go { display: inline-flex; align-items: center; gap: 4px; min-height: 30px; margin: 4px 0 -4px -8px; padding: 4px 8px; border: 0; border-radius: var(--iz-radius); background: transparent; color: var(--iz-accent); font: inherit; font-size: var(--iz-fs-sm); font-weight: 600; white-space: nowrap; cursor: pointer; transition: background var(--iz-transition); }
.pc-attention-item__go:hover { background: var(--iz-accent-bg); color: var(--iz-accent-bg-text); }
.pc-attention-item__go:focus-visible { outline: 2px solid var(--iz-accent); outline-offset: 1px; }
.pc-attention-item__go > .material-design-icon { transition: transform var(--iz-transition); }
.pc-attention-item__go:hover > .material-design-icon { transform: translateX(2px); }

.pc-attention-menu__tips { margin: 4px 0 0; padding-top: 6px; border-top: 1px solid var(--iz-border); background: var(--iz-surface-subtle); border-radius: 0 0 var(--iz-radius) var(--iz-radius); }
.pc-attention-menu__tips-label { margin: 0; padding: 6px 12px 0; font-size: var(--iz-fs-xs); font-weight: 600; color: var(--iz-text-secondary); }
.pc-attention-menu__tips .pc-attention-item + .pc-attention-item { border-top-color: transparent; }
.pc-attention-menu__unchecked { display: flex; align-items: center; gap: 6px; margin: 0; padding: 10px 12px; border-top: 1px solid var(--iz-border); font-size: var(--iz-fs-sm); color: var(--iz-text-secondary); }
.pc-visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

@media (prefers-reduced-motion: reduce) {
	.pc-attention-item__go > .material-design-icon { transition: none; }
}
</style>
