// Plain helpers for fingerprint sign-in (services/biometricSignIn.js), kept free of app imports so
// they can be tested directly.
const DEVICE_INFO_KEY = 'cdm_biometric_device'
const DECLINED_KEY = 'cdm_biometric_declined'
const OFFER_KEY = 'cdm_biometric_offer'
const CANCELLED_CODES = new Set(['userCancel', 'appCancel', 'systemCancel', 'userFallback'])

// "Pixel 8" from "Mozilla/5.0 (Linux; Android 14; Pixel 8 Build/…)"; the user sees it in their phone list.
// Newer Chrome reduces the model to "K", which is not worth showing.
export const deviceNameFromUserAgent = (userAgent = '') => {
  const match = /Android [\d.]+; (?:[a-z]{2}[-_][a-z]{2}; )?([^;)]+?)(?: Build\/|\))/i.exec(userAgent)
  const model = match?.[1]?.trim()
  return model && model !== 'K' ? model.slice(0, 80) : 'Android phone'
}

/** '' when the user simply cancelled (no message to show). */
export const messageForBiometryError = (error) => {
  const code = error?.code
  if (CANCELLED_CODES.has(code)) return ''
  if (code === 'biometryLockout') return 'Too many tries. Unlock your phone, or sign in with your password.'
  if (code === 'biometryNotEnrolled') return 'Add a fingerprint in your phone settings first.'
  if (code === 'authenticationFailed') return 'Fingerprint not recognised. Try again or use your password.'
  return 'Fingerprint sign-in is unavailable right now. Sign in with your password.'
}

export const readRememberedDevice = (storage = globalThis.localStorage) => {
  try {
    const info = JSON.parse(storage?.getItem(DEVICE_INFO_KEY) || 'null')
    return info?.id && info?.username ? info : null
  } catch {
    return null
  }
}
export const writeRememberedDevice = (info, storage = globalThis.localStorage) => storage?.setItem(DEVICE_INFO_KEY, JSON.stringify(info))
export const clearRememberedDevice = (storage = globalThis.localStorage) => storage?.removeItem(DEVICE_INFO_KEY)

// After a password, Google or email-code sign-in the app shell may offer to turn it on, once.
export const markBiometricOffer = (storage = globalThis.sessionStorage) => storage?.setItem(OFFER_KEY, '1')
export const takeBiometricOffer = (storage = globalThis.sessionStorage) => {
  const offered = storage?.getItem(OFFER_KEY) === '1'
  storage?.removeItem(OFFER_KEY)
  return offered
}
export const declineBiometricOffer = (username, storage = globalThis.localStorage) => storage?.setItem(DECLINED_KEY, username || '1')
export const clearBiometricDecline = (storage = globalThis.localStorage) => storage?.removeItem(DECLINED_KEY)
export const hasDeclinedBiometricOffer = (username, storage = globalThis.localStorage) => {
  const declined = storage?.getItem(DECLINED_KEY)
  return Boolean(declined) && (declined === '1' || declined === username)
}

// The fingerprint prompt opens by itself once per app launch (sessionStorage lasts as long as the app
// process). The signed-in app shell uses up that launch too, so signing out or an expired session
// later shows the button without popping the prompt.
const AUTO_PROMPT_KEY = 'cdm_biometric_auto_prompt_used'
export const markBiometricAutoPromptUsed = (storage = globalThis.sessionStorage) => storage?.setItem(AUTO_PROMPT_KEY, '1')
export const takeBiometricAutoPrompt = (storage = globalThis.sessionStorage) => {
  if (!storage || storage.getItem(AUTO_PROMPT_KEY) === '1') return false
  storage.setItem(AUTO_PROMPT_KEY, '1')
  return true
}
