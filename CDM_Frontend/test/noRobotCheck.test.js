import assert from 'node:assert/strict'
import { existsSync } from 'node:fs'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'

// The portal does not use a human-verification (Cloudflare Turnstile) check anywhere.
const source = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')
const ROBOT_CHECK = /TurnstileVerification|turnstile|challenges\.cloudflare\.com|human verification/i

const compiles = (text, filename) => {
  const { descriptor, errors } = parse(text, { filename })
  assert.deepEqual(errors, [], filename)
  const script = compileScript(descriptor, { id: filename })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename, compilerOptions: { bindingMetadata: script.bindings } }).errors, [], filename)
}

test('sign-in keeps the e-mailed code and Google steps without a robot check', async () => {
  const [login, store] = await Promise.all([source('src/views/LoginView.vue'), source('src/stores/authStore.js')])
  assert.doesNotMatch(login, ROBOT_CHECK)
  assert.doesNotMatch(store, ROBOT_CHECK)
  assert.match(login, /completeGoogleSignIn\(event\.data\.code\)/)
  assert.match(login, /authStore\.exchangeGoogleCode\(code, verifier\)/)
  assert.match(store, /post\('\/auth\/google\/exchange', verifier \? \{ code, verifier \} : \{ code \}\)/)
  assert.match(login, /<LoginOtpVerification/)
})

test('registration, activation and the Registrar-visit form send without a robot check', async () => {
  assert.equal(existsSync(new URL('../src/components/TurnstileVerification.vue', import.meta.url)), false)
  const registration = await source('src/components/RegistrationWizard.vue')
  const activation = await source('src/components/StudentAccountActivation.vue')
  compiles(registration, 'RegistrationWizard.vue')
  compiles(activation, 'StudentAccountActivation.vue')
  for (const text of [registration, activation]) assert.doesNotMatch(text, ROBOT_CHECK)
  assert.match(registration, /post\('\/registration\/email-verification\/send', \{\s*email: form\.email\.trim\(\),\s*\}\)/)
  assert.match(activation, /post\('\/student-account\/send-code', details\(\)\)/)
  assert.match(activation, /post\('\/student-account\/visit-requests', \{\s*student_number: form\.student_number\.trim\(\), \.\.\.visit,\s*\}\)/)
  // The Registrar needs a day's notice, as the server requires.
  assert.match(activation, /type="date" :min="tomorrow" required/)
})

test('the security policy no longer allows Cloudflare scripts or frames', async () => {
  const vite = await source('vite.config.js')
  assert.doesNotMatch(vite, ROBOT_CHECK)
  // Scripts come only from the portal itself; nothing needs WebAssembly or eval any more.
  assert.match(vite, /"script-src 'self'",/)
  assert.match(vite, /"frame-src 'self' blob:"/)
  assert.doesNotMatch(vite, /script-src[^\n]*https:\/\/\*/)
})
