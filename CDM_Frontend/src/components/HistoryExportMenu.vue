<script setup>
import { nextTick, onBeforeUnmount, ref } from 'vue'
import { apiClient } from '../services/apiClient'
import { EXPORT_FORMATS, downloadHistoryExport, exportErrorMessage } from '../services/historyExport'

// One "Export" button for every history screen: PDF, Excel or CSV of exactly what the
// current filters show. The server builds the file and checks the same access as the screen.
const props = defineProps({
  endpoint: { type: String, required: true },
  // The screen's current filters; a function is read at the moment of export.
  params: { type: [Object, Function], default: () => ({}) },
  disabled: { type: Boolean, default: false },
  label: { type: String, default: 'Export' },
  formats: { type: Array, default: () => EXPORT_FORMATS.map(format => format.value) },
})

const open = ref(false)
const busy = ref('')
const status = ref('')
const error = ref('')
const root = ref(null)
const trigger = ref(null)
const menu = ref(null)
const menuStyle = ref({})
const choices = EXPORT_FORMATS.filter(format => props.formats.includes(format.value))
let hideTimer = null

function showStatus(text, { hideAfter = 0 } = {}) {
  globalThis.clearTimeout(hideTimer)
  status.value = text
  if (hideAfter) hideTimer = globalThis.setTimeout(() => { status.value = '' }, hideAfter)
}

// The menu is drawn over the page (not inside the panel), so a panel that hides its overflow
// cannot cut it off. It opens below the button, or above it when there is no room below.
const MENU_HEIGHT = 190

function placeMenu() {
  const box = trigger.value?.getBoundingClientRect()
  if (!box) return
  const right = `${Math.max(8, window.innerWidth - box.right)}px`
  menuStyle.value = box.bottom + MENU_HEIGHT + 8 > window.innerHeight && box.top > MENU_HEIGHT + 8
    ? { right, bottom: `${window.innerHeight - box.top + 6}px` }
    : { right, top: `${box.bottom + 6}px` }
}

function listen(on) {
  const method = on ? 'addEventListener' : 'removeEventListener'
  document[method]('pointerdown', onOutside, true)
  window[method]('resize', onViewportChange)
  window[method]('scroll', onViewportChange, true)
}

function close({ focus = false } = {}) {
  open.value = false
  listen(false)
  if (focus) trigger.value?.focus()
}

function onOutside(event) {
  if (!root.value?.contains(event.target) && !menu.value?.contains(event.target)) close()
}

function onViewportChange(event) {
  // Scrolling inside the menu itself is fine; anything else moves the button away.
  if (event?.type === 'scroll' && menu.value?.contains(event.target)) return
  close()
}

async function toggle() {
  if (open.value) return close()
  placeMenu()
  open.value = true
  error.value = ''
  showStatus('')
  listen(true)
  await nextTick()
  menu.value?.querySelector('button')?.focus()
}

function onMenuKey(event) {
  const items = [...(menu.value?.querySelectorAll('button') || [])]
  const index = items.indexOf(document.activeElement)
  if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close({ focus: true }) }
  else if (event.key === 'ArrowDown') { event.preventDefault(); items[(index + 1) % items.length]?.focus() }
  else if (event.key === 'ArrowUp') { event.preventDefault(); items[(index - 1 + items.length) % items.length]?.focus() }
  else if (event.key === 'Tab') close()
}

async function choose(format) {
  close({ focus: true })
  busy.value = format.value
  showStatus(`Preparing ${format.label}…`)
  error.value = ''
  try {
    const params = typeof props.params === 'function' ? props.params() : props.params
    const { filename, truncatedAt } = await downloadHistoryExport(props.endpoint, format.value, params, { client: apiClient })
    if (truncatedAt) showStatus(`${filename} includes the first ${truncatedAt.toLocaleString()} rows. Narrow the filters, or use Excel or CSV for the full list.`, { hideAfter: 15000 })
    else showStatus(`${filename} is ready.`, { hideAfter: 6000 })
  } catch (err) {
    showStatus('')
    error.value = await exportErrorMessage(err)
  } finally {
    busy.value = ''
  }
}

onBeforeUnmount(() => {
  listen(false)
  globalThis.clearTimeout(hideTimer)
})
</script>

