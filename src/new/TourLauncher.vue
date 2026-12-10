<template>
	<div class="pc-tour-launcher">
		<div v-if="welcome" class="pc-tour-launcher__backdrop">
			<section ref="welcome"
				class="pc-tour-launcher__card"
				role="dialog"
				aria-modal="true"
				aria-labelledby="pc-tour-welcome-title"
				tabindex="-1">
				<h2 id="pc-tour-welcome-title" class="pc-tour-launcher__title">
					{{ t('New to Projects?') }}
				</h2>
				<p class="pc-tour-launcher__text">
					{{ t('In about five minutes we show you how to:') }}
				</p>
				<ol class="pc-tour-launcher__list">
					<li>{{ t('create a new project') }} <span class="iz-pill">{{ t('for administrators') }}</span></li>
					<li>{{ t('find your way in the tabs of a project.') }}</li>
				</ol>
				<div class="pc-tour-launcher__actions">
					<button type="button" class="iz-btn iz-btn--primary" @click="open">
						{{ t('Start the tour') }}
					</button>
					<button type="button" class="iz-btn" @click="later">
						{{ t('Later') }}
					</button>
				</div>
				<p class="pc-tour-launcher__fine">
					{{ t('You practise with a made-up project: nothing is saved and nobody else sees it. You can always find the tour again in a project, under More.') }}
				</p>
			</section>
		</div>
		<iframe v-if="frame"
			class="pc-tour-launcher__frame"
			:src="practiceUrl"
			:title="t('Guided tour')" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

// The message the practice page sends when its Close is clicked.
export const CLOSE_MESSAGE = 'projectcreatoraio-tour-close'

/**
 * The guided tour from the real interface: a welcome card the first time a
 * person opens Projects (once per person), and the practice page in a frame
 * over everything, opened from that card or from the Guided tour button.
 */
export default {
	name: 'TourLauncher',
	emits: ['closed'],
	data() {
		return { welcome: false, frame: false, practiceUrl: generateUrl('/apps/projectcreatoraio/practice'), alive: true }
	},
	async mounted() {
		// Over the whole window, Nextcloud's header and side rail included.
		document.body.appendChild(this.$el)
		window.addEventListener('message', this.onMessage)
		try {
			const { data } = await axios.get(generateUrl('/apps/projectcreatoraio/api/v1/tour'))
			if (this.alive && data && data.seen === false && !this.frame) {
				this.welcome = true
				await this.$nextTick()
				this.$refs.welcome?.focus()
			}
		} catch { /* No welcome card; the tour stays under its button. */ }
	},
	beforeDestroy() {
		this.alive = false
		window.removeEventListener('message', this.onMessage)
		this.$el.remove()
	},
	methods: {
		markSeen() {
			axios.post(generateUrl('/apps/projectcreatoraio/api/v1/tour/seen'), {}).catch(() => { /* Asked again next visit. */ })
		},
		open() {
			if (this.welcome) this.markSeen()
			this.welcome = false
			this.frame = true
		},
		later() {
			this.welcome = false
			this.markSeen()
			this.$emit('closed')
		},
		onMessage(event) {
			if (event.origin !== window.location.origin || event.data?.type !== CLOSE_MESSAGE) return
			this.frame = false
			this.$emit('closed')
		},
	},
}
</script>

<style scoped>
.pc-tour-launcher__backdrop {
	position: fixed;
	inset: 0;
	z-index: 10000;
	display: grid;
	place-items: center;
	padding: 16px;
	background: rgba(23, 22, 42, .5);
}

.pc-tour-launcher__card {
	box-sizing: border-box;
	width: min(420px, 100%);
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 24px;
	border-radius: var(--iz-radius-lg, 14px);
	background: var(--iz-surface, #fff);
	color: var(--iz-text, #1e1b2e);
	box-shadow: var(--iz-shadow-modal, 0 20px 50px rgba(23, 22, 42, .3));
}

.pc-tour-launcher__title {
	margin: 0;
	font-size: var(--iz-fs-xl, 21px);
}

.pc-tour-launcher__text {
	margin: 0;
}

.pc-tour-launcher__list {
	margin: 0;
	padding-left: 20px;
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.pc-tour-launcher__actions {
	display: flex;
	gap: 8px;
}

.pc-tour-launcher__fine {
	margin: 0;
	font-size: var(--iz-fs-sm, 12.5px);
	line-height: 1.45;
	color: var(--iz-text-muted, #6b6477);
}

.pc-tour-launcher__frame {
	position: fixed;
	inset: 0;
	z-index: 10000;
	width: 100%;
	height: 100%;
	border: 0;
	background: var(--iz-surface, #fff);
}
</style>
