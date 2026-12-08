<script setup>
// Settings > Security: fingerprint sign-in for this phone (Android app) and the list of trusted
// phones, so a lost phone can be removed from the website too.
import { onMounted, ref } from 'vue'
import StatusToast from './StatusToast.vue'
import { apiClient } from '../services/apiClient'
import { clientPlatform } from '../config/clientPlatform'
import { useAuthStore } from '../stores/authStore'
import { biometricStatus, disableBiometricSignIn, enableBiometricSignIn, readRememberedDevice } from '../services/biometricSignIn'

const authStore = useAuthStore()
const devices = ref([])
const loading = ref(true)
const busy = ref(false)
const message = ref('')
const error = ref('')
const status = ref({ available: false, reason: '' })
const thisDevice = ref(clientPlatform === 'mobile' ? readRememberedDevice() : null)
const isThisAccountsDevice = () => thisDevice.value && thisDevice.value.username === authStore.currentUser?.username

const formatDate = (value) => value ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(new Date(value)) : 'Not yet'

const load = async () => {
  loading.value = true
  try {
    const { data } = await apiClient.get('/auth/devices')
    devices.value = data.data
    // Removed elsewhere (website, password change): stop showing it as on.
    if (thisDevice.value && isThisAccountsDevice() && !devices.value.some(device => device.id === thisDevice.value.id)) {
      await disableBiometricSignIn()
      thisDevice.value = null
    }
  } catch {
    error.value = 'Trusted phones could not be loaded.'
  } finally {
    loading.value = false
  }
}

const turnOn = async () => {
  busy.value = true
  error.value = ''
  message.value = ''
  try {
    thisDevice.value = await enableBiometricSignIn(authStore.currentUser)
    message.value = 'Fingerprint sign-in is on for this phone.'
    await load()
  } catch (err) {
    if (!err.cancelled) error.value = err.response?.data?.message || err.message || 'Fingerprint sign-in could not be turned on.'
  } finally {
    busy.value = false
  }
}

const remove = async (device) => {
  busy.value = true
  error.value = ''
  message.value = ''
  try {
    if (thisDevice.value?.id === device.id) {
      await disableBiometricSignIn()
      thisDevice.value = null
    } else {
      await apiClient.delete(`/auth/devices/${device.id}`)
    }
    message.value = `${device.name} can no longer sign in with a fingerprint.`
    await load()
  } catch {
    error.value = 'The phone could not be removed. Try again.'
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  if (clientPlatform === 'mobile') status.value = await biometricStatus()
  await load()
})
</script>

<template>
  <section class="trusted-devices" aria-labelledby="trusted-devices-title">
    <div class="trusted-devices-head">
      <h3 id="trusted-devices-title">Fingerprint sign-in</h3>
      <p>Sign in to the CDM Portal Android app with your fingerprint instead of your password and email code. Your fingerprint stays on your phone; CDM Portal never receives it.</p>
    </div>

    <div v-if="clientPlatform === 'mobile'" class="trusted-devices-this">
      <template v-if="isThisAccountsDevice()">
        <span class="trusted-devices-on">On for this phone</span>
        <button type="button" class="secondary" :disabled="busy" @click="remove({ id: thisDevice.id, name: 'This phone' })">Turn off</button>
      </template>
      <template v-else-if="status.available">
        <span>Off for this phone</span>
        <button type="button" :disabled="busy" @click="turnOn">{{ busy ? 'Waiting for fingerprint…' : 'Turn on' }}</button>
      </template>
      <span v-else class="trusted-devices-muted">{{ status.reason }}</span>
    </div>

    <StatusToast v-model="message" />
    <p v-if="error" class="trusted-devices-error" role="alert">{{ error }}</p>

    <div class="trusted-devices-list">
      <strong>Phones that can sign in with a fingerprint</strong>
      <p v-if="loading" class="trusted-devices-muted">Loading…</p>
      <p v-else-if="!devices.length" class="trusted-devices-muted">None. Turn it on in the CDM Portal Android app.</p>
      <ul v-else>
        <li v-for="device in devices" :key="device.id">
          <div>
            <span>{{ device.name }}<em v-if="thisDevice?.id === device.id"> · this phone</em></span>
            <small>Added {{ formatDate(device.created_at) }} · Last used {{ formatDate(device.last_used_at) }}</small>
          </div>
          <button type="button" class="secondary" :disabled="busy" @click="remove(device)">Remove</button>
        </li>
      </ul>
      <p class="trusted-devices-muted">Changing your password removes every phone. A phone unused for 90 days is removed automatically.</p>
    </div>
  </section>
</template>

<style scoped>
.trusted-devices { display: grid; gap: 14px; margin-top: 8px; padding-top: 20px; border-top: 1px solid var(--settings-border, #cddbd0); }
.trusted-devices-head h3 { margin: 0; color: var(--settings-text, #213329); font-size: 1rem; }
.trusted-devices-head p, .trusted-devices-muted { margin: 4px 0 0; color: var(--settings-muted, #5e7064); font-size: .82rem; line-height: 1.5; }
.trusted-devices-this { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 14px; border: 1px solid var(--settings-border, #cddbd0); border-radius: 12px; background: var(--settings-surface, #fffdf8); }
.trusted-devices-on { color: var(--settings-accent, #155f39); font-weight: 800; }
.trusted-devices button { min-height: 40px; padding: 8px 14px; border: 0; border-radius: 10px; background: var(--settings-primary, #176c42); color: var(--settings-on-primary, #fff); font: inherit; font-weight: 800; }
.trusted-devices button.secondary { border: 1px solid var(--settings-border, #cddbd0); background: transparent; color: var(--settings-text, #213329); }
.trusted-devices button:disabled { opacity: .6; }
.trusted-devices-error { margin: 0; padding: 10px 12px; border: 1px solid var(--settings-danger-border, #edc3bd); border-radius: 10px; background: var(--settings-danger-bg, #fff0ed); color: var(--settings-danger, #a8291f); font-size: .85rem; }
.trusted-devices-list { display: grid; gap: 8px; }
.trusted-devices-list > strong { color: var(--settings-text, #213329); font-size: .9rem; }
.trusted-devices-list ul { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
.trusted-devices-list li { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 12px; border: 1px solid var(--settings-border, #cddbd0); border-radius: 12px; }
.trusted-devices-list li div { display: grid; gap: 2px; min-width: 0; }
.trusted-devices-list li span { color: var(--settings-text, #213329); font-weight: 700; overflow-wrap: anywhere; }
.trusted-devices-list li em { color: var(--settings-accent, #155f39); font-style: normal; font-weight: 600; }
.trusted-devices-list li small { color: var(--settings-muted, #5e7064); font-size: .78rem; }
</style>
