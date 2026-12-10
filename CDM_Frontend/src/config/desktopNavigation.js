import { workspaceGroupForDestination } from './workspaceTabs.js'

const destinationFromItem = item => ({
  name: item.name,
  label: item.label,
  path: item.path,
  activeRoutes: item.activeRoutes || [item.name],
  activeQuery: item.activeQuery,
  shortcut: item.shortcut === true,
})

// Pages that share a workspace tab group become one sidebar entry; the tab bar on the page
// switches between them. A group the reader can reach only one page of stays a plain entry.
function groupDestinations(destinations) {
  const groups = new Map()
  for (const destination of destinations) {
    const group = destination.shortcut ? null : workspaceGroupForDestination(destination)
    if (group) groups.set(group.key, [...(groups.get(group.key) || []), destination])
  }
  const placed = new Set()
  return destinations.flatMap(destination => {
    const group = destination.shortcut ? null : workspaceGroupForDestination(destination)
    const members = group ? groups.get(group.key) : null
    if (!members || members.length < 2) return [destination]
    if (placed.has(group.key)) return []
    placed.add(group.key)
    return [{
      name: group.key,
      label: group.label,
      path: members[0].path,
      activeRoutes: [],
      shortcut: false,
      members,
    }]
  })
}

export function desktopModulesFromMenu(items = []) {
  return items.map(item => ({
    name: item.name,
    label: item.label
      .replace('Registrar Dashboard', 'Overview')
      .replace('Admin Dashboard', 'Overview')
      .replace('Student Management', 'Students')
      .replace('Document Requests', 'Documents'),
    destinations: item.children ? groupDestinations(item.children.map(destinationFromItem)) : [destinationFromItem(item)],
  }))
}

export const destinationContainsDesktopRoute = (destination, route) => {
  if (destination.members) return destination.members.some(member => destinationContainsDesktopRoute(member, route))
  // A shortcut links into another module's page and never claims that page as its own.
  if (destination.shortcut) return false
  if (destination.name === route.name || destination.activeRoutes?.includes(route.name)) return true
  const [path, query = ''] = destination.path.split('?')
  if (path !== route.path) return false
  const expectedQuery = destination.activeQuery || Object.fromEntries(new URLSearchParams(query))
  return Object.entries(expectedQuery).every(([key, value]) => String(route.query?.[key] ?? '') === String(value))
}

// Pending counts for a sidebar entry, summed over a group's pages.
export const destinationBadge = (destination, badges = {}) =>
  (destination.members || [destination]).reduce((total, member) => total + (Number(badges[member.name]) || 0), 0)

export const desktopModuleContainsRoute = (module, route) =>
  module?.destinations.some(destination => destinationContainsDesktopRoute(destination, route)) === true

export const desktopModuleForRoute = (modules, route) =>
  modules.find(module => desktopModuleContainsRoute(module, route)) || null
