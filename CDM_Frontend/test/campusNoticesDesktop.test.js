import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'

const source = file => readFile(new URL(`../src/${file}`, import.meta.url), 'utf8')

test('desktop Campus Notices compiles as one accessible composer workspace', async () => {
  const view = await source('modules/campus-notices/CampusNoticesView.vue')
  const { descriptor, errors } = parse(view, { filename: 'CampusNoticesView.vue' })

  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'campus-notices-desktop', inlineTemplate: true })
  assert.match(view, /desktop-notice-command/)
  assert.match(view, /notice-command-card/)
  assert.match(view, /notice-composer-layout/)
  assert.match(view, /aria-label="Live notice preview"/)
  assert.match(view, /aria-label="Notice audience"/)
  assert.match(view, /aria-label="Start a new notice"/)
  assert.match(view, /aria-label="Refresh notice history"/)
  assert.match(view, /\.list-tools\{align-items:flex-end;/)
  assert.match(view, /:value="item">\{\{ label\(item\) \}\}<\/option>/)
  assert.match(view, /form\?\.reportValidity\(\)/)
})

test('desktop Campus Notices preserves its server-backed publishing contract', async () => {
  const [view, service] = await Promise.all([
    source('modules/campus-notices/CampusNoticesView.vue'),
    source('services/campusNoticeService.js'),
  ])

  for (const field of [
    'publication_start_at',
    'publication_end_at',
    'effective_start_at',
    'effective_end_at',
    'recurrence_weekdays',
    'requires_acknowledgement',
    'official_source',
    'affected_scope',
    'target_route',
  ]) assert.match(view, new RegExp(field))

  assert.match(view, /saveCampusNotice\(payload\(\), editingId\.value\)/)
  assert.match(view, /publishCampusNotice\(saved\.id\)/)
  assert.match(view, /archiveCampusNotice\(notice\.id\)/)
  assert.match(view, /Weather forecasts cannot publish suspensions/)
  assert.match(service, /apiClient\.post\('\/campus-notices'/)
  assert.match(service, /apiClient\.put\(`\/campus-notices\/\$\{id\}`/)
  assert.match(service, /apiClient\.post\(`\/campus-notices\/\$\{id\}\/publish`\)/)
  assert.match(service, /apiClient\.post\(`\/campus-notices\/\$\{id\}\/archive`\)/)
})

test('the composer asks only for what every notice needs and keeps the rest under More options', async () => {
  const view = await source('modules/campus-notices/CampusNoticesView.vue')
  // Essentials stay visible; optional settings are collapsed until needed or already set.
  assert.match(view, /<details class="composer-section more-options" :open="showMore"/)
  assert.match(view, /showMore\.value = optionalCount\.value > 0/)
  assert.match(view, /role="radiogroup" aria-label="When to publish"/)
  assert.match(view, /v-if="publishMode === 'later'" v-model="form\.publication_start_at" label="Publish on"/)
  // A dropdown of safe pages replaces typing a route by hand.
  assert.match(view, /<CdmSelect v-model="form\.target_route" label="Link to page">/)
  assert.doesNotMatch(view, /label="Safe Portal route"/)
  assert.match(view, /\{ value: '\/enrollment\/status', text: 'Enrollment status' \}/)
  // Class suspensions open their own short section with the required fields.
  assert.match(view, /<section v-if="suspension" class="composer-section suspension-section"/)
  for (const field of ['Official memo or source', 'Who is affected', 'Suspended from', 'Suspended until']) assert.ok(view.includes(`label="${field}"`), field)
  assert.match(view, /category === 'class_suspension' && \['normal', 'low'\]\.includes\(form\.priority\)\) form\.priority = 'urgent'/)
  const style = view.slice(view.indexOf('<style'))
  assert.deepEqual([...style.matchAll(/font-size:\s*(\d+)px/g)].filter(match => Number(match[1]) < 11).map(match => match[0]), [])
})

test('students see who a notice affects in CDM Buddy', async () => {
  const buddy = await source('components/CDMBuddy.vue')
  assert.match(buddy, /<p v-if="notice\.affected_scope" class="buddy-affected"><strong>Affected:<\/strong> \{\{ notice\.affected_scope \}\}<\/p>/)
})
