import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { build } from 'esbuild'
import { scrollPositionFor, waitForHeight } from '../src/router/scrollPosition.js'
import { menuPaths, prefetchScreens, screenLoaders } from '../src/services/routePrefetch.js'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

async function bundle(contents, mocks, define = {}) {
  const result = await build({
    stdin: { contents, resolveDir: process.cwd(), sourcefile: 'entry.js' },
    bundle: true, platform: 'node', format: 'cjs', write: false, define,
    plugins: [{
      name: 'mocks',
      setup(plugin) {
        const pattern = new RegExp(`(?:${Object.keys(mocks).join('|')})(?:\\.js)?$`)
        plugin.onResolve({ filter: pattern }, args => ({ path: args.path, namespace: 'mock' }))
        plugin.onLoad({ filter: /.*/, namespace: 'mock' }, args => ({ contents: mocks[Object.keys(mocks).find(key => new RegExp(key).test(args.path))] }))
      },
    }],
  })
  const module = { exports: {} }
  new Function('module', 'exports', 'require', result.outputFiles[0].text)(module, module.exports, () => ({}))
  return module.exports
}

test('a new screen opens at the top, Back returns to the old position, and filters keep it', async () => {
  assert.deepEqual(scrollPositionFor({ path: '/document-requests' }, { path: '/student-dashboard' }, null), { top: 0, left: 0 })
  let waitedFor
  assert.deepEqual(await scrollPositionFor({ path: '/student-dashboard' }, { path: '/document-requests' }, { left: 0, top: 1400 }, top => { waitedFor = top; return Promise.resolve() }), { left: 0, top: 1400 })
  assert.equal(waitedFor, 1400)
  // Back waits for the returning screen to grow tall enough, but never forever.
  const page = { documentElement: { scrollHeight: 900 } }
  const view = { innerHeight: 800, requestAnimationFrame: callback => setTimeout(callback, 5) }
  setTimeout(() => { page.documentElement.scrollHeight = 2300 }, 30)
  const started = Date.now()
  await waitForHeight(1400, { doc: page, view })
  assert.ok(Date.now() - started >= 25)
  const short = Date.now()
  await waitForHeight(5000, { doc: page, view, timeout: 60 })
  assert.ok(Date.now() - short < 500)
  assert.equal(scrollPositionFor({ path: '/grading', query: { class: 2 } }, { path: '/grading', query: {} }, null), false)
})

test('menu screens are preloaded one at a time, and not on data saver or 2G', async () => {
  const items = [{ path: '/student-dashboard' }, { children: [{ path: '/enrollment/status' }, { path: '/enrollment/schedule' }] }, { path: '/student-dashboard' }]
  assert.deepEqual(menuPaths(items), ['/student-dashboard', '/enrollment/status', '/enrollment/schedule'])
  const loaded = []
  const lazy = name => () => { loaded.push(name); return Promise.resolve({}) }
  const shared = lazy('EnrollmentView')
  const records = { '/student-dashboard': [{ components: { default: lazy('Dashboard') } }], '/enrollment/status': [{ components: { default: shared } }], '/enrollment/schedule': [{ components: { default: shared } }] }
  const router = { resolve: path => ({ matched: records[path] || [] }) }
  assert.equal(screenLoaders(router, menuPaths(items)).length, 2)
  assert.equal(await prefetchScreens(router, menuPaths(items), { connection: {} }), 2)
  assert.deepEqual(loaded, ['Dashboard', 'EnrollmentView'])
  assert.equal(await prefetchScreens(router, menuPaths(items), { connection: { saveData: true } }), 0)
  assert.equal(await prefetchScreens(router, menuPaths(items), { connection: { effectiveType: 'slow-2g' } }), 0)
})

