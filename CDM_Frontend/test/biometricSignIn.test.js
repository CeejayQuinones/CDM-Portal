import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'
import {
  declineBiometricOffer,
  deviceNameFromUserAgent,
  hasDeclinedBiometricOffer,
  markBiometricAutoPromptUsed,
  markBiometricOffer,
  messageForBiometryError,
  readRememberedDevice,
  takeBiometricAutoPrompt,
  takeBiometricOffer,
  writeRememberedDevice,
} from '../src/utils/biometricSignInRules.js'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const compile = (source, filename) => {
  const { descriptor, errors } = parse(source, { filename })
  assert.deepEqual(errors, [])
  const script = compileScript(descriptor, { id: filename })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename, compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
}
const memoryStorage = () => {
  const values = new Map()
  return { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, String(value)), removeItem: key => values.delete(key) }
}

test('the phone list shows a readable model name', () => {
  assert.equal(deviceNameFromUserAgent('Mozilla/5.0 (Linux; Android 14; Pixel 8 Build/AP2A.240805.005; wv) AppleWebKit/537.36'), 'Pixel 8')
  assert.equal(deviceNameFromUserAgent('Mozilla/5.0 (Linux; Android 13; SM-A546E) AppleWebKit/537.36'), 'SM-A546E')
  assert.equal(deviceNameFromUserAgent('Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36'), 'Android phone')
  assert.equal(deviceNameFromUserAgent(''), 'Android phone')
})

test('cancelling the fingerprint prompt shows no error; lockouts explain what to do', () => {
  for (const code of ['userCancel', 'appCancel', 'systemCancel', 'userFallback']) assert.equal(messageForBiometryError({ code }), '')
  assert.match(messageForBiometryError({ code: 'biometryLockout' }), /Too many tries/)
  assert.match(messageForBiometryError({ code: 'authenticationFailed' }), /not recognised/)
  assert.match(messageForBiometryError(new Error('boom')), /password/)
})

test('the trusted phone record needs an id and an account, and survives bad JSON', () => {
  const storage = memoryStorage()
  assert.equal(readRememberedDevice(storage), null)
  writeRememberedDevice({ id: 'abc', username: '2024-0001', name: 'Pixel 8' }, storage)
  assert.deepEqual(readRememberedDevice(storage), { id: 'abc', username: '2024-0001', name: 'Pixel 8' })
  storage.setItem('cdm_biometric_device', '{broken')
  assert.equal(readRememberedDevice(storage), null)
  writeRememberedDevice({ id: 'abc' }, storage)
  assert.equal(readRememberedDevice(storage), null)
})

test('the turn-on offer appears once per sign-in and "Not now" is remembered per account', () => {
  const session = memoryStorage()
  const local = memoryStorage()
  assert.equal(takeBiometricOffer(session), false)
  markBiometricOffer(session)
  assert.equal(takeBiometricOffer(session), true)
  assert.equal(takeBiometricOffer(session), false)

  declineBiometricOffer('2024-0001', local)
  assert.equal(hasDeclinedBiometricOffer('2024-0001', local), true)
  assert.equal(hasDeclinedBiometricOffer('2024-0002', local), false)
})

test('the device key lives only in secure storage, behind a strong-biometric prompt', () => {
  const service = read('../src/services/biometricSignIn.js')
  assert.match(service, /import\('@aparajita\/capacitor-biometric-auth'\)/)
  assert.match(service, /import\('@aparajita\/capacitor-secure-storage'\)/)
  assert.match(service, /androidBiometryStrength: AndroidBiometryStrength\.strong/)
  assert.match(service, /allowDeviceCredential: false/)
  assert.match(service, /SecureStorage\.set\(DEVICE_KEY, data\.data\.device_key/)
  // The key is never put in localStorage; only the public id and username are.
  assert.doesNotMatch(service, /localStorage\.setItem\([^)]*device_key/)
  assert.doesNotMatch(read('../src/utils/biometricSignInRules.js'), /device_key/)
})

test('the Android sign-in screen offers the fingerprint under Sign in and prompts on launch', () => {
  const login = read('../src/views/LoginView.vue')
  compile(login, 'LoginView.vue')
  const app = login.match(/<div v-else-if="clientPlatform === 'mobile'" class="app-login"[^>]*>[\s\S]*?\r?\n  <\/div>\r?\n/)?.[0]
  assert.ok(app)
  assert.match(app, /<button v-if="biometricReady && biometricDevice" type="button" class="app-login-fingerprint"/)
  assert.match(app, /@click="signInWithFingerprint"/)
  assert.ok(app.indexOf('class="app-login-submit"') < app.indexOf('signInWithFingerprint'))
  assert.match(login, /if \(available && takeBiometricAutoPrompt\(\)\) signInWithFingerprint\(\)/)
  // A refused key stops the button being offered; a cancelled prompt shows nothing.
  assert.match(login, /error\.forgotten \|\| error\.response\?\.status === 401/)
  assert.match(login, /if \(!error\.cancelled\)/)
  assert.match(login, /if \(clientPlatform === 'mobile'\) markBiometricOffer\(\)/)
})

test('a refused device key is a failed sign-in, not an ended session', () => {
  const client = read('../src/services/apiClient.js')
  assert.match(client, /!error\.config\?\.url\?\.endsWith\('\/auth\/devices\/sign-in'\)/)
  const store = read('../src/stores/authStore.js')
  assert.match(store, /const signInWithDevice = async \(deviceKey\) => \{[\s\S]*?apiClient\.post\('\/auth\/devices\/sign-in', \{ device_key: deviceKey \}\)[\s\S]*?startSession\(data\.data\)/)
})

test('Settings > Security lists trusted phones for website and app accounts, not staff', () => {
  const settings = read('../src/views/SettingsView.vue')
  assert.match(settings, /<TrustedDevicesPanel v-if="!staffMode" \/>/)
  compile(read('../src/components/TrustedDevicesPanel.vue'), 'TrustedDevicesPanel.vue')
  compile(read('../src/components/BiometricOfferSheet.vue'), 'BiometricOfferSheet.vue')
  assert.match(read('../src/layouts/MobileAppShell.vue'), /<BiometricOfferSheet \/>/)
  assert.match(read('../android/app/src/main/AndroidManifest.xml'), /android\.permission\.USE_BIOMETRIC/)
})

test('the fingerprint prompt opens by itself once per app launch, and never after the app shell opened', () => {
  const launch = memoryStorage()
  assert.equal(takeBiometricAutoPrompt(launch), true)
  assert.equal(takeBiometricAutoPrompt(launch), false)

  const signedIn = memoryStorage()
  markBiometricAutoPromptUsed(signedIn)
  assert.equal(takeBiometricAutoPrompt(signedIn), false)
  assert.equal(takeBiometricAutoPrompt(null), false)

  const shell = read('../src/layouts/MobileAppShell.vue')
  assert.match(shell, /markBiometricAutoPromptUsed\(\)/)
})

test('the fingerprint offer is a centred overlay on a blurred page, rendered on body', () => {
  const sheet = read('../src/components/BiometricOfferSheet.vue')
  compile(sheet, 'BiometricOfferSheet.vue')
  assert.match(sheet, /<Teleport to="body">/)
  assert.match(sheet, /\.biometric-offer \{[^}]*place-items: center[^}]*backdrop-filter: blur\(/)
  assert.doesNotMatch(sheet, /border-radius: 24px 24px 0 0/)
})
