import { computed, onScopeDispose, ref } from 'vue'
import { defineStore } from 'pinia'
import { isNavigationFailure } from 'vue-router'
import { apiClient } from '../services/apiClient'
import { clearGradeRecoveryForAccount } from '../modules/grading/gradeDraftRecovery'
import { clientPlatform } from '../config/clientPlatform'
import {
  clearLastActivity,
  isSessionIdle,
  rememberSignOutReason,
  watchSessionActivity,
  writeLastActivity,
} from '../services/sessionActivity'

const AUTH_STORAGE_KEY = 'cdm_portal_auth'
const LOGIN_CHALLENGE_STORAGE_KEY = 'cdm_portal_login_challenge'
export const SIGNING_OUT_EVENT = 'cdm:signing-out'

// Website sign-ins expire after inactivity; the desktop app keeps only the server's token lifetime.
const usesIdleTimeout = clientPlatform === 'web'

const readStoredAuth = () => {
  try {
    const stored = JSON.parse(localStorage.getItem(AUTH_STORAGE_KEY)) || {}
    // A browser left closed past the idle limit opens signed out instead of restoring the old session.
    if (usesIdleTimeout && stored.token && isSessionIdle(localStorage, stored.idleTimeoutMinutes)) {
      localStorage.removeItem(AUTH_STORAGE_KEY)
      clearLastActivity(localStorage)
      rememberSignOutReason('idle')
      return {}
    }
    return stored
  } catch {
    localStorage.removeItem(AUTH_STORAGE_KEY)
    return {}
  }
}

const getErrorMessage = (error) =>
  error.response?.data?.message || error.response?.data?.errors?.username?.[0] || 'Unable to complete the request.'

const readPendingChallenge = () => {
  try {
    const challenge = JSON.parse(localStorage.getItem(LOGIN_CHALLENGE_STORAGE_KEY))
    if (!challenge?.challenge_id || new Date(challenge.expires_at).getTime() <= Date.now()) {
      localStorage.removeItem(LOGIN_CHALLENGE_STORAGE_KEY)
      return null
    }
    return challenge
  } catch {
    localStorage.removeItem(LOGIN_CHALLENGE_STORAGE_KEY)
    return null
  }
}

