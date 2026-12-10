<template>
	<section class="pc-view iz-app pc-practice-board" :aria-label="t('Whiteboard')">
		<header class="pc-view__head">
			<div class="pc-view__heading">
				<h2 class="pc-view__title">
					{{ t('Whiteboard') }}
				</h2>
				<p class="pc-view__lede">
					{{ t('Practice board: drawing and measuring work, nothing is saved.') }}
				</p>
			</div>
			<div class="pc-view__head-actions">
				<button type="button"
					class="iz-btn"
					:disabled="!ready"
					@click="running ? stopTour() : startTour()">
					<HelpCircleOutline :size="18" />
					{{ running ? t('Stop the whiteboard tour') : t('Whiteboard tour') }}
				</button>
			</div>
		</header>
		<div class="iz-panel pc-practice-board__panel">
			<iframe ref="frame"
				class="pc-practice-board__frame"
				:src="src"
				:title="t('Practice board')" />
		</div>
	</section>
</template>

<script>
// The whiteboard tab in the practice project: the Whiteboard app's practice
// board, the real board on a sample drawing where nothing is saved. Its own
// guided tour runs inside it, started here or from the project tour.
import HelpCircleOutline from 'vue-material-design-icons/HelpCircleOutline.vue'
import { BOARD_MESSAGE, BOARD_START_EVENT, announceBoardTour, boardMessage, boardUrl } from './board.js'

export default {
	name: 'PracticeWhiteboard',
	components: { HelpCircleOutline },
	inheritAttrs: false,
	data() {
		return { src: boardUrl(), ready: false, running: false, startWhenReady: false }
	},
	mounted() {
		window.addEventListener('message', this.onMessage)
		window.addEventListener(BOARD_START_EVENT, this.startTour)
	},
	beforeDestroy() {
		window.removeEventListener('message', this.onMessage)
		window.removeEventListener(BOARD_START_EVENT, this.startTour)
		// Another tab: the board and its tour are gone.
		if (this.running) announceBoardTour(false)
	},
	methods: {
		post(message) {
			this.$refs.frame?.contentWindow?.postMessage(message, window.location.origin)
		},
		onMessage(event) {
			const message = boardMessage(event, this.$refs.frame)
			if (!message) return
			if (message.type === BOARD_MESSAGE.ready) {
				this.ready = true
				if (this.startWhenReady) this.startTour()
			} else if (message.type === BOARD_MESSAGE.tour) {
				this.running = !!message.running
				announceBoardTour(this.running)
			}
		},
		startTour() {
			if (!this.ready) {
				this.startWhenReady = true
				return
			}
			this.startWhenReady = false
			this.post({ type: BOARD_MESSAGE.start, chapter: 'all' })
			this.$refs.frame?.focus()
		},
		stopTour() {
			this.post({ type: BOARD_MESSAGE.stop })
		},
	},
}
</script>

<style scoped>
.pc-practice-board__panel {
	padding: 0;
	overflow: hidden;
}

/* As tall as a real project's board. */
.pc-practice-board__frame {
	display: block;
	width: 100%;
	height: 560px;
	max-height: 72vh;
	min-height: 420px;
	border: 0;
}
</style>
