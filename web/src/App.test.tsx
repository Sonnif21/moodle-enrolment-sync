// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import App from './App'

function response(rows: unknown[], status = 200): Response {
  const payload = status >= 400
    ? { error: { message: 'CSV import failed.' } }
    : { rows }
  return new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } })
}

const previewRows = [
  { line: 1, action: 'create', reason: 'ok' },
  { line: 2, action: 'skip', reason: 'invalid_email', source: { email: 'bad', first_name: 'First' } },
  { line: 3, action: 'conflict', reason: 'role_conflict_in_file', source: { email: 'dup', first_name: 'Second' } },
]

function selectFile(): File {
  const file = new File(['email,first_name\na@example.test,Name'], 'enrolments.csv', { type: 'text/csv' })
  fireEvent.change(screen.getByLabelText('CSV file', { selector: 'input[type="file"]' }), { target: { files: [file] } })
  return file
}

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('import screen', () => {
  it('requires a selected file, then previews and renders server decisions and summary', async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(response(previewRows))
    vi.stubGlobal('fetch', fetcher)
    render(<App />)

    expect((screen.getByRole('button', { name: 'Preview import' }) as HTMLButtonElement).disabled).toBe(true)
    expect((screen.getByRole('button', { name: 'Apply import' }) as HTMLButtonElement).disabled).toBe(true)
    const file = selectFile()
    expect(screen.getByText('enrolments.csv')).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'Preview import' }))
    await waitFor(() => expect(fetcher).toHaveBeenCalledTimes(1))
    expect(fetcher).toHaveBeenCalledWith('/api/import/preview', expect.objectContaining({ method: 'POST' }))
    const previewBody = fetcher.mock.calls[0][1]?.body
    expect(previewBody).toBeInstanceOf(FormData)
    expect((previewBody as FormData).get('file')).toBe(file)
    expect(await screen.findByText('role_conflict_in_file')).toBeTruthy()
    expect(screen.getByText('3', { selector: '.summary-count' })).toBeTruthy()
    expect(screen.getByText('1', { selector: '.count-skip' })).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: /Skip/ }))
    expect(screen.queryByText('role_conflict_in_file')).toBeNull()
    expect(screen.getByText('invalid_email')).toBeTruthy()
  })

  it('clears the selected file and disables Preview and Apply', () => {
    render(<App />)
    selectFile()
    fireEvent.click(screen.getByRole('button', { name: 'Remove' }))

    const fileInput = screen.getByLabelText('CSV file', { selector: 'input[type="file"]' }) as HTMLInputElement
    expect(fileInput.value).toBe('')
    expect((screen.getByRole('button', { name: 'Preview import' }) as HTMLButtonElement).disabled).toBe(true)
    expect((screen.getByRole('button', { name: 'Apply import' }) as HTMLButtonElement).disabled).toBe(true)
  })

  it('applies the previewed file and displays the actual apply result', async () => {
    const fetcher = vi.fn<typeof fetch>()
      .mockResolvedValueOnce(response(previewRows))
      .mockResolvedValueOnce(response([{ line: 1, action: 'update', reason: 'ok' }]))
    vi.stubGlobal('fetch', fetcher)
    render(<App />)
    const file = selectFile()

    fireEvent.click(screen.getByRole('button', { name: 'Preview import' }))
    await screen.findByText('role_conflict_in_file')
    fireEvent.click(screen.getByRole('button', { name: 'Apply import' }))
    expect((await screen.findByRole('status')).textContent).toMatch(/Import completed/)
    expect(fetcher).toHaveBeenCalledTimes(2)
    expect(fetcher.mock.calls[1][0]).toBe('/api/import/apply')
    const applyBody = fetcher.mock.calls[1][1]?.body
    expect(applyBody).toBeInstanceOf(FormData)
    expect((applyBody as FormData).get('file')).toBe(file)
    expect(screen.getByText('update')).toBeTruthy()
    expect(screen.queryByText('role_conflict_in_file')).toBeNull()
  })

  it('invalidates the Preview when the selected file changes', async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(response(previewRows))
    vi.stubGlobal('fetch', fetcher)
    render(<App />)
    selectFile()
    fireEvent.click(screen.getByRole('button', { name: 'Preview import' }))
    await screen.findByText('role_conflict_in_file')
    expect((screen.getByRole('button', { name: 'Apply import' }) as HTMLButtonElement).disabled).toBe(false)

    fireEvent.change(screen.getByLabelText('CSV file', { selector: 'input[type="file"]' }), {
      target: { files: [new File(['other'], 'other.csv', { type: 'text/csv' })] },
    })
    expect((screen.getByRole('button', { name: 'Apply import' }) as HTMLButtonElement).disabled).toBe(true)
    expect(screen.queryByText('role_conflict_in_file')).toBeNull()
  })

  it('does not show success after Apply fails and keeps the previous preview', async () => {
    const fetcher = vi.fn<typeof fetch>()
      .mockResolvedValueOnce(response(previewRows))
      .mockResolvedValueOnce(response([], 500))
    vi.stubGlobal('fetch', fetcher)
    render(<App />)
    selectFile()
    fireEvent.click(screen.getByRole('button', { name: 'Preview import' }))
    await screen.findByText('role_conflict_in_file')
    fireEvent.click(screen.getByRole('button', { name: 'Apply import' }))

    expect((await screen.findByRole('alert')).textContent).toContain('CSV import failed.')
    expect(screen.queryByText(/Import completed/)).toBeNull()
    expect(screen.getByText('role_conflict_in_file')).toBeTruthy()
  })

  it('disables repeated Preview clicks while the request is running', async () => {
    let finish!: (result: Response) => void
    const fetcher = vi.fn<typeof fetch>().mockImplementation(() => new Promise((resolve) => { finish = resolve }))
    vi.stubGlobal('fetch', fetcher)
    render(<App />)
    selectFile()
    const previewButton = screen.getByRole('button', { name: 'Preview import' })
    fireEvent.click(previewButton)
    expect((await screen.findByRole('button', { name: /Previewing/ }) as HTMLButtonElement).disabled).toBe(true)
    fireEvent.click(screen.getByRole('button', { name: /Previewing/ }))
    expect(fetcher).toHaveBeenCalledTimes(1)
    finish(response(previewRows))
    await screen.findByText('role_conflict_in_file')
  })

  it('enables rejects download only when Skip or Conflict rows exist', async () => {
    const createOnly = [{ line: 1, action: 'create', reason: 'ok' }]
    const fetcher = vi.fn<typeof fetch>()
      .mockResolvedValueOnce(response(createOnly))
      .mockResolvedValueOnce(response(previewRows))
    vi.stubGlobal('fetch', fetcher)
    render(<App />)
    selectFile()

    const download = screen.getByRole('button', { name: /Download rejects/ })
    expect((download as HTMLButtonElement).disabled).toBe(true)
    fireEvent.click(screen.getByRole('button', { name: 'Preview import' }))
    await screen.findByText('create')
    expect((download as HTMLButtonElement).disabled).toBe(true)

    fireEvent.change(screen.getByLabelText('CSV file', { selector: 'input[type="file"]' }), {
      target: { files: [new File(['different'], 'second.csv', { type: 'text/csv' })] },
    })
    fireEvent.click(screen.getByRole('button', { name: 'Preview import' }))
    await screen.findByText('role_conflict_in_file')
    expect((download as HTMLButtonElement).disabled).toBe(false)
  })

  it('streams the original reject rows to a CSV file', async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(response(previewRows))
    vi.stubGlobal('fetch', fetcher)
    const write = vi.fn(async (_part: string) => undefined)
    const close = vi.fn(async () => undefined)
    const filePicker = vi.fn(async () => ({ createWritable: async () => ({ write, close }) }))
    vi.stubGlobal('showSaveFilePicker', filePicker)
    render(<App />)
    selectFile()
    fireEvent.click(screen.getByRole('button', { name: 'Preview import' }))
    await screen.findByText('role_conflict_in_file')
    fireEvent.click(screen.getByRole('button', { name: /Download rejects/ }))

    await waitFor(() => expect(close).toHaveBeenCalledOnce())
    expect(filePicker).toHaveBeenCalledWith(expect.objectContaining({ suggestedName: 'rejects.csv' }))
    expect(write).toHaveBeenCalledTimes(3)
    expect(write.mock.calls[0][0]).toBe('email,first_name,line,action,reason\r\n')
    expect(write.mock.calls[1][0]).toContain('invalid_email')
    expect(write.mock.calls[2][0]).toContain('role_conflict_in_file')
  })
})
