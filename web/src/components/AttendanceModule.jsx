import { useState, useEffect } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import { QrCode } from 'lucide-react'
import { attendance } from '../api/endpoints'
import OnlineAttendanceImport from './OnlineAttendanceImport'
import { errorMessage } from '../api/client'
import { useToast } from './Toast'
import { useConfirm } from './ConfirmDialog'
import { useLiveEventData } from '../hooks/useLiveEventData'
import { useRealtimeConnected } from '../hooks/useRealtime'
import Pagination from './Pagination'

/**
 * The status to show and to gate actions on.
 *
 * `session_status` is what the organizer last asked for; `effective_status` is
 * what the server says the session actually is, having applied the configured
 * end time to that intent. Always prefer the server's answer - the fallback is
 * only for a payload from an older backend.
 */
const statusOf = (s) => s?.effective_status ?? s?.session_status

/**
 * THE ATTENDANCE TAB.
 *
 * A top-level module of the event, containing everything attendance-related:
 *   - attendance sessions
 *   - the rotating / dynamic QR (opened on its own display screen)
 *   - optional geofence configuration
 *   - live attendance monitoring (polling)
 *   - the roster with check-in / check-out status
 *
 * The flow is fixed: the ORGANIZER displays a rotating code and the
 * PARTICIPANT scans it. There is no participant-generated code and the
 * organizer never scans a participant's screen.
 */
/**
 * A4 - `readOnly` is set when an accepted collaborator was NOT granted
 * attendance permission. The roster stays viewable; every mutation control is
 * removed rather than merely disabled, so no unauthorized request can be fired
 * from the UI.
 */
