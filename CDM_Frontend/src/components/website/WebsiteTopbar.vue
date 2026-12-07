<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, toRef, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { authorizedSearchDestinations, filterWebsiteDestinations, moveSearchSelection } from '../../config/websiteSearch'
import WebsiteUserAvatar from './WebsiteUserAvatar.vue'
import WebsiteNotificationBell from './WebsiteNotificationBell.vue'
import { NOTIFICATION_ROLES } from '../../config/enrollmentNotifications'
import { isRouteOnClient } from '../../config/clientPlatform'
import { usePortalThemeToggle } from '../../composables/usePortalThemeToggle'

const props = defineProps({
  title: { type: String, default: 'Dashboard' },
  moduleLabel: { type: String, default: 'CDM Portal' },
  modules: { type: Array, default: () => [] },
  displayName: { type: String, default: 'Portal User' },
  role: { type: String, default: '' },
  appearanceAccount: { type: [String, Number], default: null },
  initials: { type: String, default: 'CDM' },
  avatarUrl: { type: String, default: '' },
  avatarRevision: { type: Number, default: 0 },
  accountOpen: Boolean,
})
const emit = defineEmits(['open-navigation', 'toggle-account', 'open-profile', 'logout', 'theme-change'])
const router = useRouter()
const moduleIcon = computed(() => props.modules.find(module => module.label === props.moduleLabel)?.icon || 'M4 7h16M4 12h16M4 17h16')
const settingsRoute = computed(() => {
  const name = ({ Student: 'settings', Professor: 'professor-settings', 'Registrar Staff': 'registrar-settings', Admin: 'registrar-settings' })[props.role]
  return name && isRouteOnClient(router.resolve({ name })) ? name : null
})
const { effectiveDark, themeAction, toggleTheme } = usePortalThemeToggle(toRef(props, 'role'), toRef(props, 'appearanceAccount'), theme => emit('theme-change', theme))
const searchOpen = ref(false)
const notificationsOpen = ref(false)
const showNotifications = computed(() => NOTIFICATION_ROLES.includes(props.role))
const search = ref('')
const selectedResult = ref(-1)
const searchInput = ref(null)
const searchTrigger = ref(null)
const searchWrap = ref(null)
const closeSearch = (restoreFocus = false) => {
  if (!searchOpen.value) return
  searchOpen.value = false
  search.value = ''
  selectedResult.value = -1
  if (restoreFocus) nextTick(() => searchTrigger.value?.focus())
}
const destinations = computed(() => authorizedSearchDestinations(props.modules))
const results = computed(() => filterWebsiteDestinations(destinations.value, search.value, search.value.trim() ? 8 : 6))
const openSearch = () => {
  if (searchOpen.value) return closeSearch(true)
  if (props.accountOpen) emit('toggle-account')
  notificationsOpen.value = false
  searchOpen.value = true
  selectedResult.value = results.value.length ? 0 : -1
  nextTick(() => searchInput.value?.focus())
}
const clearSearch = () => {
  search.value = ''
  selectedResult.value = results.value.length ? 0 : -1
  nextTick(() => searchInput.value?.focus())
}
const selectDestination = async item => {
  if (!item) return
  await router.push(item.path || { name: item.name })
  closeSearch(false)
}
const handleSearchKeydown = event => {
  if (event.key === 'Escape') {
    event.preventDefault()
    closeSearch(true)
  } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    selectedResult.value = moveSearchSelection(selectedResult.value, event.key === 'ArrowDown' ? 'next' : 'previous', results.value.length)
  } else if (event.key === 'Enter' && selectedResult.value >= 0) {
    event.preventDefault()
    selectDestination(results.value[selectedResult.value])
  }
}
const toggleAccount = () => {
  if (!props.accountOpen && searchOpen.value) closeSearch(false)
  notificationsOpen.value = false
  emit('toggle-account')
}
const openSettings = () => {
  closeSearch(false)
  if (props.accountOpen) emit('toggle-account')
}
const handleOutsidePointer = event => {
  if (searchOpen.value && !searchWrap.value?.contains(event.target)) closeSearch(false)
}

