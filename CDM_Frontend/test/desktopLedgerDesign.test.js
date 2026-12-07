import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

// Registrar desktop "ledger" design: one stylesheet, one palette, shared primitives.
const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')
const ledgerCss = () => read('src/assets/styles/desktop-ledger.css')

const palette = (css, selector) => {
  const start = css.indexOf(selector)
  assert.notEqual(start, -1, `${selector} palette block must exist`)
  const block = css.slice(start, css.indexOf('}', start))
  return Object.fromEntries([...block.matchAll(/--ledger-([a-z0-9-]+):\s*(#[0-9a-f]{6})/g)].map(match => [match[1], match[2]]))
}
const luminance = hex => {
  const [r, g, b] = hex.match(/[a-f\d]{2}/gi).map(value => parseInt(value, 16) / 255)
    .map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4)
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}
const contrast = (foreground, background) => {
  const [high, low] = [luminance(foreground), luminance(background)].sort((a, b) => b - a)
  return (high + 0.05) / (low + 0.05)
}

test('ledger palette is defined for light, explicit dark and system dark', async () => {
  const css = await ledgerCss()
  const light = palette(css, 'html.cdm-desktop-client:root {')
  const dark = palette(css, "html.cdm-desktop-client:root[data-student-theme='dark'] {")
  const system = palette(css, "html.cdm-desktop-client:root[data-student-theme='system'] {")
  for (const token of ['paper', 'sheet', 'sheet-2', 'rule', 'rule-strong', 'ink', 'ink-2', 'muted', 'green', 'on-green', 'gold', 'binding', 'danger', 'warning', 'info']) {
    assert.ok(light[token], `light --ledger-${token}`)
    assert.ok(dark[token], `dark --ledger-${token}`)
  }
  assert.deepEqual(system, dark, 'system dark must mirror explicit dark')
  assert.match(css, /@media \(prefers-color-scheme: dark\) \{\s*html\.cdm-desktop-client:root\[data-student-theme='system'\]/)
})

test('ledger text and controls meet WCAG AA contrast in both themes', async () => {
  const css = await ledgerCss()
  for (const [theme, selector] of [['light', 'html.cdm-desktop-client:root {'], ['dark', "html.cdm-desktop-client:root[data-student-theme='dark'] {"]]) {
    const p = palette(css, selector)
    for (const [foreground, background] of [
      ['ink', 'paper'], ['ink', 'sheet'], ['ink-2', 'sheet'], ['ink-2', 'paper'],
      ['muted', 'sheet'], ['muted', 'paper'], ['muted', 'sheet-2'],
      ['green', 'sheet'], ['green', 'paper'], ['green', 'green-soft'], ['on-green', 'green'],
      ['danger', 'sheet'], ['warning', 'sheet'], ['info', 'sheet'],
      ['danger', 'danger-soft'], ['warning', 'warning-soft'],
      ['binding-ink', 'binding'], ['binding-muted', 'binding'],
    ]) {
      const ratio = contrast(p[foreground], p[background])
      assert.ok(ratio >= 4.5, `${theme}: --ledger-${foreground} on --ledger-${background} is ${ratio.toFixed(2)}:1`)
    }
  }
})

test('older token families resolve to the ledger palette so module CSS follows the theme', async () => {
  const css = await ledgerCss()
  for (const [token, ledger] of [
    ['desk-canvas', 'paper'], ['desk-surface', 'sheet'], ['desk-line', 'rule'], ['desk-ink', 'ink'], ['desk-primary', 'green'], ['desk-gold', 'gold'],
    ['bg-page', 'paper'], ['bg-surface', 'sheet'], ['text-primary', 'ink'], ['text-secondary', 'ink-2'], ['border-color', 'rule'], ['accent', 'green'],
    ['cdm-primary', 'green'], ['danger', 'danger'], ['warning', 'warning'],
  ]) assert.match(css, new RegExp(`--${token}: var\\(--ledger-${ledger}\\)`), `--${token} → --ledger-${ledger}`)
})

test('the serif face ships with the app and nothing loads from a font CDN', async () => {
  const [css, pkg] = await Promise.all([ledgerCss(), read('package.json')])
  assert.match(pkg, /"@fontsource-variable\/source-serif-4"/)
  assert.match(css, /@import '@fontsource-variable\/source-serif-4\/opsz\.css'/)
  assert.match(css, /--ledger-serif: 'Source Serif 4 Variable'/)
  assert.doesNotMatch(css, /https?:\/\//)
})

test('every module page header shares the serif title, ruled base and gold mark, without eyebrows', async () => {
  const css = await ledgerCss()
  const headers = ['.page-header', '.cdm-page-header', '.dr-page-header', '.en-modern-header', '.ui4-staff-header', '.grading-hero', '.admission-modern-header', '.ledger-page-header']
  const headerGroup = css.match(/:is\((\.page-header, [^)]*)\) \{\s*align-items: flex-end;/)
  assert.ok(headerGroup, 'shared page-header rule')
  for (const header of headers) assert.ok(headerGroup[1].includes(header), `${header} is covered`)
  assert.match(css, /::after \{\s*background: var\(--ledger-gold\);[^}]*width: 48px;/)
  assert.match(css, /h1[^{]*\{\s*color: var\(--ledger-ink\);\s*display: block;\s*font-family: var\(--ledger-serif\);/)
  assert.match(css, /:is\(\.page-kicker, \.dr-page-eyebrow, \.ui4-kicker, \.grading-eyebrow, \.roster-kicker, \.registration-eyebrow\)[\s\S]{0,260}display: none;/)
  // Flat .page-header markup keeps the description under the title rather than beside it.
  assert.match(css, /\.page-header > \.page-description \{ flex: 0 0 100%;[^}]*order: 2;/)
})

test('tables, tabs, status marks and figure strips are shared ledger primitives', async () => {
  const css = await ledgerCss()
  assert.match(css, /thead th \{[\s\S]{0,400}font-variant-caps: all-small-caps;/)
  assert.match(css, /border-bottom: 3px double var\(--ledger-rule-strong\)/)
  assert.match(css, /font-variant-numeric: tabular-nums/)
  assert.match(css, /\[role='tab'\]\[aria-selected='true'\]/)
  assert.match(css, /:is\(\.en-badge, \.ear-badge, \.status-badge, \.ui4-status, \.cdm-badge, \.ledger-status\)/)
  assert.match(css, /\[data-status/)
  assert.match(css, /:is\(\.account-overview, \.student-metrics, \.storage-summary, \.summary-grid\) :is\(strong, dd\) \{[^}]*font-family: var\(--ledger-serif\);/)
})

test('decorative initial and icon tiles are gone from Registrar summaries and section cards', async () => {
  const [accounts, students, sections] = await Promise.all([
    read('src/modules/account-management/AccountProvisioningView.vue'),
    read('src/modules/student-management/StudentRecordsView.vue'),
    read('src/modules/enrollment/EnrollmentAcademicStaff.vue'),
  ])
  assert.match(accounts, /class="account-overview"/)
  assert.doesNotMatch(accounts, /class="stat-icon/)
  assert.match(students, /class="student-metrics"/)
  assert.doesNotMatch(students, /metric\.icon|icon: '(ST|EN|PF)'/)
  assert.match(sections, /class="en-section-card"/)
  assert.doesNotMatch(sections, /en-section-monogram/)
})

test('the running header shows a breadcrumb and today’s date instead of repeating the page title', async () => {
  const [header, rail] = await Promise.all([
    read('src/components/desktop/DesktopContextHeader.vue'),
    read('src/components/desktop/DesktopPrimaryRail.vue'),
  ])
  assert.match(header, /<nav class="desktop-header-context" aria-label="Breadcrumb">/)
  assert.match(header, /aria-current="page"/)
  assert.match(header, /<time class="desktop-header-date" :datetime="today\.iso">/)
  assert.doesNotMatch(header, /<h1/)
  assert.match(rail, /Registrar’s Office/)
})

test('the Registrar overview greets the user and lists work that needs attention', async () => {
  const dashboard = await read('src/modules/registrar-dashboard/RegistrarDashboardView.vue')
  const template = dashboard.slice(dashboard.indexOf('<template>'), dashboard.lastIndexOf('</template>'))
  assert.match(dashboard, /Good morning|Good afternoon|Good evening/)
  assert.match(template, /class="ledger-page-header operations-header"/)
  assert.match(template, /class="ledger-button retry-button" aria-label="Refresh dashboard"/)
  assert.match(template, /Needs attention/)
  assert.doesNotMatch(dashboard, /linear-gradient|radial-gradient/)
})

test('Registrar Settings uses the ledger page header and ledger tokens only', async () => {
  const settings = await read('src/views/SettingsView.vue')
  assert.match(settings, /<AcademicPageHeader v-else-if="isRegistrarDesktop" eyebrow="Registrar Settings" title="Settings"/)
  const desktopBlock = settings.slice(settings.indexOf('/* Registrar desktop: ledger treatment.'), settings.indexOf('.registrar-appearance-help'))
  assert.ok(desktopBlock.length > 500)
  assert.doesNotMatch(desktopBlock, /--desk-/)
  assert.match(desktopBlock, /--settings-primary: var\(--ledger-green\)/)
  assert.match(desktopBlock, /\.settings-content-heading h2 \{[^}]*font-family: var\(--ledger-serif\)/)
})

test('Registrar desktop stylesheets keep text at a readable size', async () => {
  for (const path of [
    'src/assets/styles/desktop-ledger.css',
    'src/modules/enrollment/registrarEnrollmentComplete.css',
    'src/modules/enrollment/registrarEnrollmentUi4.css',
    'src/modules/admission/admissionStaffModern.css',
    'src/modules/account-management/account-management.css',
  ]) {
    const css = await read(path)
    const tiny = [...css.matchAll(/font-size:\s*(\d+(?:\.\d+)?)px/g)].filter(match => Number(match[1]) < 11)
    assert.deepEqual(tiny.map(match => match[0]), [], `${path} has text below 11px`)
  }
})
