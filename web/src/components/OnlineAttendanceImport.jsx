import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { attendance } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { useToast } from './Toast'

/**
 * ONLINE ATTENDANCE REPORT.
 *
 * For Online and Hybrid events the meeting platform already recorded who
 * attended, so participants are not asked to check in a second time. The
 * organizer exports the platform's CSV and uploads it here; EUnify matches
 * attendees to participants BY EMAIL and writes ordinary attendance records.
 *
 * Validate first, apply second. The preview parses and matches without writing
 * anything, so the organizer sees the reconciliation before committing.
 */
export default function OnlineAttendanceImport({ eventId, readOnly = false }) {
  const qc = useQueryClient()
  const toast = useToast()
  const [file, setFile]       = useState(null)
  const [preview, setPreview] = useState(null)
  const [busy, setBusy]       = useState(false)
  const [error, setError]     = useState(null)

  const run = async (dryRun) => {
    if (!file) return
    setBusy(true); setError(null)
    try {
      const res = await attendance.importOnline(eventId, file, dryRun)
      setPreview(res.data.data)
      if (!dryRun) {
        qc.invalidateQueries({ queryKey: ['sessions', eventId] })
        toast.success(`${res.data.data.matched_attendees} attendee(s) reconciled.`)
      }
    } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <div className="eu-card p-4 mb-5">
      <div className="text-sm font-medium mb-1">Online Attendance</div>
      <p className="text-[11px] text-gray-500 mb-3">
        Upload the attendance report exported from your online meeting platform (Zoom).
        Participants should join using the same email address associated with their EUnify
        account or guest profile — that email is how attendees are matched.
      </p>

      {error && <div className="mb-3 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      <div className="flex flex-wrap items-center gap-3">
        <input type="file" accept=".csv,text/csv" className="text-sm" disabled={readOnly || busy}
               onChange={(e) => { setFile(e.target.files?.[0] ?? null); setPreview(null) }} />
        <button className="eu-btn-ghost text-xs" disabled={!file || busy || readOnly}
                onClick={() => run(true)}>
          {busy && !preview ? 'Validating…' : 'Validate'}
        </button>
        <button className="eu-btn-primary text-xs" disabled={!file || busy || readOnly}
                onClick={() => run(false)}>
          Validate &amp; Apply Attendance
        </button>
      </div>

      {preview && (
        <div className="mt-4">
          {preview.dry_run && (
            <p className="text-[11px] text-amber-700 mb-2">
              Preview only — no attendance has been recorded yet.
            </p>
          )}

          <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
            <Stat label="Registered participants" value={preview.registered_participants} />
            <Stat label="Matched attendees"       value={preview.matched_attendees} tone="text-green-700" />
            <Stat label="Unmatched in report"     value={preview.unmatched_attendees} tone="text-amber-700" />
            <Stat label="Registered, not found"   value={preview.registered_not_found} tone="text-gray-700" />
          </div>

          {!preview.dry_run && (
            <p className="text-[11px] text-gray-500 mb-3">
              {preview.attendance_created} record(s) created, {preview.attendance_updated} updated.
              Re-uploading the same report updates these records rather than duplicating them.
            </p>
          )}

          {preview.unmatched?.length > 0 && (
            <div className="rounded-lg border border-amber-200 bg-amber-50 p-3">
              <div className="text-xs font-semibold mb-1">
                Unmatched online attendees — review required
              </div>
              <p className="text-[11px] text-amber-900 mb-2">
                These addresses did not match any EUnify participant for this event. No account,
                guest profile or attendance record was created for them.
              </p>
              <div className="max-h-48 overflow-y-auto">
                {preview.unmatched.map((u) => (
                  <div key={u.email} className="text-[11px] py-0.5">
                    <span className="font-mono">{u.email}</span>
                    {u.name && <span className="ml-2 text-gray-600">{u.name}</span>}
                  </div>
                ))}
              </div>
            </div>
          )}

          {preview.registered_not_found > 0 && (
            <p className="text-[11px] text-gray-500 mt-2">
              {preview.registered_not_found} registered participant(s) do not appear in the report.
              They receive no attendance — registering is not attending.
            </p>
          )}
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
