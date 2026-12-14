import { ROUTE_ROLES } from '../../config/accessControl.js'

export const REGISTRAR_OPERATION_TABS = Object.freeze([
  { key: 'requirements', name: 'registrar-requirements', label: 'Requirements Tracking' },
  { key: 'visits', name: 'registrar-account-visits', label: 'Account Visits' },
  { key: 'professor-accounts', name: 'professor-management', label: 'Account Management' },
  { key: 'registrar-accounts', name: 'registrar-management', label: 'Account Management' },
  { key: 'notices', name: 'campus-notices', label: 'Campus Notices' },
  { key: 'logs', name: 'registrar-logs', label: 'Registrar Logs', platforms: ['desktop'] },
])

export const registrarOperationTabs = (role, platform) => REGISTRAR_OPERATION_TABS.filter((tab) =>
  ROUTE_ROLES[tab.name]?.includes(role)
  && (!tab.platforms || tab.platforms.includes(platform)),
)
