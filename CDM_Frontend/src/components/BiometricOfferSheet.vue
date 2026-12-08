<script setup>
// Android app: right after a password, Google or email-code sign-in, offer fingerprint sign-in once.
// "Not now" is remembered for this account; it can still be turned on in Settings > Security.
import { onMounted, ref } from 'vue'
import { useAuthStore } from '../stores/authStore'
import {
  biometricStatus,
  declineBiometricOffer,
  enableBiometricSignIn,
  hasDeclinedBiometricOffer,
  readRememberedDevice,
  takeBiometricOffer,
} from '../services/biometricSignIn'

const authStore = useAuthStore()
const open = ref(false)
const busy = ref(false)
const error = ref('')
const done = ref(false)

onMounted(async () => {
  if (!takeBiometricOffer()) return
  const username = authStore.currentUser?.username
  if (!username || readRememberedDevice()?.username === username || hasDeclinedBiometricOffer(username)) return
  if ((await biometricStatus()).available) open.value = true
})

const notNow = () => {
  declineBiometricOffer(authStore.currentUser?.username)
  open.value = false
}

const turnOn = async () => {
  busy.value = true
  error.value = ''
  try {
    await enableBiometricSignIn(authStore.currentUser)
    done.value = true
    window.setTimeout(() => { open.value = false }, 1400)
  } catch (err) {
    if (!err.cancelled) error.value = err.response?.data?.message || err.message || 'Fingerprint sign-in could not be turned on.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <!-- Rendered on <body>: inside the app shell an animated ancestor would shift a fixed overlay off centre. -->
  <Teleport to="body">
    <Transition name="biometric-offer">
      <div v-if="open" class="biometric-offer" role="dialog" aria-modal="true" aria-labelledby="biometric-offer-title">
        <div class="biometric-offer-content">
          <span class="biometric-offer-icon" :class="{ done }" aria-hidden="true">
            <svg v-if="!done" viewBox="0 0 24 24"><path d="M12 10a2 2 0 0 0-2 2c0 1.02-.1 2.51-.26 4M14 13.12c0 2.38 0 6.38-1 8.88M17.29 21.02c.12-.6.43-2.3.5-3.02M2 12a10 10 0 0 1 18-6M2 16h.01M21.8 16c.2-2 .131-5.354 0-6M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2M8.65 22c.21-.66.45-1.32.57-2M9 6.8a6 6 0 0 1 9 5.2v2" /></svg>
            <svg v-else viewBox="0 0 24 24"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>
          </span>
          <h2 id="biometric-offer-title">{{ done ? 'Fingerprint sign-in is on' : 'Sign in faster next time?' }}</h2>
          <p v-if="!done">Use your fingerprint instead of your password and email code. Your fingerprint stays on this phone.</p>
          <p v-else>Next time you open the app, just touch the sensor.</p>
          <p v-if="error" class="biometric-offer-error" role="alert">{{ error }}</p>
          <div v-if="!done" class="biometric-offer-actions">
            <button type="button" class="primary" :disabled="busy" @click="turnOn">{{ busy ? 'Waiting for fingerprint…' : 'Turn on' }}</button>
            <button type="button" :disabled="busy" @click="notNow">Not now</button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
/* No card: the page behind is blurred and darkened, and the text and buttons sit in the middle. */
.biometric-offer { position: fixed; inset: 0; z-index: 200; display: grid; place-items: center; padding: max(24px, env(safe-area-inset-top)) 28px max(24px, env(safe-area-inset-bottom)); background: rgb(4 16 11 / 58%); -webkit-backdrop-filter: blur(18px) saturate(120%); backdrop-filter: blur(18px) saturate(120%); color: #f2f7f4; text-align: center; }
.biometric-offer-content { width: min(100%, 340px); display: grid; justify-items: center; gap: 12px; }
.biometric-offer-icon { width: 84px; height: 84px; display: grid; place-items: center; margin-bottom: 6px; border: 1.5px solid rgb(61 220 151 / 45%); border-radius: 50%; color: #3ddc97; }
.biometric-offer-icon svg { width: 44px; height: 44px; fill: none; stroke: currentColor; stroke-width: 1.6; stroke-linecap: round; stroke-linejoin: round; }
.biometric-offer-icon.done { border-color: #3ddc97; background: rgb(61 220 151 / 14%); }
.biometric-offer h2 { margin: 0; font-size: 1.35rem; line-height: 1.25; }
.biometric-offer p { margin: 0; color: rgb(242 247 244 / 78%); font-size: .95rem; line-height: 1.55; }
.biometric-offer .biometric-offer-error { color: #ffb4a8; }
.biometric-offer-actions { width: 100%; display: grid; gap: 6px; margin-top: 14px; }
.biometric-offer-actions button { min-height: 52px; border: 0; border-radius: 999px; background: transparent; color: #f2f7f4; font: inherit; font-size: 1rem; font-weight: 800; }
.biometric-offer-actions button.primary { background: #3ddc97; color: #06301f; }
.biometric-offer-actions button:active:not(:disabled) { transform: scale(.97); }
.biometric-offer-actions button:disabled { opacity: .65; }
.biometric-offer-enter-active, .biometric-offer-leave-active { transition: opacity 220ms ease; }
.biometric-offer-enter-active .biometric-offer-content, .biometric-offer-leave-active .biometric-offer-content { transition: transform 260ms cubic-bezier(.2, .8, .2, 1); }
.biometric-offer-enter-from, .biometric-offer-leave-to { opacity: 0; }
.biometric-offer-enter-from .biometric-offer-content, .biometric-offer-leave-to .biometric-offer-content { transform: scale(.94); }
@media (prefers-reduced-motion: reduce) { .biometric-offer-enter-active, .biometric-offer-leave-active, .biometric-offer-enter-active .biometric-offer-content, .biometric-offer-leave-active .biometric-offer-content { transition: none; } }
</style>
