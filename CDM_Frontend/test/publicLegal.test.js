import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const source = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('Terms and Privacy describe the current portal and compile', async () => {
  const view = await source('src/views/PublicLegalView.vue')
  const { descriptor, errors } = parse(view, { filename: 'PublicLegalView.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'legal' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'PublicLegalView.vue', id: 'legal' }).errors, [])

  assert.match(view, /const LAST_UPDATED = 'December 8, 2026'/)
  assert.doesNotMatch(view, /Project draft|August 26, 2026/)
  for (const topic of ['Fingerprint sign-in', 'Notifications on your phone', 'Error reports', 'Your rights', 'Data Privacy Act of 2012', 'Firebase Cloud Messaging', 'National Privacy Commission']) {
    assert.match(view, new RegExp(topic), topic)
  }
  for (const topic of ['Signing in', 'Enrollment and admission', 'Document requests and appointments', 'cancelled automatically']) {
    assert.match(view, new RegExp(topic), topic)
  }
  // Multi-point sections render as lists; the contents list links to each section.
  assert.match(view, /<ul v-if="Array\.isArray\(item\[1\]\)">/)
  assert.match(view, /:id="`section-\$\{index \+ 1\}`"/)
})

test('the browser tab uses the white-centre school logo', async () => {
  const html = await source('index.html')
  assert.match(html, /<link rel="icon" type="image\/png" href="\.\/favicon\.png" \/>/)
  const icon = await readFile(new URL('../public/favicon.png', import.meta.url))
  assert.equal(icon.subarray(0, 8).toString('hex'), '89504e470d0a1a0a')
  assert.equal(icon.readUInt32BE(16), 64)
  assert.equal(icon.readUInt32BE(20), 64)
})