// Only one topbar popover is open at a time.
watch(notificationsOpen, open => {
  if (!open) return
  closeSearch(false)
  if (props.accountOpen) emit('toggle-account')
})
watch(search, () => { selectedResult.value = results.value.length ? 0 : -1 })
watch(() => props.accountOpen, open => { if (open && searchOpen.value) closeSearch(false) })
onMounted(() => document.addEventListener('pointerdown', handleOutsidePointer))
onBeforeUnmount(() => document.removeEventListener('pointerdown', handleOutsidePointer))
</script>

<template>
  <header class="website-topbar" :class="{ 'search-active': searchOpen }" data-website-topbar="true">
    <button class="mobile-menu" type="button" aria-label="Open navigation menu" @click="$emit('open-navigation')">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" stroke-linecap="round" /></svg>
    </button>
    <div class="workspace-location">
      <span class="location-emblem" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path :d="moduleIcon" /></svg></span>
      <strong class="location-name">{{ title }}</strong>
    </div>
    <div class="topbar-actions">
      <div class="topbar-tools" role="group" aria-label="Workspace tools">
        <div ref="searchWrap" class="search-wrap" :class="{ open: searchOpen }">
          <div class="search-surface">
            <button v-if="!searchOpen" ref="searchTrigger" class="search-trigger" type="button" aria-expanded="false" aria-controls="website-search-popover" aria-label="Search portal destinations" title="Search portal" @click="openSearch">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4" stroke-linecap="round"/></svg>
            </button>
            <div v-else class="search-input-content">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4" stroke-linecap="round"/></svg>
              <label class="sr-only" for="website-route-search">Find an authorized portal destination</label>
              <input id="website-route-search" ref="searchInput" v-model="search" type="search" autocomplete="off" placeholder="Search portal" role="combobox" aria-autocomplete="list" aria-controls="website-search-results" :aria-expanded="searchOpen" :aria-activedescendant="selectedResult >= 0 ? `website-search-result-${selectedResult}` : undefined" @keydown="handleSearchKeydown" />
              <button type="button" :aria-label="search ? 'Clear search' : 'Close search'" :title="search ? 'Clear search' : 'Close search'" @click="search ? clearSearch() : closeSearch(true)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" stroke-linecap="round" /></svg>
              </button>
            </div>
          </div>
          <Transition name="search-results">
            <div v-if="searchOpen" id="website-search-popover" class="search-popover">
              <nav id="website-search-results" role="listbox" aria-label="Authorized portal destinations">
                <RouterLink v-for="(item, index) in results" :id="`website-search-result-${index}`" :key="item.name" :to="item.path" role="option" :aria-selected="selectedResult === index" :class="{ selected: selectedResult === index }" @mouseenter="selectedResult = index" @click="closeSearch(false)"><span>{{ item.label }}</span><small>{{ item.moduleLabel }}</small></RouterLink>
                <p v-if="!results.length" role="status">No matching authorized workspace.</p>
              </nav>
            </div>
          </Transition>
        </div>
        <WebsiteNotificationBell v-if="showNotifications" v-model:open="notificationsOpen" :role="role" />
        <RouterLink v-if="settingsRoute" class="icon-button settings-link" :to="{ name: settingsRoute }" :aria-current="router.currentRoute.value.name === settingsRoute ? 'page' : undefined" aria-label="Open settings" title="Settings" @click="openSettings">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h8m4 0h4M4 17h2m4 0h10" /><circle cx="14" cy="7" r="2" /><circle cx="8" cy="17" r="2" /></svg>
        </RouterLink>
        <button class="icon-button theme-toggle" type="button" :aria-label="themeAction" :aria-pressed="effectiveDark" :title="themeAction" @click="toggleTheme">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z" /></svg>
        </button>
      </div>
      <button class="account-trigger" type="button" :aria-expanded="accountOpen" aria-label="Open account actions" @click="toggleAccount">
        <span class="account-avatar"><WebsiteUserAvatar :src="avatarUrl" :initials="initials" :revision="avatarRevision" :label="`${displayName} profile picture`" /></span><span class="account-copy"><strong>{{ displayName }}</strong><small>{{ role }}</small></span><svg class="account-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 10 5 5 5-5" /></svg>
      </button>
      <div v-if="accountOpen" class="account-popover">
        <div class="account-identity">
          <span class="popover-avatar"><WebsiteUserAvatar :src="avatarUrl" :initials="initials" :revision="avatarRevision" :label="`${displayName} profile picture`" /></span>
          <p><strong>{{ displayName }}</strong><span>{{ role }} account</span></p>
        </div>
        <button v-if="role === 'Student'" type="button" @click="$emit('open-profile')">Profile</button>
        <button type="button" @click="$emit('logout')">Sign out</button>
      </div>
    </div>
  </header>
