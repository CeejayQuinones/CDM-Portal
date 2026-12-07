import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const compile = (source, filename) => {
  const { descriptor, errors } = parse(source, { filename })
  assert.deepEqual(errors, [])
  const script = compileScript(descriptor, { id: filename })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename, compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  return script.bindings
}

test('the Android app signs in on its own app screen, not the Website homepage', () => {
  const login = read('../src/views/LoginView.vue')
  compile(login, 'LoginView.vue')
  const app = login.match(/<div v-else-if="clientPlatform === 'mobile'" class="app-login">[\s\S]*?\r?\n  <\/div>\r?\n/)?.[0]
  assert.ok(app, 'Android sign-in block')
  // Same sign-in state and handlers as the Website card, including the e-mail code step.
  assert.match(app, /<LoginOtpVerification\s+v-if="authStore\.pendingLoginChallenge"/)
  assert.match(app, /<form v-else novalidate @submit\.prevent="submit">/)
  assert.match(app, /v-model="form\.username"/)
  assert.match(app, /v-model="form\.password" :type="showPassword \? 'text' : 'password'"/)
  assert.match(app, /v-model="rememberUsername"/)
  assert.match(app, /@click="showRegistration = true"/)
  // Google's redirect cannot return to the app and student activation is Website-only.
  assert.doesNotMatch(app, /googleSignIn|showStudentActivation|WebsitePublicHome/)
  assert.match(login, /<RegistrationWizard v-if="\(clientPlatform === 'web' \|\| clientPlatform === 'mobile'\) && showRegistration"/)
  assert.match(login, /<style scoped src="\.\.\/assets\/styles\/mobile-login\.css"><\/style>/)
  const css = read('../src/assets/styles/mobile-login.css')
  assert.match(css, /env\(safe-area-inset-top\)/)
  assert.match(css, /prefers-color-scheme: dark/)
  assert.match(css, /prefers-reduced-motion: reduce/)
})

test('signed-in Android screens use an app shell with an app bar, bottom tabs and bottom sheets', () => {
  const layout = read('../src/layouts/DashboardLayout.vue')
  assert.match(layout, /const MobileAppShell = clientPlatform === 'mobile' \? defineAsyncComponent\(\(\) => import\('\.\/MobileAppShell\.vue'\)\) : null/)
  assert.match(layout, /<MobileAppShell v-if="MobileAppShell" \/>\s*<WebsiteAppShell v-else-if="isWebsitePresentation" \/>/)

  const shell = read('../src/layouts/MobileAppShell.vue')
  const bindings = compile(shell, 'MobileAppShell.vue')
  for (const name of ['tabModules', 'moreModules', 'subDestinations', 'openModule', 'openSheet', 'logout', 'toggleTheme']) assert.ok(bindings[name], name)
  // Theme tokens for the shared page styles come from these classes.
  assert.match(shell, /<div class="website-ui-2-shell website-academic-shell app-shell-android">/)
  // The Android status bar colour follows the app bar, and Back closes an open sheet (Escape).
  assert.match(shell, /<header class="app-bar" data-website-topbar="true">/)
  assert.match(shell, /<section v-if="sheet === 'account'" class="app-sheet" role="dialog" aria-modal="true"/)
  assert.match(shell, /const handleEscape = \(event\) => \{ if \(event\.key === 'Escape' && sheet\.value\) closeSheet\(\) \}/)
  // At most five tabs; extra modules go to "More". CDM Buddy stays clear of the tab bar.
  assert.match(shell, /const MAX_TABS = 5/)
  assert.match(shell, /<nav class="app-bottom-nav" aria-label="Main" data-buddy-obstacle="true">/)
  assert.match(shell, /padding-bottom: env\(safe-area-inset-bottom\)/)
})
