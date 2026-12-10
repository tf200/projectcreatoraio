// The whiteboard in the practice project: the Whiteboard app's own practice
// board (the real board, nothing saved), shown in a frame on the Whiteboard
// tab. The board talks to this page with window messages; the tab and the
// project tour talk to each other with window events.

import { generateUrl } from '@nextcloud/router'

/** Messages to and from the board (the Whiteboard app's src/practice/embed.ts). */
export const BOARD_MESSAGE = {
	ready: 'whiteboard-practice-ready',
	tour: 'whiteboard-practice-tour',
	start: 'whiteboard-practice-start',
	stop: 'whiteboard-practice-stop',
}

/** The project tour asks the Whiteboard tab to start the board's own tour. */
export const BOARD_START_EVENT = 'pc-practice-board-start'
/** The Whiteboard tab tells the project tour whether the board's tour is on (detail: { running }). */
export const BOARD_TOUR_EVENT = 'pc-practice-board-tour'

export const boardUrl = () => generateUrl('/apps/whiteboard/practice') + '?embedded=1'

/** A message from the board in `frame`, on this origin; null for anything else. */
export function boardMessage(event, frame, origin = window.location.origin) {
	if (!frame || event.origin !== origin || event.source !== frame.contentWindow) return null
	const type = event.data?.type
	return Object.values(BOARD_MESSAGE).includes(type) ? event.data : null
}

export function askBoardTour() {
	window.dispatchEvent(new CustomEvent(BOARD_START_EVENT))
}

export function announceBoardTour(running) {
	window.dispatchEvent(new CustomEvent(BOARD_TOUR_EVENT, { detail: { running: !!running } }))
}
