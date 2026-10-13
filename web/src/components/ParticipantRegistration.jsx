import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { events } from '../api/endpoints'
import { errorMessage } from '../api/client'

/**
 * PARTICIPANT REGISTRATION — web.
 *
 * Reuses the existing POST /events/{id}/register and DELETE .../register.
 * The button only appears when registration is genuinely possible: the event is
 * published, registration is enabled, and the window is open.
 *
 * Cancelling is blocked once the event has started or the window has closed —
 * the server enforces that too, so this only avoids offering an action that
 * would be refused.
 */
export default function ParticipantRegistration({ event }) {
  const qc = useQueryClient()
  const [error, setError] = useState(null)
  const [busy, setBusy] = useState(false)
  const [confirmCancel, setConfirmCancel] = useState(false)

  if (!event?.enable_registration) return null

  const now = new Date()
  const opensAt  = event.registration_start ? new Date(event.registration_start) : null
  const closesAt = event.registration_end ? new Date(event.registration_end) : null

  const windowOpen  = (!opensAt || now >= opensAt) && (!closesAt || now <= closesAt)
  const eventLive   = ['Ongoing','Completed','Cancelled','Archived'].includes(event.event_status)
  const publishable = event.event_status === 'Published'
  const full = event.participant_limit && (event.registered_count ?? 0) >= event.participant_limit

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['event', String(event.event_id)] })
    qc.invalidateQueries({ queryKey: ['events'] })
  }

  const act = async (fn) => {
    setBusy(true); setError(null)
    try { await fn(); setConfirmCancel(false); refresh() }
    catch (e) { setError(errorMessage(e)); setConfirmCancel(false) }
    finally { setBusy(false) }
  }

  return (
    <div className="eu-card p-4 bg-gray-50 border mb-4">
      <h4 className="font-semibold text-sm mb-1">Registration</h4>
      <p className="text-[11px] text-gray-500 mb-3">
        {event.registered_count ?? 0}
        {event.participant_limit ? ` / ${event.participant_limit}` : ''} registered
        {closesAt && ` · closes ${closesAt.toLocaleString()}`}
      </p>

      {error && <div className="mb-3 p-2 rounded-lg bg-red-50 text-red-700 text-xs">{error}</div>}

      {event.is_registered ? (
        <>
          <div className="rounded-lg bg-green-50 border border-green-200 px-3 py-2 text-sm text-green-900 mb-2">
            &#10003; You are registered for this event.
          </div>

          {!eventLive && windowOpen ? (
            confirmCancel ? (
              <div className="rounded-lg bg-red-50 border border-red-200 p-3">
                <p className="text-xs text-red-900 mb-2">
                  Cancel your registration? You may lose your slot if the event fills up.
                </p>
                <div className="flex gap-2">
                  <button className="eu-btn-ghost text-xs" disabled={busy}
                          onClick={() => setConfirmCancel(false)}>Keep it</button>
                  <button className="eu-btn text-xs bg-red-600 text-white hover:bg-red-700" disabled={busy}
                          onClick={() => act(() => events.cancelRegistration(event.event_id))}>
                    Cancel registration
                  </button>
                </div>
              </div>
            ) : (
              <button className="eu-btn-ghost text-xs" disabled={busy}
                      onClick={() => setConfirmCancel(true)}>Cancel registration</button>
            )
          ) : (
            <p className="text-[11px] text-gray-500">
              {eventLive
                ? 'The event has started, so registration can no longer be cancelled.'
                : 'The registration period has ended, so registration can no longer be cancelled.'}
            </p>
          )}
        </>
      ) : !publishable ? (
        <p className="text-[11px] text-gray-500">Registration is not open for this event.</p>
      ) : !windowOpen ? (
        <p className="text-[11px] text-gray-500">
          {opensAt && now < opensAt
            ? `Registration opens ${opensAt.toLocaleString()}.`
            : 'Registration has closed.'}
        </p>
      ) : full ? (
        <p className="text-[11px] text-gray-500">This event is full.</p>
      ) : (
        <button className="eu-btn-primary text-sm" disabled={busy}
                onClick={() => act(() => events.register(event.event_id))}>
          {busy ? 'Registering…' : 'Register for this event'}
        </button>
      )}
    </div>
  )
}
