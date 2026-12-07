// Android app integration: the hardware/gesture Back button and the colour of the system bars.
// Loaded only by the Android build (see main.js).
import { App } from '@capacitor/app'
import { Capacitor, registerPlugin } from '@capacitor/core'
import { dashboardForRole } from '../config/accessControl'

const OPEN_LAYERS = '[role="dialog"], [aria-modal="true"], [aria-expanded="true"], html.website-navigation-open'
const nextFrame = () => new Promise(resolve => requestAnimationFrame(() => setTimeout(resolve, 0)))

const openLayerCount = (doc = document) => doc.querySelectorAll(OPEN_LAYERS).length

// Back first closes whatever is open (menu, notifications, CDM Buddy, a dialog) the same way the
// Escape key does. When nothing closes, it is a navigation.
export async function closeOpenLayer(doc = document) {
  const before = openLayerCount(doc)
  if (!before) return false
  const target = doc.activeElement && doc.activeElement !== doc.body ? doc.activeElement : doc.body
  target.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true, cancelable: true }))
  await nextFrame()
  return openLayerCount(doc) < before
}

export function isLandingScreen(route, role) {
  if (!route) return true
  if (['login', 'home'].includes(route.name)) return true
  return Boolean(role) && route.path === dashboardForRole(role)
}

export async function handleBackButton({ router, getRole, minimize, doc = document }) {
  if (await closeOpenLayer(doc)) return 'closed'
  const route = router.currentRoute.value
  const role = getRole()
  // Leaving from the home screen keeps the app as it was, like other Android apps.
  if (isLandingScreen(route, role)) { await minimize(); return 'minimized' }
  if (window.history.state?.back) { router.back(); return 'back' }
  await router.replace(role ? dashboardForRole(role) : '/login')
  return 'home'
}

export function installBackButton(router, getRole) {
  if (!Capacitor.isNativePlatform()) return null
  let busy = false
  return App.addListener('backButton', async () => {
    if (busy) return
    busy = true
    try {
      await handleBackButton({ router, getRole, minimize: () => App.minimizeApp() })
    } finally {
      busy = false
    }
  })
}

// --- System bars -----------------------------------------------------------------------------
// The page sits between the status bar and the navigation bar (see MainActivity.java). Their
// background follows the top of the current screen, with dark or light icons to match.

const SystemBars = registerPlugin('CDMSystemBars')
const nativeBars = () => (Capacitor.isNativePlatform()
  ? { setColors: (color, dark) => SystemBars.setColors({ color, dark }).catch(() => {}) }
  : null)

export function toHexColor(value) {
  const match = String(value || '').match(/rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,/]+([\d.]+%?))?\s*\)/)
  if (!match) return null
  const alpha = match[4] === undefined ? 1 : match[4].endsWith('%') ? Number.parseFloat(match[4]) / 100 : Number(match[4])
  if (alpha < 0.95) return null
  return `#${match.slice(1, 4).map(part => Number(part).toString(16).padStart(2, '0')).join('')}`
}

export function isDarkColor(hex) {
  const [r, g, b] = [1, 3, 5].map(index => Number.parseInt(hex.slice(index, index + 2), 16) / 255)
  return 0.2126 * r + 0.7152 * g + 0.0722 * b < 0.5
}

export function screenTopColor(doc = document, view = window) {
  const candidates = [doc.querySelector('[data-website-topbar="true"]'), doc.body, doc.documentElement]
  for (const element of candidates) {
    if (!element) continue
    const hex = toHexColor(view.getComputedStyle(element).backgroundColor)
    if (hex) return hex
  }
  return '#f8fafc'
}

export function syncSystemBars(router, bridge = nativeBars()) {
  if (!bridge?.setColors) return null
  let frame = 0
  let last = ''
  const update = () => {
    cancelAnimationFrame(frame)
    frame = requestAnimationFrame(() => {
      const color = screenTopColor()
      if (color === last) return
      last = color
      bridge.setColors(color, isDarkColor(color))
    })
  }
  const observer = new MutationObserver(update)
  observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-student-theme', 'style'] })
  window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener?.('change', update)
  router.afterEach(() => setTimeout(update, 60))
  update()
  return update
}
