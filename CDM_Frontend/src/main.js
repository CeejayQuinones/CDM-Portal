import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router from './router'
import './assets/styles/main.css'
import './design-system/tokens.css'
import './assets/styles/mobile-app.css'
import './pwa'
import { performanceMonitor } from './services/performance/performanceMonitor'
import { bootstrapPortalAppearance } from './composables/useStudentTheme'
import { clientPlatform } from './config/clientPlatform'
import { useAuthStore } from './stores/authStore'
import { installErrorReporting } from './services/errorReporting'

bootstrapPortalAppearance()
document.documentElement.classList.toggle('cdm-desktop-client', clientPlatform === 'desktop')
document.documentElement.classList.toggle('cdm-mobile-client', clientPlatform === 'mobile')
const app = createApp(App)
installErrorReporting(app)

app.use(createPinia())
app.use(router)

app.mount('#app')
if (clientPlatform === 'mobile') {
  // Android: Back button and status/navigation bar colours (kept out of the web and desktop bundles).
  import('./services/androidApp').then(({ installBackButton, syncSystemBars }) => {
    const auth = useAuthStore()
    installBackButton(router, () => auth.currentRole)
    syncSystemBars(router)
  })
}
performanceMonitor.markStartupComplete()
