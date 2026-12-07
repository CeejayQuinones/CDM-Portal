import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { build } from 'esbuild'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')
const memoryStorage = (entries = []) => {
  const values = new Map(entries)
  return { values, getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, String(value)), removeItem: key => values.delete(key) }
}

async function bundle(contents, platform = 'web') {
  const result = await build({
    stdin: { contents, resolveDir: process.cwd(), sourcefile: 'session-entry.js' },
    bundle: true, platform: 'node', format: 'cjs', write: false,
    define: { 'import.meta.env.VITE_API_TIMEOUT_MS': 'undefined', 'import.meta.env.VITE_API_BASE_URL': '"https://api.example/api"' },
    plugins: [{
      name: 'isolated-session',
      setup(plugin) {
        plugin.onResolve({ filter: /^axios$/ }, () => ({ path: 'axios', namespace: 'mock' }))
        plugin.onResolve({ filter: /(?:demoMode|offlineApi|performanceMonitor|clientPlatform|gradeDraftRecovery)(?:\.js)?$/ }, args => ({ path: args.path, namespace: 'mock' }))
        plugin.onLoad({ filter: /.*/, namespace: 'mock' }, (args) => {
          if (args.path === 'axios') return { contents: 'export default { create() { const client = { defaults: {}, interceptors: { request: { use() {} }, response: { use(ok, fail) { client.reject = fail } } } }; globalThis.__cdmSessionAxios = client; return client } }' }
          if (args.path.includes('demoMode')) return { contents: 'export const isOfflineDemo = false' }
          if (args.path.includes('offlineApi')) return { contents: 'export const createOfflineApiClient = () => null' }
          if (args.path.includes('performanceMonitor')) return { contents: 'export const performanceMonitor = { beginApiRequest() {}, endApiRequest() {} }' }
          if (args.path.includes('clientPlatform')) return { contents: `export const clientPlatform = ${JSON.stringify(platform)}` }
          if (args.path.includes('gradeDraftRecovery')) return { contents: 'export const clearGradeRecoveryForAccount = () => {}' }
        })
      },
    }],
  })
  const module = { exports: {} }
  new Function('module', 'exports', 'require', result.outputFiles[0].text)(module, module.exports, (await import('node:module')).createRequire(import.meta.url))
  return module.exports
}

async function withBrowser(local, fn) {
  const saved = { window: globalThis.window, localStorage: globalThis.localStorage, sessionStorage: globalThis.sessionStorage }
  globalThis.localStorage = local
  globalThis.sessionStorage = memoryStorage()
  globalThis.window = Object.assign(new EventTarget(), { location: { hash: '#/student-dashboard' } })
  try { return await fn() } finally { Object.assign(globalThis, saved) }
}

const stored = JSON.stringify({ token: 'saved-token', currentUser: { id: 7, role: { role_name: 'Student' } }, currentRole: 'Student', idleTimeoutMinutes: 60 })

test('the idle check treats a missing or hour-old last activity as signed out', async () => {
  const { isSessionIdle, writeLastActivity, idleMinutesOf } = await bundle("export * from './src/services/sessionActivity.js'")
  const storage = memoryStorage()
  const now = Date.parse('2026-12-06T10:00:00Z')
  assert.equal(isSessionIdle(storage, 60, now), true)
  writeLastActivity(storage, now - 59 * 60 * 1000)
  assert.equal(isSessionIdle(storage, 60, now), false)
  writeLastActivity(storage, now - 60 * 60 * 1000)
  assert.equal(isSessionIdle(storage, 60, now), true)
  assert.equal(isSessionIdle(storage, 90, now), false)
  assert.equal(idleMinutesOf(null), 60)
})

