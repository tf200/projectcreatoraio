<template>
	<div class="pc-practice">
		<div class="pc-practice__band">
			<strong>{{ t('Practice project') }}</strong>
			<span class="pc-practice__band-note">· {{ t('not saved, only you can see it') }}</span>
			<span class="pc-practice__spacer" />
			<button type="button" class="pc-practice__band-btn" @click="openStart">
				{{ t('Guided tour') }}
			</button>
			<button type="button" class="pc-practice__band-btn pc-practice__band-btn--close" @click="close">
				{{ t('Close') }}
			</button>
		</div>

		<NewApp v-if="appKey"
			:key="appKey"
			ref="app"
			@tour="openStart" />

		<div v-if="startOpen" class="pc-practice__backdrop">
			<section ref="start"
				class="pc-practice__card"
				role="dialog"
				aria-modal="true"
				aria-labelledby="pc-practice-start-title"
				tabindex="-1">
				<h2 id="pc-practice-start-title" class="pc-practice__title">
					{{ t('Guided tour') }}
				</h2>
				<p class="pc-practice__intro">
					{{ t('Practise here with a made-up project. Nothing is saved and nobody else sees it. Choose what you want to learn.') }}
				</p>
				<button type="button" class="pc-practice__choice pc-practice__choice--all" @click="begin([1, 2])">
					<span>{{ t('Everything') }}</span><small>{{ t('about 5 minutes') }}</small>
				</button>
				<button type="button" class="pc-practice__choice" @click="begin([1])">
					<span class="pc-practice__num" aria-hidden="true">1</span>
					<span class="pc-practice__choice-label">{{ t('Create a project') }}</span>
					<span class="iz-pill pc-practice__admin">{{ t('For administrators') }}</span>
				</button>
				<button type="button" class="pc-practice__choice" @click="begin([2])">
					<span class="pc-practice__num" aria-hidden="true">2</span>
					<span class="pc-practice__choice-label">{{ t('Tour of the project') }}</span>
				</button>
				<button type="button" class="pc-practice__choice" @click="explore">
					<span>{{ t('Look around yourself') }}</span><small>{{ t('without the tour') }}</small>
				</button>
			</section>
		</div>

		<TourGuide v-if="steps"
			:key="tourKey"
			:steps="steps"
			:ctx="ctx"
			@again="openStart"
			@close="close" />

		<p class="pc-practice__toast"
			:class="{ 'pc-practice__toast--shown': toast }"
			role="status"
			aria-live="polite">
			{{ toast }}
		</p>
	</div>
</template>

<script>
import { generateUrl } from '@nextcloud/router'
import NewApp from '../NewApp.vue'
import TourGuide from './TourGuide.vue'
import { installPractice } from './install.js'
import { stepsFor } from './steps.js'
import { DEMO_ID, DEFAULTS } from './demo.js'
import { interfaceUrl } from '../navigation.js'

export const CLOSE_MESSAGE = 'projectcreatoraio-tour-close'

export default {
	name: 'PracticeApp',
	components: { NewApp, TourGuide },
	props: {
		// From createMockServer: the practice project's data.
		server: { type: Object, required: true },
	},
	data() {
		return { appKey: 1, startOpen: true, steps: null, tourKey: 0, toast: '', toastTimer: null, base: generateUrl('/apps/projectcreatoraio') }
	},
	computed: {
		ctx() {
			return {
				openProject: tab => this.openProject(tab),
				currentTab: () => (this.$refs.app?.route?.projectId ? this.$refs.app.route.tab : null),
				fillExample: () => this.fillExample(),
			}
		},
	},
	created() {
		installPractice(this.server, message => this.notify(message))
	},
	mounted() {
		this.focusStart()
	},
	beforeDestroy() {
		clearTimeout(this.toastTimer)
	},
	methods: {
		notify(message) {
			this.toast = message
			clearTimeout(this.toastTimer)
			this.toastTimer = setTimeout(() => { this.toast = '' }, 4000)
		},
		async focusStart() {
			await this.$nextTick()
			this.$refs.start?.focus()
		},
		openStart() {
			this.steps = null
			this.startOpen = true
			this.focusStart()
		},
		// A fresh practice page: no project (to create one), or the demo project.
		async restart(withProject) {
			if (withProject) this.server.createDefault()
			else this.server.reset()
			history.replaceState(null, '', interfaceUrl(this.base, withProject ? { projectId: DEMO_ID, tab: 'overview' } : {}, true))
			// The old pages go first: a new one would empty the old one's
			// keyboard skip links (NcContent), and the old one then fails to close.
			const next = this.appKey + 1
			this.appKey = 0
			await this.$nextTick()
			this.appKey = next
			await this.$nextTick()
		},
		async begin(chapters) {
			this.startOpen = false
			await this.restart(!chapters.includes(1))
			this.steps = stepsFor(chapters)
			this.tourKey++
		},
		async explore() {
			this.startOpen = false
			this.steps = null
			await this.restart(false)
		},
		async openProject(tab) {
			const app = this.$refs.app
			if (!app) return
			if (app.route?.projectId !== DEMO_ID || app.route?.tab !== tab || app.route?.create) await app.navigate(DEMO_ID, tab)
		},
		// Types into the create form as a person would, so the form sees it.
		fillExample() {
			const inputs = Array.from(document.querySelectorAll('.pc-create__row--name input'))
			const values = [DEFAULTS.name, DEFAULTS.number]
			inputs.slice(0, 2).forEach((input, index) => {
				if (String(input.value || '').trim()) return
				input.value = values[index]
				input.dispatchEvent(new Event('input', { bubbles: true }))
			})
		},
		close() {
			if (window.parent && window.parent !== window) {
				window.parent.postMessage({ type: CLOSE_MESSAGE }, window.location.origin)
			} else {
				window.location.assign(this.base + '/')
			}
		},
	},
}
</script>

