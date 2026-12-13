import { apiClient } from '../../services/apiClient'

export async function getRegistrarActivityLogs(params = {}) {
  const response = await apiClient.get('/registrar/activity-logs', { params })
  return response.data.data
}
