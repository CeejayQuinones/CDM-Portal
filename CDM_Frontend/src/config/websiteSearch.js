// Search can point to a tab inside an authorized page without adding another rail item.
// These shortcuts are only created when the user's menu already contains the parent route.
const SEARCH_SHORTCUTS = Object.freeze({
  'enrollment-teaching': [
    { name: 'enrollment-teaching-schedule', label: 'Class schedule', path: '/enrollment/teaching?view=schedule', description: 'Weekly teaching timetable, subjects and sections' },
    { name: 'enrollment-teaching-classes', label: 'Class list', path: '/enrollment/teaching', description: 'Assigned sections and enrolled student roster' },
  ],
  'enrollment-cor': [
    { name: 'enrollment-ovrf', label: 'OVRF', path: '/enrollment/registration-documents?document=ovrf', description: 'Official Verification Registration Form' },
    { name: 'enrollment-cor-document', label: 'COR', path: '/enrollment/registration-documents?document=cor', description: 'Certificate of Registration' },
  ],
})

export const authorizedSearchDestinations = (modules = []) => modules.flatMap(module =>
  module.destinations.flatMap(item => [item, ...(SEARCH_SHORTCUTS[item.name] || [])]
    .map(destination => ({ ...destination, moduleLabel: module.label }))),
)

export function filterWebsiteDestinations(destinations = [], query = '', limit = 8) {
  const normalized = query.trim().toLowerCase()
  const matches = normalized
    ? destinations.filter(item => `${item.label} ${item.moduleLabel} ${item.description || ''}`.toLowerCase().includes(normalized))
    : destinations
  if (!normalized) return matches.slice(0, limit)
  // A direct page name is more useful than a broad description match (e.g. OVRF).
  return matches.sort((left, right) => {
    const rank = item => item.label.toLowerCase().startsWith(normalized) ? 0 : item.label.toLowerCase().includes(normalized) ? 1 : 2
    return rank(left) - rank(right)
  }).slice(0, limit)
}

export function moveSearchSelection(current, direction, length) {
  if (!length) return -1
  if (direction === 'next') return current < length - 1 ? current + 1 : 0
  return current > 0 ? current - 1 : length - 1
}
