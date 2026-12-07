import { defineConfig, loadEnv } from 'vite'
import { fileURLToPath } from 'node:url'
import { existsSync, rmSync } from 'node:fs'
import { join } from 'node:path'

const apkContentType = (req, res, next) => {
  if (/^\/downloads\/[^/?]+\.apk(?:\?|$)/.test(req.url || '')) res.setHeader('Content-Type', 'application/vnd.android.package-archive')
  next()
}
import vue from '@vitejs/plugin-vue'
import { VitePWA } from 'vite-plugin-pwa'
import { LOCAL_APK_PATH, resolveApkUrl } from './src/config/mobileApp.js'

export const clientPlatformForMode = (mode) => {
  if (mode === 'desktop' || mode === 'desktop-development') return 'desktop'
  if (mode === 'mobile' || mode === 'mobile-development' || mode === 'demo-mobile') return 'mobile'
  return 'web'
}

const developmentBuildModes = new Set(['demo', 'demo-mobile', 'desktop-development', 'mobile-development'])

const isDevelopmentHostname = (hostname) => {
  const normalized = hostname.toLowerCase().replace(/^\[|\]$/g, '')
  if (normalized === 'localhost' || normalized === '::1' || normalized.endsWith('.localhost')) return true
  if (/^127\./.test(normalized) || /^10\./.test(normalized) || /^192\.168\./.test(normalized)) return true

  const private172 = normalized.match(/^172\.(\d+)\./)
  return private172 ? Number(private172[1]) >= 16 && Number(private172[1]) <= 31 : false
}

export const assertProductionApiBaseUrl = (value, label) => {
  if (!value) {
    throw new Error(`${label} is required for production builds.`)
  }

  let parsed
  try {
    parsed = new URL(value)
  } catch {
    throw new Error(`${label} must be a valid absolute HTTPS URL.`)
  }

  if (parsed.protocol !== 'https:' || isDevelopmentHostname(parsed.hostname)) {
    throw new Error(`${label} must use HTTPS and a non-development host for production builds.`)
  }

  return value.replace(/\/$/, '')
}

export const apiBaseUrlForMode = (mode, env, command = 'serve') => {
  const desktop = clientPlatformForMode(mode) === 'desktop'
  const configured = desktop ? env.VITE_DESKTOP_API_BASE_URL : env.VITE_API_BASE_URL
  const productionBuild = command === 'build' && !developmentBuildModes.has(mode)

  if (productionBuild) {
    return assertProductionApiBaseUrl(
      configured,
      desktop ? 'VITE_DESKTOP_API_BASE_URL' : 'VITE_API_BASE_URL',
    )
  }

  return configured || (desktop ? 'http://127.0.0.1:8000/api' : undefined)
}

export const contentSecurityPolicyForMode = (mode, apiBaseUrl, command = 'serve') => {
  const sources = new Set(["'self'"])
  if (apiBaseUrl) sources.add(new URL(apiBaseUrl, 'https://cdm.local').origin)
  if (command === 'serve' || developmentBuildModes.has(mode)) {
    sources.add('http://localhost:*')
    sources.add('http://127.0.0.1:*')
    sources.add('ws://localhost:*')
    sources.add('ws://127.0.0.1:*')
  }
  const connections = [...sources].join(' ')
  const images = [...new Set(["'self'", 'data:', 'blob:', ...[...sources].filter((source) => source !== "'self'")])].join(' ')

  return [
    "default-src 'self'",
    "base-uri 'self'",
    "form-action 'self'",
    "script-src 'self'",
    "style-src 'self' 'unsafe-inline'",
    `img-src ${images}`,
    "font-src 'self' data:",
    `connect-src ${connections}`,
    "worker-src 'self' blob:",
    "manifest-src 'self'",
    "media-src 'self' data: blob:",
    "frame-src 'self' blob:",
    "object-src 'self' blob:",
  ].join('; ')
}

// The website's "Download for Android" link. VITE_ANDROID_APK_URL wins when set ("none" hides the
// button). Left empty, the button is offered only if the APK is really in public/downloads/: it is
// not in Git, so a build from a fresh checkout (Cloudflare Pages) hides the button instead of
// serving the site's HTML as a broken CDM-Portal.apk.
export function androidApkUrlForBuild(env, apkFile = fileURLToPath(new URL('./public/downloads/CDM-Portal.apk', import.meta.url))) {
  const configured = String(env.VITE_ANDROID_APK_URL || '').trim()
  if (configured) return configured
  return existsSync(apkFile) ? '' : 'none'
}

