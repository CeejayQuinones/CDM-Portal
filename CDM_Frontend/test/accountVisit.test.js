import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import { createRequire } from 'node:module'
import test from 'node:test'
import { build } from 'esbuild'
import { compileScript, parse } from '@vue/compiler-sfc'
import { VISIT_STATUS, formatVisitDate, formatVisitTime, isVisitReference, schoolDate } from '../src/utils/accountVisit.js'

const REFERENCE = '3f2a9c1b-0d4e-4f5a-8b6c-7d8e9f0a1b2c'

test('visit dates follow the school clock, not the device clock', () => {
  // 17:30 UTC on Dec 7 is already Dec 8 in Manila, so the earliest visit date is Dec 9.
  assert.equal(schoolDate(new Date('2026-12-07T17:30:00Z')), '2026-12-08')
  assert.equal(schoolDate(new Date('2026-12-07T17:30:00Z'), 1), '2026-12-09')
  assert.equal(schoolDate(new Date('2026-12-31T20:00:00Z'), 1), '2027-01-02')
  assert.equal(formatVisitDate('2026-12-09'), 'Wednesday, December 9, 2026')
  assert.equal(formatVisitTime('14:30'), '2:30 PM')
  assert.equal(formatVisitTime('00:05'), '12:05 AM')
  assert.equal(formatVisitTime('afternoon'), 'Afternoon')
  assert.ok(isVisitReference(REFERENCE.toUpperCase()))
  assert.equal(isVisitReference('3F2A-9C1B'), false)
  for (const status of ['requested', 'scheduled', 'resolved', 'declined', 'expired']) assert.ok(VISIT_STATUS[status].label)
})

async function load() {
  const root = fileURLToPath(new URL('../', import.meta.url))
  const bundle = await build({
    absWorkingDir: root, bundle: true, write: false, platform: 'node', format: 'cjs',
    stdin: { resolveDir: root, contents: `
      export { createRenderer, h, nextTick } from 'vue'
      export { createRouter, createMemoryHistory } from 'vue-router'
      export { default as Activation } from './src/components/StudentAccountActivation.vue'
      export { default as Queue } from './src/modules/student-management/StudentAccountVisitQueue.vue'
    ` },
    plugins: [{ name: 'visit-stubs', setup(plugin) {
      plugin.onResolve({ filter: /services\/apiClient$/ }, () => ({ path: 'api', namespace: 'stub' }))
      plugin.onResolve({ filter: /composables\/useStepUpAuth$/ }, () => ({ path: 'step-up', namespace: 'stub' }))
      plugin.onLoad({ filter: /^api$/, namespace: 'stub' }, () => ({ contents: 'export const apiClient = new Proxy({}, { get: (_, key) => (...args) => globalThis.__visitApi[key](...args) })', loader: 'js' }))
      plugin.onLoad({ filter: /^step-up$/, namespace: 'stub' }, () => ({ contents: 'export const useStepUpAuth = () => ({ runWithStepUp: run => run() }); export const isStepUpCancelled = () => false', loader: 'js' }))
      plugin.onLoad({ filter: /\.vue$/ }, async ({ path }) => {
        const { descriptor } = parse(await readFile(path, 'utf8'), { filename: path })
        return { contents: compileScript(descriptor, { id: path, inlineTemplate: true }).content, loader: 'js' }
      })
    } }],
  })
  const compiled = { exports: {} }
  new Function('require', 'module', 'exports', bundle.outputFiles[0].text)(createRequire(import.meta.url), compiled, compiled.exports)
  const { createRenderer, h, nextTick, createRouter, createMemoryHistory } = compiled.exports
  const node = (type, text = '') => {
    const listeners = {}
    return { type, text, props: {}, children: [], parent: null, listeners,
      addEventListener: (name, handler) => { (listeners[name] ||= []).push(handler) },
      removeEventListener: () => {} }
  }
  const detach = child => { if (child.parent) child.parent.children.splice(child.parent.children.indexOf(child), 1) }
  const renderer = createRenderer({
    createElement: node, createText: text => node('#text', text), createComment: text => node('#comment', text),
    setText: (target, text) => { target.text = text },
    setElementText: (target, text) => { target.text = text; target.children = [] },
    patchProp: (target, key, _, value) => { target.props[key] = value },
    insert: (child, parent, anchor = null) => {
      detach(child)
      parent.children.splice(anchor ? parent.children.indexOf(anchor) : parent.children.length, 0, child)
      child.parent = parent
    },
    remove: detach, parentNode: target => target.parent,
    nextSibling: target => target.parent?.children[target.parent.children.indexOf(target) + 1],
  })
  const text = target => `${target.text || ''}${target.children.map(text).join('')}`
  const all = (target, predicate) => [...(predicate(target) ? [target] : []), ...target.children.flatMap(child => all(child, predicate))]
  const settle = async () => { for (let i = 0; i < 5; i += 1) { await new Promise(resolve => setTimeout(resolve)); await nextTick() } }
  const mount = (component, props = {}) => {
    const tree = node('root')
    const app = renderer.createApp({ render: () => h(component, props) })
    app.use(createRouter({ history: createMemoryHistory(), routes: [{ path: '/:any(.*)*', component: {} }] }))
    app.mount(tree)
    return tree
  }
  return { ...compiled.exports, mount, text, all, settle }
}