export default function AttendanceModule({ eventId, enabled, readOnly = false, onRegisterSave, eventMode, eventEnded = false }) {
  const navigate = useNavigate()
  const qc = useQueryClient()
  const toast = useToast()
  const confirm = useConfirm()
  const [error, setError]       = useState(null)
  /** Roster filter: show every check-in, or only those flagged for review. */
  const [flagFilter, setFlagFilter] = useState('all')
  const [selected, setSelected] = useState(null)
  const [editingId, setEditingId] = useState(null)
  const [confirmId, setConfirmId] = useState(null)      // pending DELETE confirmation
  const [confirmClose, setConfirmClose] = useState(null) // pending CLOSE confirmation
  const [busy, setBusy] = useState(false)
  const [draft, setDraft] = useState({})
  const [form, setForm] = useState({
    session_name: '', session_start: '', session_end: '',
    grace_minutes: 15, require_checkout: false, require_geofence: false,
  })

  // ANOTHER EVENT, A CLEAN SLATE. The event page is reused when the organizer
  // moves from one event to another (a notification link, say), so this module
  // can receive a new eventId without remounting. The selected session, open
  // edits and confirmations belonged to the previous event; carried over, its
  // roster would be shown under this one. Reset during render (React's pattern
  // for state derived from a prop), before anything is fetched for it.
  const [stateFor, setStateFor] = useState(eventId)
  if (stateFor !== eventId) {
    setStateFor(eventId)
    setSelected(null); setEditingId(null); setConfirmId(null); setConfirmClose(null)
    setDraft({}); setError(null); setFlagFilter('all')
  }

  const { data: sessions = [] } = useQuery({
    queryKey: ['sessions', eventId],
    queryFn: async () => (await attendance.sessions(eventId)).data.data,
    enabled: !!eventId,
  })

  /**
   * ASK AGAIN THE MOMENT A SESSION'S END TIME ARRIVES.
   *
   * This list was fetched once and never again, so a session the organizer had
   * opened manually kept reading OPEN on screen for as long as the tab stayed
   * put - even though the server had already closed it. The rule itself is NOT
   * re-implemented here: this is a single timeout that expires at the earliest
   * `session_end` still in the future, after which the server is asked for the
   * status afresh. One timer, no interval, cleared on unmount.
   */
  useEffect(() => {
    const nextEnd = sessions
      .filter((s) => (s.effective_status ?? s.session_status) !== 'Closed' && s.session_end)
      .map((s) => new Date(s.session_end).getTime())
      .filter((t) => Number.isFinite(t) && t > Date.now())
      .sort((a, b) => a - b)[0]
    if (nextEnd === undefined) return undefined

    const timer = setTimeout(
      () => qc.invalidateQueries({ queryKey: ['sessions', eventId] }),
      Math.min(nextEnd - Date.now() + 1000, 2147483647))
    return () => clearTimeout(timer)
  }, [sessions, eventId, qc])
  // THE ROSTER IS PAGED ON THE SERVER, with its name search and status /
  // flagged filters applied there, so a large session is not sent whole.
  // ['records', selected, ...] still starts with the keys the live-data hook
  // invalidates, so a check-in refreshes whichever page is on screen.
  const [rosterSearch, setRosterSearch] = useState('')
  const [rosterQuery, setRosterQuery] = useState('')
  const [statusFilter, setStatusFilter] = useState('')
  const [rosterPage, setRosterPage] = useState(1)
  useEffect(() => { const t = setTimeout(() => setRosterQuery(rosterSearch.trim()), 300); return () => clearTimeout(t) }, [rosterSearch])
  useEffect(() => { setRosterPage(1) }, [selected, rosterQuery, statusFilter, flagFilter])
  const rosterParams = {
    page: rosterPage, per_page: 25,
    ...(rosterQuery ? { search: rosterQuery } : {}),
    ...(statusFilter ? { status: statusFilter } : {}),
    ...(flagFilter === 'flagged' ? { flagged: 1 } : {}),
  }
  const { data: rosterRes } = useQuery({
    queryKey: ['records', selected, rosterParams],
    queryFn: async () => (await attendance.records(selected, rosterParams)).data,
    enabled: !!selected,
  })
  const records = rosterRes?.data ?? []
  const rosterMeta = rosterRes?.meta
  const [correcting, setCorrecting] = useState(null)   // { record, check_in, check_out, clear, status, reason }
  const toLocalInput = (iso) => {
    if (!iso) return ''
    const d = new Date(iso)
    const pad = (n) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
  }
  const saveCorrection = async () => {
    const c = correcting
    try {
      await attendance.correctTimes(c.record.attendance_id, {
        check_in_time: c.check_in || null,
        ...(c.clear ? { clear_check_out: true } : { check_out_time: c.check_out || null }),
        ...(c.status !== c.record.attendance_status ? { attendance_status: c.status } : {}),
        reason: c.reason,
      })
      toast.success('Attendance corrected.')
      setCorrecting(null)
      qc.invalidateQueries({ queryKey: ['records', selected] })
      qc.invalidateQueries({ queryKey: ['session-live', selected] })
    } catch (e) { toast.error(errorMessage(e)) }
  }
  const { data: live } = useLiveEventData(selected, { enabled: !!selected })
  const liveConnected  = useRealtimeConnected()


  if (!enabled) return (
    <p className="text-sm text-gray-500">
      Attendance is switched off for this event. Enable it in the Details tab.
    </p>
  )

  const create = async () => {
    setError(null)
    try {
      await attendance.createSession(eventId, form)
      qc.invalidateQueries({ queryKey: ['sessions', eventId] })
      setForm({ session_name: '', session_start: '', session_end: '',
                grace_minutes: 15, require_checkout: false, require_geofence: false })
    } catch (e) { setError(errorMessage(e)) }
  }

  /**
   * Open the session and show its rotating QR.
   *
   * The event id travels with the navigation so the QR screen can send the
   * organizer back to THIS event's Attendance tab rather than guessing with
   * history. The QR payload also carries event_id, which covers a hard refresh
   * on the projector machine where router state is gone.
   */
  const open = async (sid) => {
    try {
      await attendance.open(sid)
      navigate(`/sessions/${sid}/qr`, { state: { eventId } })
    } catch (e) { setError(errorMessage(e)) }
  }

  const startEdit = (s) => {
    setEditingId(s.session_id)
    setDraft({
      session_name: s.session_name,
      session_start: s.session_start?.slice(0, 16) ?? '',
      session_end: s.session_end?.slice(0, 16) ?? '',
      grace_minutes: s.grace_minutes,
      require_checkout: !!s.require_checkout,
      require_geofence: !!s.require_geofence,
    })
  }

  const saveEdit = async (sid) => {
    setError(null)
    try {
      await attendance.updateSession(sid, draft)
      setEditingId(null)
      qc.invalidateQueries({ queryKey: ['sessions', eventId] })
      return true
    } catch (e) { setError(errorMessage(e)); return false }
  }

  // REGISTER WITH THE EVENT FORM.
  //
  // Session open/close/delete are immediate module actions and stay where they
  // are. What the footer's single SAVE CHANGES needs from this module is the
  // session edit still open in the inline editor, so that a collaborator with
  // attendance permission can edit here and save from the bottom of the form.
  useEffect(() => {
    if (!onRegisterSave) return
    onRegisterSave('attendance', readOnly ? null : (() => editingId ? saveEdit(editingId) : false))
    return () => onRegisterSave('attendance', null)
  }, [onRegisterSave, readOnly, editingId, draft])

  /**
   * Delete is refused by the backend once the session holds attendance records
   * or is Open. Attendance is evidence, so that guard is deliberate - the error
   * is surfaced rather than worked around.
   */
  const removeSession = async (sid) => {
    if (busy) return                       // guard against a double-click sending two DELETEs
    setBusy(true); setError(null)
    try {
      await attendance.deleteSession(sid)
      if (selected === sid) setSelected(null)
      if (editingId === sid) setEditingId(null)
      setConfirmId(null)
      qc.invalidateQueries({ queryKey: ['sessions', eventId] })
    } catch (e) {
      // The backend refuses when the session holds attendance records or is
      // Open. Show that real reason and keep the session in the list - never
      // pretend it was deleted.
      setError(errorMessage(e))
      setConfirmId(null)
    } finally { setBusy(false) }
  }

  return (
    <>
      {/* ONLINE ATTENDANCE. Shown for Online and Hybrid events only: an
          On-Ground event has no platform report to reconcile, and for an
          Online event this REPLACES participant check-in entirely. */}
      {eventMode !== 'On-Ground' && (
        <OnlineAttendanceImport eventId={eventId} readOnly={readOnly} />
      )}

    <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <div className="lg:col-span-2 space-y-4">
        {error && <div className="p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

        {sessions.length === 0 && (
          <div className="border rounded-xl p-10 text-center text-gray-400">Session not created</div>
        )}

        {sessions.map((s) => (
          <div key={s.session_id} className="border rounded-xl p-5">
            <div className="flex items-start justify-between">
              <div>
                <h4 className="font-semibold">{s.session_name}</h4>
                <p className="text-xs text-gray-500 mt-1">
                  {new Date(s.session_start).toLocaleString()} → {new Date(s.session_end).toLocaleTimeString()}
                </p>
                <div className="flex gap-2 mt-2 flex-wrap">
                  <span className="eu-pill bg-gray-100 text-gray-600">Grace {s.grace_minutes} min</span>
                  {s.require_geofence
                    ? <span className="eu-pill bg-blue-100 text-blue-700">Location check ON</span>
                    : <span className="eu-pill bg-gray-100 text-gray-500">QR only</span>}
                  {s.require_checkout && <span className="eu-pill bg-gray-100 text-gray-600">Check-out required</span>}
                </div>
              </div>
              <div className="flex flex-col items-end gap-2">
                {/* The SERVER decides whether this session is still open: it
                    reports effective_status, which is session_status once the
                    configured end time has been applied to it. A manual Open
                    does not survive past session_end, so neither does the pill
                    nor any of the actions gated on it below. */}
                <span className={`eu-pill ${statusOf(s) === 'Open' ? 'bg-green-100 text-green-700' : 'bg-gray-100'}`}>
                  {statusOf(s)}
                </span>
                <div className="flex gap-2">
                  {/* ISSUE 3 - real toggle. Selecting the same session again
                      clears it, and the label reflects the current state.
                      No refetch is triggered just to hide already-loaded data:
                      the query is keyed on the session id and cached. */}
                  <button className="eu-btn-ghost text-xs"
                          onClick={() => setSelected(selected === s.session_id ? null : s.session_id)}>
                    {selected === s.session_id ? 'Hide roster' : 'View roster'}
                  </button>
                  {!readOnly && (
                    <>
                      <button className="eu-btn-ghost text-xs" onClick={() => startEdit(s)}>Edit</button>
                      <button className="text-xs text-red-600 hover:underline px-2"
                              onClick={async () => {
                            setError(null)
                            const ok = await confirm({
                              title: 'Delete this attendance session?',
                              message: `"${s.session_name}" will be removed. This cannot be undone, and a session that already has attendance records cannot be deleted at all.`,
                              confirmLabel: 'Delete session', destructive: true,
                            })
                            if (!ok) return                      // Cancel: no request
                            try {
                              await attendance.deleteSession(s.session_id)
                              if (selected === s.session_id) setSelected(null)
                              toast.success('Session deleted.')
                              qc.invalidateQueries({ queryKey: ['sessions', eventId] })
                            } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
                          }}>Delete</button>
                      {statusOf(s) !== 'Closed' && (
                        <button className="eu-btn-primary text-xs flex items-center gap-1"
                                onClick={() => open(s.session_id)}>
                          <QrCode size={13}/> {statusOf(s) === 'Open' ? 'Show QR' : 'Open + Show QR'}
                        </button>
                      )}
                      {/* 3 - REOPEN. A closed session can be reopened as an
                          explicit override, reusing the existing open endpoint:
                          no new status model, no new session, and attendance
                          already recorded is untouched. */}
                      {/* An EXPIRED session is not reopenable: the server
                          refuses it (SESSION_EXPIRED), because reopening a
                          window that has closed would let people check in to a
                          session that had already ended. Late arrivals are
                          recorded through Manual entry, with a reason. */}
                      {statusOf(s) === 'Closed' && !s.has_expired && (
                        <button className="eu-btn-ghost text-xs"
                                onClick={async () => {
                                  const ok = await confirm({
                                    title: 'Reopen this attendance session?',
                                    message: 'Participants will be able to check in again. Attendance already recorded is kept, and the session still closes automatically at its scheduled end.',
                                    confirmLabel: 'Reopen session',
                                  })
                                  if (!ok) return
                                  try {
                                    await attendance.open(s.session_id)
                                    toast.success('Session reopened.')
                                    qc.invalidateQueries({ queryKey: ['sessions', eventId] })
                                  } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
                                }}>Reopen Session</button>
                      )}

                      {statusOf(s) === 'Open' && (
                        <button className="eu-btn-ghost text-xs"
                                onClick={async () => {
                                  const ok = await confirm({
                                    title: 'Close this attendance session?',
                                    message: 'Participants will no longer be able to check in. Attendance already recorded is kept.',
                                    confirmLabel: 'Close session',
                                  })
                                  if (!ok) return
                                  try {
                                    await attendance.close(s.session_id)
                                    toast.success('Session closed.')
                                    qc.invalidateQueries({ queryKey: ['sessions', eventId] })
                                  } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
                                }}>Close Session</button>
                      )}
                    </>
                  )}
                </div>
              </div>
            </div>

              {/* P - closing early stops check-ins, so it is confirmed. */}
              {!readOnly && confirmClose === s.session_id && (
                <div className="mt-4 pt-4 border-t">
                  <div className="rounded-lg bg-amber-50 border border-amber-300 p-4">
                    <p className="text-sm font-semibold text-amber-900 mb-1">Close this session?</p>
                    <p className="text-xs text-amber-800 mb-3">
                      Participants will no longer be able to check in. Attendance already
                      recorded is kept. The session would close automatically at its
                      scheduled end anyway.
                    </p>
                    <div className="flex gap-2">
                      <button className="eu-btn-ghost text-xs" disabled={busy}
                              onClick={() => setConfirmClose(null)}>Cancel</button>
                      <button className="eu-btn-primary text-xs" disabled={busy}
                              onClick={async () => {
                                if (busy) return
                                setBusy(true); setError(null)
                                try {
                                  await attendance.close(s.session_id)
                                  toast.success('Session closed.')
                                  qc.invalidateQueries({ queryKey: ['sessions', eventId] })
                                } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
                                finally { setBusy(false); setConfirmClose(null) }
                              }}>
                        Close session
                      </button>
                    </div>
                  </div>
                </div>
              )}

              {/* ISSUE 2 - confirm before a destructive action. */}
              {!readOnly && confirmId === s.session_id && (
                <div className="mt-4 pt-4 border-t">
                  <div className="rounded-lg bg-red-50 border border-red-200 p-4">
                    <p className="text-sm font-semibold text-red-900 mb-1">
                      Delete this attendance session?
                    </p>
                    <p className="text-xs text-red-800 mb-3">
                      This action cannot be undone. Sessions that already have
                      attendance records cannot be deleted at all &mdash; attendance
                      is evidence.
                    </p>
                    <div className="flex gap-2">
                      <button className="eu-btn-ghost text-xs" disabled={busy}
                              onClick={() => setConfirmId(null)}>Cancel</button>
                      <button className="eu-btn text-xs bg-red-600 text-white hover:bg-red-700"
                              disabled={busy}
                              onClick={() => removeSession(s.session_id)}>
                        {busy ? 'Deleting\u2026' : 'Delete'}
                      </button>
                    </div>
                  </div>
                </div>
              )}

              {/* ISSUE 1 - the edit form. startEdit() set state, but this panel
                  was never rendered, so clicking Edit appeared to do nothing. */}
              {!readOnly && editingId === s.session_id && (
                <div className="mt-4 pt-4 border-t">
                  <h5 className="font-semibold text-sm mb-3">Edit session</h5>
                  <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div className="md:col-span-2">
                      <label className="eu-label">Session name</label>
                      <input className="eu-input" value={draft.session_name || ''}
                             onChange={(e) => setDraft({ ...draft, session_name: e.target.value })}/>
                    </div>

                    {!s.has_records && (
                      <>
                        <div><label className="eu-label">Starts</label>
                          <input type="datetime-local" className="eu-input"
                                 value={draft.session_start || ''}
                                 onChange={(e) => setDraft({ ...draft, session_start: e.target.value })}/></div>
                        <div><label className="eu-label">Ends</label>
                          <input type="datetime-local" className="eu-input"
                                 value={draft.session_end || ''}
                                 onChange={(e) => setDraft({ ...draft, session_end: e.target.value })}/></div>
                        <div><label className="eu-label">Grace (minutes)</label>
                          <input type="number" min="0" className="eu-input"
                                 value={draft.grace_minutes ?? 15}
                                 onChange={(e) => setDraft({ ...draft, grace_minutes: +e.target.value })}/></div>
                        <div className="flex flex-col justify-end gap-1">
                          <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={!!draft.require_checkout}
                                   onChange={(e) => setDraft({ ...draft, require_checkout: e.target.checked })}/>
                            Require check-out
                          </label>
                          <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={!!draft.require_geofence}
                                   onChange={(e) => setDraft({ ...draft, require_geofence: e.target.checked })}/>
                            Require venue location check
                          </label>
                        </div>
                      </>
                    )}
                  </div>

                  <p className="text-[11px] text-gray-500 mt-3">
                    {s.has_records
                      ? 'This session already has attendance records, so only its name can be changed — its timing rules are evidence for those records.'
                      : 'Enabling the location check inherits coordinates from the event’s preset venue.'}
                  </p>

                  <div className="flex justify-end gap-2 mt-3">
                    <button className="eu-btn-ghost text-xs" onClick={() => setEditingId(null)}>Cancel</button>
                    <button className="eu-btn-primary text-xs"
                            onClick={() => saveEdit(s.session_id)}>Save Changes</button>
                  </div>
                </div>
              )}

          </div>
        ))}

        {selected && (
          <div className="border rounded-xl p-5">
            {/* ONE COMPACT CARD FOR EVERY SESSION - any mode (Online, On-Ground,
                Hybrid), any event state (upcoming, ongoing, past): "Attendance -
                Checked In: X / Y" and the session's name, for the session whose
                roster is below. The old Online "Attendance Report (this session)
                - Recorded Attendees" card, the green "Live Attendance" card and
                the event-wide "Attended at least one of X sessions" line are gone;
                event-wide distinct attendees belong to the Narrative Report.
                While the event is not over, one quiet line says how the figure
                refreshes. The data and the realtime subscription are unchanged. */}
            {live && (
              <PastAttendanceSummary live={live}
                sessionName={sessions.find((x) => x.session_id === selected)?.session_name}
                updating={(eventEnded || live.event_ended === true) ? null
                  : (liveConnected ? 'Updating automatically' : 'Updating periodically')} />
            )}
            {(rosterMeta?.flagged_total ?? 0) > 0 && (
              <div className="mb-3 p-3 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-900">
                <b>{rosterMeta.flagged_total} check-in(s) flagged for review.</b>{' '}
                A flag means the device reported a mock-location provider. These are still recorded as
                attendance — review them and adjust manually only if you decide they are not genuine.
                <div className="mt-2 space-y-0.5">
                  {records.filter((r) => r.location_flagged).map((r) => (
                    <div key={`fl-${r.attendance_id}`}>
                      <span className="font-medium">{r.participant_name}</span>
                      {r.location_flag_reason && <span className="ml-2">— {r.location_flag_reason}</span>}
                    </div>
                  ))}
                </div>
              </div>
            )}

            <div className="flex items-center gap-2 mb-2 flex-wrap">
              <input className="eu-input text-xs py-1 w-48" placeholder="Search participant…"
                     aria-label="Search roster" value={rosterSearch}
                     onChange={(e) => setRosterSearch(e.target.value)} />
              <select className="eu-input text-xs py-1 w-auto" aria-label="Status filter" value={statusFilter}
                      onChange={(e) => setStatusFilter(e.target.value)}>
                <option value="">All statuses</option>
                {['Present','Late','Absent','Excused'].map((st) => <option key={st} value={st}>{st}</option>)}
              </select>
              {['all','flagged'].map((f) => (
                <button key={f} onClick={() => setFlagFilter(f)}
                        className={`text-[11px] px-2 py-1 rounded ${
                          flagFilter === f ? 'bg-maroon text-white' : 'bg-gray-100 text-gray-600'}`}>
                  {f === 'all' ? 'All' : 'Flagged only'}
                </button>
              ))}
            </div>

            <table className="w-full text-sm">
              <thead className="text-left text-xs text-gray-500 border-b">
                <tr><th className="py-2">Participant</th><th>Status</th><th>Method</th><th>Check-in</th><th>Check-out</th><th>Distance</th><th>Security</th>
                  {!readOnly && <th className="text-right">Correct</th>}</tr>
              </thead>
              <tbody>
                {records.map((r) => (
                  <tr key={r.attendance_id} className="border-b last:border-0">
                    <td className="py-2">
                      {r.participant_name}
                      {r.is_external && <span className="ml-2 eu-pill bg-gold-light text-maroon">Guest</span>}
                      {r.manually_corrected && (
                        <span className="ml-2 eu-pill bg-blue-100 text-blue-800" data-testid="corrected-badge"
                              title="An organizer manually recorded or corrected this attendance">Edited</span>
                      )}
                    </td>
                    <td>
                      <span className={`eu-pill ${
                        r.attendance_status === 'Present' ? 'bg-green-100 text-green-700'
                        : r.attendance_status === 'Late' ? 'bg-amber-100 text-amber-700' : 'bg-gray-100'}`}>
                        {r.attendance_status}
                      </span>
                    </td>
                    <td className="text-xs text-gray-500">{r.attendance_method}</td>
                    <td className="text-xs text-gray-500">{r.check_in_time ? new Date(r.check_in_time).toLocaleTimeString() : '—'}</td>
                    <td className="text-xs text-gray-500">{r.check_out_time ? new Date(r.check_out_time).toLocaleTimeString() : '—'}</td>
                    <td className="text-xs text-gray-500">{r.distance_meters ? `${r.distance_meters} m` : '—'}</td>
                    {/* FLAGGED IS NOT REJECTED. The check-in above stands as
                        recorded attendance; this column asks the organizer to
                        take a look, nothing more. */}
                    <td className="text-xs">
                      {r.location_flagged
                        ? <span className="eu-pill bg-amber-100 text-amber-800"
                                title={r.location_flag_reason || ''}>⚠ Review</span>
                        : <span className="text-gray-400">—</span>}
                    </td>
                    {!readOnly && (
                      <td className="text-right">
                        <button className="text-xs text-maroon hover:underline"
                                onClick={() => setCorrecting({ record: r,
                                  check_in: toLocalInput(r.check_in_time),
                                  check_out: toLocalInput(r.check_out_time),
                                  clear: false, status: r.attendance_status, reason: '' })}>
                          Correct
                        </button>
                      </td>
                    )}
                  </tr>
                ))}
                {records.length === 0 && (
                  <tr><td colSpan={8} className="py-6 text-center text-gray-400">
                    {(rosterMeta?.session_total ?? 0) === 0
                      ? 'No check-ins yet.'
                      : flagFilter === 'flagged' && !rosterQuery && !statusFilter
                        ? 'No check-ins are flagged for review.'
                        : 'No records match this search or filter.'}
                  </td></tr>
                )}
              </tbody>
            </table>
            {records.length > 0 && <Pagination meta={rosterMeta} onPage={setRosterPage} noun="records" />}

            {correcting && (
              <div className="mt-3 p-4 rounded-lg border border-blue-200 bg-blue-50 text-sm" data-testid="correct-panel">
                <p className="font-semibold mb-1">Correct attendance — {correcting.record.participant_name}</p>
                <p className="text-[11px] text-gray-600 mb-3">
                  Edits this record in place (no second record). Who, when, why and the before/after
                  values are kept in the audit log, and the roster marks the record as edited.
                </p>
                <div className="grid grid-cols-1 md:grid-cols-3 gap-2 mb-2">
                  <label className="text-xs">Check-in
                    <input type="datetime-local" className="eu-input text-xs" value={correcting.check_in}
                           onChange={(e) => setCorrecting({ ...correcting, check_in: e.target.value })} />
                  </label>
                  <label className="text-xs">Check-out
                    <input type="datetime-local" className="eu-input text-xs" value={correcting.check_out}
                           disabled={correcting.clear}
                           onChange={(e) => setCorrecting({ ...correcting, check_out: e.target.value })} />
                  </label>
                  <label className="text-xs">Status
                    <select className="eu-input text-xs" value={correcting.status}
                            onChange={(e) => setCorrecting({ ...correcting, status: e.target.value })}>
                      {['Present','Late','Absent','Excused'].map((st) => <option key={st} value={st}>{st}</option>)}
                    </select>
                  </label>
                </div>
                {correcting.record.check_out_time && (
                  <label className="flex items-center gap-2 text-xs mb-2">
                    <input type="checkbox" checked={correcting.clear}
                           onChange={(e) => setCorrecting({ ...correcting, clear: e.target.checked })} />
                    Remove the check-out (it was recorded by mistake)
                  </label>
                )}
                <input className="eu-input text-xs mb-2" placeholder="Reason for the correction (required)"
                       value={correcting.reason}
                       onChange={(e) => setCorrecting({ ...correcting, reason: e.target.value })} />
                <div className="flex justify-end gap-2">
                  <button className="eu-btn-ghost text-xs" onClick={() => setCorrecting(null)}>Cancel</button>
                  <button className="eu-btn-primary text-xs" disabled={correcting.reason.trim().length < 3}
                          onClick={saveCorrection}>Save correction</button>
                </div>
              </div>
            )}
          </div>
        )}
      </div>

      {!readOnly && (
      <div className="border rounded-xl p-6 h-fit">
        <h4 className="font-semibold mb-4">Create attendance session</h4>

        <label className="eu-label">Session name</label>
        <input className="eu-input mb-3" placeholder="Day 1 — Morning" value={form.session_name}
               onChange={(e) => setForm({ ...form, session_name: e.target.value })}/>

        <label className="eu-label">Starts</label>
        <input type="datetime-local" className="eu-input mb-3" value={form.session_start}
               onChange={(e) => setForm({ ...form, session_start: e.target.value })}/>

        <label className="eu-label">Ends</label>
        <input type="datetime-local" className="eu-input mb-3" value={form.session_end}
               onChange={(e) => setForm({ ...form, session_end: e.target.value })}/>

        <label className="eu-label">Grace (minutes)</label>
        <input type="number" min="0" className="eu-input mb-1" value={form.grace_minutes}
               onChange={(e) => setForm({ ...form, grace_minutes: +e.target.value })}/>
        <p className="text-[11px] text-gray-500 mb-4">After this, check-ins are Late.</p>

        <label className="flex items-center gap-2 text-sm mb-2">
          <input type="checkbox" checked={form.require_checkout}
                 onChange={(e) => setForm({ ...form, require_checkout: e.target.checked })}/>
          Require checking out as well as in
        </label>

        <label className="flex items-center gap-2 text-sm mb-1">
          <input type="checkbox" checked={form.require_geofence}
                 onChange={(e) => setForm({ ...form, require_geofence: e.target.checked })}/>
          Require the participant to be at the venue (location check)
        </label>
        <p className="text-[11px] text-gray-500 mb-4">
          Optional. Coordinates are inherited from the event's preset venue.
          Leave this off for QR-only attendance.
        </p>

        <button className="eu-btn-primary w-full" onClick={create}>Create session</button>
      </div>
      )}
    </div>
    </>
  )
}


/**
 * THE PAST-EVENT ATTENDANCE CARD - one for every mode.
 *
 * One figure: Present + Late for the selected session (liveStats
 * signed_in_count) over the registered total, labelled with the session it
 * belongs to, because the roster underneath is that session's. No second,
 * event-wide count beside it - that figure (people at one session or more)
 * belongs to the Narrative Report, where it is defined. The data model is
 * unchanged; this only chooses which metric this screen shows.
 */
export function PastAttendanceSummary({ live, sessionName, updating = null }) {
  if (!live) return null
  return (
    <div className="mb-4 px-4 py-3 rounded-lg bg-gray-50 border border-gray-200"
         data-testid="attendance-summary">
      <div className="text-sm text-gray-900 font-semibold">
        Attendance — Checked In: {live.signed_in_count}
        {live.expected_count ? ` / ${live.expected_count}` : ''}
      </div>
      {sessionName && (
        <p className="text-[11px] text-gray-500 mt-0.5" data-testid="attendance-summary-session">
          {sessionName}
        </p>
      )}
      {updating && (
        <p className="text-[11px] text-gray-500" data-testid="live-transport">{updating}</p>
      )}
    </div>
  )
}

/** The same card under the name the session view uses it by. */
export const SessionAttendanceSummary = PastAttendanceSummary
