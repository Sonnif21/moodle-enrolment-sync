export const SYNC_CLIENT_REV = '6279b67c'

export type ImportAction = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict'

export interface ImportRow {
  line: number
  action: ImportAction
  reason: string
  source?: Record<string, string>
}

export interface ImportResponse {
  rows: ImportRow[]
}

const actions = new Set<ImportAction>([
  'create',
  'update',
  'unchanged',
  'skip',
  'conflict',
])

export class ImportApiError extends Error {}

export async function importCsv(
  operation: 'preview' | 'apply',
  file: File,
  fetcher: typeof fetch = fetch,
): Promise<ImportResponse> {
  const body = new FormData()
  body.append('file', file)

  let response: Response
  try {
    response = await fetcher(`/api/import/${operation}`, {
      method: 'POST',
      body,
    })
  } catch {
    throw new ImportApiError('Could not reach the server. Check your connection and try again.')
  }

  let payload: unknown
  try {
    payload = await response.json()
  } catch {
    throw new ImportApiError('The server returned a response that could not be read.')
  }

  if (!response.ok) {
    const message =
      typeof payload === 'object' && payload !== null && 'error' in payload &&
      typeof payload.error === 'object' && payload.error !== null &&
      'message' in payload.error && typeof payload.error.message === 'string'
        ? payload.error.message
        : `The request failed (HTTP ${response.status}).`
    throw new ImportApiError(message)
  }

  if (!isImportResponse(payload)) {
    throw new ImportApiError('The server response did not match the import result format.')
  }

  return payload
}

function isImportResponse(value: unknown): value is ImportResponse {
  if (typeof value !== 'object' || value === null || !('rows' in value)) return false
  if (!Array.isArray(value.rows)) return false

  return value.rows.every((row: unknown) => {
    if (typeof row !== 'object' || row === null) return false
    if (!('line' in row) || typeof row.line !== 'number' || !Number.isInteger(row.line) || row.line < 1) return false
    if (!('action' in row) || !actions.has(row.action as ImportAction)) return false
    if (!('reason' in row) || typeof row.reason !== 'string') return false
    if (row.action === 'skip' || row.action === 'conflict') {
      if (!('source' in row) || !isSource(row.source)) return false
    }
    return true
  })
}

function isSource(value: unknown): value is Record<string, string> {
  return typeof value === 'object' && value !== null && !Array.isArray(value) &&
    Object.values(value).every((field) => typeof field === 'string')
}
