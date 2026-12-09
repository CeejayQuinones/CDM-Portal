// The subjects a Professor handles this term, each with its sections, for the line under their name on the
// dashboard. Classes come from the professor dashboard summary (one row per subject + section).
const naturalOrder = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' })

export function professorTeachingLoad(classes = []) {
  const subjects = new Map()
  const sections = new Set()
  for (const item of classes || []) {
    const code = String(item?.subject_code || '').trim()
    if (!code) continue
    if (!subjects.has(code)) subjects.set(code, { code, name: String(item.subject_name || ''), sections: [] })
    const section = String(item.section || '').trim()
    if (section && !subjects.get(code).sections.includes(section)) subjects.get(code).sections.push(section)
    if (section) sections.add(section)
  }
  return {
    subjects: [...subjects.values()]
      .map(subject => ({ ...subject, sections: subject.sections.sort(naturalOrder.compare) }))
      .sort((a, b) => naturalOrder.compare(a.code, b.code)),
    sections: sections.size,
  }
}
