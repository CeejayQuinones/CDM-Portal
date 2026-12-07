import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

test('native checkboxes keep their own box across website, desktop, and mobile styles', async () => {
  const css = await readFile(new URL('../src/assets/styles/main.css', import.meta.url), 'utf8')
  assert.match(css, /input:not\(\[type='checkbox'\]\):not\(\[type='radio'\]\),\s*select,\s*textarea\s*\{/)
  assert.match(css, /#app input\[type='checkbox'\]:not\(:is\([^)]*\.toggle input[^)]*\.dr-status-switch input\)\)\s*\{[^}]*width: 18px;[^}]*height: 18px;[^}]*min-height: 18px;[^}]*padding: 0;[^}]*border: 0;[^}]*accent-color: var\(--accent\);/)
})
