<script setup>
// Android app shell: app bar, sub-page tabs, bottom navigation and bottom sheets, instead of the
// Website's side rail and top bar. Pages are the same Vue screens the Website uses.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, toRef, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import CDMBuddy from '../components/CDMBuddy.vue'
import StepUpAuthModal from '../components/StepUpAuthModal.vue'
import BiometricOfferSheet from '../components/BiometricOfferSheet.vue'
import { startPushNotifications } from '../services/pushNotifications'
import { markBiometricAutoPromptUsed } from '../utils/biometricSignInRules'
import WebsiteNotificationBell from '../components/website/WebsiteNotificationBell.vue'
import WebsiteUserAvatar from '../components/website/WebsiteUserAvatar.vue'
import { WEBSITE_NAVIGATION_LAYOUT_EVENT } from '../composables/useWebsiteNavigation'
import { usePortalThemeToggle } from '../composables/usePortalThemeToggle'
import { isRouteOnClient } from '../config/clientPlatform'
import { NOTIFICATION_ROLES } from '../config/enrollmentNotifications'
import { STUDENT_DASHBOARD_PROFILE_EVENT } from '../config/studentDashboardProfile'
import { destinationContainsRouteName, destinationForModule, moduleContainsRoute, websiteModulesFromMenu } from '../config/websiteNavigation'
import { authorizedSearchDestinations, filterWebsiteDestinations } from '../config/websiteSearch'
import { apiClient } from '../services/apiClient'
import { menuPaths, prefetchScreens } from '../services/routePrefetch'
import { useAuthStore } from '../stores/authStore'
import { useNavigationStore } from '../stores/navigation'
import { useStudentProfileStore } from '../stores/studentProfile'

const MAX_TABS = 5
const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const navigationStore = useNavigationStore()
const studentProfile = useStudentProfileStore()
const sheet = ref('') // '' | 'more' | 'account'
const notificationsOpen = ref(false)
const subTabs = ref(null)

const role = computed(() => authStore.currentRole)
const accountKey = computed(() => authStore.currentUser?.id || authStore.currentUser?.username || 'session')
const displayName = computed(() => {
  const profile = authStore.currentUser?.profile
  const preferred = role.value === 'Student' ? studentProfile.preferredDisplayName : ''
  return preferred || [profile?.first_name, profile?.last_name].filter(Boolean).join(' ') || authStore.currentUser?.username || 'Portal User'
})
const initials = computed(() => displayName.value.split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]).join('').toUpperCase())
const modules = computed(() => websiteModulesFromMenu(navigationStore.menuItemsForRole(role.value, authStore.currentUser?.admission)))
// Five or fewer modules fit the bar; otherwise the first four plus "More".
const tabModules = computed(() => modules.value.length <= MAX_TABS ? modules.value : modules.value.slice(0, MAX_TABS - 1))
const moreModules = computed(() => modules.value.length <= MAX_TABS ? [] : modules.value.slice(MAX_TABS - 1))
const routeModule = computed(() => modules.value.find(module => moduleContainsRoute(module, route)) || null)
const moreActive = computed(() => moreModules.value.some(module => module === routeModule.value))
const subDestinations = computed(() => (routeModule.value?.destinations?.length > 1 ? routeModule.value.destinations : []))
const pageTitle = computed(() => route.meta.title || routeModule.value?.shortLabel || 'CDM Portal')
const showNotifications = computed(() => NOTIFICATION_ROLES.includes(role.value))
const settingsRoute = computed(() => {
  const name = ({ Student: 'settings', Professor: 'professor-settings' })[role.value]
  return name && isRouteOnClient(router.resolve({ name })) ? name : null
})
const { effectiveDark, toggleTheme } = usePortalThemeToggle(role, toRef(() => accountKey.value), (theme) => {
  if (role.value === 'Student') apiClient.patch('/student/settings/preferences', { appearance: theme }).catch(() => {})
})

