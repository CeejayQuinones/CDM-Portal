<script setup>
// Topbar bell for Student and Professor accounts: unread badge and a dropdown with every notification.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { apiClient } from '../../services/apiClient'
import { notificationAge, notificationMeta } from '../../config/enrollmentNotifications'

const props = defineProps({ role: { type: String, required: true }, open: Boolean })
const emit = defineEmits(['update:open'])
const API = '/enrollment/academic/notifications'
const REFRESH_MS = 60_000
// Moving between screens reuses a recent count instead of asking the server again.
const ROUTE_REFRESH_MS = 30_000

const router = useRouter()
const items = ref([])
const unread = ref(0)
const page = ref(1)
const lastPage = ref(1)
const filter = ref('all')
const loading = ref(false)
const error = ref('')
const wrap = ref(null)
const trigger = ref(null)
const now = ref(Date.now())
let sequence = 0
let timer
let loadedAt = 0

const badge = computed(() => unread.value > 9 ? '9+' : String(unread.value))
const label = computed(() => unread.value ? `Notifications, ${unread.value} unread` : 'Notifications')
const rows = computed(() => items.value.map(item => ({ ...item, meta: notificationMeta(item, props.role), age: notificationAge(item.created_at, now.value) })))

async function load(more = false) {
  const current = ++sequence
  loading.value = true
  error.value = ''
  try {
    const response = await apiClient.get(API, { params: { page: more ? page.value + 1 : 1, filter: filter.value } })
    if (current !== sequence) return
    const result = response.data.data
    items.value = more ? [...items.value, ...result.data] : result.data
    page.value = result.current_page
    lastPage.value = result.last_page || 1
    unread.value = Number(response.data.unread_count ?? result.data.filter(item => !item.read_at).length)
    now.value = Date.now()
    loadedAt = now.value
  } catch {
    if (current === sequence) error.value = 'Notifications are temporarily unavailable.'
  } finally {
    if (current === sequence) loading.value = false
  }
}

async function markRead(item) {
  if (item.read_at) return
  const previous = item.read_at
  item.read_at = new Date().toISOString()
  unread.value = Math.max(0, unread.value - 1)
  if (filter.value === 'unread') items.value = items.value.filter(row => row.id !== item.id)
  try {
    await apiClient.patch(`${API}/${item.id}/read`)
  } catch {
    item.read_at = previous
    unread.value += 1
    error.value = 'Could not mark this notification as read.'
  }
}

async function markAllRead() {
  if (!unread.value) return
  const snapshot = items.value.map(item => ({ ...item }))
  const count = unread.value
  items.value = filter.value === 'unread' ? [] : items.value.map(item => ({ ...item, read_at: item.read_at || new Date().toISOString() }))
  unread.value = 0
  try {
    await apiClient.patch(`${API}/read-all`)
  } catch {
    items.value = snapshot
    unread.value = count
    error.value = 'Could not mark notifications as read.'
  }
}

async function openItem(item) {
  markRead(item)
  close(false)
  if (item.meta.link) await router.push(item.meta.link)
}

function toggle() {
  if (props.open) return close(true)
  emit('update:open', true)
  load()
}
function close(restoreFocus) {
  if (!props.open) return
  emit('update:open', false)
  if (restoreFocus) nextTick(() => trigger.value?.focus())
}
function setFilter(value) {
  if (filter.value === value) return
  filter.value = value
  load()
}
const handleOutside = event => { if (props.open && !wrap.value?.contains(event.target)) close(false) }
const handleKey = event => { if (props.open && event.key === 'Escape') { event.preventDefault(); close(true) } }
const refreshCount = () => { if (document.visibilityState === 'visible' && !props.open) load() }

watch(() => router.currentRoute.value.path, () => { if (!props.open && Date.now() - loadedAt >= ROUTE_REFRESH_MS) load() })
onMounted(() => {
  load()
  timer = setInterval(refreshCount, REFRESH_MS)
  document.addEventListener('pointerdown', handleOutside)
  document.addEventListener('keydown', handleKey)
  document.addEventListener('visibilitychange', refreshCount)
})
onBeforeUnmount(() => {
  sequence++
  clearInterval(timer)
  document.removeEventListener('pointerdown', handleOutside)
  document.removeEventListener('keydown', handleKey)
  document.removeEventListener('visibilitychange', refreshCount)
})
</script>

