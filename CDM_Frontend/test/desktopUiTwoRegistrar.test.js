import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('Electron selects the ledger workspace and the retired desktop UI layers stay deleted', async () => {
  const [main, layout, shell] = await Promise.all([
    read('src/main.js'),
    read('src/layouts/DashboardLayout.vue'),
    read('src/layouts/DesktopAppShell.vue'),
  ])

  assert.match(main, /classList\.toggle\('cdm-desktop-client', clientPlatform === 'desktop'\)/)
  assert.match(layout, /const isDesktopPresentation = clientPlatform === 'desktop'/)
  assert.match(layout, /<DesktopAppShell v-else-if="isDesktopPresentation"/)
  for (const retired of ['desktop-ui-2.css', 'desktop-ui-3.css']) {
    assert.doesNotMatch(layout, new RegExp(retired.replace('.', '\\.')))
    assert.doesNotMatch(shell, new RegExp(retired.replace('.', '\\.')))
    await assert.rejects(read(`src/assets/styles/${retired}`), { code: 'ENOENT' })
  }
  assert.match(shell, /desktop-ledger\.css/)
})

test('desktop shell supports an account-scoped collapsible rail and narrow-window drawer', async () => {
  const [layout, sidebar, navbar] = await Promise.all([
    read('src/layouts/DashboardLayout.vue'),
    read('src/components/Sidebar.vue'),
    read('src/components/Navbar.vue'),
  ])

  assert.match(layout, /`cdm-desktop-sidebar:\$\{accountKey\.value\}`/)
  assert.match(layout, /isDesktopShellWide/)
  assert.match(layout, /isDesktopShellDrawer/)
  assert.match(layout, /:mobile-drawer="\(isMobileWebsite \|\| isDesktopShellDrawer\) && isSidebarOpen"/)
  assert.match(sidebar, /'is-desktop-sidebar': desktopPresentation/)
  assert.match(navbar, /class="desktop-page-context"/)
  assert.match(navbar, /class="desktop-account"/)
})

test('desktop navigation exposes only real role-gated registrar and admin destinations', async () => {
  const [access, routes] = await Promise.all([
    read('src/config/accessControl.js'),
    read('src/router/index.js'),
  ])

  for (const destination of [
    'registrar-dashboard',
    'student-management',
    'physical-records',
    'registrar-document-requests',
    'enrollment-applications',
    'enrollment-records',
    'grading-student-history',
    'registrar-settings',
  ]) assert.match(access, new RegExp(`['\"]?${destination}['\"]?`))

  assert.match(routes, /to\.meta\.platforms && !to\.meta\.platforms\.includes\(clientPlatform\)/)
  assert.doesNotMatch(access, /Event Management/)
})
