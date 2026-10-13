import { useEffect, useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Sparkles, Save, CheckCircle2, FileDown, Archive, RotateCcw, History, FileText } from 'lucide-react'
import { eventReports } from '../../api/endpoints'
import { errorMessage, errorCode } from '../../api/client'
import { useConfirm } from './../ConfirmDialog'
import { useToast } from './../Toast'
import { useRealtimeRefresh } from '../../hooks/useRealtime'
import {
  EventInfo, SummaryCards, AttendanceChart, RegistrationVsAttendance, SurveySummary, StaleFigures, FigureChanges,
} from './ReportAnalytics'
import { REPORT_STATUS_STYLE, reportStatusLabel, versionSourceLabel } from '../../pages/reports/reportLabels'

/**
 * THE EVENT'S NARRATIVE REPORT — analytics, the AI-assisted narrative, and the
 * organizer's decision, INSIDE THE EVENT.
 *
 * This is the event's own Narrative Report tab, not a separate destination: the
 * report is always the report for THIS event, and the organizer never leaves
 * the event to write it. The global Reports tab is only a library of what has
 * been produced here.
 *
 *   EVENT INFORMATION -> SUMMARY -> VISUAL ANALYTICS -> SURVEY SUMMARY ->
 *   AI-ASSISTED NARRATIVE (Google Gemini draft, organizer edit) ->
 *   VERSION HISTORY -> FINALIZE / APPROVE -> EXPORT PDF
 *
 * THE ORGANIZER HAS THE FINAL SAY, and the screen is built around it:
 *   - "Generate draft" asks the server, which asks the Google Gemini API. The
 *     result is a NEW version marked as an unreviewed draft; it never replaces
 *     saved text silently (the server keeps every version, and the screen asks
 *     before overwriting anything in the editor).
 *   - The editor is always editable while the report is a Draft. Saving creates
 *     an organizer version; that - not the AI text - is what can be approved.
 *   - Unsaved editor text is never thrown away by a failed AI call, a
 *     collaborator's save or a live update. If the report moved on, the save is
 *     refused by the server and the text stays in the editor.
 *   - Finalize is enabled only for a saved organizer version with no unsaved
 *     changes, which is the same rule the server enforces.
 */
/** A per-attempt idempotency key. */
export const newRequestId = () =>
  (globalThis.crypto?.randomUUID?.() ?? `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`)

