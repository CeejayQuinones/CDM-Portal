// "Remember my username on this device" keeps only the username, never a password or sign-in token,
// so the next visit still asks for the password and never signs in by itself.

export const REMEMBERED_ACCOUNT_KEY = 'cdm_portal_remembered_account'

export function readRememberedAccount(storage = globalThis.localStorage) {
  try {
    const value = JSON.parse(storage?.getItem(REMEMBERED_ACCOUNT_KEY) || 'null')
    const username = typeof value?.username === 'string' ? value.username.trim() : ''
    return username ? { username } : null
  } catch {
    storage?.removeItem(REMEMBERED_ACCOUNT_KEY)
    return null
  }
}

export function rememberAccount(username, storage = globalThis.localStorage) {
  const value = String(username || '').trim()
  if (!value) return
  storage?.setItem(REMEMBERED_ACCOUNT_KEY, JSON.stringify({ username: value }))
}

export function forgetRememberedAccount(storage = globalThis.localStorage) {
  storage?.removeItem(REMEMBERED_ACCOUNT_KEY)
}