<style>
/* The project pages fill the window below the band: no Nextcloud header or
   side rail on this page. */
body.pc-practice-body #content,
body.pc-practice-body #content-vue {
	position: fixed !important;
	inset: 44px 0 0 0 !important;
	width: auto !important;
	height: auto !important;
	margin: 0 !important;
	border-radius: 0 !important;
}

body.pc-practice-body {
	font-family: var(--font-face, 'Inter', system-ui, -apple-system, sans-serif);
	background: var(--color-main-background, #fff);
}
</style>

<style scoped>
.pc-practice__band {
	position: fixed;
	inset: 0 0 auto 0;
	z-index: 10020;
	box-sizing: border-box;
	display: flex;
	align-items: center;
	gap: 10px;
	height: 44px;
	padding: 0 20px;
	background: #2b2540;
	color: #fff;
}

.pc-practice__band-note {
	opacity: .8;
}

@media (max-width: 600px) {
	.pc-practice__band {
		padding: 0 12px;
		gap: 8px;
	}

	.pc-practice__band-note {
		display: none;
	}
}

.pc-practice__spacer {
	flex: 1;
}

.pc-practice__band-btn {
	min-height: 32px;
	padding: 0 14px;
	border: 1px solid rgba(255, 255, 255, .4);
	border-radius: var(--iz-radius-sm, 8px);
	background: transparent;
	color: #fff;
	font-weight: 500;
	cursor: pointer;
}

.pc-practice__band-btn--close {
	background: #fff;
	border-color: #fff;
	color: #2b2540;
}

.pc-practice__backdrop {
	position: fixed;
	inset: 0;
	z-index: 10015;
	display: grid;
	place-items: center;
	padding: 16px;
	background: rgba(23, 22, 42, .5);
}

.pc-practice__card {
	box-sizing: border-box;
	width: min(460px, 100%);
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding: 24px;
	border-radius: var(--iz-radius-lg, 14px);
	background: var(--iz-surface, #fff);
	color: var(--iz-text, #1e1b2e);
	box-shadow: var(--iz-shadow-modal, 0 20px 50px rgba(23, 22, 42, .3));
}

.pc-practice__title {
	margin: 0;
	font-size: var(--iz-fs-xl, 21px);
}

.pc-practice__intro {
	margin: 0 0 4px;
	line-height: 1.5;
}

.pc-practice__choice {
	display: flex;
	align-items: center;
	gap: 10px;
	min-height: 48px;
	padding: 0 16px;
	border: 1px solid var(--iz-border, #e3dbe2);
	border-radius: var(--iz-radius, 10px);
	background: var(--iz-surface, #fff);
	color: inherit;
	font-weight: 500;
	text-align: left;
	cursor: pointer;
}

.pc-practice__choice:hover,
.pc-practice__choice:focus-visible {
	border-color: var(--iz-accent, #bb4cb5);
}

.pc-practice__choice small {
	margin-left: auto;
	font-weight: 400;
	color: var(--iz-text-muted, #6b6477);
}

.pc-practice__choice--all {
	background: var(--iz-accent, #bb4cb5);
	border-color: var(--iz-accent, #bb4cb5);
	color: #fff;
}

.pc-practice__choice--all small {
	color: rgba(255, 255, 255, .9);
}

.pc-practice__choice-label {
	flex: 1;
}

.pc-practice__num {
	display: inline-grid;
	place-items: center;
	width: 24px;
	height: 24px;
	border-radius: 50%;
	background: var(--iz-accent-bg, #f6e9f5);
	color: var(--iz-accent-bg-text, #6d2569);
	font-size: 12px;
}

.pc-practice__toast {
	position: fixed;
	left: 50%;
	bottom: 24px;
	z-index: 10030;
	max-width: min(520px, calc(100vw - 32px));
	margin: 0;
	padding: 10px 16px;
	border-radius: var(--iz-radius, 10px);
	background: #2b2540;
	color: #fff;
	transform: translateX(-50%);
	opacity: 0;
	pointer-events: none;
	transition: opacity .2s ease;
}

.pc-practice__toast--shown {
	opacity: 1;
}
</style>