export default function EventReportWorkspace({ eventId }) {
  const qc = useQueryClient()
  const confirm = useConfirm()
  const toast = useToast()

  // ONE REQUEST, KEYED ON THE EVENT. The report for this event, or the reason
  // there is not one yet (it has not finished, or this user may not start it).
  const { data: payload, isLoading, error: loadError } = useQuery({
    queryKey: ['event-report', eventId],
    queryFn: async () => (await eventReports.forEvent(eventId)).data.data,
    enabled: !!eventId,
    retry: false,
  })
  const r = payload?.report ?? null

  // THE EDITOR. `baseId` is the version the text in the editor started from;
  // saving sends it so the server can refuse a save over a newer version.
  const [text, setText]         = useState('')
  const [baseText, setBaseText] = useState('')
  const [baseId, setBaseId]     = useState(null)
  const [busy, setBusy]         = useState(null)        // which action is running
  const [error, setError]       = useState(null)
  const [aiWarnings, setAiWarnings] = useState([])
  const [notice, setNotice]     = useState(null)       // a saved draft the response could not show
  const generating = useRef(false)                      // synchronous guard: one generation per click
  const [openVersion, setOpenVersion] = useState(null)  // { version_id, narrative }
  const [starting, setStarting] = useState(false)
  const [startError, setStartError] = useState(null)

  const dirty = text !== baseText
  const currentId = r?.current?.version_id ?? null

  // Which report the editor's text belongs to. Another event's report never
  // inherits it: moving between events on the same page resets the editor,
  // even with unsaved text, which belonged to the previous event.
  const [editorFor, setEditorFor] = useState(null)

  // Adopt the server's current version when the editor holds nothing unsaved.
  useEffect(() => {
    if (!r) return
    const otherReport = editorFor !== r.report_id
    if (otherReport) { setEditorFor(r.report_id); setAiWarnings([]); setOpenVersion(null) }
    if (otherReport || !dirty || baseId === null) {
      setText(r.current?.narrative ?? '')
      setBaseText(r.current?.narrative ?? '')
      setBaseId(currentId)
    }
    // Deliberately keyed on the version id only: a refetch that brings the same
    // version must not touch what the organizer is typing.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [currentId, r?.report_id])

  // Live: a collaborator's save or a status change refreshes this report, and
  // new attendance refreshes the live figures while it is still a draft.
  useRealtimeRefresh(r ? `report.${r.report_id}` : null, 'report.updated', [['event-report', eventId]])
  useRealtimeRefresh(eventId ? `event.${eventId}` : null, 'attendance.updated', [['event-report', eventId]],
                     { enabled: r?.report_status === 'Draft' })

  const startReport = async () => {
    setStarting(true); setStartError(null)
    try {
      const { data } = await eventReports.start(eventId)
      qc.setQueryData(['event-report', eventId], { ...payload, report: data.data, can_create: false })
      qc.invalidateQueries({ queryKey: ['report-library'] })
    } catch (e) { setStartError(errorMessage(e)) }
    finally { setStarting(false) }
  }

  if (isLoading) return <p className="text-sm text-gray-400">Loading report…</p>
  if (loadError) return <p className="text-sm text-red-700">{errorMessage(loadError)}</p>

  // NO REPORT YET. Either the event is not over (the server says so and why),
  // or it is and this organizer can start one right here.
  if (!r) return (
    <div className="max-w-xl">
      <div className="flex items-center gap-2 mb-2">
        <FileText size={16} className="text-maroon" />
        <h2 className="font-semibold">Narrative report</h2>
      </div>
      {payload?.blocked_reason ? (
        <>
          <p className="text-sm text-gray-600" data-testid="report-blocked">{payload.blocked_reason}</p>
          <p className="text-[11px] text-gray-500 mt-2">
            Reports summarise what actually happened, so they are written once the event is over.
          </p>
        </>
      ) : payload?.can_create ? (
        <>
          <p className="text-sm text-gray-600 mb-3">
            This event has finished. Start its report to see the analytics, generate an AI-assisted draft
            with the Google Gemini API, edit it, approve it and export the PDF.
          </p>
          {startError && <p className="text-sm text-red-700 mb-2" role="alert">{startError}</p>}
          <button className="eu-btn-primary text-sm" disabled={starting} onClick={startReport}>
            {starting ? 'Starting…' : 'Start narrative report'}
          </button>
        </>
      ) : (
        <p className="text-sm text-gray-600">
          No report has been started for this event yet, and you do not have permission to start one.
        </p>
      )}
    </div>
  )

  const isDraft    = r.report_status === 'Draft'
  const canManage  = !!r.permissions?.can_manage
  const canApprove = !!r.permissions?.can_approve
  const editable   = isDraft && canManage
  const current    = r.current
  const stale      = baseId !== null && currentId !== baseId   // report moved on under the editor
  const reviewed   = current?.source === 'HumanEdited'

  const apply = (data) => {
    qc.setQueryData(['event-report', eventId], { ...payload, report: data })
    qc.invalidateQueries({ queryKey: ['report-library'] })
    qc.invalidateQueries({ queryKey: ['report-candidates'] })
    setText(data.current?.narrative ?? '')
    setBaseText(data.current?.narrative ?? '')
    setBaseId(data.current?.version_id ?? null)
  }

  const run = async (name, fn, success) => {
    setBusy(name); setError(null)
    try {
      const res = await fn()
      if (res?.data?.data) apply(res.data.data)
      if (success) toast.success(success)
      return res
    } catch (e) {
      // NOTHING LOCAL IS LOST ON FAILURE: the editor text is untouched.
      setError({ code: errorCode(e), message: errorMessage(e),
                 hint: e?.response?.data?.error?.details?.hint,
                 // A FIGURES_CHANGED refusal names what moved.
                 figures: e?.response?.data?.error?.details?.figures })
      return null
    } finally { setBusy(null) }
  }

  /**
   * GENERATE A DRAFT - exactly once per click, and an honest answer.
   *
   * A synchronous guard (a ref, not state) stops a double click or a second
   * click during the confirmation from sending a second request. Each attempt
   * carries its own request id, so the server never turns one attempt into two
   * drafts. Afterwards:
   *   - a Gemini error (AI_*): confirmed that no draft was created;
   *   - anything else (a timeout, a dropped connection, a proxy or server
   *     error, "already in progress"): the outcome is unknown, so the report is
   *     reloaded and the history checked for this request's draft before
   *     anything is said. A saved draft is never reported as a failure.
   */
  const generate = async () => {
    if (generating.current) return
    generating.current = true
    try {
      if (dirty) {
        const ok = await confirm({
          title: 'Replace your unsaved text?',
          message: 'The editor has changes you have not saved. A new Google Gemini draft will be loaded into '
                 + 'the editor and those unsaved changes will be lost. Save them first if you want to keep them.',
          confirmLabel: 'Generate anyway', destructive: true,
        })
        if (!ok) return
      } else if (current) {
        const ok = await confirm({
          title: 'Generate a new draft?',
          message: `This creates version ${Math.max(...r.versions.map((v) => v.version_number)) + 1} from the `
                 + `Google Gemini API. Version ${current.version_number} stays in the history and can be restored.`,
          confirmLabel: 'Generate draft',
        })
        if (!ok) return
      }
      const requestId = newRequestId()
      setBusy('generate'); setError(null); setNotice(null)
      try {
        const res = await eventReports.generate(r.report_id, requestId)
        const d = res?.data?.data ?? {}
        if (d.refresh_failed) {
          setNotice(`The draft was saved as version ${d.version_number}, but the updated report could not be loaded. `
                  + 'Reload the page to see it.')
          qc.invalidateQueries({ queryKey: ['event-report', eventId] })
        } else {
          apply(d)
          setAiWarnings(d.warnings ?? [])
          toast.success(d.replayed ? `The draft was already saved as version ${d.version_number}.`
                                   : 'Draft generated. Review it before saving.')
        }
      } catch (e) {
        const code = errorCode(e)
        if (code?.startsWith('AI_')) {
          // The provider failed before anything was saved.
          setError({ code, message: errorMessage(e), hint: e?.response?.data?.error?.details?.hint })
          return
        }
        const found = await findDraft(requestId)
        if (found) {
          apply(found.report)
          setNotice(`The connection was interrupted, but the draft was saved as version ${found.version.version_number}.`)
        } else if (code === 'GENERATION_IN_PROGRESS') {
          setError({ code, message: errorMessage(e) })
        } else {
          setError({ code: 'GENERATION_UNCONFIRMED',
            message: 'EUnify could not confirm whether a draft was created, and none has appeared in the version history. '
                   + 'If a draft is still being generated it will appear shortly; otherwise you can try again.' })
        }
      } finally { setBusy(null) }
    } finally { generating.current = false }
  }

  /** Reload the report and look for the draft this request produced. */
  const findDraft = async (requestId) => {
    try {
      const fresh = (await eventReports.forEvent(eventId)).data.data
      qc.setQueryData(['event-report', eventId], fresh)
      const version = fresh?.report?.versions?.find((v) => v.ai?.request_id === requestId)
      return version ? { report: fresh.report, version } : null
    } catch { return null }
  }

  const save = () => run('save', () => eventReports.save(r.report_id, text, baseId), 'Narrative saved.')

  const restore = async (v) => {
    const ok = await confirm({
      title: `Restore version ${v.version_number}?`,
      message: `Its wording becomes a new version. Nothing is deleted - version ${current?.version_number ?? ''} `
             + 'stays in the history.' + (dirty ? ' Your unsaved changes in the editor will be replaced.' : ''),
      confirmLabel: 'Restore', destructive: dirty,
    })
    if (ok) await run('restore', () => eventReports.restore(r.report_id, v.version_id, currentId), `Version ${v.version_number} restored.`)
  }

  const finalize = async () => {
    const ok = await confirm({
      title: 'Finalize and approve this report?',
      message: `Version ${current.version_number} becomes the approved report used for the PDF and the archive. `
             + 'You can reopen it later if something needs to change.',
      confirmLabel: 'Finalize report',
    })
    if (ok) await run('finalize', () => eventReports.finalize(r.report_id), 'Report finalized.')
  }

  const lifecycle = async (name, fn, title, message, success) => {
    const ok = await confirm({ title, message, confirmLabel: title.replace('?', '') })
    if (ok) await run(name, fn, success)
  }

  const downloadPdf = async () => {
    setBusy('pdf'); setError(null)
    try {
      const res = await eventReports.pdf(r.report_id)
      const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
      const a = document.createElement('a')
      const name = /filename="([^"]+)"/.exec(res.headers?.['content-disposition'] ?? '')?.[1]
      a.href = url; a.download = name || `event-report-${r.report_id}.pdf`; a.click()
      URL.revokeObjectURL(url)
      qc.invalidateQueries({ queryKey: ['event-report', eventId] })
    } catch (e) {
      // A blob request returns its JSON error as a Blob; read it so the
      // organizer sees the server's reason, not "[object Blob]".
      let message = errorMessage(e)
      try {
        const body = JSON.parse(await e.response.data.text())
        message = body?.error?.message ?? message
      } catch { /* keep the generic message */ }
      setError({ message })
    } finally { setBusy(null) }
  }

  const viewVersion = async (v) => {
    if (openVersion?.version_id === v.version_id) { setOpenVersion(null); return }
    try {
      const { data } = await eventReports.version(r.report_id, v.version_id)
      setOpenVersion(data.data)
    } catch (e) { setError({ message: errorMessage(e) }) }
  }

  const a = r.analytics
  const warnings = aiWarnings.length ? aiWarnings
    : (current?.source === 'AIGenerated' ? current?.ai?.warnings ?? [] : [])

  return (
    <div className="max-w-4xl">
      {/* ---- REPORT HEADER. The event is named by the page around this tab;
              this states which report of that event is on screen. */}
      <div className="flex flex-wrap items-start justify-between gap-4 mb-5">
        <div>
          <h2 className="text-lg font-bold text-maroon">Narrative report</h2>
          <p className="text-sm text-gray-500">
            {r.event.title}{current ? ` · version ${current.version_number}` : ''} · {r.version_count} version(s)
          </p>
        </div>
        <div className="flex flex-col items-end gap-2">
          <span className={`eu-pill ${REPORT_STATUS_STYLE[r.report_status] ?? 'bg-gray-100'}`}
                data-testid="report-status">
            {reportStatusLabel(r.report_status)}
          </span>
          <div className="flex flex-wrap gap-2 justify-end">
            {canApprove && isDraft && (
              <button className="eu-btn-primary text-sm flex items-center gap-1.5"
                      onClick={finalize}
                      disabled={!!busy || !current || !reviewed || dirty}
                      title={!reviewed ? 'Save the narrative first - AI drafts are never approved as is.'
                             : dirty ? 'Save or discard your changes first.' : undefined}>
                <CheckCircle2 size={15} /> Finalize &amp; approve
              </button>
            )}
            {canApprove && r.report_status === 'Finalized' && (<>
              <button className="eu-btn-ghost text-sm flex items-center gap-1.5" disabled={!!busy}
                      onClick={() => lifecycle('reopen', () => eventReports.reopen(r.report_id), 'Reopen for editing?',
                        'The report returns to Draft. The approved version stays in the history.', 'Report reopened.')}>
                <RotateCcw size={15} /> Reopen
              </button>
              <button className="eu-btn-ghost text-sm flex items-center gap-1.5" disabled={!!busy}
                      onClick={() => lifecycle('archive', () => eventReports.archive(r.report_id), 'Archive this report?',
                        'It stays in the library under Archived and can still be opened and exported.', 'Report archived.')}>
                <Archive size={15} /> Archive
              </button>
            </>)}
            {canApprove && r.report_status === 'Archived' && (
              <button className="eu-btn-ghost text-sm" disabled={!!busy}
                      onClick={() => lifecycle('unarchive', () => eventReports.unarchive(r.report_id), 'Restore from archive?',
                        'The report returns to Finalized.', 'Report restored from the archive.')}>
                Restore from archive
              </button>
            )}
            <button className="eu-btn-ghost text-sm flex items-center gap-1.5"
                    onClick={downloadPdf} disabled={!!busy || isDraft}
                    title={isDraft ? 'Finalize the report to export the approved version.' : undefined}>
              <FileDown size={15} /> {busy === 'pdf' ? 'Preparing…' : 'Export PDF'}
            </button>
          </div>
        </div>
      </div>

      {notice && (
        <div className="mb-4 p-3 rounded-lg bg-amber-50 border border-amber-200 text-sm text-amber-900"
             data-testid="generate-notice">{notice}</div>
      )}
      {error && (
        <div role="alert" className="mb-4 p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-800">
          {error.message}
          {error.code === 'VERSION_CONFLICT' && (
            <div className="mt-1 text-xs">Your text is still in the editor below. Copy it, reload the report, and save again.</div>
          )}
          {error.code?.startsWith('AI_') && (
            <div className="mt-1 text-xs">Nothing was changed. You can keep editing and save the narrative yourself.</div>
          )}
          {/* WHAT TO ACTUALLY DO ABOUT IT, from the server: which setting to
              check. The full provider/cURL reason is in the server log and in
              `php artisan eunify:gemini-check`; it is deliberately not shown
              in the browser. */}
          {error.hint && <div className="mt-1 text-xs" data-testid="error-hint"><b>Fix:</b> {error.hint}</div>}
          {error.code === 'FIGURES_CHANGED' && error.figures?.length > 0 && (
            <details className="mt-1 text-xs"><summary className="cursor-pointer">What changed</summary>
              <FigureChanges items={error.figures} testId="finalize-figures" /></details>
          )}
        </div>
      )}

      <Section title="Event information"><EventInfo event={a?.event} /></Section>

      <Section title="Summary"
               note={r.analytics_basis === 'live'
                 ? 'Live figures. Each version you save keeps the figures as they were at that moment.'
                 : `Figures as approved with version ${current?.version_number}.`}>
        <StaleFigures items={r.stale_figures} />
        <SummaryCards analytics={a} />
      </Section>

      <Section title="Visual analytics">
        <div className="grid md:grid-cols-2 gap-6">
          <div><h3 className="text-sm font-semibold mb-2">Attendance</h3><AttendanceChart attendance={a?.attendance}
            registered={a?.registration?.applicable ? a.registration.registered : null} /></div>
          <div><h3 className="text-sm font-semibold mb-2">Registration vs attendance</h3>
            <RegistrationVsAttendance registration={a?.registration} attendance={a?.attendance} /></div>
        </div>
      </Section>

      <Section title="Survey summary"><SurveySummary survey={a?.survey} /></Section>

      {/* ---- AI-ASSISTED NARRATIVE + ORGANIZER EDIT */}
      <Section title="Narrative">
        <div className="flex flex-wrap items-center justify-between gap-3 mb-3">
          <p className="text-xs text-gray-600">
            {current
              ? <>Showing version {current.version_number} — <b>{versionSourceLabel(current.source)}</b>
                  {current.saved_by ? `, by ${current.saved_by}` : ''}.</>
              : 'No narrative yet. Generate a draft or write it yourself.'}
          </p>
          {editable && (
            <button className="eu-btn-ghost text-sm flex items-center gap-1.5"
                    onClick={generate} disabled={!!busy || !r.ai_available}>
              <Sparkles size={15} /> {busy === 'generate' ? 'Generating with Google Gemini…'
                : current ? 'Regenerate draft' : 'Generate draft with Google Gemini'}
            </button>
          )}
        </div>

        {editable && !r.ai_available && (
          <p className="text-xs text-gray-500 mb-2">
            AI drafting is not configured on this server. You can write the narrative yourself.
          </p>
        )}

        <p className="text-[11px] text-gray-500 mb-2">
          In a generated draft, every date, count, percentage and rating is written by EUnify from the figures
          above; the Google Gemini API (a third-party AI service) writes only the connecting prose. It is a
          starting point: review it, edit it, and save it. Only a version you save can be approved.
        </p>
        {editable && (
          <p className="mb-2 text-xs text-gray-700" data-testid="review-reminder">
            Before finalizing, verify the event details, attendance figures and survey results in this narrative.
          </p>
        )}

        {current?.source === 'AIGenerated' && !dirty && (
          <div className="mb-2 p-2.5 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-900">
            This is an unreviewed Google Gemini draft. Check it against the figures, edit anything that is
            wrong, then <b>Save</b> — saving is how you accept the wording.
          </div>
        )}
        {warnings.length > 0 && (
          <ul className="mb-2 text-xs text-amber-900 list-disc pl-5" data-testid="ai-warnings">
            {warnings.map((w) => <li key={w}>{w}</li>)}
          </ul>
        )}
        {stale && dirty && (
          <div className="mb-2 p-2.5 rounded-lg bg-red-50 border border-red-200 text-xs text-red-800">
            A newer version ({current?.version_number}) was saved while you were editing. Your text is kept
            here, but saving it would overwrite that version, so the server will refuse. Copy your text and reload.
          </div>
        )}

        {editable ? (
          <>
            <textarea className="eu-input w-full min-h-[260px] leading-relaxed" value={text}
                      onChange={(e) => setText(e.target.value)} aria-label="Report narrative"
                      placeholder="Write the narrative for this event report…" />
            <div className="flex items-center gap-2 mt-2">
              <button className="eu-btn-primary text-sm flex items-center gap-1.5"
                      onClick={save} disabled={!!busy || !text.trim() || (!dirty && reviewed)}>
                <Save size={15} /> {busy === 'save' ? 'Saving…'
                  : (!dirty && current?.source === 'AIGenerated') ? 'Accept & save this draft' : 'Save narrative'}
              </button>
              {dirty && (
                <button className="text-sm text-gray-600 hover:underline" disabled={!!busy}
                        onClick={() => setText(baseText)}>
                  Discard changes
                </button>
              )}
              {dirty && <span className="text-xs text-amber-700">Unsaved changes</span>}
            </div>
          </>
        ) : (
          <div className="prose-sm max-w-none space-y-3 text-sm leading-relaxed" data-testid="narrative-readonly">
            {(current?.narrative ?? '').split(/\n\s*\n/).filter((p) => p.trim()).map((p, i) => <p key={i}>{p}</p>)}
            {!current && <p className="text-gray-400">No narrative has been saved.</p>}
            {!isDraft && canApprove && <p className="text-[11px] text-gray-500">Reopen the report to make changes.</p>}
          </div>
        )}
      </Section>

      {/* ---- VERSION HISTORY */}
      <Section title="Version history" icon={<History size={14} />}>
        {r.versions.length === 0 ? <p className="text-sm text-gray-400">No versions yet.</p> : (
          <ul className="divide-y">
            {r.versions.map((v) => (
              <li key={v.version_id} className="py-2.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="text-sm">
                    <b>v{v.version_number}</b>{' '}
                    <span className={`eu-pill text-[10px] ${v.source === 'AIGenerated'
                      ? 'bg-amber-100 text-amber-800' : 'bg-blue-50 text-blue-700'}`}>
                      {v.source === 'AIGenerated' ? 'Google Gemini draft' : 'Organizer'}
                    </span>
                    {v.version_id === currentId && <span className="ml-1 text-[10px] text-green-700 font-semibold">CURRENT</span>}
                    <span className="text-xs text-gray-500 ml-2">
                      {v.saved_by ?? '—'} · {v.saved_at ? new Date(v.saved_at).toLocaleString() : ''}
                    </span>
                  </div>
                  <div className="flex gap-3 text-xs">
                    <button className="text-maroon hover:underline" onClick={() => viewVersion(v)}>
                      {openVersion?.version_id === v.version_id ? 'Hide' : 'View'}
                    </button>
                    {editable && v.version_id !== currentId && (
                      <button className="text-maroon hover:underline" disabled={!!busy} onClick={() => restore(v)}>Restore</button>
                    )}
                  </div>
                </div>
                {openVersion?.version_id === v.version_id
                  ? <div className="mt-2 p-3 bg-gray-50 rounded text-sm whitespace-pre-wrap">{openVersion.narrative}</div>
                  : <p className="text-xs text-gray-500 mt-0.5">{v.excerpt}</p>}
              </li>
            ))}
          </ul>
        )}
        {r.exports?.length > 0 && (
          <p className="text-[11px] text-gray-500 mt-3">
            Last exported {new Date(r.exports[0].exported_at).toLocaleString()}
            {r.exports[0].exported_by ? ` by ${r.exports[0].exported_by}` : ''} · {r.exports.length} export(s).
          </p>
        )}
      </Section>
    </div>
  )
}

function Section({ title, note, icon, children }) {
  return (
    <section className="eu-card p-5 mb-4">
      <h2 className="text-xs font-bold uppercase tracking-wide text-maroon mb-1 flex items-center gap-1.5">{icon}{title}</h2>
      {note && <p className="text-[11px] text-gray-500 mb-3">{note}</p>}
      {!note && <div className="mb-3" />}
      {children}
    </section>
  )
}