</template>

<style scoped>
.website-topbar { position: sticky; top: 10px; z-index: 30; min-height: 64px; display: flex; align-items: center; justify-content: space-between; gap: 18px; margin: 10px clamp(16px,2vw,28px) 0; padding: 8px clamp(16px,2vw,24px); border: 1px solid var(--website-border); border-radius: 16px; background: var(--website-surface-elevated); box-shadow: 0 5px 18px rgba(5,34,25,.055); }
.workspace-location { min-width: 0; flex: 1; display: flex; align-items: center; gap: 11px; }
.location-emblem { width: 38px; height: 38px; flex: 0 0 38px; display: grid; place-items: center; border: 1px solid color-mix(in srgb,var(--website-emerald) 18%,var(--website-border)); border-radius: 11px; background: color-mix(in srgb,var(--website-emerald) 8%,var(--website-surface-elevated)); color: var(--website-deep-green); }
.location-emblem svg { width: 19px; height: 19px; }
.location-name { min-width: 0; max-width: min(42vw,460px); overflow: hidden; color: var(--website-ink); font-size: 14px; font-weight: 720; letter-spacing: -.01em; text-overflow: ellipsis; white-space: nowrap; }
.topbar-actions { position: relative; flex-shrink: 0; display: flex; align-items: center; gap: 12px; }
.topbar-tools { display: flex; align-items: center; gap: 4px; padding-right: 12px; border-right: 1px solid var(--website-border); }
.topbar-tools .icon-button,.topbar-tools .search-surface { border-color: transparent; background: transparent; }
.topbar-tools .icon-button:hover,.topbar-tools .search-surface:hover,.topbar-tools .settings-link[aria-current='page'] { background: var(--website-surface-soft); }
.icon-button,.mobile-menu { width: 38px; height: 38px; display: grid; place-items: center; border: 1px solid var(--website-border); border-radius: 10px; background: var(--website-surface-elevated); color: var(--website-muted); cursor: pointer; text-decoration: none; }
.icon-button svg,.mobile-menu svg { width: 20px; height: 20px; }
.icon-button:hover,.mobile-menu:hover { color: var(--website-deep-green); border-color: rgba(5,150,105,.3); }
.settings-link[aria-current='page'] { color: var(--website-deep-green); }
.settings-link:focus-visible { outline: 2px solid var(--website-focus); outline-offset: 2px; }
.theme-toggle[aria-pressed='true'] { color: var(--website-emerald); border-color: color-mix(in srgb,var(--website-emerald) 45%,var(--website-border)); }
.theme-toggle:focus-visible { outline: 2px solid var(--website-focus); outline-offset: 2px; }
.mobile-menu { display: none; }
.search-wrap { position: relative; width: 38px; flex: 0 0 auto; transition: width 290ms cubic-bezier(.22,1,.36,1); }
.search-wrap.open { width: min(340px,38vw); }
.search-surface { width: 100%; height: 38px; overflow: hidden; border: 1px solid var(--website-border); border-radius: 10px; background: var(--website-surface-elevated); color: var(--website-muted); box-shadow: 0 0 0 0 transparent; transition: border-color 160ms ease,box-shadow 160ms ease; }
.search-wrap.open .search-surface { border-color: color-mix(in srgb,var(--website-emerald) 42%,var(--website-border)); box-shadow: 0 8px 22px rgba(4,32,23,.1); }
.search-wrap.open .search-surface:focus-within { border-color: var(--website-emerald); box-shadow: 0 0 0 3px color-mix(in srgb,var(--website-emerald) 22%,transparent),0 8px 22px rgba(4,32,23,.1); }
.search-trigger { width: 36px; height: 36px; display: grid; place-items: center; padding: 0; border: 0; background: transparent; color: inherit; cursor: pointer; }
.search-trigger svg,.search-input-content>svg { width: 20px; height: 20px; flex: 0 0 auto; }
.search-input-content { height: 36px; display: grid; grid-template-columns: 22px minmax(0,1fr) 32px; align-items: center; gap: 7px; padding: 0 4px 0 12px; animation: search-content-in 160ms ease both; }
.search-surface .search-input-content input,.search-surface .search-input-content input:focus,.search-surface .search-input-content input:focus-visible { appearance: none; min-width: 0; width: 100%; height: 38px; padding: 0; border: 0; border-radius: 0; outline: 0; background: transparent; box-shadow: none; color: var(--website-ink); font: inherit; font-size: 13px; caret-color: var(--website-emerald); }
.search-input-content input::placeholder { color: var(--website-muted); }
.search-input-content button { width: 32px; height: 32px; display: grid; place-items: center; padding: 0; border: 0; border-radius: 9px; background: transparent; color: var(--website-muted); cursor: pointer; }
.search-input-content button:hover { background: var(--website-hover); color: var(--website-ink); }
.search-input-content button svg { width: 17px; height: 17px; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0,0,0,0); clip-path: inset(50%); white-space: nowrap; }
@keyframes search-content-in { from { opacity: 0; } to { opacity: 1; } }
.account-trigger { min-height: 42px; display: grid; grid-template-columns: 36px minmax(0,auto) 16px; align-items: center; gap: 9px; padding: 3px 8px 3px 3px; border: 0; border-radius: 24px; background: transparent; color: var(--website-ink); cursor: pointer; transition: background-color 160ms ease; }
.account-trigger:hover,.account-trigger[aria-expanded='true'] { background: var(--website-surface-soft); }
.account-trigger:focus-visible,.search-trigger:focus-visible { outline: 2px solid var(--website-focus); outline-offset: 2px; }
.account-avatar { width: 36px; height: 36px; display: grid; place-items: center; overflow: hidden; border-radius: 50%; background: var(--website-deep-green); color: var(--website-on-primary); font-size: 11px; font-weight: 800; }
.account-copy { display: grid; min-width: 0; text-align: left; }
.account-copy strong { max-width: 150px; overflow: hidden; font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }
.account-copy small { color: var(--website-muted); font-size: 10px; }
.account-chevron { width: 15px; height: 15px; color: var(--website-muted); transition: transform 160ms ease; }
.account-trigger[aria-expanded='true'] .account-chevron { transform: rotate(180deg); }
.search-popover,.account-popover { position: absolute; top: calc(100% + 10px); right: 0; width: min(340px, calc(100vw - 24px)); padding: 14px; border: 1px solid var(--website-border); border-radius: 16px; background: var(--website-surface-elevated); color: var(--website-ink); box-shadow: var(--website-shadow); }
.search-popover { top: calc(100% + 9px); width: 100%; min-width: min(280px,calc(100vw - 24px)); transform-origin: top right; }
.search-popover nav { display: grid; gap: 3px; max-height: min(340px,calc(100vh - 100px)); overflow-y: auto; }
.search-popover a { display: flex; justify-content: space-between; gap: 12px; padding: 9px; border-radius: 9px; color: var(--website-ink); text-decoration: none; font-size: 13px; }
.search-popover a:hover,.search-popover a.selected { background: var(--website-hover); box-shadow: inset 3px 0 var(--website-gold); }
.search-popover a:focus-visible { outline: 2px solid var(--website-focus); outline-offset: -2px; }
.search-popover small,.search-popover p { color: var(--website-muted); }
.search-popover p { margin: 0; padding: 13px 10px; font-size: 12px; }
.search-results-enter-active,.search-results-leave-active { transition: opacity 150ms ease,transform 180ms cubic-bezier(.22,1,.36,1); }
.search-results-enter-from,.search-results-leave-to { opacity: 0; transform: translateY(-5px); }
.account-popover { width: 224px; display: grid; gap: 4px; padding: 9px; border: 0; border-radius: 16px; box-shadow: 0 14px 38px rgba(4,32,23,.16),0 2px 8px rgba(4,32,23,.06); }
.account-identity { display: grid; grid-template-columns: 40px minmax(0,1fr); align-items: center; gap: 10px; margin: 0 0 4px; padding: 9px 9px 12px; }
.popover-avatar { width: 40px; height: 40px; overflow: hidden; border-radius: 50%; font-size: 11px; }
.account-popover p { display: grid; gap: 2px; min-width: 0; margin: 0; }
.account-popover p strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.account-popover p span { color: var(--website-muted); font-size: 12px; }
.account-popover a,.account-popover button { min-height: 42px; display: flex; align-items: center; padding: 8px 10px; border: 0; border-radius: 9px; background: transparent; color: var(--website-ink); text-align: left; text-decoration: none; font: inherit; font-size: 13px; cursor: pointer; }
.account-popover a:hover,.account-popover button:hover { background: var(--website-hover); }
@media (max-width: 900px) { .website-topbar { top: 0; min-height: 64px; margin: 0; padding: 7px max(14px,env(safe-area-inset-right)) 7px max(14px,env(safe-area-inset-left)); border-top: 0; border-right: 0; border-left: 0; border-radius: 0; box-shadow: 0 4px 18px rgba(5,34,25,.045); } .mobile-menu { display: grid; } .location-emblem { width: 34px; height: 34px; flex-basis: 34px; } .account-copy,.account-chevron { display: none; } .account-trigger { min-height: 42px; grid-template-columns: 36px; padding: 3px; } .search-wrap.open { width: min(310px,40vw); } }
@media (max-width: 680px) { .website-topbar.search-active .workspace-location,.website-topbar.search-active .bell-wrap { display: none; } .website-topbar.search-active .topbar-actions { min-width: 0; flex: 1; justify-content: flex-end; } .website-topbar.search-active .theme-toggle,.website-topbar.search-active .settings-link { display: none; } .search-wrap.open { width: min(310px,calc(100vw - 130px)); } }
@media (max-width: 480px) { .website-topbar { gap: 8px; } .mobile-menu { flex-shrink: 0; } .workspace-location { gap: 8px; } .location-emblem { display: none; } .location-name { max-width: 100%; font-size: 12px; } .topbar-actions { gap: 6px; } .topbar-tools { gap: 0; padding-right: 5px; } .topbar-tools .icon-button,.search-wrap { width: 34px; } .search-wrap.open { width: min(280px,calc(100vw - 126px)); } .search-popover { min-width: 100%; } }
@media (prefers-reduced-motion: reduce) { .search-wrap,.search-surface,.search-results-enter-active,.search-results-leave-active { transition: none; } .search-input-content { animation: none; } }
</style>