const isTabActive = module => module === routeModule.value
const activeTabIndex = computed(() => {
  const index = tabModules.value.findIndex(isTabActive)
  return index >= 0 ? index : (moreActive.value ? tabModules.value.length : -1)
})
const tabCount = computed(() => tabModules.value.length + (moreModules.value.length ? 1 : 0))

// Sub-page tabs: one pill slides under the selected tab.
const subIndicator = ref({ left: 0, width: 0, visible: false })
const placeSubIndicator = () => {
  const active = subTabs.value?.querySelector('[aria-current="page"]')
  subIndicator.value = active ? { left: active.offsetLeft, width: active.offsetWidth, visible: true } : { ...subIndicator.value, visible: false }
}

// Search the pages this account may open (the same list as the Website's search).
const searchOpen = ref(false)
const searchQuery = ref('')
const searchInput = ref(null)
const searchDestinations = computed(() => authorizedSearchDestinations(modules.value))
// Before typing: one shortcut per section; while typing: the best matches.
const searchResults = computed(() => searchQuery.value.trim()
  ? filterWebsiteDestinations(searchDestinations.value, searchQuery.value, 12)
  : searchDestinations.value.filter((item, index, all) => all.findIndex(other => other.moduleLabel === item.moduleLabel) === index).slice(0, 8))
const moduleIcon = label => modules.value.find(module => module.label === label)?.icon
const openSearch = () => {
  sheet.value = ''
  notificationsOpen.value = false
  searchQuery.value = ''
  searchOpen.value = true
  nextTick(() => searchInput.value?.focus())
}
const closeSearch = () => { searchOpen.value = false; searchQuery.value = '' }
const openSearchResult = async (item) => {
  closeSearch()
  await router.push(item.path || { name: item.name })
}

// Screens slide forward or back depending on where the next page sits in the menu.
const screenTransition = ref('app-forward')
const screenOrder = (target) => {
  const moduleIndex = modules.value.findIndex(module => moduleContainsRoute(module, target))
  if (moduleIndex < 0) return -1
  const destinationIndex = (modules.value[moduleIndex].destinations || []).findIndex(destination => destinationContainsRouteName(destination, target.name) || destination.path === target.path)
  return moduleIndex * 100 + Math.max(destinationIndex, 0)
}

// The app bar lifts off the page once the page scrolls under it.
const scrolled = ref(false)
const handleScroll = () => { scrolled.value = window.scrollY > 4 }
const isDestinationActive = destination => destinationContainsRouteName(destination, route.name) || destination.path === route.path
const openModule = async (module) => {
  sheet.value = ''
  const target = destinationForModule(module)
  if (target && target !== route.path) await router.push(target)
}
const openSheet = (name) => { notificationsOpen.value = false; sheet.value = sheet.value === name ? '' : name }
const closeSheet = () => { sheet.value = '' }
const logout = async () => { sheet.value = ''; await authStore.signOut(router) }
const openProfile = async () => {
  sheet.value = ''
  if (route.name !== 'student-dashboard') await router.push({ name: 'student-dashboard' })
  await nextTick()
  window.dispatchEvent(new CustomEvent(STUDENT_DASHBOARD_PROFILE_EVENT, { detail: { expanded: true, focus: true } }))
}
const handleEscape = (event) => {
  if (event.key !== 'Escape') return
  if (searchOpen.value) closeSearch()
  else if (sheet.value) closeSheet()
}

// Keep the selected sub-page tab in view, with the pill under it.
watch(() => route.fullPath, () => {
  sheet.value = ''
  searchOpen.value = false
  nextTick(() => {
    subTabs.value?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'smooth' })
    placeSubIndicator()
  })
})
watch(subDestinations, () => nextTick(placeSubIndicator))

