// The Documents tab's "Download all shared files (ZIP)": Nextcloud's own ZIP
// of the project's Shared Files folder, the folder the old interface's
// Download ZIP gave. The files API names the folder "/{user}/files/…"; WebDAV
// wants "/files/{user}/…", as ProjectFilesBrowser's normalizedDavPath does.
export function sharedZipUrl(davRoot, sharedRoots) {
	const root = Array.isArray(sharedRoots) && sharedRoots.length === 1 ? sharedRoots[0] : null
	const path = typeof root?.path === 'string' ? root.path : ''
	const parts = path.split('/')
	if (parts.length < 4 || parts[0] !== '' || parts[2] !== 'files' || !parts[1]) return ''
	;[parts[1], parts[2]] = [parts[2], parts[1]]
	return String(davRoot).replace(/\/+$/, '') + parts.map(part => encodeURIComponent(part)).join('/') + '?accept=zip'
}

// Notes live in Communicatie. Projects from the time notes were files may
// still have an empty note file, in a notes folder ("Gedeelde notities") or a
// private folder. The Documents tab leaves out only what is empty: an empty
// note file, and a notes folder holding nothing else. A note with text, or a
// notes folder with other files, stays visible.
const NOTES_FOLDERS = /^(public notes|gedeelde notities|openbare notities|private notes)$/i
const NOTE_FILES = /^(public-note|private-note)\.md$/i
const isEmptyNote = node => node?.type === 'file' && NOTE_FILES.test(String(node.name || '')) && Number(node.size) === 0
const isEmptyNotesFolder = node => node?.type === 'folder' && NOTES_FOLDERS.test(String(node.name || '')) && (node.children || []).every(isEmptyNote)
export function withoutNotes(nodes) {
	if (!Array.isArray(nodes)) return nodes
	return nodes
		.filter(node => !isEmptyNote(node) && !isEmptyNotesFolder(node))
		.map(node => (node?.type === 'folder' && Array.isArray(node.children) ? { ...node, children: withoutNotes(node.children) } : node))
}
