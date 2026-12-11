// The Android app offered on the public website. The APK itself is not in Git: it is copied to
// public/downloads/ (served as /downloads/CDM-Portal.apk) or hosted elsewhere and set through
// VITE_ANDROID_APK_URL. Set VITE_ANDROID_APK_URL=none to hide the download (for example on a test site
// that has no APK built for its own API). Update the version and size when a new signed release is published.
export const LOCAL_APK_PATH = '/downloads/CDM-Portal.apk'

export function resolveApkUrl(value) {
  const configured = String(value ?? '').trim()
  if (configured.toLowerCase() === 'none') return ''
  return configured || LOCAL_APK_PATH
}

export const androidApp = Object.freeze({
  url: resolveApkUrl(import.meta.env?.VITE_ANDROID_APK_URL),
  version: '1.7.2',
  size: '9.6 MB',
  minimumAndroid: 'Android 6.0 or newer', // minSdkVersion 23 in android/variables.gradle
})

/**
 * Which kind of device is reading the page: 'android', 'ios' (iPhone/iPad, which cannot install an APK)
 * or 'desktop'. Uses User-Agent Client Hints when available and the user-agent string otherwise.
 */
export function detectDevice(nav = globalThis.navigator) {
  if (!nav) return 'desktop'
  const ua = String(nav.userAgent || '')
  const platform = String(nav.userAgentData?.platform || nav.platform || '')
  if (/android/i.test(ua) || /android/i.test(platform)) return 'android'
  if (/iPhone|iPad|iPod/i.test(ua)) return 'ios'
  // iPadOS reports itself as a Mac; a touch screen gives it away.
  if (/Macintosh|MacIntel/i.test(ua + platform) && Number(nav.maxTouchPoints) > 1) return 'ios'
  if (nav.userAgentData?.mobile === true || /Mobile/i.test(ua)) return 'android'
  return 'desktop'
}

/**
 * The download button is shown only on Android phones and tablets, and only when this site offers an APK;
 * PCs and iPhones never see it.
 */
export const canDownloadAndroidApp = (device = detectDevice(), url = androidApp.url) => device === 'android' && Boolean(url)
