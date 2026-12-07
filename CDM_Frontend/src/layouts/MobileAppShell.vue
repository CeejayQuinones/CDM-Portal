<script setup>
// Android app shell: app bar, sub-page tabs, bottom navigation and bottom sheets, instead of the
// Website's side rail and top bar. Pages are the same Vue screens the Website uses.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, toRef, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import CDMBuddy from '../components/CDMBuddy.vue'
import StepUpAuthModal from '../components/StepUpAuthModal.vue'
import WebsiteNotificationBell from '../components/website/WebsiteNotificationBell.vue'
import WebsiteUserAvatar from '../components/website/WebsiteUserAvatar.vue'
import { WEBSITE_NAVIGATION_LAYOUT_EVENT } from '../composables/useWebsiteNavigation'
import { usePortalThemeToggle } from '../composables/usePortalThemeToggle'
import { isRouteOnClient } from '../config/clientPlatform'
import { NOTIFICATION_ROLES } from '../config/enrollmentNotifications'
import { STUDENT_DASHBOARD_PROFILE_EVENT } from '../config/studentDashboardProfile'
import { destinationContainsRouteName, destinationForModule, moduleContainsRoute, websiteModulesFromMenu } from '../config/websiteNavigation'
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
const handleEscape = (event) => { if (event.key === 'Escape' && sheet.value) closeSheet() }