export default defineConfig(({ command, mode }) => {
  const env = loadEnv(mode, process.cwd(), 'VITE_')
  const apiBaseUrl = apiBaseUrlForMode(mode, env, command)
  const contentSecurityPolicy = contentSecurityPolicyForMode(mode, apiBaseUrl, command)
  const androidApkUrl = androidApkUrlForBuild(env)
  let builtOutDir

  return {
    base: './',
    build: {
      outDir: clientPlatformForMode(mode) === 'mobile' ? 'dist-mobile' : 'dist',
    },

    resolve: {
      alias: {
        // 512px display copy of images/cdm_logo.png (the approved original stays in the repository).
        '@portal-seal': fileURLToPath(new URL('./src/assets/styles/images/display/cdm_logo.webp', import.meta.url)),
      },
    },

    define: {
      'import.meta.env.VITE_CDM_CLIENT': JSON.stringify(clientPlatformForMode(mode)),
      ...(apiBaseUrl ? { 'import.meta.env.VITE_API_BASE_URL': JSON.stringify(apiBaseUrl) } : {}),
      ...(mode === 'demo-mobile' ? { 'import.meta.env.VITE_OFFLINE_DEMO': JSON.stringify('true') } : {}),
      'import.meta.env.VITE_ANDROID_APK_URL': JSON.stringify(androidApkUrl),
    },

    server: {
      host: '0.0.0.0',
      // Compile the app's screens in the background as soon as `npm run dev` starts, so the first
      // visit to each page does not wait for Vite to read and transform its files (slow on a hard disk).
      warmup: {
        clientFiles: ['./src/main.js', './src/App.vue', './src/layouts/**/*.vue', './src/views/**/*.vue', './src/modules/**/*.vue'],
      },
    },

    plugins: [
      {
        name: 'cdm-content-security-policy',
        transformIndexHtml: (html) => html.replace('__CDM_CSP__', contentSecurityPolicy),
      },
      vue(),
      {
        // public/downloads/ holds the Android APK offered by the website. The mobile and desktop
        // apps must not carry a copy of it inside themselves.
        name: 'cdm-website-only-downloads',
        configResolved(config) { builtOutDir = config.command === 'build' ? config.build.outDir : null },
        // Vite does not know the .apk type; phones need it to save and open the file as an app.
        configureServer(server) { server.middlewares.use(apkContentType) },
        configurePreviewServer(server) { server.middlewares.use(apkContentType) },
        // The website keeps downloads/ only when it offers that local APK; with "none" or an APK hosted
        // elsewhere, a copy left on this PC (built for the live API) must not ship with the site.
        closeBundle() {
          const offersLocalApk = clientPlatformForMode(mode) === 'web' && resolveApkUrl(androidApkUrl) === LOCAL_APK_PATH
          if (builtOutDir && !offersLocalApk) rmSync(join(builtOutDir, 'downloads'), { recursive: true, force: true })
        },
      },
      VitePWA({
      registerType: 'autoUpdate',
      includeAssets: ['favicon.png'],
      manifest: {
        name: 'CDM Portal',
        short_name: 'CDM Portal',
        description: 'Campus management system for CDM Portal.',
        theme_color: '#1f7a5a',
        background_color: '#f6f7fb',
        display: 'standalone',
        orientation: 'portrait',
        start_url: './',
        scope: './',
        icons: [
          {
            src: 'icons/icon-192.png',
            sizes: '192x192',
            type: 'image/png',
            purpose: 'any',
          },
          {
            src: 'icons/icon-512.png',
            sizes: '512x512',
            type: 'image/png',
            purpose: 'any',
          },
          {
            src: 'icons/icon-maskable-512.png',
            sizes: '512x512',
            type: 'image/png',
            purpose: 'maskable',
          },
        ],
      },
      workbox: {
        navigateFallback: '/index.html',
        // The Android APK download must always come from the server, never the app shell.
        navigateFallbackDenylist: [/^\/downloads\//],
        globPatterns: ['**/*.{js,css,html,svg,png,webp,ico}'],
        // The campus photo is larger than Workbox's precache limit; load it on demand.
        globIgnores: ['**/CDM-bdng-*.png'],
      },
      }),
    ],
  }
})
