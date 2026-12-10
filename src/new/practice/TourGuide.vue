<template>
	<div class="pc-tour">
		<!-- The shade takes every click outside the highlighted part; the part
			itself stays usable. -->
		<svg class="pc-tour__shade"
			:width="viewport.width"
			:height="viewport.height"
			aria-hidden="true">
			<path :d="shadePath" fill-rule="evenodd" />
		</svg>
		<div v-if="hole" class="pc-tour__ring" :style="boxStyle(hole)" />
		<div v-if="ring" class="pc-tour__ring" :style="boxStyle(ring)" />
		<section v-show="!boardTour"
			ref="pop"
			class="pc-tour__pop"
			:class="{ 'pc-tour__pop--final': step.final }"
			:style="popStyle"
			role="dialog"
			aria-modal="false"
			aria-labelledby="pc-tour-title"
			aria-live="polite">
			<span class="pc-tour__chapter">{{ chapter }}</span>
			<h2 id="pc-tour-title" class="pc-tour__title">
				{{ step.title() }}
			</h2>
			<p class="pc-tour__text">
				{{ step.text() }}
			</p>
			<p v-if="view.showDoIt" class="pc-tour__do">
				→ {{ step.doIt() }}
			</p>
			<div v-if="step.boardTour" class="pc-tour__board">
				<p class="pc-tour__board-text">
					{{ t('The whiteboard has its own guided tour: importing a PDF, calibrating the ruler, Vrij Tracé, notes and symbols. About four minutes.') }}
				</p>
				<button type="button" class="iz-btn" @click="startBoardTour">
					{{ t('Start the whiteboard tour') }}
				</button>
			</div>
			<button v-if="step.form && !doneNow"
				type="button"
				class="iz-btn pc-tour__example"
				@click="ctx.fillExample()">
				{{ t('Fill in the example') }}
			</button>
			<div class="pc-tour__foot">
				<span class="pc-tour__progress">{{ t('{current} of {total}', { current: index + 1, total: steps.length }) }}</span>
				<template v-if="step.final">
					<button type="button" class="iz-btn" @click="$emit('again')">
						{{ t('Again') }}
					</button>
					<button type="button" class="iz-btn iz-btn--primary" @click="$emit('close')">
						{{ t('Close') }}
					</button>
				</template>
				<template v-else>
					<button v-if="view.showBack"
						type="button"
						class="iz-btn"
						@click="back">
						{{ t('Back') }}
					</button>
					<button v-if="view.showNext"
						type="button"
						class="iz-btn iz-btn--primary"
						@click="next">
						{{ t('Next') }}
					</button>
				</template>
			</div>
		</section>
	</div>
</template>

<script>
import { chapterLabel, stepState, tabStepIndex, aheadIndex, unionRect, placePopover } from './steps.js'
import { BOARD_TOUR_EVENT, askBoardTour } from './board.js'

const PAD = 6
// The practice page's band along the top stays above the tour.
const BAND = 44
// A step whose page is gone (the create form closed) waits this long before
// the tour goes back to the start of its chapter.
const RECOVER_MS = 1500

const clip = (rect, viewport) => {
	if (!rect) return null
	const left = Math.max(rect.left, 0)
	const top = Math.max(rect.top, viewport.top || 0)
	const right = Math.min(rect.left + rect.width, viewport.width)
	const bottom = Math.min(rect.top + rect.height, viewport.height)
	return right > left && bottom > top ? { left, top, width: right - left, height: bottom - top } : null
}
const grow = rect => (rect ? { left: rect.left - PAD, top: rect.top - PAD, width: rect.width + 2 * PAD, height: rect.height + 2 * PAD } : null)

