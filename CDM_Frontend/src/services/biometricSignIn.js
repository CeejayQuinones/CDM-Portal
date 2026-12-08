// Fingerprint (or face) sign-in for the Android app.
//
// After a normal sign-in the user can trust this phone: the server issues a random device key, the
// app keeps it in Android's encrypted secure storage, and it is read back only after the phone's own
// biometric prompt succeeds. The fingerprint never leaves the phone and the server never sees it.
// The server revokes keys on password changes, account resets, deactivation, after 90 unused days,
// or when the user removes the phone in Settings > Security.
import { apiClient } from './apiClient'
import { clientPlatform } from '../config/clientPlatform'
import {
  clearBiometricDecline,
  clearRememberedDevice,
  deviceNameFromUserAgent,
  messageForBiometryError,
  readRememberedDevice,
  writeRememberedDevice,
} from '../utils/biometricSignInRules'

export {
  declineBiometricOffer,
  hasDeclinedBiometricOffer,
  markBiometricAutoPromptUsed,
  markBiometricOffer,
  readRememberedDevice,
  takeBiometricAutoPrompt,
  takeBiometricOffer,
} from '../utils/biometricSignInRules'

const DEVICE_KEY = 'device_key'
const STORAGE_PREFIX = 'cdm_biometric_'

export class BiometricSignInError extends Error {
  constructor(message, { cancelled = false, forgotten = false } = {}) {
    super(message)
    this.cancelled = cancelled
    this.forgotten = forgotten
  }
}

const isNativeApp = () => clientPlatform === 'mobile' && Boolean(globalThis.Capacitor?.isNativePlatform?.())

// Loaded only inside the Android app; the Website and Desktop never download these.
let pluginsPromise = null
const plugins = () => {
  pluginsPromise ??= Promise.all([
    import('@aparajita/capacitor-biometric-auth'),
    import('@aparajita/capacitor-secure-storage'),
  ]).then(async ([biometric, storage]) => {
    await storage.SecureStorage.setKeyPrefix(STORAGE_PREFIX)
    return { BiometricAuth: biometric.BiometricAuth, AndroidBiometryStrength: biometric.AndroidBiometryStrength, SecureStorage: storage.SecureStorage }
  })
  return pluginsPromise
}

/** { available, reason }: strong (class 3) biometrics only, so a weak face unlock cannot release the key. */
export async function biometricStatus() {
  if (!isNativeApp()) return { available: false, reason: 'Fingerprint sign-in works only in the CDM Portal Android app.' }
  try {
    const { BiometricAuth } = await plugins()
    const result = await BiometricAuth.checkBiometry()
    if (result.strongBiometryIsAvailable) return { available: true, reason: '' }
    return { available: false, reason: result.code === 'biometryNotEnrolled' ? 'Add a fingerprint in your phone settings to use this.' : 'This phone has no fingerprint sensor CDM Portal can use.' }
  } catch {
    return { available: false, reason: 'Fingerprint sign-in is unavailable on this phone.' }
  }
}

async function confirmWithBiometrics(title, subtitle) {
  const { BiometricAuth, AndroidBiometryStrength } = await plugins()
  try {
    await BiometricAuth.authenticate({
      reason: title,
      androidTitle: title,
      androidSubtitle: subtitle,
      cancelTitle: 'Use password',
      allowDeviceCredential: false,
      androidConfirmationRequired: false,
      androidBiometryStrength: AndroidBiometryStrength.strong,
    })
  } catch (error) {
    const message = messageForBiometryError(error)
    throw new BiometricSignInError(message, { cancelled: message === '' })
  }
}

async function forgetLocally() {
  clearRememberedDevice()
  try {
    const { SecureStorage } = await plugins()
    await SecureStorage.remove(DEVICE_KEY)
  } catch { /* nothing stored */ }
}

/** Trust this phone for the signed-in account (asks for the fingerprint first). */
export async function enableBiometricSignIn(user) {
  await confirmWithBiometrics('Turn on fingerprint sign-in', 'Confirm it is you')
  const { data } = await apiClient.post('/auth/devices', { name: deviceNameFromUserAgent(globalThis.navigator?.userAgent) })
  const { SecureStorage } = await plugins()
  await SecureStorage.set(DEVICE_KEY, data.data.device_key, false)
  const info = { id: data.data.device.id, username: user?.username || '', name: data.data.device.name }
  writeRememberedDevice(info)
  clearBiometricDecline()
  return info
}

/** Fingerprint prompt, then the stored key; the caller exchanges the key for a session. */
export async function unlockDeviceKey() {
  const device = readRememberedDevice()
  if (!device) throw new BiometricSignInError('Fingerprint sign-in is not set up on this phone.', { forgotten: true })
  await confirmWithBiometrics('Sign in to CDM Portal', device.username)
  const { SecureStorage } = await plugins()
  const key = await SecureStorage.get(DEVICE_KEY, false)
  if (typeof key !== 'string' || !key) {
    await forgetLocally()
    throw new BiometricSignInError('Fingerprint sign-in needs to be set up again. Sign in with your password.', { forgotten: true })
  }
  return key
}

/** The server refused the key (removed, expired, password changed): stop offering it. */
export const forgetBiometricSignIn = () => forgetLocally()

/** Turn it off from Settings: remove the phone on the server, then locally. */
export async function disableBiometricSignIn() {
  const device = readRememberedDevice()
  if (device) await apiClient.delete(`/auth/devices/${device.id}`).catch(() => {})
  await forgetLocally()
}
