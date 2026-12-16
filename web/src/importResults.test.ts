import { describe, expect, it } from 'vitest'
import { createRejectsCsv, filterRows, summarizeRows } from './importResults'
import type { ImportRow } from './importApi'

const rows: ImportRow[] = [
  { line: 1, action: 'create', reason: 'ok' },
  { line: 2, action: 'update', reason: 'ok' },
  { line: 3, action: 'unchanged', reason: 'ok' },
  {
    line: 4,
    action: 'skip',
    reason: 'invalid_email',
    source: { email: 'not-an-email', first_name: 'Mina' },
  },
  {
    line: 5,
    action: 'conflict',
    reason: 'role_conflict_in_file',
    source: { email: 'a@example.test', first_name: 'She said "hello", Mina\nTanaka' },
  },
]

describe('import results', () => {
  it('counts every action and filters each action without rewriting decisions', () => {
    expect(summarizeRows(rows)).toEqual({ create: 1, update: 1, unchanged: 1, skip: 1, conflict: 1 })
    for (const action of ['create', 'update', 'unchanged', 'skip', 'conflict'] as const) {
      expect(filterRows(rows, action).every((row) => row.action === action)).toBe(true)
    }
    expect(filterRows(rows, 'all')).toBe(rows)
    expect(rows[4].reason).toBe('role_conflict_in_file')
  })

  it('exports only skip and conflict with original headers and escaped values', () => {
    expect(createRejectsCsv(rows)).toBe([
      'email,first_name,line,action,reason',
      'not-an-email,Mina,4,skip,invalid_email',
      'a@example.test,"She said ""hello"", Mina\nTanaka",5,conflict,role_conflict_in_file',
      '',
    ].join('\r\n'))
  })

  it('returns no export when there are no rejects', () => {
    expect(createRejectsCsv(rows.slice(0, 3))).toBe('')
  })
})