const pass = (overrides = {}) => ({
  reference: REFERENCE, short_code: '3F2A-9C1B', status: 'scheduled', student_number: '26-00042', full_name: 'Maria Santos',
  preferred_date: '2026-12-08', preferred_time: 'afternoon', scheduled_date: '2026-12-09', scheduled_time: '14:30',
  is_today: true, decline_reason: null, ...overrides,
})

test('the e-mailed link opens a scheduled visit as a pass to show the Registrar', async () => {
  const { Activation, mount, text, settle } = await load()
  const requests = []
  globalThis.__visitApi = { get: async url => { requests.push(url); return { data: { data: pass() } } } }
  const tree = mount(Activation, { visitReference: REFERENCE })
  await settle()
  const page = text(tree)
  assert.deepEqual(requests, [`/student-account/visit-requests/${REFERENCE}`])
  for (const expected of ['Show this to the Registrar', 'Your visit is today', 'Maria Santos', '26-00042', 'Wednesday, December 9, 2026', '2:30 PM', '3F2A-9C1B', 'physical school ID']) {
    assert.ok(page.includes(expected), expected)
  }

  globalThis.__visitApi.get = async () => ({ data: { data: pass({ status: 'declined', is_today: false, scheduled_date: null, decline_reason: 'Name does not match the ID.' }) } })
  const declined = mount(Activation, { visitReference: REFERENCE })
  await settle()
  const declinedText = text(declined)
  assert.ok(declinedText.includes('Name does not match the ID.'))
  assert.equal(declinedText.includes('Show this to the Registrar'), false)
})

test('the Registrar finds a visit by its pass code and sees today first with the record it matches', async () => {
  const { Queue, mount, text, all, settle, nextTick } = await load()
  const row = (id, extra) => ({ ...pass(extra), id, contact_email: `student${id}@example.test`, other_open_requests: 0, can_correct_email: true, correction_blocker: null, student: { id: 40 + id, name: 'Maria Santos', recorded_email: 'old@example.test' } })
  globalThis.__visitApi = { get: async () => ({ data: {
    data: [row(1), row(2, { reference: '9b8c7d6e-0000-4000-8000-000000000000', short_code: '9B8C-7D6E', full_name: 'Jose Cruz', student_number: '26-00077', is_today: false, status: 'requested', scheduled_date: null, scheduled_time: null })],
    counts: { open: 2, today: 1 }, today: '2026-12-09',
  } }) }
  const tree = mount(Queue)
  await settle()
  const details = all(tree, item => item.type === 'details')[0]
  assert.equal(details.props.open, true, 'opens by itself when someone is due today')
  let page = text(tree)
  assert.ok(page.includes('1 today'))
  assert.ok(page.indexOf('3F2A-9C1B') < page.indexOf('9B8C-7D6E'))
  assert.ok(page.includes('old@example.test'))
  const link = all(tree, item => item.type === 'a' && String(item.props.href).endsWith('/student-management/41'))
  assert.equal(link.length, 1)

  const search = all(tree, item => item.type === 'input' && item.props.type === 'search')[0]
  search.value = '9b8c 7d6e'
  search.listeners.input.forEach(handler => handler({ target: search }))
  await nextTick()
  page = text(tree)
  assert.ok(page.includes('Jose Cruz'))
  assert.equal(page.includes('3F2A-9C1B'), false)
})

test('a visit link from the e-mail still opens on the web when the browser is signed in', async () => {
  const router = await readFile(new URL('../src/router/index.js', import.meta.url), 'utf8')
  assert.match(router, /const openingVisitLink = to\.name === 'login' && clientPlatform === 'web' && typeof to\.query\.visit === 'string'/)
  assert.match(router, /record\.meta\.guestOnly\) && authStore\.isAuthenticated && !authStore\.signingOut && !openingVisitLink\)/)
})
