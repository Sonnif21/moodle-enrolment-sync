import type { ImportAction, ImportRow } from './importApi'

export const ACTIONS: ImportAction[] = ['create', 'update', 'unchanged', 'skip', 'conflict']
export type ActionFilter = 'all' | ImportAction
export type Summary = Record<ImportAction, number>

export function summarizeRows(rows: ImportRow[]): Summary {
  const summary: Summary = {
    create: 0,
    update: 0,
    unchanged: 0,
    skip: 0,
    conflict: 0,
  }
  for (const row of rows) summary[row.action] += 1
  return summary
}

export function filterRows(rows: ImportRow[], filter: ActionFilter): ImportRow[] {
  return filter === 'all' ? rows : rows.filter((row) => row.action === filter)
}

export function createRejectsCsv(rows: ImportRow[]): string {
  return [...createRejectsCsvParts(rows)].join('')
}

export function* createRejectsCsvParts(rows: ImportRow[]): Generator<string> {
  const firstReject = rows.find((row) => row.action === 'skip' || row.action === 'conflict')
  if (!firstReject) return

  const sourceHeaders = Object.keys(firstReject.source ?? {})
  yield [...sourceHeaders, 'line', 'action', 'reason'].map(escapeCsvField).join(',') + '\r\n'

  for (const row of rows) {
    if (row.action !== 'skip' && row.action !== 'conflict') continue
    const record = [
      ...sourceHeaders.map((header) => row.source?.[header] ?? ''),
      String(row.line),
      row.action,
      row.reason,
    ]
    yield record.map(escapeCsvField).join(',') + '\r\n'
  }
}

function escapeCsvField(value: string): string {
  return /[",\r\n]/.test(value) ? `"${value.replaceAll('"', '""')}"` : value
}

export function formatFileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}
