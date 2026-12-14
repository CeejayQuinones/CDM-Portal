import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

import { apiBaseUrlForMode, assertProductionApiBaseUrl, clientPlatformForMode, contentSecurityPolicyForMode } from '../vite.config.js'
import { isRoleAllowedOnClient } from '../src/config/clientPlatform.js'
import { loginErrorMessage, runLoginRequest } from '../src/utils/loginFlow.js'

const expectedPlatformMatrix = {
  Admin: { desktop: true, web: false, mobile: false },
  'Registrar Staff': { desktop: true, web: false, mobile: false },
  Professor: { desktop: false, web: true, mobile: false },
  Student: { desktop: false, web: true, mobile: true },
  Guest: { desktop: false, web: true, mobile: true },
}

test('all 15 role and platform combinations match the official access matrix', () => {
  for (const [role, platforms] of Object.entries(expectedPlatformMatrix)) {
    for (const [platform, allowed] of Object.entries(platforms)) {
      assert.equal(isRoleAllowedOnClient(role, platform), allowed, `${role} on ${platform}`)
    }
  }
})

test('Vite modes select the fixed CDM client platform', () => {
  assert.equal(clientPlatformForMode('production'), 'web')
  assert.equal(clientPlatformForMode('development'), 'web')
  assert.equal(clientPlatformForMode('desktop'), 'desktop')
  assert.equal(clientPlatformForMode('desktop-development'), 'desktop')
  assert.equal(clientPlatformForMode('mobile'), 'mobile')
  assert.equal(clientPlatformForMode('mobile-development'), 'mobile')
  assert.equal(clientPlatformForMode('demo-mobile'), 'mobile')
})

test('development modes retain explicit local API endpoints', () => {
  const env = {
    VITE_API_BASE_URL: 'http://192.168.100.34:8000/api',
  }

  assert.equal(apiBaseUrlForMode('desktop', env), 'http://127.0.0.1:8000/api')
  assert.equal(apiBaseUrlForMode('production', env), env.VITE_API_BASE_URL)
  assert.equal(
    apiBaseUrlForMode('desktop', { ...env, VITE_DESKTOP_API_BASE_URL: 'https://desktop-api.example/api' }),
    'https://desktop-api.example/api',
  )
})

test('production builds require explicit public HTTPS API endpoints', () => {
  assert.throws(() => apiBaseUrlForMode('production', {}, 'build'), /VITE_API_BASE_URL is required/)
  assert.throws(
    () => apiBaseUrlForMode('desktop', { VITE_DESKTOP_API_BASE_URL: 'http://127.0.0.1:8000/api' }, 'build'),
    /HTTPS and a non-development host/,
  )
  assert.throws(
    () => apiBaseUrlForMode('mobile', { VITE_API_BASE_URL: 'http://10.0.2.2:8000/api' }, 'build'),
    /HTTPS and a non-development host/,
  )
  assert.throws(
    () => assertProductionApiBaseUrl('https://192.168.100.34/api', 'VITE_API_BASE_URL'),
    /non-development host/,
  )
  assert.equal(
    apiBaseUrlForMode('production', { VITE_API_BASE_URL: 'https://api.cdm.example/api/' }, 'build'),
    'https://api.cdm.example/api',
  )
  assert.equal(
    apiBaseUrlForMode('desktop', { VITE_DESKTOP_API_BASE_URL: 'https://api.cdm.example/api' }, 'build'),
    'https://api.cdm.example/api',
  )
})

test('Android release networking is HTTPS-only while debug keeps local HTTP support', async () => {
  const [capacitor, releaseManifest, releaseNetwork, debugManifest, debugNetwork] = await Promise.all([
    readFile(new URL('../capacitor.config.json', import.meta.url), 'utf8'),
    readFile(new URL('../android/app/src/main/AndroidManifest.xml', import.meta.url), 'utf8'),
    readFile(new URL('../android/app/src/main/res/xml/network_security_config.xml', import.meta.url), 'utf8'),
    readFile(new URL('../android/app/src/debug/AndroidManifest.xml', import.meta.url), 'utf8'),
    readFile(new URL('../android/app/src/debug/res/xml/network_security_config.xml', import.meta.url), 'utf8'),
  ])

  assert.match(capacitor, /"androidScheme": "https"/)
  assert.match(releaseManifest, /allowBackup="false"/)
  assert.match(releaseManifest, /usesCleartextTraffic="false"/)
  assert.match(releaseNetwork, /cleartextTrafficPermitted="false"/)
  assert.doesNotMatch(releaseNetwork, /192\.168\.|10\.0\.2\.2|127\.0\.0\.1/)
  assert.match(debugManifest, /usesCleartextTraffic="true"/)
  assert.match(debugNetwork, /cleartextTrafficPermitted="true"/)
})