test('a saved account opens the first screen at once and is confirmed in the background', async () => {
  const values = new Map([['cdm_portal_auth', JSON.stringify({ token: 'saved', currentUser: { id: 7, role: { role_name: 'Student' } }, currentRole: 'Student' })], ['cdm_portal_last_activity', String(Date.now())]])
  const saved = { window: globalThis.window, localStorage: globalThis.localStorage }
  globalThis.localStorage = { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value), removeItem: key => values.delete(key) }
  globalThis.window = Object.assign(new EventTarget(), { location: { hash: '#/student-dashboard', href: 'https://portal.example/' }, setInterval, clearInterval, setTimeout, clearTimeout })
  let answer
  globalThis.__cdmMe = new Promise(resolve => { answer = resolve })
  try {
    const { useAuthStore, createPinia, setActivePinia } = await bundle(
      "export { useAuthStore } from './src/stores/authStore.js'; export { createPinia, setActivePinia } from 'pinia';",
      {
        apiClient: "export const apiClient = { get: async path => { if (path !== '/me') throw new Error(path); return globalThis.__cdmMe } }",
        clientPlatform: "export const clientPlatform = 'mobile'",
        gradeDraftRecovery: 'export const clearGradeRecoveryForAccount = () => {}',
      },
    )
    setActivePinia(createPinia())
    const store = useAuthStore()
    // initialize() returns without waiting for /me.
    assert.equal(await Promise.race([store.initialize(), new Promise(resolve => setTimeout(() => resolve('waited'), 50))]), true)
    let checked = false
    store.whenAccountChecked().then(() => { checked = true })
    await new Promise(resolve => setTimeout(resolve, 10))
    assert.equal(checked, false)
    answer({ data: { data: { id: 7, role: { role_name: 'Professor' }, profile: {} } } })
    await store.whenAccountChecked()
    assert.equal(store.currentRole, 'Professor')

    // A late reply for an account that has since been replaced never overwrites the new one.
    let late
    globalThis.__cdmMe = new Promise(resolve => { late = resolve })
    const pending = store.fetchCurrentUser()
    store.token = 'another-session'
    late({ data: { data: { id: 7, role: { role_name: 'Student' }, profile: {} } } })
    assert.equal(await pending, null)
    assert.equal(store.currentRole, 'Professor')
  } finally {
    globalThis.window = saved.window
    globalThis.localStorage = saved.localStorage
    delete globalThis.__cdmMe
  }
  const router = await read('src/router/index.js')
  assert.match(router, /authStore\.isAuthenticated \|\| authStore\.currentRole !== savedRole\)\) router\.replace\('\/'\)/)
})

test('Android Back closes what is open first, leaves from home, otherwise goes back', async () => {
  const saved = { window: globalThis.window, KeyboardEvent: globalThis.KeyboardEvent, raf: globalThis.requestAnimationFrame }
  globalThis.KeyboardEvent = class extends Event { constructor(type, init) { super(type, init); this.key = init.key } }
  globalThis.requestAnimationFrame = callback => setTimeout(callback, 0)
  globalThis.window = { history: { state: {} } }
  try {
    const { handleBackButton, isLandingScreen, toHexColor, isDarkColor } = await bundle(
      "export * from './src/services/androidApp.js'",
      {
        '@capacitor/app': 'export const App = { addListener() {}, minimizeApp() {} }',
        '@capacitor/core': 'export const Capacitor = { isNativePlatform: () => false }; export const registerPlugin = () => ({})',
      },
    )
    const doc = (open) => {
      const layers = { count: open }
      const target = { dispatchEvent: event => { if (event.key === 'Escape' && layers.closes) layers.count = 0 } }
      return { layers, body: target, activeElement: target, querySelectorAll: () => ({ length: layers.count }) }
    }
    const route = (path, name) => ({ currentRoute: { value: { path, name } }, back() { this.went = 'back' }, async replace(to) { this.went = to } })
    let minimized = 0
    const minimize = async () => { minimized += 1 }

    const panel = doc(1); panel.layers.closes = true
    assert.equal(await handleBackButton({ router: route('/document-requests'), getRole: () => 'Student', minimize, doc: panel }), 'closed')

    // Something that does not close on Escape (an expanded section) never traps Back.
    const stuck = doc(1)
    window.history.state = { back: '/student-dashboard' }
    const deep = route('/document-requests')
    assert.equal(await handleBackButton({ router: deep, getRole: () => 'Student', minimize, doc: stuck }), 'back')

    assert.equal(await handleBackButton({ router: route('/student-dashboard'), getRole: () => 'Student', minimize, doc: doc(0) }), 'minimized')
    assert.equal(minimized, 1)
    window.history.state = {}
    const opened = route('/enrollment/schedule')
    assert.equal(await handleBackButton({ router: opened, getRole: () => 'Student', minimize, doc: doc(0) }), 'home')
    assert.equal(opened.went, '/student-dashboard')
    assert.equal(isLandingScreen({ name: 'login', path: '/login' }, null), true)

    assert.equal(toHexColor('rgb(248, 250, 252)'), '#f8fafc')
    assert.equal(toHexColor('rgba(11, 22, 19, 1)'), '#0b1613')
    assert.equal(toHexColor('rgba(255, 255, 255, 0.4)'), null)
    assert.equal(isDarkColor('#0b1613'), true)
    assert.equal(isDarkColor('#f8fafc'), false)
  } finally {
    globalThis.window = saved.window
    globalThis.KeyboardEvent = saved.KeyboardEvent
    globalThis.requestAnimationFrame = saved.raf
  }
})

