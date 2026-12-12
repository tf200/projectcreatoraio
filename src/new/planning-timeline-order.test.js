import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'

const read = path => readFileSync(new URL(path, import.meta.url), 'utf8')
const source = read('../components/ProjectTimeline/header/TimelineKpiBar.vue')
const template = source.match(/<template>([\s\S]*)<\/template>/)[1]
const script = source.match(/<script>([\s\S]*?)<\/script>/)[1].replace(/^import .*$/gm, '').replace('export default', 'globalThis.component =')
// The icons and buttons it imports, as stubs.
const imported = [...source.matchAll(/^import (\w+) from /gm)].map(m => m[1])

// The bar's script with its props set, in a sandbox with a fake localStorage.
function bar(props = {}, stored = {}) {
	const storage = { ...stored }
	const localStorage = { getItem: key => (key in storage ? storage[key] : null), setItem: (key, value) => { storage[key] = String(value) } }
	const env = { ...Object.fromEntries(imported.map(name => [name, {}])), window: { localStorage }, t: (s, vars) => s.replace(/\{(\w+)\}/g, (_, k) => vars?.[k] ?? ''), n: x => x, tc: x => x, formatNumber: x => x, dateRefusal: () => null, plannedDateBounds: () => ({}), console }
	vm.runInNewContext(script, env)
	const component = env.component
	const instance = { kpis: { processCompleted: { status: 'incomplete' } }, timelineOrder: false, foldable: false, ...props }
	for (const [key, method] of Object.entries(component.methods)) instance[key] = typeof method === 'function' ? method.bind(instance) : method
	Object.assign(instance, component.data.call(instance))
	for (const [key, getter] of Object.entries(component.computed)) Object.defineProperty(instance, key, { get: getter.bind(instance) })
	instance.formatDisplayDate = d => d || ''
	return { instance, storage }
}
// Values made in the sandbox, as plain data from this realm.
const plain = value => JSON.parse(JSON.stringify(value))
const shape = phases => plain(phases.map(p => [p.key, p.label, p.steps]))

test('the legacy bar keeps its three phases and connectors', () => {
	const { instance } = bar()
	assert.deepEqual(shape(instance.kpiPhases), [
		['initiation', 'Initiation', [1, 2, 3, 4]],
		['execution', 'Execution', [5, 6, 7]],
		['delivery', 'Delivery', [8]],
	])
	assert.deepEqual({ ...instance.connectorClass(7) }, { 'kpi-connector--dashed': true })
	assert.deepEqual({ ...instance.connectorClass(6) }, {})
	assert.equal(instance.folded, false)
})

test('the new interface shows four phases in timeline order', () => {
	const { instance } = bar({ timelineOrder: true })
	assert.deepEqual(shape(instance.kpiPhases), [
		['initiation', 'Initiation', [1, 2, 3]],
		['handover', 'Handover', [4]],
		['preparation', 'Preparation', [5, 6]],
		['site', 'Work on site', [7, 8]],
	])
	assert.match(template, /timelineOrder \? t\('Work on site'\) : t\('End date'\)/)
	assert.match(template, /<span v-if="timelineOrder" class="subrow-title kpi-card__end-title">\{\{ t\('End date'\) \}\}<\/span>/)
})

test('the title folds the bar and the browser remembers it', () => {
	const { instance, storage } = bar({ timelineOrder: true, foldable: true })
	assert.equal(instance.folded, false)
	instance.toggleFolded()
	assert.equal(instance.folded, true)
	assert.equal(storage['projectcreatoraio.planningTimelineFolded'], '1')
	assert.equal(bar({ foldable: true }, storage).instance.folded, true, 'still folded on the next visit')
	assert.equal(bar({ foldable: false }, storage).instance.folded, false, 'never folded without the prop')
	assert.match(template, /<div v-if="!folded" class="timeline-kpi-bar__cards">/)
})

test('folded, one line keeps each phase and its key date', () => {
	const kpis = { processCompleted: { status: 'incomplete' }, minimumStartDate: '2027-01-11', actualHandoverDate: null, plannedEndDate: '2027-06-01' }
	const { instance } = bar({ timelineOrder: true, foldable: true, kpis, processCompletedDate: null })
	assert.deepEqual(plain(instance.foldedSummary.map(i => [i.label, i.value])), [
		['Initiation', 'Pending'],
		['Handover', 'Not set'],
		['Preparation', '2027-01-11'],
		['Work on site', 'Planned 2027-06-01'],
	])
})

test('date pickers inside the phase loop are still found', () => {
	const { instance } = bar()
	const input = { value: 'x' }
	instance.$refs = { desiredDatePicker: [input], endDatePicker: input }
	assert.equal(instance.picker('desiredDatePicker'), input)
	assert.equal(instance.picker('endDatePicker'), input)
	assert.equal(instance.picker('actualDatePicker'), undefined)
	assert.doesNotMatch(script, /this\.\$refs\.\w+/, 'every ref goes through picker()')
})

test('only the new interface opts in', () => {
	const gantt = read('../components/ProjectTimeline/GanttChart.vue')
	assert.match(gantt, /keyDatesTimeline: \{\n\t\t\ttype: Boolean,\n\t\t\tdefault: false,/)
	assert.match(gantt, /:timeline-order="keyDatesTimeline"\n\t\t\t:foldable="keyDatesTimeline"/)
	assert.match(read('./ProjectModule.vue'), /case 'planning': return \{ \.\.\.base, keyDatesTimeline: true,/)
	assert.doesNotMatch(read('../components/ProjectsHome.vue'), /key-dates-timeline|keyDatesTimeline/)
})

test('the Overview timeline shows the same phases and steps as Planning', () => {
	const overview = read('./NewOverview.vue')
	const groups = [...overview.matchAll(/<section class="pc-timeline-group"[\s\S]*?<h3 id="pc-timeline-\w+">\{\{ t\('([^']+)'\) \}\}[\s\S]*?<\/ol><\/section>/g)]
	const steps = group => [...group.matchAll(/class="pc-timeline-step"[^>]*>(\d)<\/span>/g)].map(m => Number(m[1]))
	assert.deepEqual(groups.map(g => [g[1], steps(g[0])]), [
		['Initiation', [1, 2, 3]],
		['Handover', [4]],
		['Preparation', [5, 6]],
		['Work on site', [7, 8]],
	])
	const { instance } = bar({ timelineOrder: true })
	assert.deepEqual(groups.map(g => [g[1], steps(g[0])]), shape(instance.kpiPhases).map(([, label, list]) => [label, list]))
})