export default {
	name: 'TourGuide',
	props: {
		steps: { type: Array, required: true },
		// openProject(tab), currentTab(), fillExample(): the practice page's hands.
		ctx: { type: Object, required: true },
	},
	data() {
		return { index: 0, entering: true, entryDone: false, entryTab: null, doneNow: false, hole: null, ring: null, pop: { left: 0, top: 0 }, viewport: { width: window.innerWidth, height: window.innerHeight, top: BAND }, missingSince: 0, frame: 0, boardTour: false }
	},
	computed: {
		step() { return this.steps[this.index] },
		chapter() { return chapterLabel(this.step.chapter) },
		view() { return stepState(this.step, { index: this.index, entryDone: this.entryDone, doneNow: this.doneNow }) },
		shadePath() {
			const { width, height } = this.viewport
			let path = `M0 0H${width}V${height}H0Z`
			// The highlighted part is a hole in the shade; so is the open tab, when it is beside it.
			const inside = (a, b) => b && a.left >= b.left && a.top >= b.top && a.left + a.width <= b.left + b.width && a.top + a.height <= b.top + b.height
			for (const rect of [this.hole, this.ring]) {
				if (!rect || (rect === this.ring && inside(rect, this.hole))) continue
				const { left: x, top: y, width: w, height: h } = rect
				const r = Math.min(10, w / 2, h / 2)
				path += `M${x + r} ${y}H${x + w - r}Q${x + w} ${y} ${x + w} ${y + r}V${y + h - r}Q${x + w} ${y + h} ${x + w - r} ${y + h}H${x + r}Q${x} ${y + h} ${x} ${y + h - r}V${y + r}Q${x} ${y} ${x + r} ${y}Z`
			}
			return path
		},
		popStyle() { return { left: this.pop.left + 'px', top: this.pop.top + 'px' } },
	},
	mounted() {
		window.addEventListener('resize', this.onResize)
		window.addEventListener(BOARD_TOUR_EVENT, this.onBoardTour)
		this.enter(0)
		const loop = () => { this.measure(); this.frame = requestAnimationFrame(loop) }
		this.frame = requestAnimationFrame(loop)
	},
	beforeDestroy() {
		cancelAnimationFrame(this.frame)
		window.removeEventListener('resize', this.onResize)
		window.removeEventListener(BOARD_TOUR_EVENT, this.onBoardTour)
	},
	methods: {
		// While the board's own tour runs, this tour's popup steps aside; it comes back when that one ends.
		onBoardTour(event) { this.boardTour = !!event.detail?.running },
		startBoardTour() { askBoardTour() },
		onResize() { this.viewport = { width: window.innerWidth, height: window.innerHeight, top: BAND } },
		boxStyle(rect) { return { left: rect.left + 'px', top: rect.top + 'px', width: rect.width + 'px', height: rect.height + 'px' } },
		async enter(index) {
			this.index = index
			this.entering = true
			this.missingSince = 0
			const step = this.step
			if (step.prepare) await step.prepare(this.ctx)
			await this.$nextTick()
			// Read once the page has had a moment to show what the step needs.
			await new Promise(resolve => setTimeout(resolve, 60))
			if (this.step !== step) return
			this.entryDone = !!step.done?.(document)
			this.doneNow = this.entryDone
			this.entryTab = this.ctx.currentTab()
			this.entering = false
			const first = step.targets(document)[0]
			if (first) {
				const rect = first.getBoundingClientRect()
				// A tab step brings the tab bar up, with the tab's page below it.
				const far = step.tab ? rect.top < BAND || rect.top > BAND + 140 : rect.top < BAND || rect.bottom > window.innerHeight
				if (far) first.scrollIntoView({ block: step.tab || rect.height > window.innerHeight * 0.6 ? 'start' : 'center', behavior: 'smooth' })
			}
		},
		next() {
			if (this.index < this.steps.length - 1) this.enter(this.index + 1)
		},
		back() {
			if (this.index > 0) this.enter(this.index - 1)
		},
		measure() {
			const step = this.step
			const targets = step.targets(document)
			const rect = clip(grow(unionRect(targets.map(el => el.getBoundingClientRect()))), this.viewport)
			this.hole = step.final ? null : rect
			const ring = step.ring ? step.ring(document)[0] : null
			this.ring = ring ? clip(grow(ring.getBoundingClientRect()), this.viewport) : null
			const pop = this.$refs.pop
			// The popup keeps clear of both the part and the open tab.
			if (pop) this.pop = placePopover(unionRect([this.hole, this.ring]), { width: pop.offsetWidth, height: pop.offsetHeight }, this.viewport)

			if (this.entering) return
			// Created the project before the tour got there: carry on after creating.
			const ahead = aheadIndex(this.steps, this.index, document)
			if (ahead > 0) { this.enter(ahead); return }
			if (step.done) this.doneNow = !!step.done(document)
			if (this.view.advance) { this.next(); return }

			// A tab clicked during the tab steps leads to that tab's own step.
			if (step.id === 'tabs' || step.tab) {
				const tab = this.ctx.currentTab()
				if (tab && tab !== this.entryTab) {
					const at = tabStepIndex(this.steps, tab)
					if (at >= 0) { this.enter(at); return }
				}
			}
			// The create form was closed: start the chapter again.
			if (step.needs && !step.needs(document)) {
				if (!this.missingSince) this.missingSince = Date.now()
				else if (Date.now() - this.missingSince > RECOVER_MS) {
					const first = this.steps.findIndex(other => other.chapter === step.chapter)
					this.enter(Math.max(first, 0))
				}
			} else {
				this.missingSince = 0
			}
		},
	},
}
</script>

