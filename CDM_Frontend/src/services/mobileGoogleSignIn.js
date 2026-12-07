// Google sign-in for the Android app. Google refuses sign-in inside an app's web view, so the app
// opens Google in a Chrome tab; the server then hands a one-time code back through the app link
// edu.cdm.portal://google-auth. The code is only accepted with this app's secret (verifier), so
// another app that catches the link cannot use it.
import { App } from '@capacitor/app'
import { Browser } from '@capacitor/browser'

export const APP_RETURN_URL = 'edu.cdm.portal://google-auth'
const VERIFIER_KEY = 'cdm_google_app_verifier'

const base64url = (bytes) => btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')

export async function createChallenge(cryptoImpl = globalThis.crypto) {
  const verifier = base64url(cryptoImpl.getRandomValues(new Uint8Array(32)))
  const digest = await cryptoImpl.subtle.digest('SHA-256', new TextEncoder().encode(verifier))
  return { verifier, challenge: base64url(new Uint8Array(digest)) }
}

// { code, error } from edu.cdm.portal://google-auth?code=…, or null for any other link.
export function parseAppReturn(url) {
  if (typeof url !== 'string' || !url.startsWith(`${APP_RETURN_URL}?`)) return null
  const query = new URLSearchParams(url.slice(APP_RETURN_URL.length + 1))
  return { code: query.get('code') || '', error: query.get('error') || '' }
}

export async function startAppGoogleSignIn(backendUrl, storage = sessionStorage) {
  const { verifier, challenge } = await createChallenge()
  storage.setItem(VERIFIER_KEY, verifier)
  await Browser.open({ url: `${backendUrl}/auth/google/redirect?client=mobile&challenge=${challenge}` })
}

export function takeVerifier(storage = sessionStorage) {
  const verifier = storage.getItem(VERIFIER_KEY)
  storage.removeItem(VERIFIER_KEY)
  return verifier
}

// Calls onReturn({ code, error }) when Google sends the user back, or onCancel() if the Chrome tab
// is closed first. Returns a function that stops listening.
export function listenForAppReturn({ onReturn, onCancel }) {
  let finished = false
  const handles = [
    App.addListener('appUrlOpen', ({ url }) => {
      const result = parseAppReturn(url)
      if (!result || finished) return
      finished = true
      Browser.close().catch(() => {})
      onReturn(result)
    }),
    Browser.addListener('browserFinished', () => {
      // The tab also reports "finished" after the app link closes it, so wait briefly; a late
      // return from Google is still accepted after a cancel.
      window.setTimeout(() => { if (!finished) onCancel?.() }, 600)
    }),
  ]
  return () => { finished = true; handles.forEach(handle => Promise.resolve(handle).then(h => h.remove()).catch(() => {})) }
}
