// After the first screen is up, quietly load the code for the other screens in this account's
// menu, one at a time while the phone is idle, so opening them later does not wait for a download.
// Only code is loaded here: no API request is made and nothing is rendered.

const MAX_SCREENS = 12

const slowConnection = (connection = globalThis.navigator?.connection) =>
  Boolean(connection?.saveData) || /(^|-)2g$/.test(connection?.effectiveType || '')

const whenIdle = (callback) => {
  if (typeof globalThis.requestIdleCallback === 'function') return globalThis.requestIdleCallback(callback, { timeout: 2000 })
  return globalThis.setTimeout(callback, 250)
}

export function menuPaths(items = []) {
  const paths = []
  for (const item of items) {
    if (item.path) paths.push(item.path)
    for (const child of item.children || []) if (child.path) paths.push(child.path)
  }
  return [...new Set(paths)]
}

export function screenLoaders(router, paths) {
  const loaders = new Set()
  for (const path of paths) {
    let resolved
    try { resolved = router.resolve(path) } catch { continue }
    for (const record of resolved.matched) {
      const component = record.components?.default
      // Lazy screens are plain functions returning import(); already loaded ones are objects.
      if (typeof component === 'function' && !component.prototype && component.length === 0) loaders.add(component)
    }
  }
  return [...loaders].slice(0, MAX_SCREENS)
}

// isBusy() pauses the queue, so preloading never competes with a screen the reader is opening.
export function prefetchScreens(router, paths, { connection, isBusy = () => false } = {}) {
  if (slowConnection(connection)) return Promise.resolve(0)
  const queue = screenLoaders(router, paths)
  let loaded = 0
  return new Promise((resolve) => {
    const next = () => {
      if (isBusy()) { globalThis.setTimeout(next, 400); return }
      const load = queue.shift()
      if (!load) return resolve(loaded)
      whenIdle(() => {
        Promise.resolve()
          .then(load)
          .then(() => { loaded += 1 }, () => {})
          .finally(next)
      })
    }
    next()
  })
}
