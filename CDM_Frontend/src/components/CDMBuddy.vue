<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { clientPlatform, isRoleAllowedOnClient } from '../config/clientPlatform'
import {
  BUDDY_SHORTCUTS,
  buddyGuidanceFor,
  buddyLinkLabel,
  buddyModuleForRoute,
  buddyMuteStorageKey,
  noticeMatchesBuddyModule,
} from '../config/buddyModuleGuidance'
import { useBuddyPosition } from '../composables/useBuddyPosition'
import { useBuddyProactive } from '../composables/useBuddyProactive'
import { studentBuddyTourForRoute } from '../config/studentBuddyTours'
import { STUDENT_DOCUMENT_REQUEST_TOUR_EVENT } from '../modules/document-request/studentDocumentRequestGuide'
import GuidedTour from './GuidedTour.vue'
import { acknowledgePortalNotice, getPortalNotices } from '../services/portalNoticeService'
import { useAuthStore } from '../stores/authStore'

const AUTO_MINIMIZE_DELAY = 10000
const PEEK_DELAY = 5000
const SLEEP_DELAY = 45000
const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const expanded = ref(false)
const loading = ref(false)
const notices = ref([])
const selected = ref(0)
const panel = ref(null)
const trigger = ref(null)
const interactionPaused = ref(false)
const acknowledging = ref(false)
const liveMessage = ref('')
const muted = ref(false)
const contextNotice = ref(null)
const showingContext = ref(false)
const openedAutomatically = ref(false)
const sleeping = ref(false)
const pageHidden = ref(false)
const greetingWave = ref(false)
const tourOpen = ref(false)
let minimizeTimer
let peekTimer
let sleepTimer
let waveTimer
let minimizeStartedAt = 0
let minimizeRemaining = AUTO_MINIMIZE_DELAY
let loadedForAccount = null
let noticeLoadGeneration = 0

const excludedRoutes = new Set(['settings', 'professor-settings', 'registrar-settings', 'login', 'register', 'terms', 'privacy', 'unauthorized'])
const accountKey = computed(() => authStore.currentUser?.id || authStore.currentUser?.username || 'session')
const accountFirstName = computed(() => authStore.currentUser?.profile?.first_name || '')
const muteKey = computed(() => buddyMuteStorageKey(accountKey.value))
const seenKey = computed(() => `cdm-buddy-seen:${accountKey.value}`)
const buddyVisible = computed(() => {
  const role = authStore.currentRole
  return authStore.isAuthenticated
    && ['Student', 'Guest'].includes(role)
    && isRoleAllowedOnClient(role)
    && route.meta.roles?.includes(role)
    && !excludedRoutes.has(String(route.name || ''))
})
const moduleKey = computed(() => buddyVisible.value ? buddyModuleForRoute(route.name) : null)
const pageKey = computed(() => buddyVisible.value && authStore.currentRole === 'Student' ? route.path : moduleKey.value)
const studentTour = computed(() => authStore.currentRole === 'Student' && buddyVisible.value ? studentBuddyTourForRoute(route.name) : null)
const fallbackNotice = computed(() => {
  const guidance = buddyGuidanceFor(moduleKey.value || 'portal', authStore.currentRole, accountFirstName.value)
  return studentTour.value
    ? { ...guidance, id: `context-${String(route.name)}-student`, title: studentTour.value.title, message: studentTour.value.message }
    : guidance
})
const displayNotices = computed(() => notices.value.length ? notices.value : [fallbackNotice.value])
const notice = computed(() => showingContext.value
  ? contextNotice.value || fallbackNotice.value
  : displayNotices.value[selected.value] || fallbackNotice.value)
const isBlockingNotice = computed(() =>
  notice.value.acknowledgement?.required && !notice.value.acknowledgement?.acknowledged,
)
const isAutoPersistent = computed(() => notice.value.priority === 'urgent' || isBlockingNotice.value)
const hasAttentionNotice = computed(() => displayNotices.value.some(item =>
  item.priority === 'urgent' || (item.acknowledgement?.required && !item.acknowledgement?.acknowledged),
))
const linkLabel = computed(() => buddyLinkLabel(notice.value.link))
const categoryLabel = computed(() => notice.value.type?.replaceAll('_', ' ') || 'guidance')
// Guide messages carry quick links to the pages this role uses most, skipping the page already open.
const shortcuts = computed(() => {
  if (notice.value.link || notice.value.acknowledgement?.required) return []
  const role = authStore.currentRole
  return (BUDDY_SHORTCUTS[role] || []).filter(item => {
    if (item.to === route.path) return false
    try { return router.resolve(item.to).meta?.roles?.includes(role) } catch { return false }
  }).slice(0, 3)
})
const pagerText = computed(() => showingContext.value
  ? `${notices.value.length} update${notices.value.length === 1 ? '' : 's'}`
  : `${selected.value + 1} of ${displayNotices.value.length}`)
const showPager = computed(() => showingContext.value ? notices.value.length > 0 : displayNotices.value.length > 1)
const badgeCount = computed(() => notices.value.length)
const triggerLabel = computed(() => {
  if (expanded.value) return 'Minimize CDM Buddy'
  const updates = badgeCount.value ? `, ${badgeCount.value} update${badgeCount.value === 1 ? '' : 's'}` : ''
  return position.peeking.value ? `Show and open CDM Buddy${updates}` : `Open CDM Buddy${updates}. Drag to reposition.`
})
const statusText = computed(() => loading.value
  ? 'Checking for verified updates…'
  : notices.value.length
    ? `${notices.value.length} Portal update${notices.value.length === 1 ? '' : 's'}`
    : 'Ready with informational guidance')