// A thin bar shows that a tap was received while the next screen opens.
const routeLoading = ref(false)
let loadingTimer
let navigating = false
const stopLoading = () => { navigating = false; window.clearTimeout(loadingTimer); routeLoading.value = false }
const removeStart = router.beforeEach((to, from) => {
  if (to.path !== from.path) {
    screenTransition.value = screenOrder(to) < screenOrder(from) ? 'app-back' : 'app-forward'
    navigating = true; window.clearTimeout(loadingTimer); loadingTimer = window.setTimeout(() => { routeLoading.value = true }, 120)
  }
})
const removeEnd = router.afterEach(stopLoading)
const removeError = router.onError(stopLoading)

onMounted(() => {
  // Off unless the app was built with Firebase (VITE_PUSH_ENABLED); see services/pushNotifications.js.
  startPushNotifications(router)
  // Already signed in: this launch needs no fingerprint prompt, and a later sign-out should not pop one.
  markBiometricAutoPromptUsed()
  // The page styles shared with the Website key off these classes.
  document.documentElement.classList.add('website-ui-2-client', 'website-academic-client', 'cdm-app-shell')
  window.addEventListener('keydown', handleEscape)
  window.addEventListener('scroll', handleScroll, { passive: true })
  window.addEventListener('resize', placeSubIndicator)
  nextTick(() => { window.dispatchEvent(new CustomEvent(WEBSITE_NAVIGATION_LAYOUT_EVENT)); placeSubIndicator() })
  router.isReady().then(() => window.setTimeout(() => {
    prefetchScreens(router, menuPaths(modules.value.flatMap(module => module.destinations?.length ? module.destinations : [module])), { isBusy: () => navigating })
  }, 2500))
})
onBeforeUnmount(() => {
  stopLoading(); removeStart(); removeEnd(); removeError()
  document.documentElement.classList.remove('website-ui-2-client', 'website-academic-client', 'cdm-app-shell')
  window.removeEventListener('keydown', handleEscape)
  window.removeEventListener('scroll', handleScroll)
  window.removeEventListener('resize', placeSubIndicator)
})
</script>