<style scoped>
.pc-tour__shade {
	position: fixed;
	inset: 0;
	z-index: 10010;
	pointer-events: none;
}

.pc-tour__shade path {
	fill: rgba(23, 22, 42, 0.5);
	pointer-events: auto;
}

.pc-tour__ring {
	position: fixed;
	z-index: 10011;
	border-radius: 10px;
	box-shadow: 0 0 0 3px var(--iz-accent, #bb4cb5);
	pointer-events: none;
	transition: left .15s ease, top .15s ease, width .15s ease, height .15s ease;
}

.pc-tour__pop {
	position: fixed;
	z-index: 10012;
	box-sizing: border-box;
	width: min(360px, calc(100vw - 32px));
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding: 18px;
	border-radius: var(--iz-radius-lg, 12px);
	background: var(--iz-surface, #fff);
	color: var(--iz-text, #1e1b2e);
	box-shadow: var(--iz-shadow-modal, 0 16px 40px rgba(23, 22, 42, .28));
}

.pc-tour__chapter {
	font-size: var(--iz-fs-xs, 11px);
	font-weight: 600;
	letter-spacing: .06em;
	text-transform: uppercase;
	color: var(--iz-accent-bg-text, #6d2569);
}

.pc-tour__title {
	margin: 0;
	font-size: var(--iz-fs-lg, 18px);
	line-height: 1.3;
}

.pc-tour__text {
	margin: 0;
	line-height: 1.5;
}

.pc-tour__do {
	margin: 0;
	padding: 8px 10px;
	border-radius: var(--iz-radius-sm, 8px);
	background: var(--iz-accent-bg, #f6e9f5);
	color: var(--iz-accent-bg-text, #6d2569);
	font-weight: 600;
}

.pc-tour__board {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;
	padding: 10px 12px;
	border: 1px solid var(--iz-border, #ece4eb);
	border-radius: var(--iz-radius-md, 10px);
	background: var(--iz-surface-muted, #f8f6f8);
}

.pc-tour__board-text {
	margin: 0;
}

.pc-tour__example {
	align-self: flex-start;
}

.pc-tour__foot {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-top: 4px;
}

.pc-tour__progress {
	flex: 1;
	font-size: var(--iz-fs-sm, 12px);
	color: var(--iz-text-muted, #6b6477);
}
</style>