export const useAuthStore = defineStore('auth', () => {
  const storedAuth = readStoredAuth()
  const token = ref(storedAuth.token || null)
  const currentUser = ref(storedAuth.currentUser || null)
  const currentRole = ref(storedAuth.currentRole || null)
  const firstLogin = ref(Boolean(storedAuth.firstLogin))
  const idleTimeoutMinutes = ref(storedAuth.idleTimeoutMinutes || null)
  let stopActivityWatch = null
  const isInitialized = ref(false)
  const pendingLoginChallenge = ref(readPendingChallenge())

  const isAuthenticated = computed(() => Boolean(token.value && currentUser.value))

  const persist = () => {
    if (!token.value) {
      localStorage.removeItem(AUTH_STORAGE_KEY)
      return
    }

    localStorage.setItem(
      AUTH_STORAGE_KEY,
      JSON.stringify({
        token: token.value,
        currentUser: currentUser.value,
        currentRole: currentRole.value,
        firstLogin: firstLogin.value,
        idleTimeoutMinutes: idleTimeoutMinutes.value,
      }),
    )
  }

  const setUser = (user) => {
    currentUser.value = user
    currentRole.value = user?.role?.role_name || user?.role || null
    firstLogin.value = Boolean(user?.is_first_login)
    persist()
  }

  const setPendingLoginChallenge = (challenge) => {
    pendingLoginChallenge.value = challenge
    if (challenge) localStorage.setItem(LOGIN_CHALLENGE_STORAGE_KEY, JSON.stringify(challenge))
    else localStorage.removeItem(LOGIN_CHALLENGE_STORAGE_KEY)
  }

  const clearAuth = () => {
    stopActivityWatch?.()
    stopActivityWatch = null
    if (usesIdleTimeout) clearLastActivity(localStorage)
    idleTimeoutMinutes.value = null
    const accountId = currentUser.value?.id || currentUser.value?.username
    if (accountId && typeof sessionStorage !== 'undefined') clearGradeRecoveryForAccount(sessionStorage, accountId)
    token.value = null
    currentUser.value = null
    currentRole.value = null
    firstLogin.value = false
    localStorage.removeItem(AUTH_STORAGE_KEY)
  }

  const handleInvalidatedSession = () => clearAuth()
  // Signing out in one tab signs out every tab of this browser.
  const handleStorage = (event) => {
    if (event.key !== AUTH_STORAGE_KEY || event.newValue || !token.value) return
    clearAuth()
    if (window.location.hash !== '#/login') window.location.hash = '#/login'
  }
  if (typeof window !== 'undefined') {
    window.addEventListener('cdm:auth-invalidated', handleInvalidatedSession)
    window.addEventListener('storage', handleStorage)
    onScopeDispose(() => {
      window.removeEventListener('cdm:auth-invalidated', handleInvalidatedSession)
      window.removeEventListener('storage', handleStorage)
      stopActivityWatch?.()
    })
  }

  const signOutAfterInactivity = async () => {
    rememberSignOutReason('idle')
    try {
      await logout()
    } finally {
      if (window.location.hash !== '#/login') window.location.hash = '#/login'
    }
  }

  const watchActivity = () => {
    stopActivityWatch?.()
    stopActivityWatch = null
    if (!usesIdleTimeout || !token.value) return
    stopActivityWatch = watchSessionActivity({
      storage: localStorage,
      idleMinutes: idleTimeoutMinutes.value,
      onIdle: signOutAfterInactivity,
      keepAlive: () => fetchCurrentUser().catch(() => {}),
    })
  }

  // Every way of signing in ends here: keep the token, the idle limit and the start of activity.
  const startSession = (payload) => {
    token.value = payload.token
    idleTimeoutMinutes.value = payload.idle_timeout_minutes || null
    if (usesIdleTimeout) writeLastActivity(localStorage)
    setUser(payload.user)
    watchActivity()
  }

  const login = async (credentials) => {
    setPendingLoginChallenge(null)
    const { data } = await apiClient.post('/login', credentials)
    if (data.data.requires_otp) {
      setPendingLoginChallenge(data.data)
      return { requiresOtp: true, challenge: data.data }
    }
    startSession(data.data)
    return data.data.user
  }

  // verifier: the Android app's secret for a code returned through its app link.
  const exchangeGoogleCode = async (code, verifier) => {
    setPendingLoginChallenge(null)
    const { data } = await apiClient.post('/auth/google/exchange', verifier ? { code, verifier } : { code })
    if (data.data.requires_otp) {
      setPendingLoginChallenge(data.data)
      return { requiresOtp: true, challenge: data.data }
    }
    startSession(data.data)
    return data.data.user
  }

  // Android fingerprint sign-in: the phone's device key (released by the fingerprint) replaces
  // password + email code. See services/biometricSignIn.js.
  const signInWithDevice = async (deviceKey) => {
    setPendingLoginChallenge(null)
    const { data } = await apiClient.post('/auth/devices/sign-in', { device_key: deviceKey })
    startSession(data.data)
    return data.data.user
  }

  const verifyLoginOtp = async (code) => {
    if (!pendingLoginChallenge.value?.challenge_id) throw new Error('The login verification session has expired.')
    const { data } = await apiClient.post('/auth/login/otp/verify', {
      challenge_id: pendingLoginChallenge.value.challenge_id,
      code,
    })
    setPendingLoginChallenge(null)
    startSession(data.data)
    return data.data.user
  }

  const resendLoginOtp = async () => {
    if (!pendingLoginChallenge.value?.challenge_id) throw new Error('The login verification session has expired.')
    const { data } = await apiClient.post('/auth/login/otp/resend', {
      challenge_id: pendingLoginChallenge.value.challenge_id,
    })
    setPendingLoginChallenge(data.data)
    return data.data
  }

  const cancelLoginOtp = () => setPendingLoginChallenge(null)

  const register = async (payload) => {
    const { data } = await apiClient.post('/register', payload)
    return data.data.user
  }

  const fetchCurrentUser = async () => {
    if (!token.value) return null
    // A reply for a session that has since signed out or switched accounts is ignored.
    const requestToken = token.value

    try {
      const { data } = await apiClient.get('/me')
      if (token.value !== requestToken) return null
      setUser(data.data)
      return data.data
    } catch (error) {
      if (token.value === requestToken && [401, 403].includes(error.response?.status)) clearAuth()
      throw error
    }
  }

  let accountCheck = Promise.resolve()

  const initialize = async () => {
    if (isInitialized.value) return isAuthenticated.value
    isInitialized.value = true

    if (!token.value) return false
    // The response interceptor and clearAuth handle expired or invalid tokens.
    accountCheck = fetchCurrentUser().catch(() => {})
    // With the account already saved on this device the first screen opens at once, and the
    // account is confirmed in the background; the server still authorizes every request.
    if (currentUser.value && currentRole.value) return true
    await accountCheck
    return isAuthenticated.value
  }

  // Resolves once the start-up account check has finished.
  const whenAccountChecked = () => accountCheck

  // Signing out ends the session on this device at once; the server revokes the token in the
  // background, so a slow or offline connection never keeps the user waiting on the page.
  const logout = async () => {
    const sessionToken = token.value
    clearAuth()
    // Lets the Android push service remove this phone for the account that is signing out.
    if (sessionToken && typeof window !== 'undefined') window.dispatchEvent(new CustomEvent(SIGNING_OUT_EVENT, { detail: { sessionToken } }))
    if (sessionToken) {
      apiClient.post('/logout', null, { headers: { Authorization: `Bearer ${sessionToken}` }, timeout: 8000 }).catch(() => {})
    }
  }

  // Every Sign out button uses this. The current page is asked to leave first, so a page with
  // unsaved work can keep the user (still signed in) instead of leaving them signed out on a
  // page they cannot leave. The login page is guest-only, so the router lets it open while
  // signingOut is set.
  const signingOut = ref(false)
  const signOut = async (router) => {
    if (signingOut.value) return false
    signingOut.value = true
    try {
      const failure = await router.replace({ name: 'login' })
      if (isNavigationFailure(failure)) return false
      await logout()
      return true
    } finally {
      signingOut.value = false
    }
  }

  const changePassword = async (payload) => {
    try {
      const { data } = await apiClient.post('/change-password', payload)
      clearAuth()
      return data.data
    } catch (error) {
      throw new Error(getErrorMessage(error))
    }
  }

  watchActivity()

  return {
    token,
    idleTimeoutMinutes,
    currentUser,
    currentRole,
    firstLogin,
    isAuthenticated,
    pendingLoginChallenge,
    login,
    exchangeGoogleCode,
    signInWithDevice,
    verifyLoginOtp,
    resendLoginOtp,
    cancelLoginOtp,
    register,
    logout,
    signOut,
    signingOut,
    fetchCurrentUser,
    changePassword,
    initialize,
    whenAccountChecked,
    clearAuth,
  }
})
