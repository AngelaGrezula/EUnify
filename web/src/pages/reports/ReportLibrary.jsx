import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import { FileText, Download, Search } from 'lucide-react'
import { eventReports } from '../../api/endpoints'
import { errorMessage } from '../../api/client'
import { REPORT_STATUS_STYLE, reportStatusLabel } from './reportLabels'

/**
 * GENERATED REPORTS — the library, and only the library.
 *
 * This answers one question: WHICH EVENT REPORTS ALREADY EXIST, and let me open
 * or download one. It is deliberately not a workspace: analytics, the Google
 * Gemini draft, the narrative editor and approval all live inside the event,
 * under its own Narrative Report tab, where it is always clear which event the
 * report belongs to. Opening a card goes there.
 *
 * The list comes from GET /reports, which applies the event authorization in
 * the query itself, so a report the user may not read is never sent here.
 */

const FILTERS = ['All', 'Finalized', 'Archived', 'Draft']

export default function ReportLibrary() {
  const navigate = useNavigate()
  const [filter, setFilter] = useState('All')
  const [term, setTerm] = useState('')
  const [busyId, setBusyId] = useState(null)
  const [error, setError] = useState(null)

  const { data: reports = [], isLoading, error: loadError } = useQuery({
    queryKey: ['report-library', filter],
    queryFn: async () => (await eventReports.library(filter === 'All' ? {} : { status: filter })).data.data,
  })

  const shown = useMemo(() => {
    const q = term.trim().toLowerCase()
    return q ? reports.filter((r) => r.event.title.toLowerCase().includes(q)) : reports
  }, [reports, term])

  /** The event's Narrative Report tab - where the report is actually worked on. */
  const openInEvent = (r) =>
    navigate(`/events/${r.event.event_id}?tab=${encodeURIComponent('Narrative Report')}`)

  const download = async (r) => {
    setBusyId(r.report_id); setError(null)
    try {
      const res = await eventReports.pdf(r.report_id)
      const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
      const a = document.createElement('a')
      const name = /filename="([^"]+)"/.exec(res.headers?.['content-disposition'] ?? '')?.[1]
      a.href = url; a.download = name || `event-report-${r.report_id}.pdf`; a.click()
      URL.revokeObjectURL(url)
    } catch (e) {
      let message = errorMessage(e)
      try { message = JSON.parse(await e.response.data.text())?.error?.message ?? message } catch { /* keep */ }
      setError(message)
    } finally { setBusyId(null) }
  }

  return (
    <div>
      <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div className="flex gap-2" role="tablist" aria-label="Filter reports by status">
          {FILTERS.map((f) => (
            <button key={f} role="tab" aria-selected={filter === f} onClick={() => setFilter(f)}
                    className={`px-3 py-1.5 rounded-full text-xs font-semibold border ${
                      filter === f ? 'bg-maroon text-white border-maroon' : 'text-gray-600 hover:bg-gray-50'}`}>
              {f}
            </button>
          ))}
        </div>
        <label className="relative">
          <Search size={14} className="absolute left-3 top-2.5 text-gray-400" />
          <input className="eu-input pl-8 py-1.5 text-sm w-56" placeholder="Search events…"
                 aria-label="Search reports by event" value={term} onChange={(e) => setTerm(e.target.value)} />
        </label>
      </div>

      {error && <div role="alert" className="mb-3 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}
      {loadError && <div className="mb-3 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{errorMessage(loadError)}</div>}
      {isLoading && <p className="text-sm text-gray-400">Loading reports…</p>}

      {!isLoading && shown.length === 0 && (
        <div className="eu-card p-10 text-center text-sm text-gray-400">
          {reports.length === 0
            ? <>No reports yet. Open a finished event and use its <b>Narrative Report</b> tab to create one.</>
            : 'No reports match that search.'}
        </div>
      )}

      <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        {shown.map((r) => {
          const exportable = r.report_status !== 'Draft'
          return (
            <div key={r.report_id} className="eu-card p-5 flex flex-col text-center"
                 data-testid={`report-card-${r.report_id}`}>
              <div className="mx-auto w-12 h-12 rounded-xl bg-maroon-50 flex items-center justify-center mb-3">
                <FileText size={22} className="text-maroon" />
              </div>
              <span className={`eu-pill self-center whitespace-nowrap mb-2 ${REPORT_STATUS_STYLE[r.report_status] ?? 'bg-gray-100'}`}>
                {reportStatusLabel(r.report_status)}
              </span>

              <button onClick={() => openInEvent(r)}
                      className="font-semibold text-sm hover:text-maroon hover:underline">
                {r.event.title}
              </button>
              <p className="text-[11px] text-gray-500 mt-1">
                {r.event.date_label}
                {r.current_version ? ` · Report v${r.current_version.version_number}` : ' · no narrative yet'}
              </p>
              <p className="text-[11px] text-gray-400 mb-4">
                Updated {r.updated_at ? new Date(r.updated_at).toLocaleDateString() : '—'}
              </p>

              <div className="mt-auto flex flex-col gap-2">
                {exportable ? (
                  <button className="eu-btn-primary text-xs py-2 flex items-center justify-center gap-1.5"
                          disabled={busyId === r.report_id} onClick={() => download(r)}>
                    <Download size={13} /> {busyId === r.report_id ? 'Preparing…' : 'Download PDF'}
                  </button>
                ) : (
                  /* A draft has no approved wording to export yet; the work
                     continues in the event, not here. */
                  <button className="eu-btn-ghost text-xs py-2" onClick={() => openInEvent(r)}>
                    Continue in event
                  </button>
                )}
                <button className="text-[11px] text-gray-500 hover:text-maroon hover:underline"
                        onClick={() => openInEvent(r)}>
                  Open in event
                </button>
              </div>
            </div>
          )
        })}
      </div>
    </div>
  )
}