test('the Android app keeps the page clear of the system bars and keyboard and colours them', async () => {
  const [activity, plugin, manifest, main] = await Promise.all([
    read('android/app/src/main/java/edu/cdm/portal/MainActivity.java'),
    read('android/app/src/main/java/edu/cdm/portal/SystemBarsPlugin.java'),
    read('android/app/src/main/AndroidManifest.xml'),
    read('src/main.js'),
  ])
  assert.match(activity, /registerPlugin\(SystemBarsPlugin\.class\);\s+super\.onCreate/)
  assert.match(activity, /WindowInsetsCompat\.Type\.systemBars\(\) \| WindowInsetsCompat\.Type\.displayCutout\(\)/)
  assert.match(activity, /params\.bottomMargin = Math\.max\(bars\.bottom, keyboard\.bottom\)/)
  assert.match(plugin, /@CapacitorPlugin\(name = "CDMSystemBars"\)/)
  assert.match(plugin, /setAppearanceLightStatusBars\(!dark\)/)
  assert.match(manifest, /android:windowSoftInputMode="adjustResize"/)
  assert.match(main, /if \(clientPlatform === 'mobile'\) \{\s+\/\/ Android[^\n]*\n\s+import\('\.\/services\/androidApp'\)/)
})

test('phones get light screen changes: the bell, Buddy, progress feedback and touch styles', async () => {
  const [bell, buddy, shell, mobileCss, main, settings] = await Promise.all([
    read('src/components/website/WebsiteNotificationBell.vue'),
    read('src/components/CDMBuddy.vue'),
    read('src/layouts/WebsiteAppShell.vue'),
    read('src/assets/styles/mobile-app.css'),
    read('src/main.js'),
    read('src/views/SettingsView.vue'),
  ])
  assert.match(bell, /ROUTE_REFRESH_MS = 30_000/)
  assert.match(bell, /Date\.now\(\) - loadedAt >= ROUTE_REFRESH_MS\) load\(\)/)
  assert.match(buddy, /if \(compact\.value && !expanded\.value\) \{\s+guidanceReady = showingContext\.value/)
  assert.match(buddy, /showingContext\.value = guidanceReady && Boolean\(contextNotice\.value\)/)
  assert.match(shell, /class="route-progress" role="progressbar" aria-label="Opening page"/)
  assert.match(shell, /routeLoading\.value = true \}, 120\)/)
  assert.match(shell, /prefetchScreens\(router, menuPaths\(/)
  assert.match(mobileCss, /-webkit-tap-highlight-color: transparent/)
  assert.match(mobileCss, /backdrop-filter: none !important/)
  assert.match(main, /classList\.toggle\('cdm-mobile-client', clientPlatform === 'mobile'\)/)
  assert.match(settings, /\.website-settings-workspace aside::-webkit-scrollbar \{ display: none; \}/)
})

test('Android never links to website-only professor pages', async () => {
  const [{ isRouteOnClient }, access, topbar, dashboard, grading] = await Promise.all([
    import('../src/config/clientPlatform.js'),
    read('src/config/accessControl.js'),
    read('src/components/website/WebsiteTopbar.vue'),
    read('src/modules/dashboard/ProfessorWebsiteDashboard.vue'),
    read('src/modules/grading/GradingView.vue'),
  ])
  assert.equal(isRouteOnClient({ meta: { platforms: ['web'] } }, 'mobile'), false)
  assert.equal(isRouteOnClient({ meta: { platforms: ['web'] } }, 'web'), true)
  assert.equal(isRouteOnClient({ meta: {} }, 'mobile'), true)
  assert.match(access, /name: 'grading-submission'[^\n]+platforms: \['web'\]/)
  assert.match(topbar, /isRouteOnClient\(router\.resolve\(\{ name \}\)\) \? name : null/)
  assert.match(dashboard, /\.filter\(action => isRouteOnClient\(router\.resolve\(action\.to\)\)\)/)
  assert.match(grading, /<button v-if="canOpenSubmission" type="button" @click="openSubmissionPage">Grade Submission<\/button>/)
})

test('preloading waits while a screen is being opened', async () => {
  let busy = true
  const loaded = []
  const router = { resolve: () => ({ matched: [{ components: { default: () => { loaded.push('screen'); return Promise.resolve({}) } } }] }) }
  const done = prefetchScreens(router, ['/a'], { connection: {}, isBusy: () => busy })
  await new Promise(resolve => setTimeout(resolve, 100))
  assert.deepEqual(loaded, [])
  busy = false
  assert.equal(await done, 1)
  assert.deepEqual(loaded, ['screen'])
})

test('professor pages, Settings and Grade Submission included, are website-only (professors cannot use the Android app)', async () => {
  const [routes, access] = await Promise.all([read('src/router/index.js'), read('src/config/accessControl.js')])
  assert.match(routes, /name: 'professor-settings',[\s\S]*?platforms: \['web'\] \}/)
  assert.match(access, /name: 'professor-settings',[\s\S]*?platforms: \['web'\],/)
  assert.match(routes, /title: 'Grade Submission', roles: ROUTE_ROLES\['grading-submission'\], platforms: \['web'\]/)
})