<template>
  <div ref="wrap" class="bell-wrap">
    <button ref="trigger" class="icon-button bell-trigger" type="button" :aria-label="label" :title="label" :aria-expanded="open ? 'true' : 'false'" aria-controls="website-notifications" @click="toggle">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9a6 6 0 1 1 12 0c0 5 2 6.5 2 6.5H4S6 14 6 9Z" /><path d="M10 19a2 2 0 0 0 4 0" /></svg>
      <span v-if="unread" class="bell-badge" aria-hidden="true">{{ badge }}</span>
    </button>
    <Transition name="bell-panel">
      <section v-if="open" id="website-notifications" class="bell-panel" aria-labelledby="website-notifications-title">
        <header class="bell-head">
          <h2 id="website-notifications-title">Notifications</h2>
          <button type="button" class="bell-text-button" :disabled="!unread" @click="markAllRead">Mark all as read</button>
        </header>
        <div class="bell-filters" role="group" aria-label="Show notifications">
          <button type="button" :aria-pressed="filter === 'all' ? 'true' : 'false'" @click="setFilter('all')">All</button>
          <button type="button" :aria-pressed="filter === 'unread' ? 'true' : 'false'" @click="setFilter('unread')">Unread<span v-if="unread" class="bell-filter-count">{{ unread }}</span></button>
        </div>
        <p v-if="error" class="bell-note is-error" role="alert">{{ error }}</p>
        <p v-if="loading && !items.length" class="bell-note" role="status">Loading notifications…</p>
        <p v-else-if="!items.length && !error" class="bell-note">{{ filter === 'unread' ? 'You’re all caught up.' : 'No notifications yet.' }}</p>
        <ul v-if="items.length" class="bell-list">
          <li v-for="item in rows" :key="item.id" :class="{ 'is-unread': !item.read_at }">
            <button type="button" class="bell-item" @click="openItem(item)">
              <span class="bell-marker" :class="`is-${item.meta.tone}`" aria-hidden="true" />
              <span class="bell-copy">
                <strong>{{ item.meta.title }}<span v-if="!item.read_at" class="bell-sr"> (unread)</span></strong>
                <span>{{ item.data?.message }}</span>
                <small>{{ item.age }}</small>
              </span>
            </button>
            <button v-if="!item.read_at" type="button" class="bell-read" :aria-label="`Mark “${item.meta.title}” as read`" title="Mark as read" @click="markRead(item)">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4.5 4.5L19 7" /></svg>
            </button>
          </li>
        </ul>
        <button v-if="page < lastPage" type="button" class="bell-more" :disabled="loading" @click="load(true)">{{ loading ? 'Loading…' : 'Show older notifications' }}</button>
      </section>
    </Transition>
  </div>
</template>

