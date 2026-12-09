import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { PUSH_CHANNEL_ID, routeForPushData } from '../src/utils/pushNotificationRules.js'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')

test('a tapped notification opens only screens on the allow list', () => {
  assert.deepEqual(routeForPushData({ route: 'student-document-requests' }), { name: 'student-document-requests' })
  assert.deepEqual(routeForPushData({ route: 'enrollment' }), { name: 'enrollment' })
  assert.deepEqual(routeForPushData({ route: 'grading' }), { name: 'grading' })
  assert.equal(routeForPushData({ route: 'admin-dashboard' }), null)
  assert.equal(routeForPushData({ route: 'https://example.test' }), null)
  assert.equal(routeForPushData(undefined), null)
  assert.equal(routeForPushData({ route: 'enrollment' }, { hasRoute: () => false }), null)
})

test('push stays off unless the app is built with Firebase', () => {
  const service = read('../src/services/pushNotifications.js')
  assert.match(service, /import\.meta\.env\?\.VITE_PUSH_ENABLED === 'true'/)
  assert.match(service, /Capacitor\?\.isNativePlatform/)
  assert.match(service, /import\('@capacitor\/push-notifications'\)/)
  assert.match(read('../.env.example'), /^VITE_PUSH_ENABLED=false$/m)
  // The Firebase app file stays out of the public repository.
  assert.match(read('../android/.gitignore'), /^google-services\.json$/m)
})

test('the app channel matches the one the server sends to', () => {
  assert.equal(PUSH_CHANNEL_ID, 'cdm_updates')
  assert.match(read('../../backend/app/Jobs/SendPushNotification.php'), /'channel_id' => 'cdm_updates'/)
  assert.match(read('../android/app/src/main/AndroidManifest.xml'), /android\.permission\.POST_NOTIFICATIONS/)
})

test('the app shell starts push and signing out removes this phone', () => {
  assert.match(read('../src/layouts/MobileAppShell.vue'), /startPushNotifications\(router\)/)
  // The store only announces the sign-out, so it does not pull the push plugin into every app.
  assert.match(read('../src/stores/authStore.js'), /window\.dispatchEvent\(new CustomEvent\(SIGNING_OUT_EVENT, \{ detail: \{ sessionToken \} \}\)\)/)
  assert.doesNotMatch(read('../src/stores/authStore.js'), /pushNotifications/)
  assert.match(read('../src/services/pushNotifications.js'), /window\.addEventListener\(SIGNING_OUT_EVENT, event => stopPushNotificationsFor\(event\.detail\?\.sessionToken\)\)/)
})

test('admission and announcement pushes open the Admission page and the dashboard', () => {
  for (const name of ['admission', 'student-dashboard', 'guest-dashboard']) {
    assert.deepEqual(routeForPushData({ route: name }, { hasRoute: () => true }), { name })
  }
  assert.equal(routeForPushData({ route: 'admin-dashboard' }, { hasRoute: () => true }), null)
})
