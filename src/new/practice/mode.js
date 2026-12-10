// Whether this page is the guided tour's practice page. The project pages ask
// it where the practice project needs something else (no embedded Deck board
// or whiteboard, the tour button reopening the tour's start card).
let practice = false
export function setPractice(value) { practice = !!value }
export function isPractice() { return practice }