function seenIds() {
  try { return JSON.parse(sessionStorage.getItem(seenKey.value) || '[]') }
  catch { return [] }
}

function markSeen(id) {
  sessionStorage.setItem(seenKey.value, JSON.stringify([...new Set([...seenIds(), id])]))
}

function pageIsBusy() {
  const active = document.activeElement
  const editing = active?.matches?.('input, textarea, select, [contenteditable="true"]')
  const activeForm = document.querySelector('form:focus-within, [data-buddy-sensitive="true"]')
  const modal = document.querySelector('dialog[open], [role="dialog"][aria-modal="true"]')
  const sensitiveRoute = route.name === 'student-admission-exam'
  return Boolean(editing || activeForm || sensitiveRoute || (expanded.value && isBlockingNotice.value) || (modal && modal !== panel.value))
}

function highestUnseenIndex() {
  const seen = seenIds()
  const index = displayNotices.value.findIndex(item => !seen.includes(item.id))
  return index >= 0 ? index : 0
}

function openNotice(reason = 'timer') {
  expanded.value = true
  openedAutomatically.value = reason !== 'manual'
  position.setPeek(false)
  liveMessage.value = `${notice.value.title}. ${notice.value.message}`
  greetingWave.value = reason === 'interaction' || reason === 'navigation'
  window.clearTimeout(waveTimer)
  waveTimer = window.setTimeout(() => { greetingWave.value = false }, 2400)
  scheduleMinimize()
}

let guidanceReady = false

function announceModule(module, reason = 'navigation') {
  const urgentIndex = notices.value.findIndex(item => item.priority === 'urgent' || (item.acknowledgement?.required && !item.acknowledgement?.acknowledged))
  const relevantIndex = notices.value.findIndex(item => noticeMatchesBuddyModule(item, module))
  if (authStore.currentRole === 'Student' && urgentIndex < 0) {
    contextNotice.value = fallbackNotice.value
    showingContext.value = true
  } else if (urgentIndex >= 0 || relevantIndex >= 0) {
    selected.value = urgentIndex >= 0 ? urgentIndex : relevantIndex
    showingContext.value = false
  } else {
    contextNotice.value = buddyGuidanceFor(module, authStore.currentRole, accountFirstName.value)
    showingContext.value = true
  }
  // On a phone the card would cover the screen the student just opened: wave instead,
  // and keep this screen's guidance ready for a tap. Urgent notices still open on their own.
  if (compact.value && !expanded.value) {
    guidanceReady = showingContext.value
    greetingWave.value = true
    window.clearTimeout(waveTimer)
    waveTimer = window.setTimeout(() => { greetingWave.value = false }, 2400)
    return
  }
  openNotice(reason)
}

const proactive = useBuddyProactive({
  accountKey,
  enabled: buddyVisible,
  muted,
  moduleKey,
  pageKey,
  repeatOnNavigation: computed(() => authStore.currentRole === 'Student'),
  isBusy: pageIsBusy,
  onOpen: announceModule,
})

const position = useBuddyPosition({
  accountKey,
  triggerRef: trigger,
  enabled: buddyVisible,
  onDragStart: () => {
    if (expanded.value && !isBlockingNotice.value) minimize(false)
    resetInactivity()
  },
})

const mascotState = computed(() => ({
  dragging: position.dragging.value,
  sleeping: sleeping.value && !expanded.value,
  greeting: greetingWave.value,
  curious: expanded.value && !greetingWave.value,
  attention: hasAttentionNotice.value && !expanded.value,
  hidden: pageHidden.value,
  peeking: position.peeking.value,
  positioned: position.initialized.value,
  [`dock-${position.dockSide.value}`]: true,
}))
const bubbleAbove = computed(() => position.position.value.y > (window.visualViewport?.height || window.innerHeight) / 2)

// On Android and narrow screens the card becomes a compact sheet spanning the screen width,
// placed above or below the mascot so it never covers the whole page.
const COMPACT_QUERY = '(max-width: 560px)'
const compactMedia = typeof window.matchMedia === 'function' ? window.matchMedia(COMPACT_QUERY) : null
const narrowScreen = ref(Boolean(compactMedia?.matches))
const compact = computed(() => clientPlatform === 'mobile' || narrowScreen.value)
function onCompactChange(event) { narrowScreen.value = event.matches }
const sheetStyle = computed(() => {
  if (!compact.value) return null
  const viewportHeight = window.visualViewport?.height || window.innerHeight
  const y = position.position.value.y
  const mascotHeight = trigger.value?.offsetHeight || 86
  if (bubbleAbove.value) {
    return { bottom: `${Math.max(8, viewportHeight - y + 8)}px`, maxHeight: `min(${Math.max(160, y - 16)}px, 58dvh)` }
  }
  const top = y + mascotHeight + 8
  return { top: `${top}px`, maxHeight: `min(${Math.max(160, viewportHeight - top - 12)}px, 58dvh)` }
})

function clearDisplayTimers() {
  window.clearTimeout(minimizeTimer)
  window.clearTimeout(peekTimer)
  window.clearTimeout(sleepTimer)
  window.clearTimeout(waveTimer)
}

function scheduleMinimize() {
  window.clearTimeout(minimizeTimer)
  if (!expanded.value || isAutoPersistent.value || interactionPaused.value || document.hidden) return
  minimizeStartedAt = Date.now()
  minimizeTimer = window.setTimeout(() => minimize(false), minimizeRemaining)
}

