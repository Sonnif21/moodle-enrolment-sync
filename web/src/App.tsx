import { useMemo, useRef, useState, type ChangeEvent } from 'react'
import { ImportApiError, importCsv, type ImportRow } from './importApi'
import { ACTIONS, createRejectsCsvParts, filterRows, formatFileSize, summarizeRows, type ActionFilter } from './importResults'
import './styles.css'

const PAGE_SIZE = 100

type RejectsFileHandle = {
  createWritable: () => Promise<{
    write: (content: string) => Promise<void>
    close: () => Promise<void>
  }>
}

type FilePickerWindow = Window & {
  showSaveFilePicker?: (options: {
    suggestedName: string
    types: { description: string; accept: Record<string, string[]> }[]
  }) => Promise<RejectsFileHandle>
}

const actionLabels: Record<ActionFilter, string> = {
  all: 'All',
  create: 'Create',
  update: 'Update',
  unchanged: 'Unchanged',
  skip: 'Skip',
  conflict: 'Conflict',
}

export default function App() {
  const [file, setFile] = useState<File | null>(null)
  const [previewedFile, setPreviewedFile] = useState<File | null>(null)
  const [rows, setRows] = useState<ImportRow[]>([])
  const [filter, setFilter] = useState<ActionFilter>('all')
  const [page, setPage] = useState(0)
  const [operation, setOperation] = useState<'preview' | 'apply' | null>(null)
  const [resultKind, setResultKind] = useState<'preview' | 'applied' | null>(null)
  const [error, setError] = useState<string | null>(null)
  const fileInput = useRef<HTMLInputElement>(null)

  const summary = useMemo(() => summarizeRows(rows), [rows])
  const visibleRows = useMemo(() => filterRows(rows, filter), [rows, filter])
  const pageCount = Math.max(1, Math.ceil(visibleRows.length / PAGE_SIZE))
  const pageRows = visibleRows.slice(page * PAGE_SIZE, (page + 1) * PAGE_SIZE)
  const rejectsCount = summary.skip + summary.conflict
  const isBusy = operation !== null
  const canApply = file !== null && file === previewedFile && resultKind === 'preview' && !isBusy

  function chooseFile(event: ChangeEvent<HTMLInputElement>) {
    const selected = event.currentTarget.files?.[0] ?? null
    setFile(selected)
    setPreviewedFile(null)
    setRows([])
    setResultKind(null)
    setError(null)
    setFilter('all')
    setPage(0)
  }

  function clearFile() {
    setFile(null)
    setPreviewedFile(null)
    setRows([])
    setResultKind(null)
    setError(null)
    setFilter('all')
    setPage(0)
    if (fileInput.current) fileInput.current.value = ''
  }

  async function preview() {
    if (!file || isBusy) return
    setOperation('preview')
    setError(null)
    setRows([])
    setPreviewedFile(null)
    setResultKind(null)
    setPage(0)
    try {
      const response = await importCsv('preview', file)
      setRows(response.rows)
      setPreviewedFile(file)
      setResultKind('preview')
    } catch (reason) {
      setError(reason instanceof ImportApiError ? reason.message : 'Preview failed. Please try again.')
    } finally {
      setOperation(null)
    }
  }

  async function apply() {
    if (!canApply || !file) return
    setOperation('apply')
    setError(null)
    setResultKind(null)
    try {
      const response = await importCsv('apply', file)
      setRows(response.rows)
      setResultKind('applied')
      setFilter('all')
      setPage(0)
    } catch (reason) {
      setError(reason instanceof ImportApiError ? reason.message : 'Apply failed. Please try again.')
    } finally {
      setOperation(null)
    }
  }

  async function downloadRejects() {
    if (rejectsCount === 0) return
    const saveFilePicker = (window as FilePickerWindow).showSaveFilePicker
    if (saveFilePicker) {
      try {
        const handle = await saveFilePicker.call(window, {
          suggestedName: 'rejects.csv',
          types: [{ description: 'CSV file', accept: { 'text/csv': ['.csv'] } }],
        })
        const writable = await handle.createWritable()
        for (const part of createRejectsCsvParts(rows)) await writable.write(part)
        await writable.close()
      } catch (reason) {
        if (reason instanceof DOMException && reason.name === 'AbortError') return
        setError('Could not create rejects.csv. Please try again.')
      }
      return
    }

    const parts = [...createRejectsCsvParts(rows)]
    if (parts.length === 0) return
    const url = URL.createObjectURL(new Blob(parts, { type: 'text/csv;charset=utf-8' }))
    const link = document.createElement('a')
    link.href = url
    link.download = 'rejects.csv'
    link.click()
    window.setTimeout(() => URL.revokeObjectURL(url), 0)
  }

  return (
    <div className="app-shell">
      <header className="topbar">
        <a className="brand" href="#main" aria-label="Moodle Enrolment Sync">
          <span className="brand-mark" aria-hidden="true">m</span>
          <span>Moodle <span className="brand-light">Enrolment Sync</span></span>
        </a>
        <span className="topbar-note">CSV import</span>
      </header>

      <main id="main" className="main-content">
        <section className="page-intro" aria-labelledby="page-title">
          <p className="eyebrow">ENROLMENT OPERATIONS</p>
          <h1 id="page-title">Import enrolments</h1>
          <p className="intro-copy">Review every change before saving it to Moodle.</p>
        </section>

        <section className="import-panel" aria-labelledby="upload-heading">
          <div className="file-choice">
            <h2 id="upload-heading">Choose a CSV file</h2>
            <p className="field-help">Select an enrolment export to begin.</p>
            <label className="file-picker-label" htmlFor="csv-file">CSV file</label>
            <input
              ref={fileInput}
              id="csv-file"
              className="file-input"
              type="file"
              accept=".csv,text/csv"
              onChange={chooseFile}
              disabled={isBusy}
              aria-describedby="file-guidance"
            />
            <p id="file-guidance" className="field-help small-help">CSV files up to 128 MiB.</p>
            {file ? (
              <div id="selected-file" className="selected-file" aria-live="polite">
                <span className="file-dot" aria-hidden="true" />
                <span className="file-name" title={file.name}>{file.name}</span>
                <span className="file-size">{formatFileSize(file.size)}</span>
                <button className="text-button" type="button" onClick={clearFile} disabled={isBusy}>
                  Remove
                </button>
              </div>
            ) : null}
          </div>

          <div className="import-actions">
            <button className="button button-primary" type="button" onClick={preview} disabled={!file || isBusy}>
              {operation === 'preview' ? <><span className="spinner" aria-hidden="true" /> Previewing…</> : 'Preview import'}
            </button>
            <button className="button button-apply" type="button" onClick={apply} disabled={!canApply}>
              {operation === 'apply' ? <><span className="spinner" aria-hidden="true" /> Applying…</> : 'Apply import'}
            </button>
            <p className="action-hint">Apply is available after a successful preview.</p>
          </div>
        </section>

        {error && <div className="notice notice-error" role="alert">{error}</div>}
        {resultKind === 'applied' && (
          <div className="notice notice-success" role="status">
            Import completed. These are the results confirmed by the server.
          </div>
        )}

        <section className="results" aria-labelledby="results-heading" aria-busy={isBusy}>
          <div className="results-heading-row">
            <div>
              <p className="eyebrow">{resultKind === 'applied' ? 'SAVED RESULTS' : 'REVIEW'}</p>
              <h2 id="results-heading">Import results</h2>
            </div>
            <button className="button button-secondary" type="button" onClick={downloadRejects} disabled={rejectsCount === 0 || isBusy}>
              Download rejects.csv{rejectsCount > 0 ? ` · ${rejectsCount}` : ''}
            </button>
          </div>

          {rows.length > 0 && (
            <>
              <div className="summary" aria-label="Import summary">
                <button type="button" className={`summary-item ${filter === 'all' ? 'is-selected' : ''}`} onClick={() => { setFilter('all'); setPage(0) }}>
                  <span className="summary-count">{rows.length.toLocaleString()}</span><span className="summary-label">All rows</span>
                </button>
                {ACTIONS.map((action) => (
                  <button key={action} type="button" className={`summary-item ${filter === action ? 'is-selected' : ''}`} onClick={() => { setFilter(action); setPage(0) }}>
                    <span className={`summary-count count-${action}`}>{summary[action].toLocaleString()}</span>
                    <span className="summary-label">{actionLabels[action]}</span>
                  </button>
                ))}
              </div>

              <div className="table-toolbar">
                <span>{filter === 'all' ? 'All decisions' : `${actionLabels[filter]} decisions`}</span>
                <span>{visibleRows.length.toLocaleString()} rows</span>
              </div>
              {pageRows.length > 0 ? (
                <div className="table-wrap">
                  <table>
                    <thead><tr><th scope="col">Line</th><th scope="col">Action</th><th scope="col">Reason</th></tr></thead>
                    <tbody>
                      {pageRows.map((row) => (
                        <tr key={`${row.line}-${row.action}-${row.reason}`}>
                          <td className="line-number">{row.line.toLocaleString()}</td>
                          <td><span className={`action-label action-${row.action}`}>{row.action}</span></td>
                          <td className="reason-cell">{row.reason}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <div className="empty-filter">No {actionLabels[filter].toLowerCase()} decisions in this import.</div>
              )}
              {visibleRows.length > PAGE_SIZE && (
                <nav className="pagination" aria-label="Results pages">
                  <button className="button button-secondary" type="button" onClick={() => setPage((value) => value - 1)} disabled={page === 0}>Previous</button>
                  <span>Page {page + 1} of {pageCount}</span>
                  <button className="button button-secondary" type="button" onClick={() => setPage((value) => value + 1)} disabled={page + 1 >= pageCount}>Next</button>
                </nav>
              )}
            </>
          )}

          {rows.length === 0 && !isBusy && (
            <div className="empty-results">
              <p className="empty-title">{resultKind === 'preview' ? 'No data rows found' : 'Preview to see row decisions'}</p>
              <p>{resultKind === 'preview' ? 'The selected CSV contains a header but no enrolment rows.' : 'Choose a CSV file, then run Preview. Nothing is saved during this step.'}</p>
            </div>
          )}
          {isBusy && rows.length === 0 && (
            <div className="empty-results" role="status">{operation === 'preview' ? 'Reading and checking CSV rows…' : 'Applying changes…'}</div>
          )}
        </section>
      </main>
      <footer className="page-footer">Enrolment decisions are recalculated by the server when you apply.</footer>
    </div>
  )
}
