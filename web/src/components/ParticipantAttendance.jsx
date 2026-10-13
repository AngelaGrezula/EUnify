import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import BrowserQrScanner from './BrowserQrScanner'
import { attendance } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { useToast } from './Toast'
import { useConfirm } from './ConfirmDialog'

/**
 * PARTICIPANT ATTENDANCE VIEW.
 *
 * Shows the event's attendance sessions and how to check in. It reuses the
 * existing GET /events/{id}/sessions endpoint - no new attendance API.
 *
 * Check-in itself happens by SCANNING the organizer's rotating QR. That
 * direction is fixed by design: the participant never generates a code and the
 * organizer never scans one.
 *
 * `api` LETS A GUEST USE THIS SAME SCREEN. It defaults to the university
 * attendance routes, so nothing changes for a participant; the guest event view
 * passes the guest routes instead. Both sets of routes are thin entrances to
 * the SAME AttendanceService, so what differs is the address, not the rules.
 * `statusFor` is injectable for the same reason: the university feed reports a
 * participant's records through /my-attendance, while the guest session list
 * already carries the guest's own record per session.
 */

/**
 * The server's own answer about whether a session is still open.
 *
 * `session_status` alone was the organizer's last instruction, so a session
 * they had opened manually still offered "Open for check-in" to participants
 * after its end time - and the check-in behind it was refused by the server.
 * `effective_status` is that instruction with the configured end time applied,
 * which is the same value the check-in endpoint itself uses.
 */