function pauseMinimize() {
  interactionPaused.value = true
  if (minimizeStartedAt) minimizeRemaining = Math.max(500, minimizeRemaining - (Date.now() - minimizeStartedAt))
  window.clearTimeout(minimizeTimer)
  minimizeStartedAt = 0
  resetInactivity()
}

function resumeMinimize() {
  interactionPaused.value = false
  scheduleMinimize()
}

function schedulePeek() {
  window.clearTimeout(peekTimer)
  if (expanded.value || hasAttentionNotice.value || !buddyVisible.value) return
  peekTimer = window.setTimeout(() => position.setPeek(true), PEEK_DELAY)
}

function resetInactivity() {
  sleeping.value = false
  window.clearTimeout(sleepTimer)
  if (!document.hidden) sleepTimer = window.setTimeout(() => { sleeping.value = true }, SLEEP_DELAY)
}

async function loadNotices(force = false) {
  if (!buddyVisible.value || (!force && loadedForAccount === accountKey.value)) return
  const requestedAccount = accountKey.value
  const requestGeneration = ++noticeLoadGeneration
  loadedForAccount = requestedAccount
  loading.value = true
  try {
    const data = await getPortalNotices()
    if (requestGeneration !== noticeLoadGeneration || accountKey.value !== requestedAccount) return
    notices.value = Array.isArray(data?.notices) ? data.notices : []
    if (expanded.value && notices.value.length) {
      if (!showingContext.value) {
        selected.value = highestUnseenIndex()
        liveMessage.value = `${notice.value.title}. ${notice.value.message}`
      }
    } else {
      const seen = seenIds()
      const importantUnseen = notices.value.some(item =>
        !seen.includes(item.id)
        && (item.priority === 'urgent' || (item.acknowledgement?.required && !item.acknowledgement?.acknowledged)),
      )
      if (importantUnseen && !muted.value && !pageIsBusy()) {
        selected.value = highestUnseenIndex()
        showingContext.value = false
        proactive.cancel()
        openNotice('notice')
      }
    }
  } catch {
    if (requestGeneration !== noticeLoadGeneration || accountKey.value !== requestedAccount) return
    loadedForAccount = null
    notices.value = []
  } finally {
    if (requestGeneration === noticeLoadGeneration) loading.value = false
  }
}

async function toggle() {
  if (!position.allowClick()) return
  if (loadedForAccount === null) void loadNotices()
  resetInactivity()
  position.setPeek(false)
  if (expanded.value) {
    minimize()
    return
  }
  // After a wave on a phone, the first tap shows the guidance for the screen just opened.
  showingContext.value = guidanceReady && Boolean(contextNotice.value)
  guidanceReady = false
  selected.value = Math.min(selected.value, displayNotices.value.length - 1)
  minimizeRemaining = AUTO_MINIMIZE_DELAY
  openNotice('manual')
  await nextTick()
  panel.value?.focus()
}

async function startPageTour() {
  if (!studentTour.value) return
  proactive.cancel()
  minimize(false)
  if (route.name === 'student-document-requests' || route.name === 'student-document-appointments') {
    window.dispatchEvent(new Event(STUDENT_DOCUMENT_REQUEST_TOUR_EVENT))
    return
  }
  await nextTick()
  trigger.value?.focus()
  tourOpen.value = true
}

function minimize(restoreFocus = true) {
  expanded.value = false
  openedAutomatically.value = false
  interactionPaused.value = false
  minimizeRemaining = AUTO_MINIMIZE_DELAY
  window.clearTimeout(minimizeTimer)
  minimizeStartedAt = 0
  schedulePeek()
  if (restoreFocus) nextTick(() => trigger.value?.focus())
}

function nextNotice() {
  showingContext.value = false
  selected.value = (selected.value + 1) % displayNotices.value.length
  markSeen(notice.value.id)
  minimizeRemaining = AUTO_MINIMIZE_DELAY
  liveMessage.value = `${notice.value.title}. ${notice.value.message}`
  scheduleMinimize()
}

function previousNotice() {
  showingContext.value = false
  selected.value = (selected.value - 1 + displayNotices.value.length) % displayNotices.value.length
  minimizeRemaining = AUTO_MINIMIZE_DELAY
  liveMessage.value = `${notice.value.title}. ${notice.value.message}`
  scheduleMinimize()
}

async function openShortcut(to) {
  minimize(false)
  await router.push(to)
}

function restoreMutePreference() {
  muted.value = localStorage.getItem(muteKey.value) === 'true'
}

function toggleMute() {
  muted.value = !muted.value
  localStorage.setItem(muteKey.value, String(muted.value))
  liveMessage.value = muted.value ? 'Automatic CDM Buddy messages muted.' : 'Automatic CDM Buddy messages unmuted.'
  if (muted.value && expanded.value && openedAutomatically.value && !isBlockingNotice.value) minimize(false)
}

async function acknowledge() {
  if (!notice.value.id.startsWith('campus-')) return
  acknowledging.value = true
  try {
    await acknowledgePortalNotice(notice.value.id.slice(7))
    notice.value.acknowledgement.acknowledged = true
    liveMessage.value = 'Notice acknowledged.'
    minimizeRemaining = AUTO_MINIMIZE_DELAY
    scheduleMinimize()
  } finally {
    acknowledging.value = false
  }
}

async function openTarget() {
  if (!notice.value.link) return
  minimize(false)
  await router.push(notice.value.link)
}

function onTriggerKeydown(event) {
  if (position.nudge(event)) resetInactivity()
}

function onGlobalKeydown(event) {
  resetInactivity()
  if (event.key === 'Escape' && expanded.value && !isBlockingNotice.value) minimize()
}