<template>
  <!-- website-ui-2-shell / website-academic-shell carry the theme tokens the shared page styles use. -->
  <div class="website-ui-2-shell website-academic-shell app-shell-android">
    <div v-if="routeLoading" class="app-progress" role="progressbar" aria-label="Opening page"><span></span></div>
    <StepUpAuthModal />
    <BiometricOfferSheet />

    <header class="app-bar" :class="{ scrolled }" data-website-topbar="true">
      <div class="app-bar-row">
        <Transition name="app-title" mode="out-in"><h1 :key="pageTitle" class="app-bar-title">{{ pageTitle }}</h1></Transition>
        <button class="app-bar-icon" type="button" aria-label="Search pages" :aria-expanded="searchOpen" @click="openSearch">
          <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
        </button>
        <WebsiteNotificationBell v-if="showNotifications" v-model:open="notificationsOpen" :role="role" />
        <button class="app-bar-avatar" type="button" :aria-expanded="sheet === 'account'" aria-haspopup="dialog" aria-label="Account" @click="openSheet('account')">
          <WebsiteUserAvatar :src="studentProfile.websiteAvatarUrl" :initials="initials" :revision="studentProfile.websiteAvatarRevision" />
        </button>
      </div>
      <nav v-if="subDestinations.length" ref="subTabs" class="app-sub-tabs" :aria-label="`${routeModule.shortLabel || routeModule.label} pages`">
        <span class="app-sub-tabs-indicator" :class="{ visible: subIndicator.visible }" :style="{ transform: `translateX(${subIndicator.left}px)`, width: `${subIndicator.width}px` }" aria-hidden="true"></span>
        <RouterLink v-for="destination in subDestinations" :key="destination.path" :to="destination.path" :aria-current="isDestinationActive(destination) ? 'page' : undefined">{{ destination.label }}</RouterLink>
      </nav>
    </header>

    <main class="app-content" :inert="Boolean(sheet) || searchOpen">
      <RouterView v-slot="{ Component, route: currentRoute }">
        <Transition :name="screenTransition">
          <div :key="currentRoute.path" class="website-route-view app-screen">
            <component :is="Component" />
          </div>
        </Transition>
      </RouterView>
    </main>

    <nav class="app-bottom-nav" aria-label="Main" data-buddy-obstacle="true" :style="{ '--tab-count': tabCount, '--tab-index': Math.max(activeTabIndex, 0) }">
      <span class="app-nav-indicator" :class="{ visible: activeTabIndex >= 0 }" aria-hidden="true"><span></span></span>
      <button v-for="module in tabModules" :key="module.name" type="button" :aria-current="isTabActive(module) ? 'page' : undefined" @click="openModule(module)">
        <span class="app-tab-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="module.icon" /></svg></span>
        <span class="app-tab-label">{{ module.shortLabel || module.label }}</span>
      </button>
      <button v-if="moreModules.length" type="button" :aria-current="moreActive ? 'page' : undefined" :aria-expanded="sheet === 'more'" aria-haspopup="dialog" @click="openSheet('more')">
        <span class="app-tab-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h.01M12 12h.01M19 12h.01" /></svg></span>
        <span class="app-tab-label">More</span>
      </button>
    </nav>

    <CDMBuddy />

    <Transition name="app-search">
      <div v-if="searchOpen" class="app-search" role="dialog" aria-modal="true" aria-label="Search pages">
        <div class="app-search-bar">
          <button type="button" class="app-bar-icon" aria-label="Close search" @click="closeSearch">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6" /></svg>
          </button>
          <label class="app-sr-only" for="app-search-input">Search pages</label>
          <input id="app-search-input" ref="searchInput" class="app-search-field" v-model="searchQuery" type="search" enterkeyhint="go" autocomplete="off" placeholder="Search grades, enrollment, documents…" @keydown.enter.prevent="searchResults[0] && openSearchResult(searchResults[0])" />
          <button v-if="searchQuery" type="button" class="app-bar-icon" aria-label="Clear search" @click="searchQuery = ''; searchInput?.focus()">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" /></svg>
          </button>
        </div>
        <p class="app-search-label">{{ searchQuery.trim() ? 'Results' : 'Jump to' }}</p>
        <TransitionGroup v-if="searchResults.length" tag="ul" name="app-search-item" class="app-search-results">
          <li v-for="(item, index) in searchResults" :key="item.name + item.path" :style="{ '--i': index }">
            <button type="button" @click="openSearchResult(item)">
              <span class="app-search-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="moduleIcon(item.moduleLabel) || 'M4 6h16M4 12h16M4 18h10'" /></svg></span>
              <span class="app-search-text"><strong>{{ item.label }}</strong><small>{{ item.moduleLabel }}</small></span>
              <svg class="app-search-go" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6" /></svg>
            </button>
          </li>
        </TransitionGroup>
        <p v-else class="app-search-empty">No page matches “{{ searchQuery.trim() }}”.</p>
      </div>
    </Transition>

    <Transition name="app-sheet">
      <div v-if="sheet" class="app-sheet-backdrop" @click.self="closeSheet">
        <section v-if="sheet === 'account'" class="app-sheet" role="dialog" aria-modal="true" aria-label="Account">
          <span class="app-sheet-handle" aria-hidden="true"></span>
          <div class="app-account">
            <WebsiteUserAvatar :src="studentProfile.websiteAvatarUrl" :initials="initials" :revision="studentProfile.websiteAvatarRevision" />
            <div><strong>{{ displayName }}</strong><small>{{ role }}</small></div>
          </div>
          <div class="app-sheet-list">
            <button v-if="role === 'Student'" type="button" @click="openProfile"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9a7 7 0 0 1 14 0" /></svg>My profile</button>
            <RouterLink v-if="settingsRoute" :to="{ name: settingsRoute }" @click="closeSheet"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Zm0-12v2m0 13v2m8.5-8.5h-2m-13 0h-2m15.28-6.28-1.42 1.42M6.64 17.36l-1.42 1.42m13.56 0-1.42-1.42M6.64 6.64 5.22 5.22" /></svg>Settings</RouterLink>
            <button type="button" role="switch" :aria-checked="effectiveDark" @click="toggleTheme"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4 8 8 0 1 0 20 14.5Z" /></svg>Dark mode<span class="app-switch" :class="{ on: effectiveDark }" aria-hidden="true"></span></button>
            <button type="button" class="danger" @click="logout"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h10" /></svg>Sign out</button>
          </div>
        </section>
        <section v-else class="app-sheet" role="dialog" aria-modal="true" aria-label="More">
          <span class="app-sheet-handle" aria-hidden="true"></span>
          <div v-for="module in moreModules" :key="module.name" class="app-sheet-group">
            <p>{{ module.shortLabel || module.label }}</p>
            <div class="app-sheet-list">
              <RouterLink v-for="destination in module.destinations" :key="destination.path" :to="destination.path" :aria-current="isDestinationActive(destination) ? 'page' : undefined" @click="closeSheet">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="module.icon" /></svg>{{ destination.label }}
              </RouterLink>
            </div>
          </div>
        </section>
      </div>
    </Transition>
  </div>
