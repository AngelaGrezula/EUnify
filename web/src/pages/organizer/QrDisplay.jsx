import { useParams, useNavigate, useLocation } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { QRCodeSVG } from 'qrcode.react'
import { useEffect, useState } from 'react'
import { Maximize2 } from 'lucide-react'
import { attendance } from '../../api/endpoints'
import { errorCode, errorMessage } from '../../api/client'
import { useLiveEventData } from '../../hooks/useLiveEventData'

/**
 * ORGANIZER QR DISPLAY — the screen shown on a laptop or projector.
 *
 * The ROTATING code lives here, on the organizer's screen. Participants scan
 * it with the mobile app. There is no participant-generated code anywhere in
 * this system, and the organizer never scans anything.
 *
 * The QR image and the six-character short code are two representations of the
 * SAME token, so they always rotate together.
 */

/** The session is over or shut: no further code will ever be issued for it. */
const over = (e) => ['SESSION_EXPIRED', 'SESSION_NOT_OPEN'].includes(errorCode(e))
export default function QrDisplay() {
  const { sessionId } = useParams()
  const navigate = useNavigate()
  const location = useLocation()
  const [fullscreen, setFullscreen] = useState(false)
  const [remaining, setRemaining]   = useState(0)

  // Poll for the current token. The interval follows the session's own
  // rotation setting, so the screen never displays an expired code.
  //
  // ONCE THE SESSION ENDS, THE SERVER STOPS ISSUING CODES. React Query keeps
  // the last successful payload on an error, so without this the projector
  // would have gone on showing a code that no longer works: the server refuses
  // check-ins against an expired session, and this screen said nothing. The
  // refusal is now displayed and the polling stops.
  const { data: qr, error } = useQuery({
    queryKey: ['session-qr', sessionId],
    queryFn: async () => (await attendance.qr(sessionId)).data.data,
    refetchInterval: (q) => (over(q.state.error) ? false
      : ((q.state.data?.rotation_seconds ?? 60) * 1000) / 2),
    retry: (count, e) => !over(e) && count < 1,
  })

  const { data: live } = useLiveEventData(sessionId)

  // Local countdown so the number ticks smoothly between polls.
  useEffect(() => {
    if (!qr) return
    setRemaining(qr.seconds_remaining)
    const t = setInterval(() => setRemaining((r) => Math.max(0, r - 1)), 1000)
    return () => clearInterval(t)
  }, [qr])

  /**
   * BACK TO ATTENDANCE - back to the event's ATTENDANCE tab.
   *
   * This used to be navigate(-1). That returned to /events/{id}, and because
   * the form's tab was local state seeded from ?tab= only on mount, the
   * organizer landed on Details every time. The route now names the tab
   * explicitly, using the same ?tab= deep link the events list already uses.
   *
   * The id comes from the navigation state set when the session was opened,
   * falling back to the QR payload so a refreshed projector screen still
   * returns correctly. Only if neither is available do we fall back to
   * history.
   */
  const eventId = location.state?.eventId ?? qr?.event_id

  const backToAttendance = () => {
    if (eventId) navigate(`/events/${eventId}?tab=Attendance`)
    else navigate(-1)
  }

  if (over(error)) return (
    <div className="max-w-lg">
      <button onClick={backToAttendance} className="text-sm text-gray-500 hover:text-maroon mb-4">
        ← Back to attendance
      </button>
      <div className="border rounded-xl p-8 text-center" role="alert" data-testid="session-over">
        <h2 className="text-lg font-semibold mb-2">This session is no longer open</h2>
        <p className="text-sm text-gray-600">{errorMessage(error)}</p>
        <p className="text-xs text-gray-500 mt-3">
          Attendance already recorded is kept. Anyone who attended but was not
          scanned can still be recorded from the Attendance tab using Manual
          entry, which records who added them and why.
        </p>
      </div>
    </div>
  )

  if (!qr) return <p className="text-gray-400">Opening session…</p>

  const size = fullscreen ? 460 : 260

  return (
    <div className={fullscreen ? 'fixed inset-0 bg-white z-50 flex flex-col items-center justify-center' : ''}>
      {!fullscreen && (
        <button onClick={backToAttendance} className="text-sm text-gray-500 hover:text-maroon mb-4">
          ← Back to attendance
        </button>
      )}

      <div className="flex flex-col items-center">
        <h2 className="text-xl font-semibold mb-4">Scan to check in</h2>

        <div className="border-4 border-maroon rounded-xl p-4 bg-white">
          {/* The QR encodes the CURRENT token value only. */}
          <QRCodeSVG value={qr.token_value} size={size} level="M" />
        </div>

        <p className="text-sm text-gray-500 mt-5">No camera? Enter this code in the app:</p>
        <div className="text-4xl font-bold tracking-[0.3em] text-maroon my-2 font-mono">
          {qr.short_code}
        </div>

        <p className="text-xs text-gray-400">
          This code changes every {qr.rotation_seconds} seconds — refreshing in {remaining}s
        </p>

        <button onClick={() => setFullscreen((f) => !f)}
                className="mt-4 text-sm text-maroon hover:underline flex items-center gap-1.5">
          <Maximize2 size={14}/> {fullscreen ? 'Exit full screen' : 'Full screen for projector'}
        </button>

        {live && (
          <div className="mt-8 px-6 py-3 rounded-xl bg-green-50 border border-green-200 flex items-center gap-3">
            <span className="w-2 h-2 rounded-full bg-green-600 animate-pulse"/>
            {/* Same wording as the Attendance tab's indicator, so the
                projector and the organizer's screen agree. */}
            <span className="text-sm text-green-900 font-semibold">
              Live Attendance — Checked In: {live.signed_in_count}
              {live.expected_count ? ` / ${live.expected_count}` : ''}
            </span>
            <span className="text-xs text-green-700">
              ({live.present_count} present, {live.late_count} late)
            </span>
          </div>
        )}
      </div>
    </div>
  )
}
