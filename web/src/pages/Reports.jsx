import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { reports } from '../api/endpoints'
import { errorMessage } from '../api/client'

/**
 * EVENT REPORTS - an operational listing, not analytics.
 *
 * A table of events in a date range with the counts that were actually
 * recorded. No charts, no trends, no predictions.
 *
 * REGISTERED and ACTUAL ATTENDEES ARE SEPARATE COLUMNS AND ARE NEVER MERGED.
 * They answer different questions - how many signed up, and how many turned up
 * - and collapsing them into one "participants" figure would destroy the only
 * interesting comparison in the report.
 */

const pad = (n) => String(n).padStart(2, '0')
const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`

const STATUSES = ['Draft', 'Published', 'Ongoing', 'On-Hold', 'Completed', 'Cancelled', 'Archived']

export default function Reports() {
  const today = new Date()
  const [from, setFrom]       = useState(iso(new Date(today.getFullYear(), today.getMonth(), 1)))
  const [to, setTo]           = useState(iso(new Date(today.getFullYear(), today.getMonth() + 1, 0)))
  const [status, setStatus]   = useState('')
  const [applied, setApplied] = useState({ from: null, to: null, status: '' })

  const { data: rows = [], isFetching, error } = useQuery({
    queryKey: ['event-report', applied],
    queryFn: async () => (await reports.events({
      from: applied.from, to: applied.to,
      ...(applied.status ? { status: applied.status } : {}),
    })).data.data,
    enabled: !!applied.from && !!applied.to,
  })

  return (
    <div className="p-6">
      <h1 className="text-xl font-semibold text-maroon mb-1">Event Reports</h1>
      <p className="text-sm text-gray-500 mb-5">
        Events within a date range, with the registration and attendance recorded for each.
      </p>

      <div className="eu-card p-4 mb-5">
        <div className="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
          <div><label className="eu-label">Start date</label>
            <input type="date" className="eu-input" value={from}
                   onChange={(e) => setFrom(e.target.value)} /></div>

          <div><label className="eu-label">End date</label>
            <input type="date" className="eu-input" value={to}
                   onChange={(e) => setTo(e.target.value)} /></div>

          <div><label className="eu-label">Status (optional)</label>
            <select className="eu-input" value={status} onChange={(e) => setStatus(e.target.value)}>
              <option value="">All statuses</option>
              {STATUSES.map((s) => <option key={s} value={s}>{s}</option>)}
            </select></div>

          <button className="eu-btn-primary"
                  onClick={() => setApplied({ from, to, status })}
                  disabled={!from || !to || to < from}>
            {isFetching ? 'Loading…' : 'Generate report'}
          </button>
        </div>

        {to < from && (
          <p className="text-xs text-red-600 mt-2">The end date cannot be before the start date.</p>
        )}
      </div>

      {error && (
        <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{errorMessage(error)}</div>
      )}

      {!applied.from && (
        <p className="text-sm text-gray-400">Choose a date range and generate the report.</p>
      )}

      {applied.from && !isFetching && rows.length === 0 && (
        <p className="text-sm text-gray-400">No events fall within that range.</p>
      )}

      {rows.length > 0 && (
        <div className="eu-card overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
              <tr>
                <th className="px-4 py-3">Event</th>
                <th className="px-4 py-3">Date</th>
                <th className="px-4 py-3 text-right">Registered</th>
                <th className="px-4 py-3 text-right">Actual Attendees</th>
                <th className="px-4 py-3">Status</th>
                <th className="px-4 py-3">Average Rating</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.event_id} className="border-t">
                  <td className="px-4 py-3">
                    <div className="font-medium">{r.title}</div>
                    {r.category && <div className="text-[11px] text-gray-500">{r.category}</div>}
                  </td>
                  {/* A multi-day event shows its span, not just its first day. */}
                  <td className="px-4 py-3 whitespace-nowrap">
                    {r.date_label}
                    {r.is_multi_day && <span className="ml-1 text-[10px] text-gray-400">multi-day</span>}
                  </td>
                  <td className="px-4 py-3 text-right tabular-nums">{r.registered_participants}</td>
                  <td className="px-4 py-3 text-right tabular-nums">{r.actual_attendees}</td>
                  <td className="px-4 py-3">{r.event_status}</td>
                  {/* The denominator always travels with the average. */}
                  <td className="px-4 py-3 whitespace-nowrap">
                    {r.rating
                      ? (<>{r.rating.label}
                          <span className="text-[11px] text-gray-400 ml-1">
                            ({r.rating.response_count} responses)
                          </span>
                          {/* Never show a converted figure without saying so. */}
                          {r.rating.normalised && (
                            <div className="text-[10px] text-amber-700"
                                 title={`Mixed scales: ${(r.rating.scales_present || []).join(", ")}`}>
                              normalised from mixed scales
                            </div>
                          )}</>)
                      : <span className="text-gray-400">—</span>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>

          <p className="text-[11px] text-gray-500 px-4 py-3 border-t">
            Registered counts active registrations. Actual attendees counts distinct participants with an
            attendance record of Present or Late. Ratings from questions using different scales are
            normalised before averaging and reported out of 5.
          </p>
        </div>
      )}
    </div>
  )
}
