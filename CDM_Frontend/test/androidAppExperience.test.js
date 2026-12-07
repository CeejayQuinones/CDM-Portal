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
  const app = login.match(/<div v-else-if="clientPlatform === 'mobile'" class="app-login"[^>]*>[\s\S]*?\r?\n  <\/div>\r?\n/)?.[0]
  assert.ok(app, 'Android sign-in block')
  // The Website's campus photo is the app's sign-in background.
  assert.match(app, /:style="\{ '--campus-image': `url\(\$\{desktopBuildingUrl\}\)` \}"/)
  assert.match(login, /import desktopBuildingUrl from '\.\.\/assets\/styles\/images\/display\/CDM-bdng\.webp'/)
  assert.match(app, /<div class="app-login-backdrop" aria-hidden="true">/)
  // Same sign-in state and handlers as the Website card, including the e-mail code step.
  assert.match(app, /<LoginOtpVerification\s+v-if="authStore\.pendingLoginChallenge"/)
  assert.match(app, /<form v-else novalidate @submit\.prevent="submit">/)
  assert.match(app, /v-model="form\.username"/)
  assert.match(app, /v-model="form\.password" :type="showPassword \? 'text' : 'password'"/)
  assert.match(app, /v-model="rememberUsername"/)
  assert.match(app, /@click="showRegistration = true"/)
  // Google sign-in is offered in the app too (through a Chrome tab); student activation stays Website-only.
  assert.match(app, /<button class="app-login-google" type="button" :disabled="isLoading \|\| googleSigningIn" @click="googleSignIn">/)
  assert.match(login, /if \(clientPlatform === 'mobile'\) return googleSignInApp\(\)/)
  assert.doesNotMatch(app, /showStudentActivation|WebsitePublicHome/)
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
  assert.match(shell, /<header class="app-bar" :class="\{ scrolled \}" data-website-topbar="true">/)
  assert.match(shell, /<section v-if="sheet === 'account'" class="app-sheet" role="dialog" aria-modal="true"/)
  // Escape (Android Back) closes search first, then an open sheet.
  assert.match(shell, /if \(searchOpen\.value\) closeSearch\(\)\s*else if \(sheet\.value\) closeSheet\(\)/)
  // At most five tabs; extra modules go to "More". CDM Buddy stays clear of the tab bar.
  assert.match(shell, /const MAX_TABS = 5/)
  assert.match(shell, /<nav class="app-bottom-nav" aria-label="Main" data-buddy-obstacle="true"/)
  assert.match(shell, /padding-bottom: env\(safe-area-inset-bottom\)/)
})

test('the app bar searches only the pages this account may open', () => {
  const shell = read('../src/layouts/MobileAppShell.vue')
  const bindings = compile(shell, 'MobileAppShell.vue')
  for (const name of ['searchOpen', 'searchResults', 'openSearch', 'closeSearch', 'openSearchResult']) assert.ok(bindings[name], name)
  assert.match(shell, /import \{ authorizedSearchDestinations, filterWebsiteDestinations \} from '\.\.\/config\/websiteSearch'/)
  assert.match(shell, /const searchDestinations = computed\(\(\) => authorizedSearchDestinations\(modules\.value\)\)/)
  assert.match(shell, /<button class="app-bar-icon" type="button" aria-label="Search pages" :aria-expanded="searchOpen" @click="openSearch">/)
  // A full-screen dialog: the site-wide dialog size cap must not shrink it.
  assert.match(shell, /<div v-if="searchOpen" class="app-search" role="dialog" aria-modal="true" aria-label="Search pages">/)
  assert.match(shell, /\.app-search \{ position: fixed; inset: 0;[^}]*max-width: none;[^}]*max-height: none;/)
  assert.match(shell, /<main class="app-content" :inert="Boolean\(sheet\) \|\| searchOpen">/)
})

test('app tabs animate: a sliding pill under page tabs and the bottom bar, and screens slide by direction', () => {
  const shell = read('../src/layouts/MobileAppShell.vue')
  assert.match(shell, /<span class="app-sub-tabs-indicator" :class="\{ visible: subIndicator\.visible \}" :style="\{ transform: `translateX\(\$\{subIndicator\.left\}px\)`, width: `\$\{subIndicator\.width\}px` \}"/)
  assert.match(shell, /<span class="app-nav-indicator" :class="\{ visible: activeTabIndex >= 0 \}"/)
  assert.match(shell, /screenTransition\.value = screenOrder\(to\) < screenOrder\(from\) \? 'app-back' : 'app-forward'/)
  assert.match(shell, /<Transition :name="screenTransition">/)
  // Everything that moves also respects the phone's reduced-motion setting.
  assert.match(shell, /@media \(prefers-reduced-motion: reduce\)[\s\S]*\.app-sub-tabs-indicator, \.app-nav-indicator/)
  const pages = read('../src/assets/styles/mobile-app-shell.css')
  assert.match(pages, /@keyframes app-rise/)
  assert.match(pages, /@media \(prefers-reduced-motion: reduce\)/)
  // Stat boxes become a two-column grid of tiles instead of full-width boxes.
  assert.match(pages, /:is\(\.dashboard-stat-grid, \.grading-summary, \.dr-summary-row\) \{ display: grid; grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);/)
})

test('app Google sign-in proves the code with a secret only the app holds', async () => {
  const { createChallenge, parseAppReturn, APP_RETURN_URL } = await import('../src/services/mobileGoogleSignIn.js')
  const { createHash } = await import('node:crypto')
  const { verifier, challenge } = await createChallenge()
  assert.equal(verifier.length, 43)
  // The server checks base64url(SHA-256(verifier)) === challenge (GoogleAuthController::exchange).
  assert.equal(challenge, createHash('sha256').update(verifier).digest('base64url'))
  assert.equal(APP_RETURN_URL, 'edu.cdm.portal://google-auth')
  assert.deepEqual(parseAppReturn('edu.cdm.portal://google-auth?code=abc'), { code: 'abc', error: '' })
  assert.deepEqual(parseAppReturn('edu.cdm.portal://google-auth?error=Expired'), { code: '', error: 'Expired' })
  assert.equal(parseAppReturn('https://evil.example.test/google-auth?code=abc'), null)
  const manifest = read('../android/app/src/main/AndroidManifest.xml')
  assert.match(manifest, /<data android:scheme="edu\.cdm\.portal" android:host="google-auth" \/>/)
})
