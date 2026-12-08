// Sends unexpected Website, Desktop and Android app errors to the server's built-in error monitor
// (Admin > System health). API failures are not sent: the page already shows those to the user.
// Off while developing locally and in the offline demo.
import { apiClient } from './apiClient'
import { MAX_REPORTS_PER_PAGE_LOAD, reportFor, reportKey, shouldReport } from '../utils/errorReportRules'

const sent = new Set()
let sending = false

export function reportError(error) {
  try {
    if (sending || sent.size >= MAX_REPORTS_PER_PAGE_LOAD || !shouldReport(error)) return
    const report = reportFor(error, globalThis.location, import.meta.env?.VITE_APP_VERSION || '')
    const key = reportKey(report)
    if (sent.has(key)) return
    sent.add(key)
    sending = true
    apiClient.post('/client-errors', report, { timeout: 5000 }).catch(() => {}).finally(() => { sending = false })
  } catch {
    sending = false
  }
}

export function installErrorReporting(app) {
  if (import.meta.env?.DEV || import.meta.env?.MODE === 'demo' || import.meta.env?.MODE === 'demo-mobile') return
  const previousHandler = app.config.errorHandler
  app.config.errorHandler = (error, instance, info) => {
    reportError(error)
    if (previousHandler) previousHandler(error, instance, info)
    else console.error(error)
  }
  window.addEventListener('error', event => reportError(event.error || event.message))
  window.addEventListener('unhandledrejection', event => reportError(event.reason))
}
