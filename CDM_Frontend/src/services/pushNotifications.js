// Android push notifications (Firebase Cloud Messaging).
//
// Off unless the app was built with VITE_PUSH_ENABLED=true, which needs android/app/google-services.json
// from the school's Firebase project: without that file Firebase is not set up and registering would
// crash the app. When on, the app asks for notification permission once after sign-in, sends its
// Firebase token to the server, and a tapped notification opens the screen it names.
import { apiClient } from './apiClient'
import { clientPlatform } from '../config/clientPlatform'
import { PUSH_CHANNEL_ID, PUSH_TOKEN_STORAGE_KEY, routeForPushData } from '../utils/pushNotificationRules'
import { SIGNING_OUT_EVENT } from '../stores/authStore'

const pushEnabled = () => clientPlatform === 'mobile'
  && import.meta.env?.VITE_PUSH_ENABLED === 'true'
  && Boolean(globalThis.Capacitor?.isNativePlatform?.())

let started = false

export async function startPushNotifications(router) {
  if (started || !pushEnabled()) return
  started = true
  try {
    const { PushNotifications } = await import('@capacitor/push-notifications')
    let permission = await PushNotifications.checkPermissions()
    if (permission.receive === 'prompt' || permission.receive === 'prompt-with-rationale') permission = await PushNotifications.requestPermissions()
    if (permission.receive !== 'granted') return

    await PushNotifications.createChannel({ id: PUSH_CHANNEL_ID, name: 'CDM Portal updates', description: 'Document requests, enrollment and appointment reminders', importance: 4, visibility: 1 }).catch(() => {})
    await PushNotifications.addListener('registration', ({ value }) => {
      localStorage.setItem(PUSH_TOKEN_STORAGE_KEY, value)
      apiClient.post('/push/tokens', { token: value }).catch(() => {})
    })
    await PushNotifications.addListener('pushNotificationActionPerformed', ({ notification }) => {
      const destination = routeForPushData(notification?.data, router)
      if (destination) router.push(destination).catch(() => {})
    })
    await PushNotifications.register()
  } catch {
    started = false
  }
}

/** Signing out stops pushes for that account on this phone (the token stays for the next sign-in). */
function stopPushNotificationsFor(sessionToken) {
  const token = localStorage.getItem(PUSH_TOKEN_STORAGE_KEY)
  if (!token || !sessionToken) return
  apiClient.delete('/push/tokens', { data: { token }, headers: { Authorization: `Bearer ${sessionToken}` }, timeout: 8000 }).catch(() => {})
}

if (pushEnabled()) window.addEventListener(SIGNING_OUT_EVENT, event => stopPushNotificationsFor(event.detail?.sessionToken))
