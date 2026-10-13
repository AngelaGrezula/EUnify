import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { users } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { useToast } from './Toast'

/**
 * CSV USER IMPORT — validate, preview, then confirm.
 *
 * THE PREVIEW IS A DRY RUN: it creates nothing. The administrator sees the
 * counts and the row-level reasons before any account exists, so a bad column
 * mapping is caught while it is still free to fix. Only the confirm step writes.
 *
 * The same server-side rules produce the preview and the import, so what the
 * administrator approves is what happens.
 */
const REQUIRED = ['first_name', 'last_name', 'email']
const OPTIONAL = ['employee_number', 'student_number', 'account_type', 'department_id']

export default function CsvImportPanel({ onClose }) {
  const qc = useQueryClient()
  const toast = useToast()
  const [file, setFile]       = useState(null)
  const [preview, setPreview] = useState(null)
  const [busy, setBusy]       = useState(false)
  const [error, setError]     = useState(null)

  const validate = async () => {
    if (!file) return
    setBusy(true); setError(null); setPreview(null)
    try {
      setPreview((await users.importPreview(file)).data.data)
    } catch (e) { setError(errorMessage(e)) }
    finally { setBusy(false) }
  }

  const commit = async () => {
    setBusy(true); setError(null)
    try {
      const res = await users.importCommit(file)
      const { created_count, skipped_count } = res.data.data
      qc.invalidateQueries({ queryKey: ['users'] })
      toast.success(`${created_count} account(s) created, ${skipped_count} skipped.`)
      setPreview(null); setFile(null); onClose?.()
    } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <div className="eu-card p-4 mb-6">
      <div className="flex items-start justify-between">
        <div>
          <div className="text-sm font-semibold">Import users from CSV</div>
          <p className="text-[11px] text-gray-500 mt-1">
            Required columns: <b>{REQUIRED.join(', ')}</b>.
            Optional: {OPTIONAL.join(', ')}. Imported accounts receive the Participant role.
          </p>
        </div>
        {onClose && (
          <button className="text-xs text-gray-400 hover:text-gray-700" onClick={onClose}>Close</button>
        )}
      </div>

      {error && <div className="mt-3 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      <div className="flex flex-wrap items-center gap-3 mt-4">
        <input type="file" accept=".csv,text/csv" className="text-sm"
               onChange={(e) => { setFile(e.target.files?.[0] ?? null); setPreview(null) }} />
        <button className="eu-btn-ghost text-xs" onClick={validate} disabled={!file || busy}>
          {busy && !preview ? 'Validating…' : 'Validate file'}
        </button>
      </div>

      {preview && (
        <div className="mt-4">
          <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
            <Stat label="Total rows" value={preview.total_rows} />
            <Stat label="Valid"      value={preview.valid_count}     tone="text-green-700" />
            <Stat label="Invalid"    value={preview.invalid_count}   tone="text-red-700" />
            <Stat label="Duplicates" value={preview.duplicate_count} tone="text-amber-700" />
          </div>

          <RowList title="Invalid rows — these will not be imported" rows={preview.invalid} tone="red" />
          <RowList title="Duplicates — already exist, will be skipped" rows={preview.duplicates} tone="amber" />

          <div className="flex items-center gap-3 mt-4">
            <button className="eu-btn-primary" onClick={commit}
                    disabled={busy || preview.valid_count === 0}>
              {busy ? 'Importing…' : `Import ${preview.valid_count} valid row(s)`}
            </button>
            {preview.valid_count === 0 && (
              <span className="text-xs text-gray-500">There is nothing valid to import.</span>
            )}
          </div>
        </div>
      )}
    </div>
  )
}

function Stat({ label, value, tone = 'text-gray-800' }) {
  return (
    <div className="rounded-lg border bg-white p-3">
      <div className={`text-xl font-semibold ${tone}`}>{value}</div>
      <div className="text-[11px] text-gray-500">{label}</div>
    </div>
  )
}

function RowList({ title, rows, tone }) {
  if (!rows?.length) return null
  const colour = tone === 'red' ? 'bg-red-50 border-red-200' : 'bg-amber-50 border-amber-200'

  return (
    <div className={`rounded-lg border ${colour} p-3 mb-3`}>
      <div className="text-xs font-semibold mb-2">{title}</div>
      <div className="max-h-48 overflow-y-auto">
        {rows.map((r) => (
          <div key={`${r.row}-${r.email}`} className="text-[11px] py-0.5">
            <span className="font-mono text-gray-500">Row {r.row}</span>
            {r.email && <span className="ml-2">{r.email}</span>}
            <span className="ml-2 text-gray-700">— {r.reason}</span>
          </div>
        ))}
      </div>
    </div>
  )
}
