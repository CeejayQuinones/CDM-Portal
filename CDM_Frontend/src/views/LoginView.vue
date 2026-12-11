<script setup>
import StatusToast from '../components/StatusToast.vue'
import { defineAsyncComponent, nextTick, onBeforeUnmount, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import RegistrationWizard from '../components/RegistrationWizard.vue'
import StudentAccountActivation from '../components/StudentAccountActivation.vue'
import ForgotPassword from '../components/ForgotPassword.vue'
import LoginOtpVerification from '../components/LoginOtpVerification.vue'
import { useAuthStore } from '../stores/authStore'
import { dashboardForRole } from '../utils/roleDashboard'
import { runLoginRequest } from '../utils/loginFlow'
import { apiClient } from '../services/apiClient'
import { clientPlatform } from '../config/clientPlatform'
import { portalSealUrl as logoUrl } from '../config/portalSeal'
import { takeSignOutReason } from '../services/sessionActivity'
import { forgetRememberedAccount, readRememberedAccount, rememberAccount } from '../utils/rememberedAccount'
import { biometricStatus, forgetBiometricSignIn, markBiometricOffer, readRememberedDevice, takeBiometricAutoPrompt, unlockDeviceKey } from '../services/biometricSignIn'
import desktopSealUrl from '../assets/styles/images/display/cdm_logo.webp'
import desktopBuildingUrl from '../assets/styles/images/display/CDM-bdng.webp'

// Website only; the Android app has its own sign-in screen and Desktop has its own login.
const WebsitePublicHome = import.meta.env.VITE_CDM_CLIENT === 'web'
  ? defineAsyncComponent(() => import('../components/public/WebsitePublicHome.vue'))
  : null

const router = useRouter()
const route = useRoute()
const authStore = useAuthStore()
const rememberedAccount = ref(clientPlatform !== 'desktop' ? readRememberedAccount() : null)
const form = reactive({ username: rememberedAccount.value?.username || '', password: '' })
const rememberUsername = ref(Boolean(rememberedAccount.value))
const SIGN_OUT_NOTICES = {
  idle: 'Signed out due to inactivity. Please sign in again.',
  expired: 'Your session ended. Please sign in again.',
}
const signOutNotice = ref(SIGN_OUT_NOTICES[takeSignOutReason()] || '')
const errors = ref({})
const formError = ref(route.query.platformDenied === '1'
  ? 'This account cannot use this CDM Portal application. Sign in through an authorized platform.'
  : '')
const isLoading = ref(false)
const showPostLoginLoading = ref(false)
const showPassword = ref(false)
const showRegistration = ref(route.query.signup === '1')
// The link in every account-visit email (#/login?visit=REFERENCE) opens that visit's status.
const visitLink = ref(typeof route.query.visit === 'string' ? route.query.visit : '')
const showStudentActivation = ref(Boolean(visitLink.value))
// Website only: the server refuses password resets from the Android and desktop apps.
const showForgotPassword = ref(false)
function passwordWasReset(identifier) {
  form.username = identifier
  form.password = ''
}
const closeStudentActivation = () => {
  showStudentActivation.value = false
  if (visitLink.value) {
    visitLink.value = ''
    const { visit, ...query } = route.query
    router.replace({ query })
  }
}
const registrationSuccess = ref(Boolean(route.query.registered))
const mobileMenuOpen = ref(false)
const otpError = ref('')
let viewActive = true
let googleMessageHandler = null
let googlePopup = null
let googlePopupMonitor = null

const setLoginLoading = (loading) => {
  if (viewActive) isLoading.value = loading
}

// Android: a phone trusted for fingerprint sign-in shows a fingerprint button under Sign in, and
// when the app is opened the fingerprint prompt appears by itself (once per launch).
const biometricDevice = ref(clientPlatform === 'mobile' ? readRememberedDevice() : null)
const biometricReady = ref(false)
const biometricBusy = ref(false)
if (biometricDevice.value) {
  biometricStatus().then(({ available }) => {
    if (!viewActive) return
    biometricReady.value = available
    if (available && takeBiometricAutoPrompt()) signInWithFingerprint()
  })
}

const signInWithFingerprint = async () => {
  if (isLoading.value || biometricBusy.value) return
  formError.value = ''
  biometricBusy.value = true
  try {
    const deviceKey = await unlockDeviceKey()
    await authStore.signInWithDevice(deviceKey)
    await navigateAfterAuthentication()
  } catch (error) {
    if (!viewActive) return
    // The server refused the key (phone removed, password changed, unused 90 days): stop offering it.
    if (error.forgotten || error.response?.status === 401) {
      await forgetBiometricSignIn()
      biometricDevice.value = null
    }
    if (!error.cancelled) {
      formError.value = error.response?.data?.message || error.message || 'Fingerprint sign-in failed. Sign in with your password.'
    }
  } finally {
    if (viewActive) biometricBusy.value = false
  }
}

const navigateAfterAuthentication = async () => {
  // The app shell then offers fingerprint sign-in once, if this phone can use it.
  if (clientPlatform === 'mobile') markBiometricOffer()
  if (viewActive && clientPlatform === 'web') showPostLoginLoading.value = true
  try {
    const destination = typeof route.query.redirect === 'string' ? route.query.redirect : dashboardForRole(authStore.currentRole)
    await router.replace(destination)
  } finally {
    if (viewActive) showPostLoginLoading.value = false
  }
}

onBeforeUnmount(() => {
  viewActive = false
  if (googleMessageHandler) window.removeEventListener('message', googleMessageHandler)
  if (googlePopupMonitor) clearInterval(googlePopupMonitor)
  googlePopup?.close()
  stopAppGoogleReturn?.()
})

const services = [
  { tag: 'Admissions', poster: 'Application access', title: 'Admissions', description: 'Create and follow your application through the approved admissions workflow.' },
  { tag: 'Enrollment', poster: 'Academic registration', title: 'Enrollment', description: 'Review enrollment status, subjects, schedules, and the Certificate of Registration.' },
  { tag: 'Records', poster: 'Student records', title: 'Student Records', description: 'Access academic records and track physical document requirements.' },
  { tag: 'Documents', poster: 'Registrar services', title: 'Document Requests', description: 'Request official documents and follow claim-code and appointment updates.' },
]

const scrollTo = async (id) => {
  mobileMenuOpen.value = false
  await nextTick()
  document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

const submit = async () => {
  if (isLoading.value) return
  errors.value = {}
  formError.value = ''
  if (!form.username.trim()) errors.value.username = 'Enter your student number, professor email, or username.'
  if (!form.password) errors.value.password = 'Password is required.'
  if (Object.keys(errors.value).length) return

  await runLoginRequest({
    credentials: {
      username: form.username.trim(),
      password: form.password,
    },
    login: async (credentials) => {
      const result = await authStore.login(credentials)
      saveRememberedUsername(credentials.username)
      return result
    },
    setLoading: setLoginLoading,
    redirect: navigateAfterAuthentication,
    onError: (error, message) => {
      if (!viewActive) return
      const backendErrors = error.response?.data?.errors
      errors.value = Object.fromEntries(Object.entries(backendErrors || {}).map(([field, messages]) => [field, messages[0]]))
      formError.value = message
    },
  })
}

// Only after the password is accepted, so a mistyped username is never remembered.
const saveRememberedUsername = (username) => {
  if (clientPlatform !== 'web') return
  if (rememberUsername.value) {
    rememberAccount(username)
    rememberedAccount.value = { username }
  } else {
    forgetRememberedAccount()
    rememberedAccount.value = null
  }
}

const useAnotherAccount = async () => {
  forgetRememberedAccount()
  rememberedAccount.value = null
  rememberUsername.value = false
  form.username = ''
  form.password = ''
  await nextTick()
  document.getElementById('website-username')?.focus()
}

const backendUrl = () => {
  const base = new URL(apiClient.defaults.baseURL || '/api', window.location.origin)
  return `${base.origin}${base.pathname.replace(/\/api\/?$/, '')}`
}

const completeGoogleSignIn = async (code, verifier) => {
  setLoginLoading(true)
  try {
    const result = await authStore.exchangeGoogleCode(code, verifier)
    if (result?.requiresOtp) return
    await navigateAfterAuthentication()
  } catch (error) {
    if (viewActive) {
      formError.value = error.response?.data?.message || 'Google sign-in could not be completed. Please try again.'
    }
  } finally {
    setLoginLoading(false)
  }
}

// Android app: Google opens in a Chrome tab and returns through the app link (mobileGoogleSignIn.js).
const googleSigningIn = ref(false)
let stopAppGoogleReturn = null
const googleSignInApp = async () => {
  if (isLoading.value || googleSigningIn.value) return
  formError.value = ''
  googleSigningIn.value = true
  const google = await import('../services/mobileGoogleSignIn')
  stopAppGoogleReturn?.()
  stopAppGoogleReturn = google.listenForAppReturn({
    onCancel: () => { googleSigningIn.value = false },
    onReturn: async ({ code, error }) => {
      stopAppGoogleReturn?.()
      stopAppGoogleReturn = null
      googleSigningIn.value = false
      const verifier = google.takeVerifier()
      if (!viewActive) return
      if (error || !code || !verifier) {
        formError.value = error || 'Google sign-in could not be completed. Please try again.'
        return
      }
      await completeGoogleSignIn(code, verifier)
    },
  })
  try {
    await google.startAppGoogleSignIn(backendUrl())
  } catch {
    stopAppGoogleReturn?.()
    stopAppGoogleReturn = null
    googleSigningIn.value = false
    formError.value = 'Google sign-in could not be opened. Please try again.'
  }
}

const googleSignIn = () => {
  if (clientPlatform === 'mobile') return googleSignInApp()
  if (isLoading.value || googlePopup) return
  formError.value = ''
  googlePopup = window.open(`${backendUrl()}/auth/google/redirect?client=${encodeURIComponent(clientPlatform)}`, 'cdm-google-auth', 'popup,width=520,height=700')
  if (!googlePopup) {
    formError.value = 'Allow pop-ups to continue with Google.'
    return
  }
  googlePopupMonitor = window.setInterval(() => {
    if (!googlePopup?.closed) return
    clearInterval(googlePopupMonitor)
    googlePopupMonitor = null
    googlePopup = null
    if (googleMessageHandler) window.removeEventListener('message', googleMessageHandler)
    googleMessageHandler = null
  }, 400)
  googleMessageHandler = async (event) => {
    if (event.origin !== new URL(backendUrl()).origin || event.data?.type !== 'cdm-google-auth') return
    window.removeEventListener('message', googleMessageHandler)
    googleMessageHandler = null
    if (googlePopupMonitor) clearInterval(googlePopupMonitor)
    googlePopupMonitor = null
    googlePopup.close()
    googlePopup = null
    if (!viewActive) return
    if (event.data.error) {
      formError.value = event.data.error
      return
    }
    await completeGoogleSignIn(event.data.code)
  }
  window.addEventListener('message', googleMessageHandler)
}

const verifyLoginOtp = async (code) => {
  if (isLoading.value) return
  otpError.value = ''
  setLoginLoading(true)
  try {
    await authStore.verifyLoginOtp(code)
    await navigateAfterAuthentication()
  } catch (error) {
    otpError.value = error.response?.data?.errors?.code?.[0]
      || error.response?.data?.errors?.challenge_id?.[0]
      || error.response?.data?.message
      || error.message
      || 'Unable to verify the code. Please try again.'
  } finally {
    setLoginLoading(false)
  }
}

const resendLoginOtp = async () => {
  if (isLoading.value) return
  otpError.value = ''
  setLoginLoading(true)
  try {
    await authStore.resendLoginOtp()
  } catch (error) {
    otpError.value = error.response?.data?.errors?.challenge_id?.[0]
      || error.response?.data?.message
      || error.message
      || 'Unable to resend the code. Please try again.'
  } finally {
    setLoginLoading(false)
  }
}

const cancelLoginOtp = () => {
  authStore.cancelLoginOtp()
  otpError.value = ''
  form.password = ''
}

const registrationComplete = () => {
  showRegistration.value = false
  registrationSuccess.value = true
  scrollTo('login')
}
</script>

<template>
  <WebsitePublicHome v-if="WebsitePublicHome" :logo-url="logoUrl" :authenticating="showPostLoginLoading" @start-admission="showRegistration = true">
    <template #login>
      <aside id="login" class="login-card" aria-labelledby="website-login-title">
        <div class="card-brand"><img :src="logoUrl" alt="" width="1254" height="1254" /><span>CDM <strong>PORTAL</strong></span></div>
        <p class="card-kicker">Account access</p>
        <h2 id="website-login-title">Welcome back</h2>
        <p class="login-intro">Sign in with your campus credentials.</p>
        <StatusToast v-model="registrationSuccess" text="Account created successfully. You can now sign in." />
        <LoginOtpVerification
          v-if="authStore.pendingLoginChallenge && clientPlatform !== 'desktop'"
          :challenge="authStore.pendingLoginChallenge"
          :busy="isLoading"
          :error="otpError"
          @verify="verifyLoginOtp"
          @resend="resendLoginOtp"
          @back="cancelLoginOtp"
        />
        <form v-else novalidate @submit.prevent="submit">
          <p v-if="signOutNotice && !formError" class="session-ended" role="status"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 7.5V12l3 2" /></svg>{{ signOutNotice }}</p>
          <p v-if="formError" class="form-error" role="alert">{{ formError }}</p>
          <p v-if="rememberedAccount" class="remembered-account">
            <span>Signing in as <strong>{{ rememberedAccount.username }}</strong></span>
            <button type="button" @click="useAnotherAccount">Not you?</button>
          </p>
          <label for="website-username">Student number, professor email, or username</label>
          <div class="input-with-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M7 10h4M7 14h7M16 10h2" /></svg><input id="website-username" v-model="form.username" autocomplete="username" placeholder="Student number" :aria-invalid="Boolean(errors.username)" /></div>
          <p v-if="errors.username" class="field-error">{{ errors.username }}</p>
          <label for="website-password">Password</label>
          <div class="input-with-icon password-field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2" /><path d="M8 10V7a4 4 0 0 1 8 0v3" /></svg><input id="website-password" v-model="form.password" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" placeholder="Enter your password" :aria-invalid="Boolean(errors.password)" /><button type="button" @click="showPassword = !showPassword">{{ showPassword ? 'Hide' : 'Show' }}</button></div>
          <p v-if="errors.password" class="field-error">{{ errors.password }}</p>
          <label class="remember-username" for="website-remember-username">
            <input id="website-remember-username" v-model="rememberUsername" type="checkbox" />
            <span>Remember my student number</span>
          </label>
          <p class="forgot-password-row"><button type="button" class="forgot-password-link" @click="showForgotPassword = true">Forgot password?</button></p>
          <button class="sign-in-button" type="submit" :disabled="isLoading">{{ isLoading ? 'Signing in…' : 'Sign in to portal' }} <span>→</span></button>
          <!-- Google's sign-in redirect cannot return to the installed Android app, so it stays Website-only. -->
          <div v-if="clientPlatform === 'web'" class="google-auth-option">
            <div class="divider google-divider"><span>Professor or Student?</span></div>
            <button class="google-sign-in-button" type="button" :disabled="isLoading" @click="googleSignIn">
              <svg class="google-sign-in-icon" viewBox="0 0 24 24" aria-hidden="true">
                <path fill="#4285F4" d="M21.6 12.23c0-.71-.06-1.24-.2-1.79H12v3.4h5.52a4.71 4.71 0 0 1-2.05 3.09l-.02.11 2.98 2.31.21.02c1.94-1.79 2.96-4.43 2.96-7.14Z" />
                <path fill="#34A853" d="M12 22c2.7 0 4.97-.89 6.63-2.43l-3.17-2.45c-.85.58-2 1-3.46 1a6.01 6.01 0 0 1-5.68-4.15l-.11.01-3.1 2.4-.04.11A10 10 0 0 0 12 22Z" />
                <path fill="#FBBC05" d="M6.32 13.97A6.16 6.16 0 0 1 6 12c0-.69.12-1.36.31-1.97v-.12L3.18 7.47l-.1.05A10 10 0 0 0 2 12c0 1.61.38 3.14 1.07 4.49l3.25-2.52Z" />
                <path fill="#EA4335" d="M12 5.88c1.88 0 3.15.81 3.88 1.49l2.82-2.76A9.57 9.57 0 0 0 12 2a10 10 0 0 0-8.93 5.52l3.24 2.51A6.03 6.03 0 0 1 12 5.88Z" />
              </svg>
              <span>Continue with Google</span>
            </button>
          </div>
          <div class="divider guest-divider"><span>New to CDM Portal?</span></div>
          <button class="sign-up-button" type="button" @click="showRegistration = true">Create a Guest account</button>
          <button v-if="clientPlatform === 'web'" class="sign-up-button" type="button" @click="showStudentActivation = true">Activate student or alumni account</button>
        </form>
        <p class="legal-links"><RouterLink to="/sign-in-help">How to sign in</RouterLink><span>·</span><RouterLink to="/terms">Terms & Conditions</RouterLink><span>·</span><RouterLink to="/privacy">Privacy Policy</RouterLink></p>
      </aside>
    </template>
  </WebsitePublicHome>
  <div v-else-if="clientPlatform === 'mobile'" class="app-login" :style="{ '--campus-image': `url(${desktopBuildingUrl})` }">
    <!-- The Website's campus photo, slowly drifting behind the sign-in sheet. -->
    <div class="app-login-backdrop" aria-hidden="true"><span></span></div>
    <header class="app-login-brand">
      <img :src="logoUrl" alt="" width="1254" height="1254" />
      <h1>CDM Portal</h1>
      <p>Colegio de Montalban</p>
    </header>
    <section class="app-login-sheet" aria-labelledby="app-login-title">
      <h2 id="app-login-title">Sign in</h2>
      <p class="app-login-intro">Use your student number, or your username if you are an applicant.</p>
      <StatusToast v-model="registrationSuccess" text="Account created. You can now sign in." />
      <LoginOtpVerification
        v-if="authStore.pendingLoginChallenge"
        :challenge="authStore.pendingLoginChallenge"
        :busy="isLoading"
        :error="otpError"
        @verify="verifyLoginOtp"
        @resend="resendLoginOtp"
        @back="cancelLoginOtp"
      />
      <form v-else novalidate @submit.prevent="submit">
        <p v-if="signOutNotice && !formError" class="app-login-banner" role="status">{{ signOutNotice }}</p>
        <p v-if="formError" class="app-login-banner error" role="alert">{{ formError }}</p>
        <p v-if="rememberedAccount" class="app-login-remembered">
          <span>Signing in as <strong>{{ rememberedAccount.username }}</strong></span>
          <button type="button" @click="useAnotherAccount">Not you?</button>
        </p>
        <div class="app-field" :class="{ invalid: errors.username }">
          <input id="app-username" v-model="form.username" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder=" " :aria-invalid="Boolean(errors.username)" />
          <label for="app-username">Student number or username</label>
        </div>
        <p v-if="errors.username" class="app-field-error">{{ errors.username }}</p>
        <div class="app-field" :class="{ invalid: errors.password }">
          <input id="app-password" v-model="form.password" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" placeholder=" " :aria-invalid="Boolean(errors.password)" />
          <label for="app-password">Password</label>
          <button type="button" class="app-field-action" :aria-label="showPassword ? 'Hide password' : 'Show password'" :aria-pressed="showPassword" @click="showPassword = !showPassword">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z" /><circle cx="12" cy="12" r="3" /><path v-if="showPassword" d="M4 4l16 16" /></svg>
          </button>
        </div>
        <p v-if="errors.password" class="app-field-error">{{ errors.password }}</p>
        <label class="app-login-remember" for="app-remember-username">
          <input id="app-remember-username" v-model="rememberUsername" type="checkbox" />
          <span>Remember me on this phone</span>
        </label>
        <button class="app-login-submit" type="submit" :disabled="isLoading">
          <span v-if="isLoading" class="app-login-spinner" aria-hidden="true"></span>{{ isLoading ? 'Signing in…' : 'Sign in' }}
        </button>
        <button v-if="biometricReady && biometricDevice" type="button" class="app-login-fingerprint" :class="{ busy: biometricBusy }" :disabled="isLoading || biometricBusy" :aria-label="`Sign in with fingerprint as ${biometricDevice.username}`" @click="signInWithFingerprint">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 10a2 2 0 0 0-2 2c0 1.02-.1 2.51-.26 4M14 13.12c0 2.38 0 6.38-1 8.88M17.29 21.02c.12-.6.43-2.3.5-3.02M2 12a10 10 0 0 1 18-6M2 16h.01M21.8 16c.2-2 .131-5.354 0-6M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2M8.65 22c.21-.66.45-1.32.57-2M9 6.8a6 6 0 0 1 9 5.2v2" /></svg>
          <span>{{ biometricBusy ? 'Waiting for fingerprint…' : 'Sign in with fingerprint' }}</span>
        </button>
        <div class="app-login-or" aria-hidden="true"><span>or</span></div>
        <button class="app-login-google" type="button" :disabled="isLoading || googleSigningIn" @click="googleSignIn">
          <svg class="google-sign-in-icon" viewBox="0 0 24 24" aria-hidden="true">
            <path fill="#4285F4" d="M21.6 12.23c0-.71-.06-1.24-.2-1.79H12v3.4h5.52a4.71 4.71 0 0 1-2.05 3.09l-.02.11 2.98 2.31.21.02c1.94-1.79 2.96-4.43 2.96-7.14Z" />
            <path fill="#34A853" d="M12 22c2.7 0 4.97-.89 6.63-2.43l-3.17-2.45c-.85.58-2 1-3.46 1a6.01 6.01 0 0 1-5.68-4.15l-.11.01-3.1 2.4-.04.11A10 10 0 0 0 12 22Z" />
            <path fill="#FBBC05" d="M6.32 13.97A6.16 6.16 0 0 1 6 12c0-.69.12-1.36.31-1.97v-.12L3.18 7.47l-.1.05A10 10 0 0 0 2 12c0 1.61.38 3.14 1.07 4.49l3.25-2.52Z" />
            <path fill="#EA4335" d="M12 5.88c1.88 0 3.15.81 3.88 1.49l2.82-2.76A9.57 9.57 0 0 0 12 2a10 10 0 0 0-8.93 5.52l3.24 2.51A6.03 6.03 0 0 1 12 5.88Z" />
          </svg>
          <span>{{ googleSigningIn ? 'Opening Google…' : 'Continue with Google' }}</span>
        </button>
      </form>
      <div class="app-login-footer">
        <button type="button" class="app-login-text-button" @click="showRegistration = true">New to CDM Portal? <strong>Create a Guest account</strong></button>
        <p><RouterLink to="/sign-in-help">Help</RouterLink><span aria-hidden="true">·</span><RouterLink to="/terms">Terms</RouterLink><span aria-hidden="true">·</span><RouterLink to="/privacy">Privacy</RouterLink></p>
      </div>
    </section>
  </div>

  <div v-else-if="clientPlatform === 'desktop'" class="desktop-login-page">
    <div class="desktop-login-atmosphere" aria-hidden="true">
      <span class="desktop-login-curve desktop-login-curve--top"></span>
      <span class="desktop-login-curve desktop-login-curve--bottom"></span>
      <img class="desktop-login-building" :src="desktopBuildingUrl" alt="" />
    </div>

    <section class="desktop-login-glass" aria-labelledby="desktop-login-title">
      <div class="desktop-login-brand">
        <img class="desktop-login-seal" :src="desktopSealUrl" alt="Colegio de Montalban seal" width="315" height="316" />
        <div class="desktop-login-brand-copy">
          <p class="desktop-login-kicker">Colegio de Montalban</p>
          <h1>CDM Portal</h1>
          <p>Academic Workspace</p>
        </div>
      </div>

      <span class="desktop-login-divider" aria-hidden="true"></span>

      <div class="desktop-login-access">
        <header>
          <p class="desktop-login-kicker">Account access</p>
          <h2 id="desktop-login-title">Sign in</h2>
          <p>Use your authorized CDM Portal credentials.</p>
        </header>

        <p v-if="formError" class="desktop-login-error" role="alert">{{ formError }}</p>
        <form novalidate @submit.prevent="submit">
          <label for="desktop-username">Username</label>
          <div class="desktop-login-field" :class="{ 'desktop-login-field--invalid': errors.username }">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6.5A2.5 2.5 0 0 1 6.5 4h11A2.5 2.5 0 0 1 20 6.5v11a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 17.5v-11Z"/><path d="m5 7 7 5 7-5"/></svg>
            <input id="desktop-username" v-model="form.username" autocomplete="username" placeholder="Enter your username" :aria-invalid="Boolean(errors.username)" :aria-describedby="errors.username ? 'desktop-username-error' : undefined" />
          </div>
          <p v-if="errors.username" id="desktop-username-error" class="desktop-login-field-error">{{ errors.username }}</p>

          <label for="desktop-password">Password</label>
          <div class="desktop-login-field" :class="{ 'desktop-login-field--invalid': errors.password }">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
            <input id="desktop-password" v-model="form.password" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" placeholder="Enter your password" :aria-invalid="Boolean(errors.password)" :aria-describedby="errors.password ? 'desktop-password-error' : undefined" />
            <button class="desktop-password-toggle" type="button" :aria-label="showPassword ? 'Hide password' : 'Show password'" :title="showPassword ? 'Hide password' : 'Show password'" @click="showPassword = !showPassword">
              <svg v-if="showPassword" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3 21 21"/><path d="M10.6 10.7a2 2 0 0 0 2.7 2.7"/><path d="M9.9 4.2A10.7 10.7 0 0 1 12 4c5.5 0 9 6 9 6a17.7 17.7 0 0 1-2.1 2.8M6.6 6.6C4.4 8 3 10 3 10s3.5 6 9 6c1 0 1.9-.2 2.8-.5"/></svg>
              <svg v-else viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12s3.5-6 9-6 9 6 9 6-3.5 6-9 6-9-6-9-6Z"/><circle cx="12" cy="12" r="2.5"/></svg>
            </button>
          </div>
          <p v-if="errors.password" id="desktop-password-error" class="desktop-login-field-error">{{ errors.password }}</p>

          <button class="desktop-login-submit" type="submit" :disabled="isLoading">
            <span>{{ isLoading ? 'Signing in…' : 'Sign in' }}</span>
            <svg v-if="!isLoading" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"/></svg>
            <span v-else class="desktop-login-spinner" aria-hidden="true"></span>
          </button>
        </form>
        <p class="desktop-login-security-note">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 5 6v5c0 4.6 2.8 8 7 10 4.2-2 7-5.4 7-10V6l-7-3Z"/><path d="m9 12 2 2 4-4"/></svg>
          Authorized Registrar and Admin access only.
        </p>
        <p class="desktop-login-help"><RouterLink to="/sign-in-help">How to sign in</RouterLink><span aria-hidden="true">·</span>Forgot your password? Ask the system administrator to reset it.</p>
      </div>
    </section>

    <p class="desktop-login-footnote">Official academic services workspace</p>
  </div>

  <div v-else class="public-page">
    <header class="site-header">
      <div class="nav-shell">
        <button class="brand-link" type="button" aria-label="Colegio de Montalban home" @click="scrollTo('home')">
          <img :src="logoUrl" alt="" width="1254" height="1254" />
          <span><strong>CDM Portal</strong><small>Colegio de Montalban</small></span>
        </button>
        <button class="menu-button" type="button" :aria-expanded="mobileMenuOpen" aria-label="Toggle navigation" @click="mobileMenuOpen = !mobileMenuOpen"><span></span><span></span><span></span></button>
        <nav :class="{ open: mobileMenuOpen }" aria-label="Main navigation">
          <button type="button" @click="scrollTo('home')">Home</button>
          <button type="button" @click="scrollTo('services')">Services</button>
          <button type="button" @click="scrollTo('about')">About</button>
          <button class="nav-login" type="button" @click="scrollTo('login')">Login</button>
        </nav>
      </div>
    </header>

    <main>
      <section id="home" class="hero-section">
        <div class="hero-pattern"></div>
        <div class="hero-shell">
          <div class="hero-copy">
            <p class="hero-kicker"><span></span> Colegio de Montalban</p>
            <h1>Your campus services,<br /><em>one portal away.</em></h1>
            <p class="hero-description">Access student records, enrollment, document requests, announcements, and campus services in one practical place.</p>
            <div class="hero-actions">
              <button type="button" class="yellow-button" @click="scrollTo('login')">Access the portal <span>→</span></button>
              <button type="button" class="text-button" @click="scrollTo('about')">Discover CDM <span>↓</span></button>
            </div>
            <div class="trust-line"><span>Official school portal</span><span>Secure account access</span><span>Built for the CDM community</span></div>
          </div>

          <aside id="login" class="login-card" aria-labelledby="login-title">
            <div class="card-brand"><img :src="logoUrl" alt="" width="1254" height="1254" /><span>CDM <strong>PORTAL</strong></span></div>
            <p class="card-kicker">Account access</p>
            <h2 id="login-title">Welcome back</h2>
            <p class="login-intro">Sign in with your campus credentials.</p>
            <StatusToast v-model="registrationSuccess" text="Account created successfully. You can now sign in." />
            <LoginOtpVerification
              v-if="authStore.pendingLoginChallenge && clientPlatform !== 'desktop'"
              :challenge="authStore.pendingLoginChallenge"
              :busy="isLoading"
              :error="otpError"
              @verify="verifyLoginOtp"
              @resend="resendLoginOtp"
              @back="cancelLoginOtp"
            />
            <form v-else novalidate @submit.prevent="submit">
              <p v-if="formError" class="form-error" role="alert">{{ formError }}</p>
              <label for="username">Student number, professor email, or username</label>
              <div class="input-with-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M7 10h4M7 14h7M16 10h2" /></svg><input id="username" v-model="form.username" autocomplete="username" placeholder="Student number" :aria-invalid="Boolean(errors.username)" /></div>
              <p v-if="errors.username" class="field-error">{{ errors.username }}</p>
              <label for="password">Password</label>
              <div class="input-with-icon password-field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2" /><path d="M8 10V7a4 4 0 0 1 8 0v3" /></svg><input id="password" v-model="form.password" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" placeholder="Enter your password" :aria-invalid="Boolean(errors.password)" /><button type="button" @click="showPassword = !showPassword">{{ showPassword ? 'Hide' : 'Show' }}</button></div>
              <p v-if="errors.password" class="field-error">{{ errors.password }}</p>
              <p v-if="clientPlatform === 'web'" class="forgot-password-row"><button type="button" class="forgot-password-link" @click="showForgotPassword = true">Forgot password?</button></p>
              <button class="sign-in-button" type="submit" :disabled="isLoading">{{ isLoading ? 'Signing in…' : 'Sign in to portal' }} <span>→</span></button>
              <template v-if="clientPlatform === 'web'">
                <div class="google-auth-option">
                  <div class="divider google-divider"><span>Professor or Student?</span></div>
                  <button class="google-sign-in-button" type="button" :disabled="isLoading" @click="googleSignIn">
                    <svg class="google-sign-in-icon" viewBox="0 0 24 24" aria-hidden="true">
                      <path fill="#4285F4" d="M21.6 12.23c0-.71-.06-1.24-.2-1.79H12v3.4h5.52a4.71 4.71 0 0 1-2.05 3.09l-.02.11 2.98 2.31.21.02c1.94-1.79 2.96-4.43 2.96-7.14Z" />
                      <path fill="#34A853" d="M12 22c2.7 0 4.97-.89 6.63-2.43l-3.17-2.45c-.85.58-2 1-3.46 1a6.01 6.01 0 0 1-5.68-4.15l-.11.01-3.1 2.4-.04.11A10 10 0 0 0 12 22Z" />
                      <path fill="#FBBC05" d="M6.32 13.97A6.16 6.16 0 0 1 6 12c0-.69.12-1.36.31-1.97v-.12L3.18 7.47l-.1.05A10 10 0 0 0 2 12c0 1.61.38 3.14 1.07 4.49l3.25-2.52Z" />
                      <path fill="#EA4335" d="M12 5.88c1.88 0 3.15.81 3.88 1.49l2.82-2.76A9.57 9.57 0 0 0 12 2a10 10 0 0 0-8.93 5.52l3.24 2.51A6.03 6.03 0 0 1 12 5.88Z" />
                    </svg>
                    <span>Continue with Google</span>
                  </button>
                </div>
              </template>
              <div class="divider guest-divider"><span>New to CDM Portal?</span></div>
              <button class="sign-up-button" type="button" @click="showRegistration = true">Create a Guest account</button>
            </form>
            <p class="legal-links"><RouterLink to="/sign-in-help">How to sign in</RouterLink><span>·</span><RouterLink to="/terms">Terms & Conditions</RouterLink><span>·</span><RouterLink to="/privacy">Privacy Policy</RouterLink></p>
          </aside>
        </div>
        <div class="hero-wave"></div>
      </section>

      <section id="services" class="announcements-section">
        <div class="section-shell">
          <div class="section-heading"><div><p class="section-kicker">Portal scope</p><h2>Academic and registrar services</h2></div><p>Sign in to access the services available for your account and role.</p></div>
          <div class="announcement-grid">
            <article v-for="(item, index) in services" :key="item.title" class="announcement-card" :class="{ featured: index === 0 }">
              <div class="announcement-poster">
                <div><span>{{ item.tag }}</span><strong>{{ item.poster }}</strong></div>
                <span class="poster-number">0{{ index + 1 }}</span>
              </div>
              <div class="announcement-body"><h3>{{ item.title }}</h3><p>{{ item.description }}</p><span class="card-arrow" aria-hidden="true">→</span></div>
            </article>
          </div>
        </div>
      </section>

      <section id="about" class="about-section">
        <div class="section-shell about-grid">
          <div class="about-mark">
            <div class="about-code"><span>CDM</span><strong>One school.<br />One connected portal.</strong></div>
            <div class="seal-lockup"><img :src="logoUrl" alt="Colegio de Montalban seal" width="1254" height="1254" /><span>For students, staff,<br />and campus services.</span></div>
          </div>
          <div class="about-copy">
            <p class="section-kicker">About the portal</p>
            <h2>Everyday campus access, designed for the CDM community.</h2>
            <!-- Placeholder school description: replace with approved institutional copy. -->
            <p>CDM Portal gives students and staff one clear place to access academic and registrar services. It keeps essential campus transactions easier to find, follow, and complete.</p>
            <div class="about-features">
              <article><span>01</span><div><h3>Student services</h3><p>Enrollment, records, requests, and appointments in one place.</p></div></article>
              <article><span>02</span><div><h3>Campus updates</h3><p>Announcements and schedules that are easier to keep up with.</p></div></article>
            </div>
          </div>
        </div>
      </section>

      <section class="cta-section"><div class="cta-seal"><img :src="logoUrl" alt="" width="1254" height="1254" /></div><div><p class="section-kicker">Ready when you are</p><h2>Your CDM services are one sign-in away.</h2><p>Access your account or register as a Guest to begin using available public portal services.</p></div><button class="yellow-button" type="button" @click="scrollTo('login')">Go to login <span>↑</span></button></section>
    </main>

    <footer class="site-footer"><div class="footer-shell"><div class="footer-brand"><img :src="logoUrl" alt="" width="1254" height="1254" /><div><strong>Colegio de Montalban</strong><span>CDM Portal</span></div></div><p>Centralized access to academic and registrar services.</p><nav aria-label="Legal links"><RouterLink to="/sign-in-help">How to sign in</RouterLink><RouterLink to="/terms">Terms & Conditions</RouterLink><RouterLink to="/privacy">Privacy Policy</RouterLink></nav></div><div class="footer-bottom"><span>© 2026 Colegio de Montalban. Project portal.</span><span>Designed for the CDM community.</span></div></footer>

    <RegistrationWizard v-if="showRegistration" @close="showRegistration = false" @registered="registrationComplete" />
  </div>

  <RegistrationWizard v-if="(clientPlatform === 'web' || clientPlatform === 'mobile') && showRegistration" @close="showRegistration = false" @registered="registrationComplete" />
  <ForgotPassword v-if="clientPlatform === 'web' && showForgotPassword" :identifier="form.username" @close="showForgotPassword = false" @reset="passwordWasReset" />
  <StudentAccountActivation v-if="clientPlatform === 'web' && showStudentActivation" :visit-reference="visitLink" @close="closeStudentActivation" @activated="closeStudentActivation(); registrationSuccess = true" />
</template>

<style scoped src="../assets/styles/public-home.css"></style>
<style scoped src="../assets/styles/desktop-login.css"></style>
<style scoped src="../assets/styles/mobile-login.css"></style>
