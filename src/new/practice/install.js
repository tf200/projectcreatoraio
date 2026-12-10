// Puts the practice page on the mock server: every request the project pages
// make (through either axios, or fetch) is answered in the browser, links that
// would leave the practice project are stopped, and the project pages' own
// local storage stays apart from the real one. Only the practice page calls
// this; the real interface never loads it.

import ncAxios from '@nextcloud/axios'
import axios from 'axios'
import { NOT_SAVED } from './mock-server.js'
import { t } from '../l10n.mjs'

// A refused change answers like the server would: an error with a message.
function axiosAdapter(server, notify, delay) {
	return config => new Promise((resolve, reject) => {
		const base = config.baseURL && !/^https?:|^\//.test(config.url) ? config.baseURL.replace(/\/$/, '') + '/' : ''
		const answer = server.respond({ method: config.method, url: base + config.url, params: config.params, data: config.data })
		const response = { data: answer.data, status: answer.status, statusText: String(answer.status), headers: {}, config, request: {} }
		setTimeout(() => {
			if (answer.status < 400) { resolve(response); return }
			if (answer.status === 403) notify(answer.data?.message || NOT_SAVED())
			const error = new Error('Request failed with status code ' + answer.status)
			Object.assign(error, { config, response, isAxiosError: true, code: 'ERR_BAD_REQUEST' })
			reject(error)
		}, delay(config))
	})
}

/**
 * @param {object} server - from createMockServer
 * @param {(message: string) => void} notify - shows a short message
 */
export function installPractice(server, notify) {
	// Creating the project takes a moment, as it does for real.
	const delay = config => (String(config.method).toLowerCase() === 'post' && /\/api\/v1\/projects$/.test(String(config.url).split('?')[0]) ? 1400 : 120)
	const adapter = axiosAdapter(server, notify, delay)
	ncAxios.defaults.adapter = adapter
	axios.defaults.adapter = adapter

	window.fetch = async (input, init = {}) => {
		const url = typeof input === 'string' ? input : input?.url
		const method = init.method || (typeof input === 'object' && input?.method) || 'GET'
		const answer = server.respond({ method, url, data: init.body })
		if (answer.status === 403) notify(answer.data?.message || NOT_SAVED())
		return new Response(JSON.stringify(answer.data), { status: answer.status, headers: { 'Content-Type': 'application/json' } })
	}
	const leave = () => notify(t('That opens outside the practice project, so it is not available here.'))
	window.open = () => { leave(); return null }

	// A link that leads out of the page (Talk, Files, a download) stays put.
	// The project pages' own links already stopped themselves (defaultPrevented).
	document.addEventListener('click', event => {
		const link = event.target?.closest?.('a[href]')
		if (!link || event.defaultPrevented) return
		const href = link.getAttribute('href') || ''
		if (href === '' || href.startsWith('#')) return
		event.preventDefault()
		leave()
	})
	document.addEventListener('submit', event => {
		if (!event.defaultPrevented) { event.preventDefault(); leave() }
	})

	// The project pages remember the last project per person; the practice
	// project must not become the one the real interface opens next.
	try {
		const store = new Map()
		const memory = {
			getItem: key => (store.has(String(key)) ? store.get(String(key)) : null),
			setItem: (key, value) => { store.set(String(key), String(value)) },
			removeItem: key => { store.delete(String(key)) },
			clear: () => store.clear(),
			key: index => [...store.keys()][index] ?? null,
			get length() { return store.size },
		}
		Object.defineProperty(window, 'localStorage', { configurable: true, value: memory })
	} catch { /* The real storage stays; the practice project id never matches a real one. */ }
}
