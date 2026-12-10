import { reactive } from 'vue'

// Counts a page can show beside its own workspace tabs, keyed by group then tab:
// workspaceTabCounts['student-records'] = { requirements: 12 }.
export const workspaceTabCounts = reactive({})

export function setWorkspaceTabCounts(groupKey, counts) {
  workspaceTabCounts[groupKey] = { ...counts }
}
