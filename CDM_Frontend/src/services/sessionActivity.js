// Website sign-ins end after a period with no activity, matching the server's idle limit.
// The last activity time is shared by every tab of this browser, so working in one tab keeps the others signed in.

export const LAST_ACTIVITY_KEY = 'cdm_portal_last_activity'
export const SIGN_OUT_REASON_KEY = 'cdm_portal_sign_out_reason'
export const DEFAULT_IDLE_MINUTES = 60
const ACTIVITY_WRITE_INTERVAL_MS = 15 * 1000
const CHECK_INTERVAL_MS = 30 * 1000
// Reading a page makes no requests, so activity refreshes the server session at most this often.
const KEEP_ALIVE_INTERVAL_MS = 5 * 60 * 1000
const ACTIVITY_EVENTS = ['pointerdown', 'keydown', 'wheel', 'touchstart']

export const idleMinutesOf = (value) => {
  const minutes = Number(value)
  return Number.isFinite(minutes) && minutes > 0 ? minutes : DEFAULT_IDLE_MINUTES
}

export function readLastActivity(storage) {
  const value = Number(storage?.getItem(LAST_ACTIVITY_KEY))
  return Number.isFinite(value) && value > 0 ? value : null
}

export function writeLastActivity(storage, time = Date.now()) {
  storage?.setItem(LAST_ACTIVITY_KEY, String(time))
}

export function clearLastActivity(storage) {
  storage?.removeItem(LAST_ACTIVITY_KEY)
}

/** True when the saved sign-in has gone unused longer than the idle limit, or its last use is unknown. */
export function isSessionIdle(storage, idleMinutes, now = Date.now()) {
  const last = readLastActivity(storage)
  return last === null || now - last >= idleMinutesOf(idleMinutes) * 60 * 1000
}

export function rememberSignOutReason(reason) {
  try { sessionStorage.setItem(SIGN_OUT_REASON_KEY, reason) } catch { /* storage unavailable */ }
}

export function hasSignOutReason() {
  try { return Boolean(sessionStorage.getItem(SIGN_OUT_REASON_KEY)) } catch { return false }
}

/** Reads and forgets why the last session ended, so the login page explains it once. */
export function takeSignOutReason() {
  try {
    const reason = sessionStorage.getItem(SIGN_OUT_REASON_KEY)
    sessionStorage.removeItem(SIGN_OUT_REASON_KEY)
    return reason
  } catch {
    return null
  }
}

/**
 * Watches for activity while signed in. Calls onIdle once the idle limit passes with no activity in any tab,
 * and keepAlive (throttled) while the person is active so the server session stays open too.
 */
export function watchSessionActivity({ storage, idleMinutes, onIdle, keepAlive }) {
  if (typeof window === 'undefined' || typeof document === 'undefined') return () => {}
  let lastWrite = 0
  let lastKeepAlive = Date.now()
  let stopped = false

  const check = () => {
    if (!stopped && isSessionIdle(storage, idleMinutes)) {
      stop()
      onIdle()
    }
  }
  const active = () => {
    // Activity after the limit has passed does not revive the session.
    if (stopped || isSessionIdle(storage, idleMinutes)) return check()
    const now = Date.now()
    if (now - lastWrite >= ACTIVITY_WRITE_INTERVAL_MS) {
      lastWrite = now
      writeLastActivity(storage, now)
    }
    if (keepAlive && now - lastKeepAlive >= KEEP_ALIVE_INTERVAL_MS) {
      lastKeepAlive = now
      keepAlive()
    }
  }
  const visible = () => { if (document.visibilityState === 'visible') check() }

  ACTIVITY_EVENTS.forEach((name) => window.addEventListener(name, active, { passive: true, capture: true }))
  document.addEventListener('visibilitychange', visible)
  const timer = window.setInterval(check, CHECK_INTERVAL_MS)

  function stop() {
    if (stopped) return
    stopped = true
    ACTIVITY_EVENTS.forEach((name) => window.removeEventListener(name, active, { capture: true }))
    document.removeEventListener('visibilitychange', visible)
    window.clearInterval(timer)
  }
  return stop
}
