import Vue from 'vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { t, n, tc } from './new/l10n.mjs'
import { setPractice } from './new/practice/mode.js'
import { createMockServer } from './new/practice/mock-server.js'
import PracticeApp from './new/practice/PracticeApp.vue'
import './new/new-ui.css'
import './new/tasks-theme.css'
import './new/notes-theme.css'
import './new/whiteboard-theme.css'
import './new/documents-theme.css'
import './new/planning-theme.css'

// The guided tour's practice page: the project pages on a made-up project,
// answered in the browser (practice/mock-server.js). The only real request is
// this one, for the person's own organisation and features.
Vue.mixin({ methods: { t, n, tc } })
setPractice(true)

// The page is a plain page (no Nextcloud header or side rail): it takes the
// person's theme from the page it opens over, so it looks the same.
function adoptTheme() {
	let source = null
	try { source = window.parent !== window ? window.parent.document.body : null } catch { /* Not the same origin. */ }
	const attributes = source ? [...source.attributes].filter(attribute => attribute.name.startsWith('data-theme')) : []
	if (!attributes.length) {
		document.body.setAttribute('data-themes', 'light')
		document.body.setAttribute('data-theme-light', '')
	}
	for (const attribute of attributes) document.body.setAttribute(attribute.name, attribute.value)
	document.body.classList.add('pc-practice-body')
	// The plain layout marks the page public (#body-public), and Nextcloud's
	// public-page styles pin every <footer> to the window and pad the page. The
	// project pages are made for a signed-in page, so the practice page is one.
	document.body.id = 'body-user'
}

async function start() {
	adoptTheme()
	let context = {}
	try {
		context = (await axios.get(generateUrl('/apps/projectcreatoraio/api/v1/projects/context'))).data || {}
	} catch { /* The practice project works without it. */ }
	const user = window.OC?.getCurrentUser?.() || {}
	const id = String(user.uid || context.userId || 'me')
	const server = createMockServer({ me: { id, name: String(user.displayName || id) }, context })
	return new Vue({ el: '#pc-practice-root', render: h => h(PracticeApp, { props: { server } }) })
}
start()
