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
  <Transition name="biometric-offer">
    <div v-if="open" class="biometric-offer-backdrop" @click.self="notNow">
      <section class="biometric-offer" role="dialog" aria-modal="true" aria-labelledby="biometric-offer-title">
        <span class="biometric-offer-icon" aria-hidden="true">
          <svg viewBox="0 0 24 24"><path d="M12 10a2 2 0 0 0-2 2c0 1.02-.1 2.51-.26 4M14 13.12c0 2.38 0 6.38-1 8.88M17.29 21.02c.12-.6.43-2.3.5-3.02M2 12a10 10 0 0 1 18-6M2 16h.01M21.8 16c.2-2 .131-5.354 0-6M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2M8.65 22c.21-.66.45-1.32.57-2M9 6.8a6 6 0 0 1 9 5.2v2" /></svg>
        </span>
        <h2 id="biometric-offer-title">{{ done ? 'Fingerprint sign-in is on' : 'Sign in faster next time?' }}</h2>
        <p v-if="!done">Use your fingerprint instead of your password and email code. Your fingerprint stays on this phone.</p>
        <p v-else>Next time, tap the fingerprint on the sign-in screen.</p>
        <p v-if="error" class="biometric-offer-error" role="alert">{{ error }}</p>
        <div v-if="!done" class="biometric-offer-actions">
          <button type="button" class="primary" :disabled="busy" @click="turnOn">{{ busy ? 'Waiting for fingerprint…' : 'Turn on' }}</button>
          <button type="button" :disabled="busy" @click="notNow">Not now</button>
        </div>
      </section>
    </div>
  </Transition>
</template>

<style scoped>
.biometric-offer-backdrop { position: fixed; inset: 0; z-index: 200; display: flex; align-items: flex-end; background: rgb(6 20 14 / 45%); }
.biometric-offer { width: 100%; box-sizing: border-box; display: grid; justify-items: center; gap: 10px; padding: 26px 22px calc(22px + env(safe-area-inset-bottom)); border-radius: 24px 24px 0 0; background: var(--website-surface-elevated, #fff); color: var(--website-ink, #15281f); text-align: center; }
.biometric-offer-icon { width: 68px; height: 68px; display: grid; place-items: center; border-radius: 50%; background: color-mix(in srgb, var(--website-deep-green, #0f7650) 12%, transparent); color: var(--website-deep-green, #0f7650); }
.biometric-offer-icon svg { width: 36px; height: 36px; fill: none; stroke: currentColor; stroke-width: 1.6; stroke-linecap: round; }
.biometric-offer h2 { margin: 4px 0 0; font-size: 1.15rem; }
.biometric-offer p { max-width: 34ch; margin: 0; color: var(--website-muted, #5f7268); font-size: .92rem; line-height: 1.5; }
.biometric-offer .biometric-offer-error { color: var(--website-danger, #b42318); }
.biometric-offer-actions { width: 100%; display: grid; gap: 8px; margin-top: 8px; }
.biometric-offer-actions button { min-height: 50px; border: 0; border-radius: 999px; background: transparent; color: var(--website-ink, #15281f); font: inherit; font-weight: 800; }
.biometric-offer-actions button.primary { background: var(--website-deep-green, #0f7650); color: var(--website-surface-elevated, #fff); }
.biometric-offer-actions button:disabled { opacity: .65; }
.biometric-offer-enter-active, .biometric-offer-leave-active { transition: opacity 200ms ease; }
.biometric-offer-enter-active .biometric-offer, .biometric-offer-leave-active .biometric-offer { transition: transform 240ms cubic-bezier(.2, .8, .2, 1); }
.biometric-offer-enter-from, .biometric-offer-leave-to { opacity: 0; }
.biometric-offer-enter-from .biometric-offer, .biometric-offer-leave-to .biometric-offer { transform: translateY(100%); }
@media (prefers-reduced-motion: reduce) { .biometric-offer-enter-active, .biometric-offer-leave-active, .biometric-offer-enter-active .biometric-offer, .biometric-offer-leave-active .biometric-offer { transition: none; } }
</style>
