// Exports can take longer than an ordinary screen request (a long PDF is built on the server).
export const EXPORT_TIMEOUT_MS = 180_000

export const EXPORT_FORMATS = [
  { value: 'pdf', label: 'PDF', hint: 'Ready to print or share' },
  { value: 'xlsx', label: 'Excel', hint: 'Sort and filter in a spreadsheet' },
  { value: 'csv', label: 'CSV', hint: 'Open in any program' },
]

export function filenameFrom(disposition = '') {
  const encoded = disposition.match(/filename\*=UTF-8''([^;]+)/i)?.[1]
  if (encoded) {
    try { return decodeURIComponent(encoded) } catch { /* fall through to the plain name */ }
  }
  return disposition.match(/filename="?([^";]+)"?/i)?.[1] || ''
}

export function saveBlob(blob, filename, doc = globalThis.document, urls = globalThis.URL) {
  const url = urls.createObjectURL(blob)
  const link = doc.createElement('a')
  link.href = url
  link.download = filename
  link.rel = 'noopener'
  doc.body.appendChild(link)
  link.click()
  link.remove()
  // Revoke later: the desktop app's save dialog still reads the file after click() returns.
  globalThis.setTimeout(() => urls.revokeObjectURL(url), 60_000)
}

// Downloads `endpoint?format=...` with the screen's current filters and saves the file.
export async function downloadHistoryExport(endpoint, format, params = {}, { client, save = saveBlob } = {}) {
  const response = await client.get(endpoint, {
    params: { ...params, format },
    responseType: 'blob',
    timeout: EXPORT_TIMEOUT_MS,
  })
  const headers = response.headers || {}
  const filename = filenameFrom(headers['content-disposition']) || `history.${format}`
  save(response.data, filename)
  return { filename, truncatedAt: Number(headers['x-export-truncated'] || 0) }
}

// Error replies to a blob request arrive as a Blob; read the server's message out of it.
export async function exportErrorMessage(error, fallback = 'The file could not be prepared. Please try again.') {
  if (error?.code === 'ECONNABORTED') return 'The export took too long. Narrow the filters and try again.'
  const data = error?.response?.data
  if (data && typeof data.text === 'function') {
    try { return JSON.parse(await data.text())?.message || fallback } catch { return fallback }
  }
  return data?.message || fallback
}
