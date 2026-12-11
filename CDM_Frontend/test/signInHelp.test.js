import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { isRoleAllowedOnClient } from '../src/config/clientPlatform.js'

const read = (path) => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8')
const view = read('src/views/SignInHelpView.vue')
const backend = (path) => readFileSync(new URL(`../../backend/${path}`, import.meta.url), 'utf8')

test('the How to sign in page is a public route linked from every sign-in screen and the homepage', () => {
  const router = read('src/router/index.js')
  assert.match(router, /path: '\/sign-in-help',\s*name: 'sign-in-help',\s*component: SignInHelpView,\s*meta: \{ title: 'How to sign in' \}/)
  const route = router.slice(router.indexOf("path: '/sign-in-help'"), router.indexOf('},', router.indexOf("path: '/sign-in-help'")))
  assert.doesNotMatch(route, /requiresAuth|guestOnly|platforms/)

  const login = read('src/views/LoginView.vue')
  assert.equal(login.match(/to="\/sign-in-help"/g).length, 5, 'website, Android, desktop app, alternate layout and the site footer')
  assert.match(login, /class="desktop-login-help"><RouterLink to="\/sign-in-help">How to sign in<\/RouterLink>[\s\S]*?Ask the system administrator to reset it\./)
  assert.match(read('src/components/public/WebsitePublicHome.vue'), /<RouterLink to="\/sign-in-help">How to sign in<\/RouterLink>/)
  // The Android app no longer tells professors to sign in there.
  assert.match(login, /Use your student number, or your username if you are an applicant\./)
  assert.doesNotMatch(login, /app-login-intro">Use your student number, professor email or username/)
})

test('the guide covers every kind of account and prints each part on its own page', () => {
  for (const id of ['students', 'activate', 'applicants', 'professors', 'forgot', 'registrar']) assert.match(view, new RegExp(`id: '${id}'`))
  assert.match(view, /id="email-code"/)
  assert.match(view, /id="trouble"/)
  assert.match(view, /@click="printGuide"/)
  assert.match(view, /@media print \{[\s\S]*\.help-group \{[^}]*break-after: page/)
})

test('the guide states where each role may sign in, matching the real platform rules', () => {
  const block = (id) => view.slice(view.indexOf(`id: '${id}'`), view.indexOf('notes:', view.indexOf(`id: '${id}'`)))
  assert.match(block('professors'), /where: \['Website only'\]/)
  assert.equal(isRoleAllowedOnClient('Professor', 'mobile'), false)
  assert.equal(isRoleAllowedOnClient('Professor', 'desktop'), false)
  assert.match(block('registrar'), /where: \['Desktop app only'\]/)
  assert.equal(isRoleAllowedOnClient('Registrar Staff', 'web'), false)
  assert.match(block('students'), /where: \['Website', 'Android app'\]/)
  assert.equal(isRoleAllowedOnClient('Student', 'mobile'), true)
  // Activation is offered on the website sign-in page only.
  assert.match(block('activate'), /where: \['Website only'\]/)
  assert.match(read('src/views/LoginView.vue'), /v-if="clientPlatform === 'web'"[^>]*>Activate student or alumni account/)
})

test('the guide matches the server: identifiers, who gets an email code, and code limits', () => {
  const auth = backend('app/Services/AuthenticationService.php')
  assert.match(auth, /Students use their student number, Professors use email, and other roles use username/)
  const login = backend('app/Http/Controllers/Api/AuthController.php')
  assert.match(login, /if \(\$client !== ClientPlatform::DESKTOP && \$user->role\?->role_name !== Role::PROFESSOR\) \{\s*\$challenge = \$this->loginOtpService->create/)
  assert.match(view, /No email code is needed/)
  const otp = backend('app/Services/LoginOtpService.php')
  assert.match(otp, /CODE_TTL_MINUTES = 5;/)
  assert.match(otp, /RESEND_COOLDOWN_SECONDS = 60;/)
  assert.match(otp, /MAX_ATTEMPTS = 5;/)
  assert.match(view, /works for 5 minutes/)
  assert.match(view, /After 5 wrong tries/)
  assert.match(view, /new code after 1 minute/)
  // Activation and guest passwords are at least 8 characters.
  assert.match(backend('app/Http/Controllers/Api/StudentAccountActivationController.php'), /'password' => \['required', 'string', 'min:8', 'confirmed'\]/)
  assert.match(backend('app/Http/Requests/RegisterGuestRequest.php'), /'password' => \['required', 'string', 'min:8', 'confirmed'\]/)
  assert.equal(view.match(/at least 8 characters/g).length, 3)
})

test('the desktop app shows only the Registrar part; the website and Android app never show it', () => {
  assert.match(view, /const isDesktop = clientPlatform === 'desktop'/)
  assert.match(view, /groups\.filter\(\(group\) => \(group\.id === 'registrar'\) === isDesktop\)/)
  assert.match(view, /<section v-for="group in visibleGroups"/)
  assert.match(view, /<section v-if="!isDesktop" id="email-code"/)
  assert.match(view, /v-for="\[problem, answer\] in visibleTroubles"/)
  assert.doesNotMatch(view, /<section v-for="group in groups"/)
})

test('the section chooser scrolls instead of using #anchors the hash router would read as pages', () => {
  const chooser = view.slice(view.indexOf('class="help-chooser"'), view.indexOf('</nav>'))
  assert.doesNotMatch(chooser, /href=/)
  assert.match(chooser, /@click="showSection\(group\.id\)"/)
  assert.match(view, /function showSection\(id\) \{\s*document\.getElementById\(id\)\?\.scrollIntoView/)
})

test('Forgot password is offered on the website only and matches the server reset rules', () => {
  const login = read('src/views/LoginView.vue')
  assert.equal(login.match(/class="forgot-password-link" @click="showForgotPassword = true">Forgot password\?<\/button>/g).length, 2)
  assert.match(login, /<p v-if="clientPlatform === 'web'" class="forgot-password-row">/)
  assert.match(login, /<ForgotPassword v-if="clientPlatform === 'web' && showForgotPassword"/)
  const dialog = read('src/components/ForgotPassword.vue')
  assert.match(dialog, /apiClient\.post\('\/password\/forgot', \{ identifier: /)
  assert.match(dialog, /apiClient\.post\('\/password\/reset', \{/)
  const routes = backend('routes/api.php')
  assert.match(routes, /Route::post\('\/password\/forgot', \[PasswordResetController::class, 'request'\]\)->middleware\('throttle:10,1'\)/)
  assert.match(routes, /Route::post\('\/password\/reset', \[PasswordResetController::class, 'reset'\]\)->middleware\('throttle:20,1'\)/)
  const service = backend('app/Services/PasswordResetService.php')
  assert.match(service, /CODE_TTL_MINUTES = 10;/)
  assert.match(service, /RESEND_COOLDOWN_SECONDS = 60;/)
  assert.match(service, /MAX_ATTEMPTS = 5;/)
  const forgot = view.slice(view.indexOf("id: 'forgot'"), view.indexOf("id: 'registrar'"))
  assert.match(forgot, /where: \['Website only'\]/)
  assert.match(forgot, /works for 10 minutes/)
  assert.match(forgot, /"Send code"/)
  assert.match(forgot, /"Change password"/)
  assert.doesNotMatch(view, /no "Forgot password" link yet/)
})