function onVisibilityChange() {
  pageHidden.value = document.hidden
  if (document.hidden) {
    pauseMinimize()
    window.clearTimeout(sleepTimer)
  } else {
    resumeMinimize()
    resetInactivity()
  }
}

function onFocusOut(event) {
  if (!panel.value?.contains(event.relatedTarget)) resumeMinimize()
}

watch(buddyVisible, visible => {
  if (visible) {
    void loadNotices()
    resetInactivity()
  } else {
    expanded.value = false
    position.setPeek(false)
    window.clearTimeout(minimizeTimer)
    window.clearTimeout(peekTimer)
  }
})
watch(accountKey, () => {
  loadedForAccount = null
  notices.value = []
  selected.value = 0
  showingContext.value = false
  contextNotice.value = null
  restoreMutePreference()
  void loadNotices(true)
})
watch(moduleKey, (module, previous) => {
  if (module && module !== previous && expanded.value && openedAutomatically.value && !isBlockingNotice.value) minimize(false)
})
watch(() => route.fullPath, () => { tourOpen.value = false })
watch(isAutoPersistent, persistent => { if (!persistent) scheduleMinimize() })

onMounted(() => {
  restoreMutePreference()
  window.addEventListener('keydown', onGlobalKeydown)
  window.addEventListener('pointerdown', resetInactivity, { passive: true })
  document.addEventListener('visibilitychange', onVisibilityChange)
  compactMedia?.addEventListener?.('change', onCompactChange)
  proactive.resetForAccount()
  void loadNotices()
  resetInactivity()
})
onBeforeUnmount(() => {
  noticeLoadGeneration++
  clearDisplayTimers()
  window.removeEventListener('keydown', onGlobalKeydown)
  window.removeEventListener('pointerdown', resetInactivity)
  document.removeEventListener('visibilitychange', onVisibilityChange)
  compactMedia?.removeEventListener?.('change', onCompactChange)
})
</script>


