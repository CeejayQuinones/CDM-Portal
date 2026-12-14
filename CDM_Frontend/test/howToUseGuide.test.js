import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const components = [
  '../src/components/HowToUseGuide.vue',
  '../src/modules/grading/GradingView.vue',
  '../src/modules/grading/ProfessorGradeSubmissionView.vue',
  '../src/modules/document-request/DocumentTypesManagementView.vue',
  '../src/modules/document-request/RegistrarDocumentRequestView.vue',
  '../src/modules/document-request/StudentDocumentRequestView.vue',
  '../src/modules/admission/AdmissionExamsView.vue',
]

for (const component of components) {
  test(`${component} guide integration compiles`, () => {
    const filename = fileURLToPath(new URL(component, import.meta.url))
    const source = readFileSync(filename, 'utf8')
    const { descriptor, errors } = parse(source, { filename })
    assert.deepEqual(errors, [])
    assert.match(source, component.includes('/components/') ? /GuidedTour/ : /HowToUseGuide/)
    assert.ok(descriptor.scriptSetup)
    assert.ok(descriptor.template)
    assert.doesNotThrow(() => compileScript(descriptor, { id: filename }))
    const template = compileTemplate({ source: descriptor.template.content, filename, id: filename })
    assert.deepEqual(template.errors, [])
  })
}
