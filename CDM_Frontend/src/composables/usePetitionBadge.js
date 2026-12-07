import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { PETITIONS_CHANGED_EVENT, PETITIONS_SUMMARY_API } from '../modules/enrollment/petitions.js'

// How often the menu count may be refreshed by moving between pages or returning to the window.
export const PETITION_BADGE_MIN_INTERVAL_MS = 30_000
// Background refresh while the app stays open on one page.
export const PETITION_BADGE_POLL_MS = 120_000

/**
 * Pending subject petitions for the staff menu badge ({ 'enrollment-petitions': n }).
 * `enabled` says whether this account can open the Petitions page; the server checks access again.
 */
export function usePetitionBadge(enabled, routePath, { client, now = () => Date.now() } = {}) {
  const badges = ref({})
  let lastLoaded = 0
  let pollTimer = null
  let sequence = 0

  async function refresh({ force = false } = {}) {
    if (!enabled.value) { badges.value = {}; return }
    if (!force && now() - lastLoaded < PETITION_BADGE_MIN_INTERVAL_MS) return
    lastLoaded = now()
    const current = ++sequence
    try {
      const response = await client.get(PETITIONS_SUMMARY_API)
      if (current !== sequence) return
      const pending = Number(response.data?.data?.pending) || 0
      badges.value = pending ? { 'enrollment-petitions': pending } : {}
    } catch {
      // A badge is a hint only; a failed count must never interrupt the page.
      lastLoaded = 0
    }
  }

  const onChanged = () => refresh({ force: true })
  const onFocus = () => refresh()

  watch(enabled, value => { if (value) refresh({ force: true }); else badges.value = {} })
  watch(routePath, () => refresh())
  onMounted(() => {
    refresh({ force: true })
    globalThis.addEventListener?.(PETITIONS_CHANGED_EVENT, onChanged)
    globalThis.addEventListener?.('focus', onFocus)
    pollTimer = globalThis.setInterval(() => refresh({ force: true }), PETITION_BADGE_POLL_MS)
  })
  onBeforeUnmount(() => {
    sequence++
    globalThis.removeEventListener?.(PETITIONS_CHANGED_EVENT, onChanged)
    globalThis.removeEventListener?.('focus', onFocus)
    globalThis.clearInterval(pollTimer)
  })

  return { badges, refresh }
}

/** Short badge text: 1–99, then 99+. */
export const badgeText = count => (count > 99 ? '99+' : String(count))