<style scoped>
.bell-wrap { position: relative; }
.icon-button { position: relative; width: 38px; height: 38px; display: grid; place-items: center; border: 1px solid transparent; border-radius: 10px; background: transparent; color: var(--website-muted); cursor: pointer; }
.icon-button svg { width: 20px; height: 20px; }
.icon-button:hover, .icon-button[aria-expanded='true'] { background: var(--website-surface-soft); color: var(--website-deep-green); }
.icon-button:focus-visible { outline: 2px solid var(--website-focus); outline-offset: 2px; }
.bell-badge { position: absolute; top: 3px; right: 2px; min-width: 17px; height: 17px; padding: 0 4px; box-sizing: border-box; display: grid; place-items: center; border: 2px solid var(--website-surface-elevated); border-radius: 999px; background: #c62828; color: #fff; font-size: 10px; font-weight: 800; line-height: 1; }
.bell-panel { position: absolute; top: calc(100% + 10px); right: -8px; z-index: 40; width: min(380px, calc(100vw - 24px)); display: grid; max-height: min(520px, calc(100vh - 96px)); grid-template-rows: auto auto auto minmax(0, 1fr) auto; border: 1px solid var(--website-border); border-radius: 16px; background: var(--website-surface-elevated); color: var(--website-ink); box-shadow: 0 14px 38px rgba(4,32,23,.16), 0 2px 8px rgba(4,32,23,.06); overflow: hidden; }
.bell-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 16px 8px; }
.bell-head h2 { margin: 0; font-size: 15px; }
.bell-text-button, .bell-more { border: 0; background: transparent; color: var(--website-deep-green); font: inherit; font-size: 12px; font-weight: 700; cursor: pointer; }
.bell-text-button:disabled { color: var(--website-muted); cursor: default; }
.bell-filters { display: flex; gap: 6px; padding: 0 16px 10px; border-bottom: 1px solid var(--website-border); }
.bell-filters button { min-height: 30px; padding: 0 12px; border: 1px solid var(--website-border); border-radius: 999px; background: transparent; color: var(--website-muted); font: inherit; font-size: 12px; font-weight: 700; cursor: pointer; }
.bell-filters button[aria-pressed='true'] { border-color: var(--website-deep-green); background: color-mix(in srgb, var(--website-emerald) 12%, transparent); color: var(--website-deep-green); }
.bell-filter-count { display: inline-block; min-width: 18px; margin-left: 6px; padding: 1px 5px; border-radius: 999px; background: var(--website-surface-soft); color: var(--website-ink); font-size: 11px; line-height: 16px; text-align: center; }
.bell-note { margin: 0; padding: 22px 16px; color: var(--website-muted); font-size: 13px; text-align: center; }
.bell-note.is-error { color: var(--website-danger); padding: 10px 16px; text-align: left; }
.bell-list { margin: 0; padding: 4px 0; list-style: none; overflow-y: auto; }
.bell-list li { position: relative; display: flex; align-items: flex-start; }
.bell-list li + li { border-top: 1px solid color-mix(in srgb, var(--website-border) 70%, transparent); }
.bell-list li.is-unread { background: color-mix(in srgb, var(--website-emerald) 7%, transparent); }
.bell-item { flex: 1; min-width: 0; display: grid; grid-template-columns: 10px minmax(0, 1fr); gap: 10px; padding: 12px 8px 12px 16px; border: 0; background: transparent; color: inherit; text-align: left; font: inherit; cursor: pointer; }
.bell-item:hover { background: var(--website-hover); }
.bell-item:focus-visible, .bell-read:focus-visible, .bell-filters button:focus-visible, .bell-text-button:focus-visible, .bell-more:focus-visible { outline: 2px solid var(--website-focus); outline-offset: -2px; }
.bell-marker { width: 8px; height: 8px; margin-top: 6px; border-radius: 50%; background: var(--website-border-strong, var(--website-border)); }
li.is-unread .bell-marker.is-info { background: var(--website-info, #1d5c9c); }
li.is-unread .bell-marker.is-good { background: var(--website-emerald); }
li.is-unread .bell-marker.is-warn { background: var(--website-warning, #b7791f); }
.bell-copy { display: grid; gap: 2px; min-width: 0; }
.bell-copy strong { font-size: 13px; }
li:not(.is-unread) .bell-copy strong { font-weight: 600; color: var(--website-muted); }
.bell-copy > span { color: var(--website-ink); font-size: 13px; line-height: 1.4; }
li:not(.is-unread) .bell-copy > span { color: var(--website-muted); }
.bell-copy small { color: var(--website-muted); font-size: 11px; }
.bell-read { flex: none; width: 32px; height: 32px; margin: 10px 10px 0 0; display: grid; place-items: center; border: 0; border-radius: 8px; background: transparent; color: var(--website-muted); cursor: pointer; }
.bell-read:hover { background: var(--website-hover); color: var(--website-deep-green); }
.bell-read svg { width: 16px; height: 16px; }
.bell-more { padding: 12px; border-top: 1px solid var(--website-border); }
.bell-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.bell-panel-enter-active, .bell-panel-leave-active { transition: opacity 150ms ease, transform 180ms cubic-bezier(.22,1,.36,1); }
.bell-panel-enter-from, .bell-panel-leave-to { opacity: 0; transform: translateY(-5px); }
@media (max-width: 480px) { .icon-button { width: 34px; } .bell-panel { position: fixed; top: 70px; right: 12px; left: 12px; width: auto; } }
@media (prefers-reduced-motion: reduce) { .bell-panel-enter-active, .bell-panel-leave-active { transition: none; } }
</style>
