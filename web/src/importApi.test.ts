import { afterEach, describe, expect, it, vi } from 'vitest'
import { importCsv, ImportApiError } from './importApi'

const file = new File(['email\nlearner@example.test'], 'enrolments.csv', { type: 'text/csv' })

afterEach(() => vi.restoreAllMocks())

describe('importCsv', () => {
  it('posts the selected file to the preview endpoint', async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(new Response(
      JSON.stringify({ rows: [{ line: 1, action: 'create', reason: 'ok' }] }),
      { status: 200, headers: { 'Content-Type': 'application/json' } },
    ))

    await importCsv('preview', file, fetcher)

    expect(fetcher).toHaveBeenCalledWith('/api/import/preview', expect.objectContaining({ method: 'POST' }))
    const body = fetcher.mock.calls[0][1]?.body as FormData
    expect(body.get('file')).toBe(file)
  })

  it('shows a server error message', async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(new Response(
      JSON.stringify({ error: { message: 'CSV is malformed.' } }), { status: 422 },
    ))
    await expect(importCsv('apply', file, fetcher)).rejects.toThrow('CSV is malformed.')
  })

  it('handles network failures, invalid JSON, and unexpected response shapes', async () => {
    await expect(importCsv('preview', file, vi.fn<typeof fetch>().mockRejectedValue(new Error('offline'))))
      .rejects.toBeInstanceOf(ImportApiError)

    await expect(importCsv('preview', file, vi.fn<typeof fetch>().mockResolvedValue(
      new Response('not json', { status: 200 }),
    ))).rejects.toThrow('could not be read')

    await expect(importCsv('preview', file, vi.fn<typeof fetch>().mockResolvedValue(
      new Response(JSON.stringify({ rows: [{ line: 0, action: 'unknown', reason: 2 }] }), { status: 200 }),
    ))).rejects.toThrow('did not match')
  })

  it('requires original CSV fields on rejected decisions', async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(new Response(
      JSON.stringify({ rows: [{ line: 1, action: 'skip', reason: 'invalid_email' }] }),
      { status: 200 },
    ))
    await expect(importCsv('preview', file, fetcher)).rejects.toThrow('did not match')
  })
})
