import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'
import { build } from 'esbuild'
import { mkdtemp, rm } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

// The source uses Vite-style extensionless imports, so bundle it for Node.
async function loadNotifications() {
  const dir = await mkdtemp(path.join(tmpdir(), 'cdm-hard-copy-'))
  const outfile = path.join(dir, 'notifications.mjs')
  await build({ entryPoints: [fileURLToPath(new URL('../src/config/enrollmentNotifications.js', import.meta.url))], bundle: true, platform: 'node', format: 'esm', outfile, logLevel: 'silent' })
  try { return await import(pathToFileURL(outfile).href) } finally { await rm(dir, { recursive: true, force: true }) }
}

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')

test('Document Types offers "Hard copy required from every student" for Student-uploaded records only and confirms changes', () => {
  const source = read('../src/modules/document-request/DocumentTypesManagementView.vue')
  const { descriptor, errors } = parse(source, { filename: 'DocumentTypesManagementView.vue' })
  assert.deepEqual(errors, [])
  const script = compileScript(descriptor, { id: 'dt' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'dt.vue', id: 'dt', compilerOptions: { bindingMetadata: script.bindings } }).errors, [])

  assert.match(source, /<template v-if="form\.workflow_category === 'supporting_record' && form\.student_uploadable">\s*<label class="checkbox wide"><input v-model="form\.physical_copy_required" type="checkbox" \/> Hard copy required from every student<\/label>/)
  assert.match(source, /physical_copy_required: uploadable && form\.physical_copy_required/)
  // Both directions change many Student records, so each is confirmed, and the server reports how many.
  assert.match(source, /hardCopyChange\.value === 'on' && !window\.confirm\(/)
  assert.match(source, /hardCopyChange\.value === 'off' && !window\.confirm\(/)
  assert.match(source, /const result = await api\.saveDocumentType\(editing\.value\?\.id, payload\)\s*showMessage\(result\.message/)
  assert.match(read('../src/modules/document-request/documentRequestService.js'), /async function saveDocumentType\(id, payload\)/)
})

test('Students are told when a hard copy is needed or no longer needed, and the notice opens Record Requirements', async () => {
  const { notificationMeta } = await loadNotifications()
  for (const [event, title] of [['hard_copy_required', 'Hard copy needed'], ['hard_copy_cancelled', 'Hard copy no longer needed'], ['document_resubmission', 'Upload your document again']]) {
    const meta = notificationMeta({ data: { event } }, 'Student')
    assert.equal(meta.title, title)
    assert.equal(meta.link, '/settings?section=record-requirements')
  }
  const settings = read('../src/views/SettingsView.vue')
  assert.match(settings, /watch\(\(\) => route\.query\.section, openLinkedSection\)/)
})
