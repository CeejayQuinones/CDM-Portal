import { fileURLToPath } from 'node:url'
import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'
import { androidApp, canDownloadAndroidApp, detectDevice } from '../src/config/mobileApp.js'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const home = read('../src/components/public/WebsitePublicHome.vue')
const homeStyles = read('../src/assets/styles/website-public-home.css')
const viteConfig = read('../vite.config.js')

const pixel = { userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36', platform: 'Linux armv8l', maxTouchPoints: 5 }
const iphone = { userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Version/18.1 Mobile/15E148 Safari/604.1', platform: 'iPhone', maxTouchPoints: 5 }
const ipad = { userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.1 Safari/605.1.15', platform: 'MacIntel', maxTouchPoints: 5 }
const windowsPc = { userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36', platform: 'Win32', maxTouchPoints: 0, userAgentData: { mobile: false, platform: 'Windows' } }
const mac = { userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.1 Safari/605.1.15', platform: 'MacIntel', maxTouchPoints: 0 }

test('only Android phones get the APK download; PCs, Macs and iPhones do not', () => {
  assert.equal(detectDevice(pixel), 'android')
  assert.equal(detectDevice(iphone), 'ios')
  assert.equal(detectDevice(ipad), 'ios')
  assert.equal(detectDevice(windowsPc), 'desktop')
  assert.equal(detectDevice(mac), 'desktop')
  assert.equal(detectDevice(undefined), 'desktop')
  assert.equal(canDownloadAndroidApp('android'), true)
  for (const device of ['ios', 'desktop']) assert.equal(canDownloadAndroidApp(device), false)
  assert.equal(androidApp.url, '/downloads/CDM-Portal.apk')
})

test('the public homepage promotes the app in the nav and in the first section after login', () => {
  const { descriptor, errors } = parse(home, { filename: 'WebsitePublicHome.vue' })
  assert.deepEqual(errors, [])
  const { bindings } = compileScript(descriptor, { id: 'website-home-app' })
  for (const name of ['androidApp', 'device', 'showApkDownload', 'promoteApp']) assert.ok(bindings[name], name)
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'WebsitePublicHome.vue', id: 'website-home-app' }).errors, [])
  assert.match(home, /<button v-if="promoteApp" class="website-home-app-link" type="button" @click="scrollToSection\('mobile-app'\)">/)
  // The Android app shares this homepage but never advertises itself.
  assert.match(home, /const promoteApp = clientPlatform === 'web'/)
  assert.match(home, /<section v-if="promoteApp" id="mobile-app"/)
  // The promotion is the section right after the hero (the login card).
  assert.ok(home.indexOf('id="mobile-app"') > home.indexOf('id="home"') && home.indexOf('id="mobile-app"') < home.indexOf('id="about"'))
  assert.match(home, /<div v-if="showApkDownload" class="website-home-app-download">\s*<a class="website-home-button primary" :href="androidApp.url" download="CDM-Portal.apk"/)
  assert.match(home, /import mobileScreenshotUrl from '\.\.\/\.\.\/assets\/styles\/images\/mobileimg\.webp'/)
  for (let index = 1; index <= 4; index++) assert.match(home, new RegExp(`import downloadStep(?:One|Two|Three|Four)Url from '../../assets/styles/images/step${index}\\.webp'`))
  assert.match(home, /const downloadSlides = \[\s*\{\s*image: mobileScreenshotUrl,/)
  assert.match(home, /\.\.\.downloadSteps,/)
  assert.match(home, /const activeDownloadSlide = ref\(0\)/)
  assert.match(home, /aria-roledescription="carousel"/)
  assert.match(home, /:src="currentDownloadSlide\.image" :alt="currentDownloadSlide\.alt"/)
  assert.match(home, /:disabled="activeDownloadSlide === downloadSlides\.length - 1"/)
  const mobileSection = home.slice(home.indexOf('<section v-if="promoteApp" id="mobile-app"'), home.indexOf('<section id="about"'))
  assert.match(mobileSection, /class="website-home-shell website-home-app-experience"/)
  assert.match(mobileSection, /class="website-home-app-story"/)
  assert.match(mobileSection, /class="website-home-app-device"/)
  assert.match(mobileSection, /class="website-home-app-rail"/)
  assert.equal((mobileSection.match(/class="website-home-app-deck"/g) || []).length, 1)
  assert.doesNotMatch(mobileSection, /class="website-home-app-guide"/)
  assert.doesNotMatch(mobileSection, /class="website-home-app-visual"/)
  assert.match(homeStyles, /Single, immersive five-slide app carousel/)
  assert.match(homeStyles, /\.website-home-app \{ display: grid; align-items: center;[^}]*background: radial-gradient/)
  assert.doesNotMatch(home, /App screenshot placeholder/)
})

test('the APK is served by the website only, never cached by the service worker or copied into the apps', () => {
  assert.match(viteConfig, /navigateFallbackDenylist: \[\/\^\\\/downloads\\\/\/\]/)
  // Kept only by a website build that offers the local APK; apps and "none"/external builds drop it.
  assert.match(viteConfig, /const offersLocalApk = clientPlatformForMode\(mode\) === 'web' && resolveApkUrl\(androidApkUrl\) === LOCAL_APK_PATH/)
  assert.match(viteConfig, /if \(builtOutDir && !offersLocalApk\) rmSync\(join\(builtOutDir, 'downloads'\)/)
  assert.match(read('../.gitignore'), /^public\/downloads\/\*\.apk$/m)
})

test('a site without an APK hides the Android download instead of serving a broken file', async () => {
  const { resolveApkUrl } = await import('../src/config/mobileApp.js')
  assert.equal(resolveApkUrl(undefined), '/downloads/CDM-Portal.apk')
  assert.equal(resolveApkUrl(' https://files.example.test/app.apk '), 'https://files.example.test/app.apk')
  assert.equal(resolveApkUrl('none'), '')
  assert.equal(canDownloadAndroidApp('android', ''), false)
  assert.equal(canDownloadAndroidApp('android', '/downloads/CDM-Portal.apk'), true)
  const home = read('../src/components/public/WebsitePublicHome.vue')
  assert.match(home, /<p v-else-if="device === 'android'" class="website-home-app-availability">The app download is unavailable here\./)
})

test('a build without the APK file hides the button unless an address is configured', async () => {
  const { androidApkUrlForBuild } = await import('../vite.config.js')
  const missing = new URL('./no-such-file.apk', import.meta.url).pathname
  assert.equal(androidApkUrlForBuild({}, missing), 'none')
  assert.equal(androidApkUrlForBuild({ VITE_ANDROID_APK_URL: ' https://files.example.test/a.apk ' }, missing), 'https://files.example.test/a.apk')
  assert.equal(androidApkUrlForBuild({}, fileURLToPath(import.meta.url)), '')
})
