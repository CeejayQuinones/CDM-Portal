// Plain helpers for services/errorReporting.js, kept free of app imports so they can be tested.
export const MAX_REPORTS_PER_PAGE_LOAD = 15

// Browser noise that is not a CDM Portal bug.
const IGNORED_MESSAGES = [/ResizeObserver loop/i, /^Script error\.?$/i, /Load failed$/i, /NetworkError when attempting to fetch/i]

/** API failures already show a message on the page, and cancelled requests are not errors. */
export const shouldReport = (error) => {
  if (!error) return false
  if (error.isAxiosError || error.response || error.config?.url) return false
  if (error.name === 'CanceledError' || error.name === 'AbortError' || error.code === 'ERR_CANCELED') return false
  const message = String(error.message ?? error)
  return !IGNORED_MESSAGES.some(pattern => pattern.test(message))
}

/** "#/document-requests?status=x" → "/document-requests"; the server strips queries as well. */
export const currentRoutePath = (location = globalThis.location) => {
  const hashPath = String(location?.hash || '').replace(/^#/, '').split('?')[0]
  return (hashPath || String(location?.pathname || '/')).slice(0, 300)
}

export const reportFor = (error, location = globalThis.location, appVersion = '') => {
  const isError = error instanceof Error || (error && typeof error === 'object' && 'message' in error)
  return {
    name: String(isError ? (error.name || 'Error') : 'Error').slice(0, 190),
    message: String(isError ? error.message : error).slice(0, 2000) || '(no message)',
    stack: isError && error.stack ? String(error.stack).slice(0, 8000) : undefined,
    path: currentRoutePath(location),
    app_version: appVersion || undefined,
  }
}

/** Same error, same place: send it once per page load. */
export const reportKey = (report) => `${report.name}|${report.message}|${String(report.stack || '').split('\n')[1] || ''}`