<template>
  <aside
    v-show="buddyVisible"
    class="cdm-buddy"
    :class="mascotState"
    :style="position.style.value"
    aria-label="CDM Buddy campus companion"
  >
    <p class="sr-only" aria-live="polite">{{ liveMessage }}</p>
    <Transition name="buddy-bubble">
      <section
        v-if="expanded"
        id="cdm-buddy-panel"
        ref="panel"
        class="buddy-card"
        :class="[{ above: bubbleAbove, compact }, `tone-${notice.priority === 'urgent' ? 'urgent' : notice.kind === 'official' ? 'official' : 'info'}`]"
        :style="sheetStyle"
        role="dialog"
        aria-modal="false"
        aria-labelledby="buddy-title"
        tabindex="-1"
        @mouseenter="pauseMinimize"
        @mouseleave="resumeMinimize"
        @focusin="pauseMinimize"
        @focusout="onFocusOut"
        @pointerdown="pauseMinimize"
      >
        <header class="buddy-head">
          <span class="buddy-avatar" aria-hidden="true">
            <svg viewBox="8 2 86 86"><path d="M27 31 Q17 57 29 73 Q49 91 72 71 Q85 53 73 30Z" fill="#f5c89e" stroke="#5c392b" stroke-width="2.5" /><path d="M23 41 Q27 15 53 17 Q76 18 79 42 Q63 36 55 28 Q46 44 23 41" fill="#513729" /><path d="M12 34 Q27 7 47 6 Q70 7 90 35 Q77 42 50 40 Q25 42 12 34" fill="#2e804a" stroke="#19472e" stroke-width="3" /><path d="M35 14 L45 5 L54 13 L62 7 L75 24 Q51 21 26 25Z" fill="#e5f6d4" /><ellipse cx="37" cy="53" rx="6" ry="8" fill="#392a22" /><ellipse cx="62" cy="53" rx="6" ry="8" fill="#392a22" /><circle cx="39" cy="50" r="2" fill="white" /><circle cx="64" cy="50" r="2" fill="white" /><path d="M42 68 Q50 77 59 68" fill="none" stroke="#943d39" stroke-width="3.5" stroke-linecap="round" /></svg>
          </span>
          <div class="buddy-id">
            <strong>CDM Buddy</strong>
            <span><i class="buddy-live" :class="{ busy: loading }" aria-hidden="true"></i>{{ statusText }}</span>
          </div>
          <div class="buddy-head-actions">
            <button
              class="icon-button"
              type="button"
              :aria-label="muted ? 'Unmute automatic CDM Buddy messages' : 'Mute automatic CDM Buddy messages'"
              :title="muted ? 'Unmute automatic messages' : 'Mute automatic messages'"
              :aria-pressed="muted"
              @click="toggleMute"
            >
              <svg v-if="muted" viewBox="0 0 24 24" aria-hidden="true"><path d="M13.7 21a2 2 0 0 1-3.4 0M18 8a6 6 0 0 0-9.3-5M6.3 6.3A6 6 0 0 0 6 8c0 7-3 7-3 9h14M3 3l18 18" /></svg>
              <svg v-else viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0" /></svg>
            </button>
            <button v-if="!isBlockingNotice" class="icon-button" type="button" aria-label="Close CDM Buddy message" title="Close" @click="minimize()">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" /></svg>
            </button>
          </div>
        </header>

        <div class="buddy-body">
          <span class="buddy-category" :class="[notice.kind, notice.priority]">
            <svg v-if="notice.kind === 'official'" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7 3v5c0 4.5-3 8.3-7 10-4-1.7-7-5.5-7-10V6l7-3Z" /><path d="m9 12 2 2 4-4" /></svg>
            <svg v-else viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 11v5M12 8h.01" /></svg>
            {{ notice.kind === 'official' ? 'Verified' : 'Info' }} · {{ categoryLabel }}
          </span>
          <h2 id="buddy-title">{{ notice.title }}</h2>
          <p class="buddy-message">{{ notice.message }}</p>
          <p v-if="notice.affected_scope" class="buddy-affected"><strong>Affected:</strong> {{ notice.affected_scope }}</p>
          <p v-if="notice.effective_at || notice.expires_at" class="buddy-period">
            Effective {{ notice.effective_at ? new Date(notice.effective_at).toLocaleString() : 'now' }}
            <template v-if="notice.expires_at"> until {{ new Date(notice.expires_at).toLocaleString() }}</template>
          </p>
          <div v-if="isBlockingNotice || notice.link || notice.attribution_url || studentTour" class="buddy-primary-actions">
            <button
              v-if="notice.acknowledgement?.required && !notice.acknowledgement?.acknowledged"
              class="primary-action"
              type="button"
              :disabled="acknowledging"
              @click="acknowledge"
            >{{ acknowledging ? 'Saving…' : 'Acknowledge' }}</button>
            <button v-if="notice.link" class="primary-action" type="button" @click="openTarget">
              {{ linkLabel }}<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
            </button>
            <a v-if="notice.attribution_url" class="secondary-action" :href="notice.attribution_url" target="_blank" rel="noopener noreferrer">Weather source</a>
            <button v-if="studentTour && !isBlockingNotice" class="buddy-tour-action" type="button" @click="startPageTour">Start page tour</button>
          </div>
          <nav v-if="shortcuts.length" class="buddy-shortcuts" aria-label="Quick links">
            <span>Jump to</span>
            <button v-for="item in shortcuts" :key="item.to" type="button" @click="openShortcut(item.to)">{{ item.label }}</button>
          </nav>
        </div>

        <footer class="buddy-foot">
          <small>{{ notice.source_label }}</small>
          <div v-if="showPager" class="buddy-pager">
            <button
              v-if="!showingContext"
              class="pager-button"
              type="button"
              aria-label="Show previous CDM Buddy notice"
              title="Previous notice"
              @click="previousNotice"
            ><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6" /></svg></button>
            <span>{{ pagerText }}</span>
            <button
              class="pager-button"
              type="button"
              aria-label="Show next CDM Buddy notice"
              title="Next notice"
              @click="nextNotice"
            ><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg></button>
          </div>
        </footer>
      </section>
    </Transition>

    <span v-if="!expanded && !position.peeking.value && !position.dragging.value" class="buddy-hint" aria-hidden="true">{{ badgeCount ? 'New updates' : 'Need a hand?' }}</span>
    <button
      ref="trigger"
      class="buddy-trigger"
      type="button"
      :aria-expanded="expanded"
      aria-controls="cdm-buddy-panel"
      :aria-label="triggerLabel"
      @click="toggle"
      @keydown="onTriggerKeydown"
      @pointerdown="position.onPointerDown"
      @pointermove="position.onPointerMove"
      @pointerup="position.onPointerUp"
      @pointercancel="position.onPointerUp"
    >
      <span v-if="badgeCount && !expanded" class="buddy-badge" :class="{ urgent: hasAttentionNotice }" aria-hidden="true">{{ badgeCount > 9 ? '9+' : badgeCount }}</span>
      <svg viewBox="0 0 100 112" role="img" aria-label="Smiling green mountain explorer mascot" xmlns="http://www.w3.org/2000/svg">
        <g class="mascot-body">
          <path d="M16 102 Q49 84 84 102 L87 110 H13Z" fill="#286b45"/>
          <path d="M35 70 L22 82 L29 103 L72 103 L78 82 L65 70" fill="#4d9d61" stroke="#19472e" stroke-width="3"/>
          <path d="M71 79 L84 91" stroke="#e9b288" stroke-width="10" stroke-linecap="round"/>
          <path d="M33 99 L31 110 M67 99 L69 110" stroke="#77563d" stroke-width="13" stroke-linecap="round"/>
        </g>
        <!-- One left arm: it hangs at his side and swings up from the shoulder to wave. -->
        <g class="mascot-wave-arm"><path d="M29 79 L16 93" stroke="#e9b288" stroke-width="10" stroke-linecap="round"/></g>
        <g class="mascot-head">
          <path d="M27 31 Q17 57 29 73 Q49 91 72 71 Q85 53 73 30Z" fill="#f5c89e" stroke="#5c392b" stroke-width="2.5"/>
          <path d="M23 41 Q27 15 53 17 Q76 18 79 42 Q63 36 55 28 Q46 44 23 41" fill="#513729"/>
          <path d="M12 34 Q27 7 47 6 Q70 7 90 35 Q77 42 50 40 Q25 42 12 34" fill="#2e804a" stroke="#19472e" stroke-width="3"/>
          <path d="M35 14 L45 5 L54 13 L62 7 L75 24 Q51 21 26 25Z" fill="#e5f6d4"/>
          <g class="mascot-eyes"><ellipse cx="37" cy="53" rx="6" ry="8" fill="#392a22"/><ellipse cx="62" cy="53" rx="6" ry="8" fill="#392a22"/><circle cx="39" cy="50" r="2" fill="white"/><circle cx="64" cy="50" r="2" fill="white"/></g>
          <path d="M42 68 Q50 77 59 68" fill="none" stroke="#943d39" stroke-width="3.5" stroke-linecap="round"/>
          <path d="M43 79 L50 86 L58 79" fill="none" stroke="#eaf2d8" stroke-width="3"/>
        </g>
      </svg>
      <span v-if="sleeping && !expanded" class="sleep-mark" aria-hidden="true"><b>z</b><b>z</b></span>
    </button>
  </aside>
  <GuidedTour v-if="studentTour" v-model="tourOpen" :title="studentTour.title" :steps="studentTour.steps" />
