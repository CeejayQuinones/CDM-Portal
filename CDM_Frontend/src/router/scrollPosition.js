// A new screen opens at the top; Back/Forward returns to where the reader was.
// Changing only the query (filters, tabs, a selected record) keeps the current position.

const RESTORE_WAIT_MS = 1200

// The screen being returned to may still be loading its content; wait until it is tall enough
// to scroll to the old position (or give up after a moment and scroll as far as possible).
export function waitForHeight(top, { timeout = RESTORE_WAIT_MS, doc = globalThis.document, view = globalThis.window } = {}) {
  return new Promise((resolve) => {
    const started = Date.now()
    const check = () => {
      const scrollable = doc.documentElement.scrollHeight - view.innerHeight
      if (scrollable >= top || Date.now() - started >= timeout) return resolve()
      view.requestAnimationFrame(check)
    }
    check()
  })
}

export function scrollPositionFor(to, from, savedPosition, wait = waitForHeight) {
  if (savedPosition) return wait(savedPosition.top || 0).then(() => savedPosition)
  if (from && to.path === from.path) return false
  return { top: 0, left: 0 }
}