test('Android uses the responsive academic presentation without changing its mobile API identity', async () => {
  const paths = [
    'src/layouts/DashboardLayout.vue',
    'src/modules/dashboard/StudentDashboardView.vue',
    'src/modules/dashboard/ProfessorDashboardView.vue',
    'src/modules/enrollment/EnrollmentStudent.vue',
    'src/modules/enrollment/EnrollmentAcademicStudent.vue',
    'src/modules/enrollment/EnrollmentLoad.vue',
    'src/modules/enrollment/EnrollmentSchedule.vue',
    'src/modules/grading/GradingView.vue',
    'src/modules/grading/StudentGradesView.vue',
    'src/views/GuestDashboardView.vue',
    'src/views/SettingsView.vue',
    'src/modules/admission/AdmissionView.vue',
  ]
  const sources = await Promise.all(paths.map(path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')))
  for (const [index, source] of sources.entries()) {
    assert.match(source, /const isWebsitePresentation\s*=\s*clientPlatform\s*===\s*'web'\s*\|\|\s*clientPlatform\s*===\s*'mobile'/, paths[index])
  }

  const [vite, api, android] = await Promise.all([
    readFile(new URL('../vite.config.js', import.meta.url), 'utf8'),
    readFile(new URL('../src/services/apiClient.js', import.meta.url), 'utf8'),
    readFile(new URL('../android/app/build.gradle', import.meta.url), 'utf8'),
  ])
  assert.match(vite, /mode === 'mobile'[\s\S]*return 'mobile'/)
  assert.match(vite, /outDir: clientPlatformForMode\(mode\) === 'mobile' \? 'dist-mobile' : 'dist'/)
  assert.match(api, /'X-CDM-Client': clientPlatform/)
  const capacitor = await readFile(new URL('../capacitor.config.json', import.meta.url), 'utf8')
  assert.equal(JSON.parse(capacitor).webDir, 'dist-mobile')
  assert.match(android, /versionCode 12/)
  assert.match(android, /versionName "1\.7\.3"/)
})

test('the shared API client sends the build-owned platform header', async () => {
  const source = await readFile(new URL('../src/services/apiClient.js', import.meta.url), 'utf8')

  assert.match(source, /'X-CDM-Client': clientPlatform/)
  assert.doesNotMatch(source, /localStorage\.getItem\([^)]*client/i)
})

test('Professors use the website only: the Android app refuses them and drops their professor pages', async () => {
  const { isRoleAllowedOnClient } = await import('../src/config/clientPlatform.js')
  assert.equal(isRoleAllowedOnClient('Professor', 'web'), true)
  assert.equal(isRoleAllowedOnClient('Professor', 'mobile'), false)
  assert.equal(isRoleAllowedOnClient('Student', 'mobile'), true)

  const router = await readFile(new URL('../src/router/index.js', import.meta.url), 'utf8')
  const access = await readFile(new URL('../src/config/accessControl.js', import.meta.url), 'utf8')
  assert.match(router, /name: 'professor-settings',[\s\S]*?platforms: \['web'\]/)
  assert.match(access, /name: 'professor-settings',[\s\S]*?platforms: \['web'\]/)
  assert.match(router, /const landingForRole = \(role\) => dashboardForRole\(role\)/)
})

test('router blocks persisted cross-platform roles and clears their local session', async () => {
  const router = await readFile(new URL('../src/router/index.js', import.meta.url), 'utf8')

  assert.match(router, /!isRoleAllowedOnClient\(authStore\.currentRole\)/)
  assert.match(router, /authStore\.clearAuth\(\)/)
  assert.match(router, /platformDenied: '1'/)
})

test('protected routes fail closed when role metadata is absent', async () => {
  const router = await readFile(new URL('../src/router/index.js', import.meta.url), 'utf8')

  assert.match(router, /!Array\.isArray\(to\.meta\.roles\)/)
  assert.doesNotMatch(router, /ALL_ROLES/)
})

test('expired API sessions clear live and persisted authentication state', async () => {
  const [client, store] = await Promise.all([
    readFile(new URL('../src/services/apiClient.js', import.meta.url), 'utf8'),
    readFile(new URL('../src/stores/authStore.js', import.meta.url), 'utf8'),
  ])

  assert.match(client, /cdm:auth-invalidated/)
  assert.match(store, /addEventListener\('cdm:auth-invalidated'/)
  assert.match(store, /const changePassword[\s\S]*clearAuth\(\)/)
})

test('builds receive a restrictive client-aware content security policy', async () => {
  const production = contentSecurityPolicyForMode('production', 'https://api.cdmportal.xyz/api', 'build')
  const desktopDevelopment = contentSecurityPolicyForMode('desktop-development', 'http://127.0.0.1:8000/api', 'build')
  const html = await readFile(new URL('../index.html', import.meta.url), 'utf8')

  assert.match(production, /default-src 'self'/)
  assert.match(production, /connect-src 'self' https:\/\/api\.cdmportal\.xyz/)
  assert.doesNotMatch(production, /localhost|127\.0\.0\.1/)
  assert.match(desktopDevelopment, /http:\/\/127\.0\.0\.1:8000/)
  assert.match(desktopDevelopment, /ws:\/\/127\.0\.0\.1:\*/)
  assert.match(html, /Content-Security-Policy/)
  assert.match(html, /__CDM_CSP__/)
})

test('Guest mobile uses the Guest dashboard without module-specific platform exceptions', async () => {
  const [access, router, navigation] = await Promise.all([
    readFile(new URL('../src/config/accessControl.js', import.meta.url), 'utf8'),
    readFile(new URL('../src/router/index.js', import.meta.url), 'utf8'),
    readFile(new URL('../src/stores/navigation.js', import.meta.url), 'utf8'),
  ])

  assert.match(access, /\[ROLES\.GUEST\]: '\/guest-dashboard'/)
  assert.doesNotMatch(router, /eventModule|eventReports|canAccessEvent/)
  assert.doesNotMatch(navigation, /canAccessEvent|eventOperational/)
})

test('login renders failures in an accessible alert', async () => {
  const source = await readFile(new URL('../src/views/LoginView.vue', import.meta.url), 'utf8')

  assert.match(source, /formError\.value = message/)
  assert.match(source, /role="alert"/)
})

test('desktop login failure displays the backend 403 and always resets loading', async () => {
  const loading = []
  let displayedMessage = ''
  const forbidden = Object.assign(new Error('forbidden'), {
    response: { status: 403, data: { message: 'Student accounts cannot access the Registrar Desktop application.' } },
  })

  const result = await runLoginRequest({
    credentials: { username: 'student', password: 'secret' },
    login: async () => { throw forbidden },
    redirect: async () => { throw new Error('redirect should not run') },
    onError: (_error, message) => { displayedMessage = message },
    setLoading: (value) => loading.push(value),
  })

  assert.equal(result, null)
  assert.equal(displayedMessage, forbidden.response.data.message)
  assert.deepEqual(loading, [true, false])
})

test('successful desktop staff login resolves and resets loading', async () => {
  const loading = []
  const registrar = { role: { role_name: 'Registrar Staff' } }
  let redirectedUser = null

  const result = await runLoginRequest({
    credentials: { username: 'registrar1', password: 'secret' },
    login: async () => registrar,
    redirect: async (user) => { redirectedUser = user },
    onError: () => { throw new Error('error handler should not run') },
    setLoading: (value) => loading.push(value),
  })

  assert.equal(result, registrar)
  assert.equal(redirectedUser, registrar)
  assert.deepEqual(loading, [true, false])
})

test('network and timeout failures use safe actionable messages', () => {
  assert.match(loginErrorMessage({ code: 'ECONNABORTED' }), /did not respond in time/)
  assert.match(loginErrorMessage({ request: {} }), /Unable to reach the CDM server/)
})

test('Electron keeps renderer isolation and restricts external navigation', async () => {
  const source = await readFile(new URL('../electron/main.cjs', import.meta.url), 'utf8')

  assert.match(source, /contextIsolation:\s*true/)
  assert.match(source, /nodeIntegration:\s*false/)
  assert.doesNotMatch(source, /webSecurity:\s*false/)
  assert.match(source, /protocol === 'https:' \|\| protocol === 'http:'/)
  assert.match(source, /webContents\.on\('will-navigate'/)
})
