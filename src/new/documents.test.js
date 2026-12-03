import test from 'node:test'
import assert from 'node:assert/strict'
import { withoutNotes } from './documents.js'

const file = (name, size = 10) => ({ type: 'file', name, size })
const folder = (name, children) => ({ type: 'folder', name, children })

test('the Documents tab leaves out empty notes folders and empty note files', () => {
	const tree = [folder('Firma - Gedeelde bestanden', [
		folder('Gedeelde notities', [file('public-note.md', 0)]),
		folder('Public Notes', []),
		file('tekening.pdf'),
	])]
	assert.deepEqual(withoutNotes(tree), [folder('Firma - Gedeelde bestanden', [file('tekening.pdf')])])
	assert.deepEqual(withoutNotes([folder('Firma - Private Files', [file('private-note.md', 0), file('offerte.pdf')])]), [folder('Firma - Private Files', [file('offerte.pdf')])])
})

test('a note with text, or a notes folder holding other files, stays visible', () => {
	const kept = [
		folder('Gedeelde notities', [file('public-note.md', 29)]),
		folder('Public Notes', [file('public-note.md', 0), file('other.txt', 11)]),
		file('private-note.md', 30),
		folder('Notulen', [file('public-note.md', 0)]),
	]
	const result = withoutNotes(kept)
	assert.equal(result.length, 4)
	assert.deepEqual(result[1].children, [file('other.txt', 11)], 'only the empty note inside goes')
	assert.deepEqual(result[3].children, [], 'an empty note file goes, but a folder with another name stays')
	assert.equal(withoutNotes(null), null)
})
