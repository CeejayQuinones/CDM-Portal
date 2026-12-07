import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { build } from 'esbuild'

// The auth store with axios mocked, as in authSessionBehavior.test.js, plus Vue Router.
async function loadStore() {
  const result = await build({
    stdin: {
      contents: "export { useAuthStore } from './src/stores/authStore.js'; export { createPinia, setActivePinia } from 'pinia'; export { createRouter, createMemoryHistory } from 'vue-router';",
      resolveDir: process.cwd(), sourcefile: 'sign-out-entry.js',
    },
    bundle: true, platform: 'node', format: 'cjs', write: false,
    define: { 'import.meta.env.VITE_API_TIMEOUT_MS': 'undefined', 'import.meta.env.VITE_API_BASE_URL': '"https://api.example/api"', 'process.env.NODE_ENV': '"production"' },
    plugins: [{
      name: 'isolated-api',
      setup(plugin) {
        plugin.onResolve({ filter: /^axios$/ }, () => ({ path: 'axios', namespace: 'mock' }))
        plugin.onResolve({ filter: /(?:demoMode|offlineApi|performanceMonitor|clientPlatform|gradeDraftRecovery)(?:\.js)?$/ }, (args) => ({ path: args.path, namespace: 'mock' }))
        plugin.onLoad({ filter: /.*/, namespace: 'mock' }, (args) => {
          if (args.path === 'axios') return { contents: `export default { create() { const client = { posts: [], defaults: { baseURL: 'https://api.example/api' }, interceptors: { request: { use() {} }, response: { use(success, failure) { client.reject = failure } } }, post(url, body, config) { client.posts.push({ url, config }); return new Promise(() => {}) } }; globalThis.__cdmTestAxios = client; return client } }` }
          if (args.path.includes('demoMode')) return { contents: 'export const isOfflineDemo = false' }
          if (args.path.includes('offlineApi')) return { contents: 'export const createOfflineApiClient = () => null' }
          if (args.path.includes('performanceMonitor')) return { contents: 'export const performanceMonitor = { beginApiRequest() {}, endApiRequest() {} }' }
          if (args.path.includes('clientPlatform')) return { contents: "export const clientPlatform = 'web'" }
          if (args.path.includes('gradeDraftRecovery')) return { contents: 'export const clearGradeRecoveryForAccount = () => {}' }
        })
      },
    }],
  })
  const module = { exports: {} }
  new Function('module', 'exports', 'require', result.outputFiles[0].text)(module, module.exports, (name) => { throw new Error(`unexpected require ${name}`) })
  return module.exports
}

test('Sign out asks the page to leave first, then ends the session at once and revokes the token in the background', async () => {
  const saved = { window: globalThis.window, localStorage: globalThis.localStorage }
  const values = new Map([['cdm_portal_auth', JSON.stringify({ token: 'old-token', currentUser: { id: 1, role: { role_name: 'Registrar Staff' } }, currentRole: 'Registrar Staff' })], ['cdm_portal_last_activity', String(Date.now())]])
  globalThis.localStorage = { getItem: (key) => values.get(key) ?? null, setItem: (key, value) => values.set(key, value), removeItem: (key) => values.delete(key) }
  globalThis.window = Object.assign(new EventTarget(), { location: { hash: '#/grading', href: 'https://portal.example/#/grading' } })
  try {
    const { createPinia, setActivePinia, useAuthStore, createRouter, createMemoryHistory } = await loadStore()
    setActivePinia(createPinia())
    const store = useAuthStore()
    const page = { template: '<div />' }
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/grading', component: page }, { path: '/login', name: 'login', component: page }] })
    let unsavedWork = true
    let signingOutDuringNavigation = null
    router.beforeEach((to) => { signingOutDuringNavigation = store.signingOut; return to.name === 'login' && unsavedWork ? false : true })
    await router.push('/grading')

    // A page with unsaved work keeps the user, still signed in, and nothing is sent.
    assert.equal(await store.signOut(router), false)
    assert.equal(store.isAuthenticated, true)
    assert.equal(router.currentRoute.value.path, '/grading')
    assert.deepEqual(globalThis.__cdmTestAxios.posts, [])

    // Otherwise the login page opens (the guest-only check sees signingOut) and the session ends
    // without waiting for the server, which never answers in this test.
    unsavedWork = false
    assert.equal(await store.signOut(router), true)
    assert.equal(signingOutDuringNavigation, true)
    assert.equal(router.currentRoute.value.name, 'login')
    assert.equal(store.isAuthenticated, false)
    assert.equal(store.signingOut, false)
    assert.equal(values.has('cdm_portal_auth'), false)
    assert.deepEqual(globalThis.__cdmTestAxios.posts.map(post => [post.url, post.config.headers.Authorization]), [['/logout', 'Bearer old-token']])

    // A late 401 from that background request must not end a session started since.
    values.set('cdm_portal_auth', JSON.stringify({ token: 'new-token' }))
    store.token = 'new-token'
    window.location.hash = '#/registrar-dashboard'
    await assert.rejects(globalThis.__cdmTestAxios.reject({ config: { url: '/logout' }, response: { status: 401 } }))
    assert.equal(values.has('cdm_portal_auth'), true)
    assert.equal(window.location.hash, '#/registrar-dashboard')
  } finally {
    globalThis.window = saved.window
    globalThis.localStorage = saved.localStorage
  }
})

test('every Sign out button uses the shared sign-out and the router lets it open the guest-only login page', () => {
  const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
  assert.match(read('../src/router/index.js'), /record\.meta\.guestOnly\) && authStore\.isAuthenticated && !authStore\.signingOut( && !openingVisitLink)?\)/)
  for (const file of ['../src/layouts/WebsiteAppShell.vue', '../src/layouts/MobileAppShell.vue', '../src/components/Sidebar.vue', '../src/components/desktop/DesktopContextHeader.vue']) {
    const source = read(file)
    assert.match(source, /\.signOut\(router\)/, file)
    assert.doesNotMatch(source, /\.logout\(\)/, file)
  }
})