const statusOf = (s) => s?.effective_status ?? s?.session_status
export default function ParticipantAttendance({
  eventId, enabled,
  api = attendance,
  statusFor: statusForProp,
  checkedOutFor,
  // READ-ONLY: report each session's record and offer nothing to press. Used
  // for ONLINE events, whose attendance comes from the organizer's imported
  // meeting report - there is no code to scan and nothing to check out of.
  // Defaults to false, so every existing caller is unchanged.
  readOnly = false,
  // Guidance about how attendance is taken for this event, shown at the top of
  // the section it describes.
  note = null,
}) {
  const qc = useQueryClient()
  // The session the participant chose to check into. Kept here so it survives
  // opening and closing the scanner.
  const [scanning, setScanning] = useState(null)
  const [busy, setBusy] = useState(null)
  const toast = useToast()
  const confirm = useConfirm()

  /**
   * 6 - per-session check-out on the browser.
   *
   * Each session gets its OWN button, and the session name appears in the
   * confirmation, so there is no doubt which one is being closed out. Reuses
   * the existing POST /sessions/{id}/check-out - no new API.
   */
  const checkOut = async (session) => {
    if (busy) return
    const ok = await confirm({
      title: `Check out of ${session.session_name}?`,
      message: 'This records that you have left this session. You may not be able to check in again.',
      confirmLabel: 'Check out', destructive: true,
    })
    if (!ok) return
    setBusy(session.session_id)
    try {
      await api.checkOut(session.session_id)
      toast.success('Check-out successful.')
      qc.invalidateQueries({ queryKey: ['my-attendance'] })
      qc.invalidateQueries({ queryKey: ['sessions', eventId] })
    } catch (e) {
      toast.error(errorMessage(e))
      // THE SERVER IS THE AUTHORITY, including when it refuses. A rejected
      // check-out (ALREADY_CHECKED_OUT, say, from a stale tab) means this view
      // is out of date, so it is resynced rather than left showing an action
      // the server will not honour.
      qc.invalidateQueries({ queryKey: ['my-attendance'] })
      qc.invalidateQueries({ queryKey: ['sessions', eventId] })
    }
    finally { setBusy(null) }
  }
  const { data: sessions = [], isLoading } = useQuery({
    queryKey: ['sessions', eventId],
    queryFn: async () => (await api.sessions(eventId)).data.data,
    enabled: !!eventId && enabled,
  })

  // Only the university feed has a /my-attendance endpoint. A caller that
  // supplies its own statusFor does not need it, so it is not requested.
  const { data: mine = [] } = useQuery({
    queryKey: ['my-attendance'],
    queryFn: async () => (await attendance.mine()).data.data,
    enabled: !statusForProp,
  })

  if (!enabled) return (
    <p className="text-sm text-gray-500">Attendance is not being taken for this event.</p>
  )
  if (isLoading) return <p className="text-sm text-gray-400">Loading sessions…</p>
  const noteBox = note && (
    <div className="rounded-lg bg-blue-50 border border-blue-200 p-4 text-sm text-blue-900 mb-4"
         data-testid="attendance-note">
      {note}
    </div>
  )

  if (sessions.length === 0) return (
    <div className="max-w-2xl">
      {readOnly && <h3 className="font-semibold mb-1">Attendance</h3>}
      {noteBox}
      <p className="text-sm text-gray-500">
        {readOnly
          ? 'Nothing recorded yet. Your attendance appears here once the organizer has imported the meeting report.'
          : 'The organizer has not opened an attendance session for this event yet.'}
      </p>
    </div>
  )

  /**
   * The viewer's own record for a session.
   *
   * MATCHED ON session_id, which /my-attendance now reports. It previously had
   * to compare the session NAME and event title as strings, because the id was
   * not in the payload - two sessions sharing a name would confuse that, and a
   * record could be read against the wrong session. The name comparison is kept
   * only as a fallback for a response that predates the id.
   */
  const recordFor = (s) => mine.find((m) => m.session_id === s.session_id)
    ?? mine.find((m) => m.session_id == null
                     && m.session_name === s.session_name && m.event_title)

  const statusFor = statusForProp ?? ((s) => recordFor(s)?.attendance_status)

  /**
   * CHECK-OUT IS ONE-TIME, so once it is recorded the action is replaced by the
   * fact. A caller may answer this itself (the guest session list carries the
   * guest's own record), and otherwise it is read from /my-attendance.
   *
   * This is presentation only. The server refuses a second check-out with
   * ALREADY_CHECKED_OUT whatever the client shows.
   */
  const checkedOut = checkedOutFor ?? ((s) => !!recordFor(s)?.check_out_time)

  return (
    <div className="max-w-2xl">
      <h3 className="font-semibold mb-1">Attendance</h3>
      <p className="text-[11px] text-gray-500 mb-4">
        {readOnly
          ? 'This is an online event, so there is no code to scan. Each session shows what the organizer\u2019s meeting report recorded.'
          : 'Check in by scanning the code the organizer is displaying, or by entering the short code shown beneath it.'}
      </p>
      {noteBox}

      <div className="space-y-3">
        {sessions.map((s) => {
          const status = statusFor(s)
          return (
            <div key={s.session_id} className="border rounded-xl p-4">
              <div className="flex items-start justify-between">
                <div>
                  <h4 className="font-semibold text-sm">{s.session_name}</h4>
                  <p className="text-xs text-gray-500 mt-1">
                    {new Date(s.session_start).toLocaleString()} &rarr;{' '}
                    {new Date(s.session_end).toLocaleTimeString()}
                  </p>
                  {s.require_geofence && (
                    <p className="text-[11px] text-blue-700 mt-1">
                      This session also checks that you are at the venue.
                    </p>
                  )}
                </div>
                <div className="flex flex-col items-end gap-1.5">
                  {status
                    ? <span className={`eu-pill ${
                        status === 'Present' ? 'bg-green-100 text-green-700'
                        : status === 'Late'  ? 'bg-amber-100 text-amber-700'
                        : 'bg-gray-100 text-gray-600'}`}>{status}</span>
                    : readOnly
                      /* With nothing to press, "Open for check-in" would be an
                         invitation that does not exist. */
                      ? <span className="eu-pill bg-gray-100 text-gray-600">Not recorded</span>
                      : <span className={`eu-pill ${
                        statusOf(s) === 'Open' ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-600'}`}>
                        {statusOf(s) === 'Open' ? 'Open for check-in' : statusOf(s)}
                      </span>}
                </div>
              </div>

              {/* 6 - already checked in and this session wants a check-out.
                  Once the check-out is recorded the action is replaced by the
                  fact, so the button cannot be pressed twice. `checkedOutFor` is
                  optional: a caller that does not supply it behaves exactly as
                  before, which keeps the university participant unchanged. */}
              {!readOnly && status && s.require_checkout && (
                <div className="mt-3 pt-3 border-t">
                  {checkedOut(s) ? (
                    <p className="text-sm text-gray-600">
                      You have checked out of <b>{s.session_name}</b>.
                    </p>
                  ) : (
                    <>
                      <button className="eu-btn-ghost text-sm w-full"
                              disabled={busy === s.session_id}
                              onClick={() => checkOut(s)}>
                        {busy === s.session_id ? 'Checking out…' : 'Check out'}
                      </button>
                      <p className="text-[11px] text-gray-500 mt-1.5">
                        Checking out of <b>{s.session_name}</b> only.
                      </p>
                    </>
                  )}
                </div>
              )}

              {!readOnly && statusOf(s) === 'Open' && !status && (
                <div className="mt-3 pt-3 border-t">
                  {/* Browser fallback: scan from this device, or type the short
                      code. Both go through the same check-in endpoint the
                      mobile app uses. */}
                  <button className="eu-btn-primary text-sm w-full"
                          onClick={() => setScanning(s)}>
                    Check in to this session
                  </button>
                  <p className="text-[11px] text-gray-500 mt-2">
                    Scan the organizer&rsquo;s QR with this device&rsquo;s camera, or enter the
                    short code shown beneath it. The mobile app works too.
                  </p>
                </div>
              )}
            </div>
          )
        })}
      </div>

      {scanning && (
        <BrowserQrScanner
          session={scanning}
          checkIn={api.checkIn}
          onClose={() => setScanning(null)}
          onSuccess={() => {
            // Refresh so the session card shows the recorded status.
            qc.invalidateQueries({ queryKey: ['my-attendance'] })
            qc.invalidateQueries({ queryKey: ['sessions', eventId] })
          }}
        />
      )}
    </div>
  )
}
