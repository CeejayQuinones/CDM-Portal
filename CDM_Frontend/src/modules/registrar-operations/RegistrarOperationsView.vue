<script setup>
import { computed, defineAsyncComponent } from 'vue'
import { useRoute } from 'vue-router'
import WorkspaceTabs from '../../components/desktop/WorkspaceTabs.vue'
import { clientPlatform } from '../../config/clientPlatform'
import { useAuthStore } from '../../stores/authStore'
import { registrarOperationTabs } from './registrarOperationsTabs'

const route = useRoute()
const auth = useAuthStore()
const RequirementsView = defineAsyncComponent(() => import('./RegistrarRequirementsView.vue'))
const AccountVisitsView = defineAsyncComponent(() => import('./RegistrarAccountVisitsView.vue'))
const AccountManagementView = defineAsyncComponent(() => import('../account-management/AccountProvisioningView.vue'))
const CampusNoticesView = defineAsyncComponent(() => import('../campus-notices/CampusNoticesView.vue'))
const RegistrarLogsView = defineAsyncComponent(() => import('../registrar-dashboard/RegistrarActivityLogsView.vue'))

const views = {
  'registrar-requirements': RequirementsView,
  'registrar-account-visits': AccountVisitsView,
  'professor-management': AccountManagementView,
  'registrar-management': AccountManagementView,
  'campus-notices': CampusNoticesView,
  'registrar-logs': RegistrarLogsView,
}

const tabs = computed(() => registrarOperationTabs(auth.currentRole, clientPlatform).map((tab) => ({
  key: tab.key,
  label: tab.label,
  to: { name: tab.name },
})))
const activeTab = computed(() => registrarOperationTabs(auth.currentRole, clientPlatform).find((tab) => tab.name === route.name)?.key || '')
const activeView = computed(() => views[route.name])
</script>

<template>
  <div class="registrar-workspace">
    <WorkspaceTabs v-if="clientPlatform !== 'desktop'" :tabs="tabs" :active="activeTab" label="Registrar Operations pages" />
    <component :is="activeView" :key="String(route.name)" />
  </div>
</template>

<style scoped>
.registrar-workspace{display:grid;gap:16px;min-width:0}
</style>