test('a website sign-in left unused for days opens signed out, with the reason kept for the login page', async () => {
  const local = memoryStorage([['cdm_portal_auth', stored], ['cdm_portal_last_activity', String(Date.now() - 3 * 24 * 60 * 60 * 1000)]])
  await withBrowser(local, async () => {
    const { createPinia, setActivePinia, useAuthStore } = await bundle("export { useAuthStore } from './src/stores/authStore.js'; export { createPinia, setActivePinia } from 'pinia'")
    setActivePinia(createPinia())
    assert.equal(useAuthStore().isAuthenticated, false)
    assert.equal(local.values.has('cdm_portal_auth'), false)
    assert.equal(local.values.has('cdm_portal_last_activity'), false)
    assert.equal(globalThis.sessionStorage.getItem('cdm_portal_sign_out_reason'), 'idle')
  })
})

test('a recent website session is restored, and signing in records the server idle limit', async () => {
  const local = memoryStorage([['cdm_portal_auth', stored], ['cdm_portal_last_activity', String(Date.now() - 10 * 60 * 1000)]])
  await withBrowser(local, async () => {
    const { createPinia, setActivePinia, useAuthStore } = await bundle("export { useAuthStore } from './src/stores/authStore.js'; export { createPinia, setActivePinia } from 'pinia'")
    setActivePinia(createPinia())
    const store = useAuthStore()
    assert.equal(store.isAuthenticated, true)
    globalThis.__cdmSessionAxios.post = async () => ({ data: { data: { token: 'new-token', idle_timeout_minutes: 45, user: { id: 7, role: { role_name: 'Student' } } } } })
    local.values.delete('cdm_portal_last_activity')
    await store.login({ username: 's', password: 'p' })
    assert.equal(JSON.parse(local.getItem('cdm_portal_auth')).idleTimeoutMinutes, 45)
    assert.ok(Date.now() - Number(local.getItem('cdm_portal_last_activity')) < 5000)
    store.clearAuth()
    assert.equal(local.values.has('cdm_portal_last_activity'), false)
  })
})

test('the desktop app keeps its saved sign-in; only the website uses the idle limit', async () => {
  const local = memoryStorage([['cdm_portal_auth', stored]])
  await withBrowser(local, async () => {
    const { createPinia, setActivePinia, useAuthStore } = await bundle("export { useAuthStore } from './src/stores/authStore.js'; export { createPinia, setActivePinia } from 'pinia'", 'desktop')
    setActivePinia(createPinia())
    assert.equal(useAuthStore().isAuthenticated, true)
  })
})

test('a rejected token sends the person to sign in with an explanation', async () => {
  const local = memoryStorage([['cdm_portal_auth', stored], ['cdm_portal_last_activity', String(Date.now())]])
  await withBrowser(local, async () => {
    await bundle("export { apiClient } from './src/services/apiClient.js'")
    await assert.rejects(globalThis.__cdmSessionAxios.reject({ config: { url: '/me' }, response: { status: 401 } }))
    assert.equal(globalThis.sessionStorage.getItem('cdm_portal_sign_out_reason'), 'expired')
    assert.equal(window.location.hash, '#/login')
  })
})

test('remembering an account saves only the username and never signs in by itself', async () => {
  const { readRememberedAccount, rememberAccount, forgetRememberedAccount } = await bundle("export * from './src/utils/rememberedAccount.js'")
  const storage = memoryStorage()
  rememberAccount('  25-00006 ', storage)
  assert.deepEqual(JSON.parse(storage.getItem('cdm_portal_remembered_account')), { username: '25-00006' })
  assert.deepEqual(readRememberedAccount(storage), { username: '25-00006' })
  forgetRememberedAccount(storage)
  assert.equal(readRememberedAccount(storage), null)

  const login = await read('src/views/LoginView.vue')
  assert.match(login, /id="website-remember-username" v-model="rememberUsername" type="checkbox"/)
  assert.match(login, /Remember my student number/)
  assert.match(login, /Not you\?<\/button>/)
  assert.doesNotMatch(login, /Only your username is saved/)
  // Saved only after the password is accepted, and only the username.
  assert.match(login, /const result = await authStore\.login\(credentials\)\s+saveRememberedUsername\(credentials\.username\)/)
  assert.doesNotMatch(login, /rememberAccount\([^)]*password/)
  assert.match(login, /const form = reactive\(\{ username: rememberedAccount\.value\?\.username \|\| '', password: '' \}\)/)
  assert.match(login, /class="session-ended" role="status"/)
})