<template>
  <div ref="root" class="history-export">
    <button
      ref="trigger"
      type="button"
      class="history-export-trigger"
      aria-haspopup="menu"
      :aria-expanded="open ? 'true' : 'false'"
      :disabled="disabled || Boolean(busy)"
      @click="toggle"
    >
      <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 3v9m0 0-3.5-3.5M10 12l3.5-3.5M4 14v2.5h12V14" /></svg>
      <span>{{ busy ? 'Preparing…' : label }}</span>
    </button>
    <Teleport to="body">
      <div v-if="open" ref="menu" class="history-export-menu" :style="menuStyle" role="menu" :aria-label="`${label} as`" @keydown="onMenuKey">
        <button v-for="format in choices" :key="format.value" type="button" role="menuitem" @click="choose(format)">
          <strong>{{ format.label }}</strong>
          <small>{{ format.hint }}</small>
        </button>
      </div>
      <!-- Progress and results appear in the corner of the window, where no panel can hide them. -->
      <div class="history-export-notices">
        <p v-if="error" class="history-export-note is-error" role="alert">
          <span>{{ error }}</span>
          <button type="button" aria-label="Dismiss export message" @click="error = ''">×</button>
        </p>
        <p class="history-export-note" :class="{ 'is-empty': !status }" role="status">{{ status }}</p>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.history-export {
  position: relative;
  display: inline-flex;
}

.history-export-trigger {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  min-height: 38px;
  padding: 0 14px;
  border: 1px solid var(--accent, #106a2e);
  border-radius: 8px;
  background: var(--bg-surface, #fff);
  color: var(--accent, #106a2e);
  font: inherit;
  font-size: 0.86rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}

.history-export-trigger:hover:not(:disabled),
.history-export-trigger[aria-expanded='true'] {
  background: var(--accent, #106a2e);
  color: var(--text-on-accent, #fff);
}

.history-export-trigger:focus-visible,
.history-export-menu button:focus-visible {
  outline: 2px solid var(--accent, #106a2e);
  outline-offset: 2px;
}

.history-export-trigger:disabled {
  cursor: not-allowed;
  opacity: 0.6;
}

.history-export-trigger svg {
  width: 16px;
  height: 16px;
  fill: none;
  stroke: currentColor;
  stroke-width: 1.8;
  stroke-linecap: round;
  stroke-linejoin: round;
}

.history-export-menu {
  position: fixed;
  z-index: 1300;
  display: grid;
  min-width: 230px;
  padding: 6px;
  border: 1px solid var(--border-color, #d6ddd8);
  border-radius: 10px;
  background: var(--bg-surface, #fff);
  box-shadow: 0 14px 30px rgb(10 40 25 / 18%);
}

.history-export-menu button {
  display: grid;
  gap: 2px;
  padding: 9px 11px;
  border: 0;
  border-radius: 7px;
  background: transparent;
  color: var(--text-primary, #1f1f1f);
  font: inherit;
  text-align: left;
  cursor: pointer;
}

.history-export-menu button:hover,
.history-export-menu button:focus-visible {
  background: var(--bg-surface-alt, #f1f5f2);
}

.history-export-menu strong {
  font-size: 0.88rem;
}

.history-export-menu small {
  color: var(--text-muted, #5e665f);
  font-size: 0.75rem;
}

.history-export-notices {
  position: fixed;
  right: 18px;
  bottom: 18px;
  z-index: 1300;
  display: grid;
  justify-items: end;
  gap: 8px;
  pointer-events: none;
}

.history-export-note {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  max-width: 380px;
  margin: 0;
  padding: 10px 12px;
  pointer-events: auto;
  border: 1px solid var(--border-color, #d6ddd8);
  border-radius: 8px;
  background: var(--bg-surface, #fff);
  box-shadow: 0 8px 20px rgb(10 40 25 / 12%);
  color: var(--text-primary, #1f1f1f);
  font-size: 0.75rem;
  line-height: 1.4;
  text-align: left;
}

.history-export-note.is-empty {
  display: none;
}

.history-export-note.is-error {
  border-color: color-mix(in srgb, var(--danger, #9c2222) 45%, transparent);
  color: var(--danger, #9c2222);
  font-weight: 650;
}

.history-export-note button {
  flex: none;
  width: 24px;
  height: 24px;
  padding: 0;
  border: 0;
  border-radius: 6px;
  background: transparent;
  color: inherit;
  font-size: 1.1rem;
  line-height: 1;
  cursor: pointer;
}

.history-export-note button:hover {
  background: var(--bg-surface-alt, #f1f5f2);
}
</style>