</template>

<style scoped>
.app-shell-android { --app-bar-h: 56px; --app-nav-h: 68px; min-height: 100dvh; background: var(--website-canvas); color: var(--website-ink); }
.app-progress { position: fixed; inset: 0 0 auto; z-index: 130; height: 3px; overflow: hidden; pointer-events: none; }
.app-progress span { display: block; width: 40%; height: 100%; background: var(--website-emerald, #059669); animation: app-progress 900ms cubic-bezier(.4,0,.2,1) infinite; }
@keyframes app-progress { from { transform: translateX(-100%); } to { transform: translateX(250%); } }

/* Springy motion shared by the tab pills and the bottom bar. */
.app-shell-android { --app-spring: cubic-bezier(.34, 1.36, .64, 1); --app-ease: cubic-bezier(.2, 0, 0, 1); }

.app-bar { position: sticky; top: 0; z-index: 60; padding-top: env(safe-area-inset-top); background: var(--website-canvas); transition: box-shadow 220ms ease, background-color 220ms ease; }
.app-bar.scrolled { background: var(--website-surface, #fff); box-shadow: 0 6px 22px rgba(0, 0, 0, .16); }
.app-bar-row { height: var(--app-bar-h); display: flex; align-items: center; gap: 2px; padding: 0 8px 0 18px; }
.app-bar-title { flex: 1; min-width: 0; margin: 0; overflow: hidden; color: var(--website-ink); font-size: 1.28rem; font-weight: 800; letter-spacing: -.02em; text-overflow: ellipsis; white-space: nowrap; }
.app-title-enter-active { transition: opacity 200ms ease, transform 260ms var(--app-ease); }
.app-title-leave-active { transition: opacity 90ms ease; }
.app-title-enter-from { opacity: 0; transform: translateY(6px); }
.app-title-leave-to { opacity: 0; }
.app-bar-icon { width: 44px; height: 44px; flex: none; display: grid; place-items: center; border: 0; border-radius: 50%; padding: 0; background: transparent; color: var(--website-ink); transition: background-color 160ms ease, transform 140ms ease; }
.app-bar-icon:active { background: var(--website-hover, rgba(127, 127, 127, .14)); transform: scale(.92); }
.app-bar-icon svg { width: 22px; height: 22px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.app-bar-avatar { width: 44px; height: 44px; display: grid; place-items: center; border: 0; border-radius: 50%; padding: 0; background: transparent; transition: transform 140ms ease; }
.app-bar-avatar:active { transform: scale(.92); }
.app-bar-avatar :deep(.website-user-avatar), .app-bar-avatar :deep(img) { width: 34px; height: 34px; box-shadow: 0 0 0 2px var(--website-canvas), 0 0 0 4px color-mix(in srgb, var(--website-emerald, #059669) 70%, transparent); }

/* Sub-page tabs: a track with one glowing pill that slides to the selected tab. */
.app-sub-tabs { position: relative; display: flex; gap: 2px; margin: 0 14px 10px; padding: 4px; overflow-x: auto; border-radius: 999px; background: color-mix(in srgb, var(--website-ink) 7%, transparent); scrollbar-width: none; scroll-snap-type: x proximity; }
.app-sub-tabs::-webkit-scrollbar { display: none; }
.app-sub-tabs-indicator { position: absolute; top: 4px; bottom: 4px; left: 0; z-index: 0; border-radius: 999px; background: linear-gradient(135deg, var(--website-emerald, #059669), color-mix(in srgb, var(--website-emerald, #059669) 70%, #0b3b2b)); box-shadow: 0 6px 16px color-mix(in srgb, var(--website-emerald, #059669) 40%, transparent); opacity: 0; transition: transform 420ms var(--app-spring), width 420ms var(--app-spring), opacity 200ms ease; }
.app-sub-tabs-indicator.visible { opacity: 1; }
.app-sub-tabs a { position: relative; z-index: 1; flex: 1 0 auto; min-height: 36px; display: inline-flex; align-items: center; justify-content: center; border-radius: 999px; padding: 0 16px; color: var(--website-muted); font-size: .84rem; font-weight: 700; text-decoration: none; white-space: nowrap; scroll-snap-align: center; transition: color 240ms ease, transform 140ms ease; }
.app-sub-tabs a:active { transform: scale(.95); }
.app-sub-tabs a[aria-current='page'] { color: #fff; }

/* Screens slide toward the direction of travel; both screens share one grid cell. */
.app-content { display: grid; grid-template-columns: minmax(0, 1fr); align-items: start; overflow-x: clip; padding-bottom: calc(var(--app-nav-h) + env(safe-area-inset-bottom)); }
.app-screen.website-route-view { grid-area: 1 / 1; width: 100%; min-width: 0; min-height: calc(100dvh - var(--app-bar-h) - var(--app-nav-h)); padding: 6px 16px 28px; }
.app-forward-enter-active, .app-back-enter-active { transition: opacity 220ms ease, transform 340ms var(--app-ease); }
.app-forward-leave-active, .app-back-leave-active { transition: opacity 140ms ease, transform 200ms ease-in; pointer-events: none; }
.app-forward-enter-from { opacity: 0; transform: translateX(32px); }
.app-forward-leave-to { opacity: 0; transform: translateX(-20px); }
.app-back-enter-from { opacity: 0; transform: translateX(-32px); }
.app-back-leave-to { opacity: 0; transform: translateX(20px); }

/* Bottom bar: a pill glides behind the selected icon, which pops when chosen. */
.app-bottom-nav { position: fixed; inset: auto 0 0; z-index: 70; display: flex; height: calc(var(--app-nav-h) + env(safe-area-inset-bottom)); padding-bottom: env(safe-area-inset-bottom); background: var(--website-surface, #fff); box-shadow: 0 -8px 30px rgba(0, 0, 0, .14); }
.app-nav-indicator { position: absolute; top: 9px; left: 0; width: calc(100% / var(--tab-count, 5)); height: 32px; display: grid; place-items: center; opacity: 0; pointer-events: none; transform: translateX(calc(var(--tab-index, 0) * 100%)); transition: transform 460ms var(--app-spring), opacity 200ms ease; }
.app-nav-indicator.visible { opacity: 1; }
.app-nav-indicator span { width: 62px; height: 32px; border-radius: 999px; background: color-mix(in srgb, var(--website-emerald, #059669) 22%, transparent); }
.app-bottom-nav button { position: relative; z-index: 1; flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; border: 0; padding: 0 2px; background: transparent; color: var(--website-muted); font: inherit; cursor: pointer; transition: color 200ms ease; }
.app-tab-icon { width: 62px; height: 32px; display: grid; place-items: center; border-radius: 999px; transition: transform 160ms ease; }
.app-bottom-nav button:active .app-tab-icon { transform: scale(.88); }
.app-tab-icon svg { width: 22px; height: 22px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
.app-tab-label { max-width: 100%; overflow: hidden; font-size: .72rem; font-weight: 600; text-overflow: ellipsis; white-space: nowrap; transition: font-weight 200ms ease; }
.app-bottom-nav button[aria-current='page'] { color: var(--website-ink); }
.app-bottom-nav button[aria-current='page'] .app-tab-icon { color: var(--website-emerald-strong, var(--website-emerald, #059669)); animation: app-tab-pop 420ms var(--app-spring); }
.app-bottom-nav button[aria-current='page'] .app-tab-icon svg { stroke-width: 2.2; }
.app-bottom-nav button[aria-current='page'] .app-tab-label { font-weight: 800; }
@keyframes app-tab-pop { 0% { transform: scale(.8); } 60% { transform: scale(1.12) translateY(-2px); } 100% { transform: none; } }

/* Full-screen search, dropping in from the app bar. */
.app-search { position: fixed; inset: 0; z-index: 150; display: flex; flex-direction: column; width: auto; max-width: none; height: auto; max-height: none; margin: 0; border-radius: 0; padding-top: env(safe-area-inset-top); background: var(--website-canvas); color: var(--website-ink); }
.app-sr-only { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
.app-search-bar { display: flex; align-items: center; gap: 4px; margin: 8px 10px 4px; padding: 2px 4px; border-radius: 999px; background: color-mix(in srgb, var(--website-ink) 8%, transparent); }
.app-search-bar .app-search-field, .app-search-bar .app-search-field:focus { background: transparent !important; border: 0 !important; box-shadow: none !important; flex: 1; min-width: 0; height: 48px; border: 0; outline: 0; padding: 0 4px; background: transparent; box-shadow: none; color: var(--website-ink); font: inherit; font-size: 16px; caret-color: var(--website-emerald, #059669); }
.app-search-bar input::placeholder { color: var(--website-muted); }
.app-search-bar input::-webkit-search-cancel-button { display: none; }
.app-search-label { margin: 16px 22px 6px; color: var(--website-muted); font-size: .72rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; }
.app-search-results { flex: 1; margin: 0; padding: 0 10px calc(20px + env(safe-area-inset-bottom)); overflow-y: auto; list-style: none; }
.app-search-results button { width: 100%; min-height: 62px; display: flex; align-items: center; gap: 14px; border: 0; border-radius: 18px; padding: 8px 12px; background: transparent; color: inherit; font: inherit; text-align: left; transition: background-color 140ms ease, transform 140ms ease; }
.app-search-results button:active { background: var(--website-hover, rgba(127, 127, 127, .12)); transform: scale(.98); }
.app-search-icon { width: 42px; height: 42px; flex: none; display: grid; place-items: center; border-radius: 14px; background: color-mix(in srgb, var(--website-emerald, #059669) 16%, transparent); color: var(--website-emerald-strong, var(--website-emerald, #059669)); }
.app-search-icon svg, .app-search-go { width: 20px; height: 20px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
.app-search-text { min-width: 0; flex: 1; display: grid; gap: 2px; }
.app-search-text strong { overflow: hidden; font-size: .98rem; font-weight: 700; text-overflow: ellipsis; white-space: nowrap; }
.app-search-text small { color: var(--website-muted); font-size: .8rem; }
.app-search-go { flex: none; color: var(--website-muted); }
.app-search-empty { margin: 30px 24px; color: var(--website-muted); text-align: center; }
.app-search-enter-active { transition: opacity 200ms ease, transform 300ms var(--app-ease); }
.app-search-leave-active { transition: opacity 150ms ease, transform 180ms ease-in; }
.app-search-enter-from, .app-search-leave-to { opacity: 0; transform: translateY(-14px); }
.app-search-item-enter-active { transition: opacity 220ms ease, transform 300ms var(--app-ease); transition-delay: calc(var(--i, 0) * 28ms); }
.app-search-item-enter-from { opacity: 0; transform: translateY(10px); }
.app-search-item-leave-active { display: none; }

.app-sheet-backdrop { position: fixed; inset: 0; z-index: 140; display: flex; align-items: flex-end; background: rgba(0, 0, 0, .42); }
.app-sheet { width: 100%; max-width: none; margin: 0; max-height: 82dvh; overflow-y: auto; border-radius: 26px 26px 0 0; padding: 8px 12px calc(16px + env(safe-area-inset-bottom)); background: var(--website-surface, #fff); color: var(--website-ink); box-shadow: 0 -12px 40px rgba(0, 0, 0, .2); }
.app-sheet-handle { width: 36px; height: 4px; display: block; margin: 4px auto 14px; border-radius: 4px; background: var(--website-border); }
.app-account { display: flex; align-items: center; gap: 14px; padding: 4px 8px 16px; border-bottom: 1px solid var(--website-border); margin-bottom: 8px; }
.app-account :deep(.website-user-avatar), .app-account :deep(img) { width: 52px; height: 52px; flex: none; border-radius: 50%; overflow: hidden; }
.app-account strong, .app-account small { display: block; }
.app-account strong { font-size: 1.05rem; }
.app-account small { margin-top: 2px; color: var(--website-muted); font-size: .82rem; }
.app-sheet-group > p { margin: 10px 12px 4px; color: var(--website-muted); font-size: .72rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
.app-sheet-list { display: grid; }
.app-sheet-list :is(button, a) { min-height: 52px; display: flex; align-items: center; gap: 16px; border: 0; border-radius: 14px; padding: 0 12px; background: transparent; color: var(--website-ink); font: inherit; font-size: .95rem; font-weight: 550; text-align: left; text-decoration: none; }
.app-sheet-list :is(button, a)[aria-current='page'] { background: color-mix(in srgb, var(--website-emerald, #059669) 14%, transparent); }
.app-sheet-list svg { width: 22px; height: 22px; flex: none; fill: none; stroke: var(--website-muted); stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
.app-sheet-list .danger, .app-sheet-list .danger svg { color: var(--website-danger, #c0392b); stroke: currentColor; }
.app-switch { position: relative; width: 44px; height: 26px; flex: none; margin-left: auto; border-radius: 999px; background: var(--website-border); transition: background-color 160ms ease; }
.app-switch::after { content: ''; position: absolute; top: 3px; left: 3px; width: 20px; height: 20px; border-radius: 50%; background: var(--website-surface, #fff); box-shadow: 0 1px 3px rgba(0, 0, 0, .3); transition: transform 160ms ease; }
.app-switch.on { background: var(--website-emerald, #059669); }
.app-switch.on::after { transform: translateX(18px); }
.app-sheet-enter-active, .app-sheet-leave-active { transition: background-color 200ms ease; }
.app-sheet-enter-active .app-sheet, .app-sheet-leave-active .app-sheet { transition: transform 240ms cubic-bezier(.2,0,0,1); }
.app-sheet-enter-from, .app-sheet-leave-to { background-color: transparent; }
.app-sheet-enter-from .app-sheet, .app-sheet-leave-to .app-sheet { transform: translateY(100%); }
@media (prefers-reduced-motion: reduce) {
  .app-forward-enter-active, .app-forward-leave-active, .app-back-enter-active, .app-back-leave-active, .app-sheet-enter-active .app-sheet, .app-sheet-leave-active .app-sheet,
  .app-search-enter-active, .app-search-leave-active, .app-search-item-enter-active, .app-sub-tabs-indicator, .app-nav-indicator, .app-title-enter-active { transition: none; }
  .app-bottom-nav button[aria-current='page'] .app-tab-icon { animation: none; }
  .app-progress span { animation: none; width: 100%; opacity: .6; }
}
</style>

<style src="../assets/styles/website-ui-2.css"></style>
<style src="../assets/styles/emerald-academic-web.css"></style>
<style src="../assets/styles/website-academic-modules.css"></style>
<style src="../assets/styles/mobile-app-shell.css"></style>