</template>

<style scoped>
.sr-only { clip: rect(0 0 0 0); clip-path: inset(50%); height: 1px; overflow: hidden; position: absolute; white-space: nowrap; width: 1px; }
.cdm-buddy { height: 100px; opacity: 0; pointer-events: none; position: fixed; transition: left .24s cubic-bezier(.2,.8,.2,1), top .24s cubic-bezier(.2,.8,.2,1), transform .24s ease, opacity .12s ease; width: 82px; z-index: 28; }
.cdm-buddy.positioned { opacity: 1; }
.cdm-buddy.dragging { transition: none; z-index: 40; }
.cdm-buddy.dragging .buddy-card { opacity: 0; pointer-events: none; }
.cdm-buddy.peeking.dock-right { transform: translateX(48px); }
.cdm-buddy.peeking.dock-left { transform: translateX(-48px); }
.cdm-buddy > * { pointer-events: auto; }

/* Mascot (original character) */
.buddy-trigger { align-items: center; background: transparent; border: 0; color: #165338; cursor: grab; display: grid; font: inherit; height: 100px; justify-items: center; padding: 0; position: relative; touch-action: none; user-select: none; width: 82px; }
.buddy-trigger::before { background: radial-gradient(ellipse, #dff5d8b8 0%, #dff5d840 48%, transparent 72%); border-radius: 50%; content: ''; inset: 24px 1px 2px; pointer-events: none; position: absolute; }
.buddy-trigger:active { cursor: grabbing; }
.buddy-trigger:focus-visible, .buddy-card button:focus-visible, .buddy-card a:focus-visible { outline: 3px solid #f4d35e; outline-offset: 3px; }
.buddy-trigger > svg { animation: buddy-float 4s ease-in-out infinite; display: block; filter: drop-shadow(0 8px 8px #123b2438); height: 94px; overflow: visible; position: relative; transform-origin: 50% 100%; width: 78px; }
.mascot-body { animation: buddy-breathe 3.2s ease-in-out infinite; transform-box: fill-box; transform-origin: center bottom; }
.mascot-head { transform-box: fill-box; transform-origin: center bottom; transition: transform .28s ease; }
.mascot-eyes { animation: buddy-blink 7s ease-in-out infinite; transform-box: fill-box; transform-origin: center; }
.mascot-wave-arm { transform-box: view-box; transform-origin: 29px 79px; }
.greeting .mascot-wave-arm { animation: buddy-wave 2.2s ease-in-out 1; }
.curious .mascot-head { transform: rotate(4deg) translateY(-1px); }
.attention .buddy-trigger { animation: buddy-attention 1.6s ease-in-out 2; }
.dragging .buddy-trigger svg { transform: rotate(-5deg) scale(.96); }
.sleeping .buddy-trigger svg { animation: none; transform: translateY(4px) scale(.98); }
.sleeping .mascot-eyes { animation: none; transform: scaleY(.14); }
.hidden .buddy-trigger svg, .hidden .mascot-body, .hidden .mascot-eyes { animation-play-state: paused; }
.buddy-badge { align-items: center; background: var(--website-emerald, #059669); border: 2.5px solid var(--website-surface-elevated, #fff); border-radius: 999px; box-shadow: 0 4px 10px #06281a40; color: var(--website-on-primary, #fff); display: inline-flex; font-size: .68rem; font-weight: 900; height: 22px; justify-content: center; min-width: 22px; padding: 0 5px; position: absolute; right: -4px; top: 2px; z-index: 2; }
/* The badge sits on the side facing the page, so it stays visible while Buddy peeks from the edge. */
.dock-right .buddy-badge { left: -4px; right: auto; }
.buddy-badge.urgent { animation: buddy-pulse 2s ease-out infinite; background: #c62828; color: #fff; }
.sleep-mark { color: var(--website-emerald, #2c6d48); font-weight: 900; pointer-events: none; position: absolute; right: 0; top: 4px; }
.sleep-mark b { animation: buddy-z 2.4s ease-in-out infinite; display: inline-block; font-size: .7rem; }
.sleep-mark b + b { animation-delay: .6s; font-size: .9rem; }
.buddy-hint { background: var(--website-surface-elevated, #fff); border: 1px solid var(--website-border, #dce6df); border-radius: 999px; bottom: 58px; box-shadow: 0 6px 18px #06281a26; color: var(--website-ink, #10251a); font-size: .7rem; font-weight: 800; opacity: 0; padding: 5px 10px; pointer-events: none; position: absolute; transform: translateX(6px); transition: opacity .2s ease, transform .2s ease; white-space: nowrap; }
.dock-right .buddy-hint { right: calc(100% + 2px); }
.dock-left .buddy-hint { left: calc(100% + 2px); transform: translateX(-6px); }
.cdm-buddy:has(.buddy-trigger:hover) .buddy-hint, .cdm-buddy:has(.buddy-trigger:focus-visible) .buddy-hint { opacity: 1; transform: none; }

/* Card */
.buddy-card { --tone: var(--website-emerald, #059669); backdrop-filter: blur(16px); background: var(--website-surface-elevated, #fff); border: 1px solid var(--website-border, #dce6df); border-radius: 18px; box-shadow: 0 22px 50px #06281a38, 0 2px 6px #06281a1a; color: var(--website-ink, #10251a); line-height: 1.45; max-height: min(520px, calc(100dvh - 130px)); overflow: auto; position: absolute; top: calc(100% + 10px); width: min(340px, calc(100vw - 28px)); }
.buddy-card::before { background: linear-gradient(90deg, var(--tone), color-mix(in srgb, var(--tone) 35%, transparent)); content: ''; display: block; height: 3px; }
.buddy-card.tone-urgent { --tone: var(--website-danger, #c62828); }
.buddy-card.tone-info { --tone: var(--website-info, #2563eb); }
.buddy-card.above { bottom: calc(100% + 10px); top: auto; }
.dock-right .buddy-card { right: 0; }.dock-left .buddy-card { left: 0; }
.buddy-head { align-items: center; background: color-mix(in srgb, var(--website-emerald, #059669) 7%, transparent); border-bottom: 1px solid var(--website-border, #dce6df); display: flex; gap: 10px; padding: 10px 10px 10px 12px; }
.buddy-avatar { background: color-mix(in srgb, var(--website-emerald, #059669) 16%, var(--website-surface-elevated, #fff)); border-radius: 50%; display: grid; flex: none; height: 34px; overflow: hidden; place-items: center; width: 34px; }
.buddy-avatar svg { height: 32px; width: 32px; }
.buddy-id { display: grid; flex: 1; gap: 1px; min-width: 0; }
.buddy-id strong { font-size: .84rem; line-height: 1.2; }
.buddy-id span { align-items: center; color: var(--website-muted, #607067); display: flex; font-size: .68rem; gap: 6px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.buddy-live { background: var(--website-emerald, #059669); border-radius: 50%; box-shadow: 0 0 0 3px color-mix(in srgb, var(--website-emerald, #059669) 22%, transparent); display: inline-block; flex: none; height: 7px; width: 7px; }
.buddy-live.busy { animation: buddy-pulse 1.4s ease-out infinite; background: var(--website-warning, #b45309); }
.buddy-head-actions { display: flex; gap: 2px; }
.icon-button { align-items: center; background: transparent; border: 0; border-radius: 10px; color: var(--website-muted, #607067); cursor: pointer; display: inline-flex; flex: 0 0 auto; height: 36px; justify-content: center; padding: 0; transition: background-color .15s ease, color .15s ease; width: 36px; }
.icon-button:hover { background: var(--website-hover, #eef5f0); color: var(--website-ink, #10251a); }
.icon-button[aria-pressed='true'] { color: var(--website-warning, #b45309); }
.icon-button svg, .pager-button svg, .primary-action svg, .buddy-category svg { fill: none; pointer-events: none; stroke: currentColor; stroke-linecap: round; stroke-linejoin: round; stroke-width: 2; }
.icon-button svg { height: 18px; width: 18px; }
.buddy-body { padding: 13px 15px 4px; }
.buddy-category { align-items: center; background: color-mix(in srgb, var(--tone) 12%, transparent); border-radius: 999px; color: color-mix(in srgb, var(--tone) 78%, var(--website-ink, #10251a)); display: inline-flex; font-size: .62rem; font-weight: 850; gap: 5px; letter-spacing: .05em; padding: 3px 9px 3px 7px; text-transform: uppercase; width: fit-content; }
.buddy-category svg { height: 12px; width: 12px; }
.buddy-body h2 { font-size: 1rem; font-weight: 800; letter-spacing: -.01em; line-height: 1.3; margin: 8px 0 4px; }
.buddy-message { color: color-mix(in srgb, var(--website-ink, #10251a) 82%, var(--website-muted, #607067)); font-size: .84rem; margin: 0 0 10px; }
.buddy-affected { background: color-mix(in srgb, var(--tone) 9%, transparent); border-left: 3px solid var(--tone); border-radius: 6px; font-size: .78rem; margin: -2px 0 10px; padding: 6px 9px; }
.buddy-affected strong { font-weight: 800; }
.buddy-period { color: var(--website-muted, #607067); font-size: .7rem; margin: -4px 0 10px; }
.buddy-primary-actions { align-items: center; display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 8px; }
.buddy-primary-actions a { text-decoration: none; }
.buddy-tour-action { background: var(--website-surface-soft, #f2f7f3); border: 1px solid var(--website-emerald, #059669); border-radius: 10px; color: var(--website-deep-green, #065f46); cursor: pointer; font: inherit; font-size: .76rem; font-weight: 800; min-height: 36px; padding: 0 13px; }
.buddy-tour-action:hover { background: color-mix(in srgb, var(--website-emerald, #059669) 12%, var(--website-surface-elevated, #fff)); }
.primary-action { align-items: center; background: var(--website-deep-green, #065f46); border: 0; border-radius: 10px; color: var(--website-on-primary, #fff); cursor: pointer; display: inline-flex; font: inherit; font-size: .76rem; font-weight: 800; gap: 6px; min-height: 36px; padding: 0 13px; transition: transform .15s ease, filter .15s ease; }
.primary-action:hover:not(:disabled) { filter: brightness(1.12); transform: translateY(-1px); }
.primary-action:disabled { cursor: progress; opacity: .7; }
.primary-action svg { height: 15px; width: 15px; }
.secondary-action { background: transparent; border: 0; color: var(--website-ink, #10251a); cursor: pointer; font: inherit; font-size: .72rem; font-weight: 750; padding: 4px 2px; text-decoration: underline; text-decoration-color: var(--website-emerald, #059669); text-underline-offset: 2px; }
.buddy-shortcuts { align-items: center; display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
.buddy-shortcuts > span { color: var(--website-muted, #607067); font-size: .66rem; font-weight: 800; letter-spacing: .05em; margin-right: 2px; text-transform: uppercase; width: 100%; }
.buddy-shortcuts button { background: var(--website-surface-soft, #f2f7f3); border: 1px solid var(--website-border, #dce6df); border-radius: 999px; color: var(--website-ink, #10251a); cursor: pointer; font: inherit; font-size: .72rem; font-weight: 750; min-height: 32px; padding: 0 11px; transition: border-color .15s ease, background-color .15s ease; }
.buddy-shortcuts button:hover { background: color-mix(in srgb, var(--website-emerald, #059669) 10%, transparent); border-color: var(--website-emerald, #059669); }
.buddy-foot { align-items: center; border-top: 1px solid var(--website-border, #dce6df); display: flex; gap: 8px; justify-content: space-between; min-height: 44px; padding: 4px 8px 4px 15px; }
.buddy-foot small { color: var(--website-muted, #607067); font-size: .66rem; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.buddy-pager { align-items: center; display: flex; flex: none; gap: 2px; }
.buddy-pager span { color: var(--website-muted, #607067); font-size: .7rem; font-variant-numeric: tabular-nums; font-weight: 750; min-width: 44px; text-align: center; }
.pager-button { align-items: center; background: transparent; border: 0; border-radius: 9px; color: var(--website-ink, #10251a); cursor: pointer; display: inline-flex; height: 34px; justify-content: center; padding: 0; transition: background-color .15s ease; width: 34px; }
.pager-button:hover { background: var(--website-hover, #eef5f0); }
.pager-button svg { height: 17px; width: 17px; }
/* Compact sheet: Android app and phone-width browsers */
.cdm-buddy:has(.buddy-card.compact) { transform: none; }
.buddy-card.compact { border-radius: 16px; left: calc(10px + env(safe-area-inset-left, 0px)); position: fixed; right: calc(10px + env(safe-area-inset-right, 0px)); width: auto; }
.buddy-card.compact:not(.above) { bottom: auto; }
.buddy-card.compact.above { top: auto; }
.buddy-card.compact .buddy-head { gap: 8px; padding: 6px 6px 6px 10px; }
.buddy-card.compact .buddy-avatar { height: 28px; width: 28px; }
.buddy-card.compact .buddy-avatar svg { height: 26px; width: 26px; }
.buddy-card.compact .buddy-body { padding: 9px 12px 2px; }
.buddy-card.compact .buddy-body h2 { font-size: .92rem; margin: 6px 0 3px; }
.buddy-card.compact .buddy-message { font-size: .8rem; margin-bottom: 8px; }
.buddy-card.compact .primary-action { min-height: 40px; }
.buddy-card.compact .buddy-shortcuts { flex-wrap: nowrap; overflow-x: auto; padding-bottom: 2px; scrollbar-width: none; }
.buddy-card.compact .buddy-shortcuts > span { display: none; }
.buddy-card.compact .buddy-shortcuts button { flex: none; min-height: 40px; }
.buddy-card.compact .buddy-foot { min-height: 40px; padding: 2px 4px 2px 12px; }
.buddy-card.compact .icon-button, .buddy-card.compact .pager-button { height: 40px; width: 40px; }
.buddy-bubble-enter-active, .buddy-bubble-leave-active { transition: opacity .2s ease, transform .24s cubic-bezier(.2,.8,.2,1); }
.buddy-bubble-enter-from, .buddy-bubble-leave-to { opacity: 0; transform: translateY(8px) scale(.96); }
.dock-right .buddy-card { transform-origin: bottom right; }.dock-left .buddy-card { transform-origin: bottom left; }
:global(html[data-student-theme='dark'].website-ui-2-client) .buddy-card { color-scheme: dark; }
@media (prefers-color-scheme: dark) { :global(html[data-student-theme='system'].website-ui-2-client) .buddy-card { color-scheme: dark; } }
@keyframes buddy-float { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-3px); } }
@keyframes buddy-breathe { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.015, .985); } }
@keyframes buddy-blink { 0%, 45%, 48%, 100% { transform: scaleY(1); } 46%, 47% { transform: scaleY(.12); } }
@keyframes buddy-wave { 0%, 100% { transform: rotate(0); } 18% { transform: rotate(96deg); } 30%, 54% { transform: rotate(78deg); } 42%, 66% { transform: rotate(106deg); } 82% { transform: rotate(92deg); } }
@keyframes buddy-attention { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }
@keyframes buddy-pulse { 0% { box-shadow: 0 0 0 0 #c6282866; } 70% { box-shadow: 0 0 0 8px #c6282800; } 100% { box-shadow: 0 0 0 0 #c6282800; } }
@keyframes buddy-z { 0%, 100% { opacity: .35; transform: translateY(0); } 50% { opacity: 1; transform: translateY(-4px); } }
@media (max-width: 520px) {
  .cdm-buddy { height: 86px; width: 70px; }.buddy-trigger { height: 86px; width: 70px; }.buddy-trigger > svg { height: 82px; width: 68px; }.buddy-hint { display: none; }.cdm-buddy.peeking.dock-right { transform: translateX(40px); }.cdm-buddy.peeking.dock-left { transform: translateX(-40px); }
}
@media (prefers-reduced-motion: reduce) {
  .cdm-buddy, .buddy-trigger, .buddy-trigger svg, .mascot-body, .mascot-head, .mascot-eyes, .mascot-wave-arm, .buddy-badge, .buddy-live, .sleep-mark b, .buddy-hint, .buddy-bubble-enter-active, .buddy-bubble-leave-active { animation: none !important; scroll-behavior: auto; transition-duration: .01ms !important; }
}
</style>
