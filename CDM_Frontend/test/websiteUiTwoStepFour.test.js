import test from 'node:test'
import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { parse, compileScript, compileStyle } from '@vue/compiler-sfc'

test('search Escape closes its own morph and restores trigger focus', async () => {
  const source = await readFile(new URL('../src/components/website/WebsiteTopbar.vue', import.meta.url), 'utf8')
  const { descriptor } = parse(source)
  assert.doesNotThrow(() => compileScript(descriptor, { id: 'topbar', inlineTemplate: true }))
  assert.match(source, /event\.key === 'Escape'[\s\S]*closeSearch\(true\)/)
  assert.match(source, /if \(restoreFocus\) nextTick\(\(\) => searchTrigger\.value\?\.focus\(\)\)/)
  assert.match(source, /document\.addEventListener\('pointerdown', handleOutsidePointer\)/)
  assert.match(source, /document\.removeEventListener\('pointerdown', handleOutsidePointer\)/)
})

test('website header uses the module identity and keeps its tools accessible at mobile sizes', async () => {
  const source = await readFile(new URL('../src/components/website/WebsiteTopbar.vue', import.meta.url), 'utf8')
  const { descriptor } = parse(source)

  assert.doesNotThrow(() => compileScript(descriptor, { id: 'topbar-identity', inlineTemplate: true }))
  assert.deepEqual(compileStyle({ source: descriptor.styles[0].content, filename: 'WebsiteTopbar.vue', id: 'topbar-identity', scoped: true }).errors, [])
  assert.match(source, /moduleIcon = computed\(\(\) => props\.modules\.find/)
  assert.match(source, /class="location-emblem"[\s\S]*:d="moduleIcon"/)
  assert.match(source, /class="location-name">\{\{ title \}\}<\/strong>/)
  assert.match(source, /class="topbar-tools" role="group" aria-label="Workspace tools"/)
  assert.match(source, /class="icon-button settings-link"[\s\S]*aria-label="Open settings"/)
  assert.match(source, /\.website-topbar \{[^}]*top: 10px;[^}]*margin: 10px[^}]*border-radius: 16px/)
  assert.match(source, /@media \(max-width: 900px\) \{ \.website-topbar \{[^}]*top: 0;[^}]*margin: 0;[^}]*border-radius: 0/)
  assert.match(source, /@media \(max-width: 900px\)/)
  assert.match(source, /@media \(max-width: 480px\)/)
  assert.match(source, /prefers-reduced-motion: reduce/)
})

test('official print overrides stay inside website print media', async () => {
  const source = await readFile(new URL('../src/assets/styles/website-academic-modules.css', import.meta.url), 'utf8')
  const result = compileStyle({ source, filename: 'website-academic-modules.css', id: 'print' })
  assert.deepEqual(result.errors, [])
  let count = 0
  result.rawResult.root.walkAtRules('media', media => {
    if (media.params !== 'print') return
    media.walkRules(rule => {
      assert.ok(rule.selector.startsWith('html.website-ui-2-client'))
      count++
    })
  })
  assert.ok(count >= 4)
})