// Keep the selected sub-page tab in view.
watch(() => route.fullPath, () => {
  sheet.value = ''
  nextTick(() => subTabs.value?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest', inline: 'center' }))
})

// A thin bar shows that a tap was received while the next screen opens.
const routeLoading = ref(false)
let loadingTimer
let navigating = false
const stopLoading = () => { navigating = false; window.clearTimeout(loadingTimer); routeLoading.value = false }
const removeStart = router.beforeEach((to, from) => {
  if (to.path !== from.path) { navigating = true; window.clearTimeout(loadingTimer); loadingTimer = window.setTimeout(() => { routeLoading.value = true }, 120) }
})
const removeEnd = router.afterEach(stopLoading)
const removeError = router.onError(stopLoading)

onMounted(() => {
  // The page styles shared with the Website key off these classes.
  document.documentElement.classList.add('website-ui-2-client', 'website-academic-client', 'cdm-app-shell')
  window.addEventListener('keydown', handleEscape)
  nextTick(() => window.dispatchEvent(new CustomEvent(WEBSITE_NAVIGATION_LAYOUT_EVENT)))
  router.isReady().then(() => window.setTimeout(() => {
    prefetchScreens(router, menuPaths(modules.value.flatMap(module => module.destinations?.length ? module.destinations : [module])), { isBusy: () => navigating })
  }, 2500))
})
onBeforeUnmount(() => {
  stopLoading(); removeStart(); removeEnd(); removeError()
  document.documentElement.classList.remove('website-ui-2-client', 'website-academic-client', 'cdm-app-shell')
  window.removeEventListener('keydown', handleEscape)
})
</script>

<template>
  <!-- website-ui-2-shell / website-academic-shell carry the theme tokens the shared page styles use. -->
  <div class="website-ui-2-shell website-academic-shell app-shell-android">
    <div v-if="routeLoading" class="app-progress" role="progressbar" aria-label="Opening page"><span></span></div>
    <StepUpAuthModal />

    <header class="app-bar" data-website-topbar="true">
      <div class="app-bar-row">
        <h1 class="app-bar-title">{{ pageTitle }}</h1>
        <WebsiteNotificationBell v-if="showNotifications" v-model:open="notificationsOpen" :role="role" />
        <button class="app-bar-avatar" type="button" :aria-expanded="sheet === 'account'" aria-haspopup="dialog" aria-label="Account" @click="openSheet('account')">
          <WebsiteUserAvatar :src="studentProfile.websiteAvatarUrl" :initials="initials" :revision="studentProfile.websiteAvatarRevision" />
        </button>
      </div>
      <nav v-if="subDestinations.length" ref="subTabs" class="app-sub-tabs" :aria-label="`${routeModule.shortLabel || routeModule.label} pages`">
        <RouterLink v-for="destination in subDestinations" :key="destination.path" :to="destination.path" :aria-current="isDestinationActive(destination) ? 'page' : undefined">{{ destination.label }}</RouterLink>
      </nav>
    </header>

    <main class="app-content" :inert="Boolean(sheet)">
      <RouterView v-slot="{ Component, route: currentRoute }">
        <Transition name="app-screen">
          <div :key="currentRoute.path" class="website-route-view app-screen">
            <component :is="Component" />
          </div>
        </Transition>
      </RouterView>
    </main>

    <nav class="app-bottom-nav" aria-label="Main" data-buddy-obstacle="true">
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

.app-bar { position: sticky; top: 0; z-index: 60; background: var(--website-surface, #fff); border-bottom: 1px solid var(--website-border); }
.app-bar-row { height: var(--app-bar-h); display: flex; align-items: center; gap: 6px; padding: 0 8px 0 18px; }
.app-bar-title { flex: 1; min-width: 0; margin: 0; overflow: hidden; color: var(--website-ink); font-size: 1.2rem; font-weight: 700; letter-spacing: -.01em; text-overflow: ellipsis; white-space: nowrap; }
.app-bar-avatar { width: 44px; height: 44px; display: grid; place-items: center; border: 0; border-radius: 50%; padding: 0; background: transparent; }
.app-bar-avatar :deep(.website-user-avatar), .app-bar-avatar :deep(img) { width: 34px; height: 34px; }
.app-sub-tabs { display: flex; gap: 8px; overflow-x: auto; padding: 0 16px 10px; scrollbar-width: none; scroll-snap-type: x proximity; }
.app-sub-tabs::-webkit-scrollbar { display: none; }
.app-sub-tabs a { flex: none; min-height: 34px; display: inline-flex; align-items: center; border: 1px solid var(--website-border); border-radius: 999px; padding: 0 14px; color: var(--website-muted); font-size: .82rem; font-weight: 650; text-decoration: none; white-space: nowrap; scroll-snap-align: center; }
.app-sub-tabs a[aria-current='page'] { border-color: transparent; background: color-mix(in srgb, var(--website-emerald, #059669) 16%, transparent); color: var(--website-ink); }

/* Screens cross-fade in one grid cell (no out-in wait), as in the Website shell. */
.app-content { display: grid; grid-template-columns: minmax(0, 1fr); align-items: start; overflow-x: clip; padding-bottom: calc(var(--app-nav-h) + env(safe-area-inset-bottom)); }
.app-screen.website-route-view { grid-area: 1 / 1; width: 100%; min-width: 0; min-height: calc(100dvh - var(--app-bar-h) - var(--app-nav-h)); padding: 14px 14px 24px; }
.app-screen-enter-active { transition: opacity 160ms ease, transform 200ms cubic-bezier(.2,0,0,1); }
.app-screen-leave-active { transition: opacity 90ms ease; }
.app-screen-enter-from { opacity: 0; transform: translateY(10px); }
.app-screen-leave-to { opacity: 0; }

.app-bottom-nav { position: fixed; inset: auto 0 0; z-index: 70; display: flex; height: calc(var(--app-nav-h) + env(safe-area-inset-bottom)); padding-bottom: env(safe-area-inset-bottom); background: var(--website-surface, #fff); border-top: 1px solid var(--website-border); }
.app-bottom-nav button { flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; border: 0; padding: 0 2px; background: transparent; color: var(--website-muted); font: inherit; cursor: pointer; }
.app-tab-icon { width: 60px; height: 30px; display: grid; place-items: center; border-radius: 999px; transition: background-color 180ms ease; }
.app-tab-icon svg { width: 22px; height: 22px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
.app-tab-label { max-width: 100%; overflow: hidden; font-size: .72rem; font-weight: 600; text-overflow: ellipsis; white-space: nowrap; }
.app-bottom-nav button[aria-current='page'] { color: var(--website-ink); }
.app-bottom-nav button[aria-current='page'] .app-tab-icon { background: color-mix(in srgb, var(--website-emerald, #059669) 20%, transparent); color: var(--website-emerald-strong, var(--website-emerald, #059669)); }
.app-bottom-nav button[aria-current='page'] .app-tab-label { font-weight: 800; }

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
  .app-screen-enter-active, .app-screen-leave-active, .app-sheet-enter-active .app-sheet, .app-sheet-leave-active .app-sheet { transition: none; }
  .app-progress span { animation: none; width: 100%; opacity: .6; }
}
</style>

<style src="../assets/styles/website-ui-2.css"></style>
<style src="../assets/styles/emerald-academic-web.css"></style>
<style src="../assets/styles/website-academic-modules.css"></style>
<style src="../assets/styles/mobile-app-shell.css"></style>
