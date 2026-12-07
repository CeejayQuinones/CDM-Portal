import { reactive } from 'vue'

// Short confirmations ("Saved", "Visit scheduled") float over the page and fade by themselves, so
// the layout never shifts. Errors stay inline next to what needs fixing; they are not toasts.
export const toasts = reactive([])

const MAX_VISIBLE = 3
let nextId = 1
const timers = new Map()

/** Long enough to read: about 3 s plus 50 ms a character, between 3 and 8 s. */
export const toastDuration = (text) => Math.min(8000, Math.max(3000, 3000 + String(text).length * 50))

export function showToast(text, { tone = 'success', duration } = {}) {
  const message = String(text ?? '').trim()
  if (!message) return null
  // The same message twice in a row restarts its timer instead of stacking a copy.
  const existing = toasts.find((toast) => toast.text === message)
  if (existing) {
    schedule(existing.id, duration ?? toastDuration(message))
    return existing.id
  }
  const id = nextId++
  toasts.push({ id, text: message, tone })
  while (toasts.length > MAX_VISIBLE) dismissToast(toasts[0].id)
  schedule(id, duration ?? toastDuration(message))
  return id
}

function schedule(id, duration) {
  clearTimeout(timers.get(id))
  timers.set(id, setTimeout(() => dismissToast(id), duration))
}

export function dismissToast(id) {
  clearTimeout(timers.get(id))
  timers.delete(id)
  const index = toasts.findIndex((toast) => toast.id === id)
  if (index >= 0) toasts.splice(index, 1)
}

/** Hovering keeps a toast open; leaving gives it a little more time. */
export const holdToast = (id) => clearTimeout(timers.get(id))
export const releaseToast = (id) => schedule(id, 2000)
