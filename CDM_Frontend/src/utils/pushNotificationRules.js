// Plain helpers for services/pushNotifications.js, kept free of app imports so they can be tested.
export const PUSH_TOKEN_STORAGE_KEY = 'cdm_push_token'
export const PUSH_CHANNEL_ID = 'cdm_updates'

// Notifications may only open screens the server names from this list; anything else opens nothing.
const ALLOWED_ROUTES = Object.freeze([
  'enrollment', 'student-document-requests', 'student-document-appointments',
  'admission', 'student-dashboard', 'guest-dashboard',
  // Professors: a returned (rejected) grade sheet opens Grading.
  'grading',
])

export const routeForPushData = (data, router) => {
  const name = typeof data?.route === 'string' ? data.route : ''
  if (!ALLOWED_ROUTES.includes(name)) return null
  if (router?.hasRoute && !router.hasRoute(name)) return null
  return { name }
}
