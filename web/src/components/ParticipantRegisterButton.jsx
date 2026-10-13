import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { events } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { useToast } from './Toast'

/**
 * B1 — Register / Registered, shown on the participant's event CARD.
 *
 * Registration lives on the listing so a participant never has to open the
 * event just to sign up. Reuses the existing endpoints.
 *
 * BOTH CONDITIONS ARE THE SERVER'S: `registration_open` decides whether
 * Register appears and `can_cancel_registration` decides whether Cancel does.
 * Both follow the organizer's registration period rather than the event's
 * lifecycle, so an event already under way still registers and cancels while
 * its window is open.
 */
export default function ParticipantRegisterButton({ event }) {
  const qc = useQueryClient()
  const toast = useToast()
  const [busy, setBusy] = useState(false)
  const [confirming, setConfirming] = useState(false)

  if (!event?.enable_registration) return null
  // F - not a target participant: no registration path at all.
  if (event.can_participate === false) {
    return <span className="text-xs text-gray-400">🔒 Not open to you</span>
  }

  // registration_start is read ONLY to word the refusal — "not open yet" reads
  // better than "closed" before the opening time. It does not decide anything:
  // the decision is `registration_open` below, and if these two ever disagreed
  // the message would be slightly off while the behaviour stayed correct.
  const now = new Date()
  const opensAt = event.registration_start ? new Date(event.registration_start) : null
  const full = event.participant_limit && (event.registered_count ?? 0) >= event.participant_limit

  const run = async (fn, message) => {
    if (busy) return                 // one request per click, never two
    setBusy(true)
    try {
      await fn()
      toast.success(message)
      qc.invalidateQueries({ queryKey: ['events'] })
      // The control now also appears on the event's own Details tab, which
      // reads ['event', id]. Without this the button would report success and
      // then go on showing "Register", because only the LISTING was refreshed.
      qc.invalidateQueries({ queryKey: ['event', String(event.event_id)] })
      qc.invalidateQueries({ queryKey: ['event', event.event_id] })
    } catch (e) { toast.error(errorMessage(e)) }
    finally { setBusy(false); setConfirming(false) }
  }

  if (event.is_registered) {
    // WHETHER CANCELLING IS STILL ALLOWED IS THE SERVER'S ANSWER, AND ONLY THE
    // SERVER'S.
    //
    // There is no local fallback any more, deliberately. Every version this
    // component has carried was wrong in a different way — one required the
    // registration window to have OPENED, which the rule does not care about;
    // the next treated any Ongoing event as uncancellable, which the rule no
    // longer does. `can_cancel_registration` is
    // EventService::cancellationBlockReason, reported on every event, so there
    // is nothing left here to drift.
    //
    // A response without the field hides the action rather than guessing: the
    // server would refuse anyway, and hiding is the safe way to be wrong.
    const cancellable = !!event.can_cancel_registration
    return confirming ? (
      <span className="flex items-center gap-1.5">
        <button className="text-xs text-gray-500 hover:underline" disabled={busy}
                onClick={() => setConfirming(false)}>Keep</button>
        <button className="text-xs text-red-600 font-semibold hover:underline" disabled={busy}
                onClick={() => run(() => events.cancelRegistration(event.event_id),
                                   'Registration cancelled.')}>
          Confirm cancel
        </button>
      </span>
    ) : (
      <span className="flex items-center gap-2">
        <span className="eu-pill bg-green-100 text-green-700">&#10003; Registered</span>
        {cancellable && (
          <button className="text-xs text-gray-500 hover:text-red-600 hover:underline"
                  onClick={() => setConfirming(true)}>Cancel</button>
        )}
      </span>
    )
  }

  // THE WINDOW IS THE SERVER'S ANSWER, AND ONLY THE SERVER'S.
  //
  // `registration_open` is EventService::registrationWindowBlockReason -
  // registration enabled, the event in a registerable status, the opening time
  // reached and the closing time not passed - so this control offers Register
  // exactly when the API would accept one.
  //
  // THERE IS NO LOCAL FALLBACK, deliberately. A fallback is a second copy of
  // the rule, and every copy this component has carried eventually disagreed
  // with the server: one demanded the window had opened when the rule did not
  // care, another treated any Ongoing event as closed when the rule no longer
  // does. A response without the field therefore HIDES the action rather than
  // recomputing it - the server would refuse anyway, and hiding is the safe way
  // to be wrong. This mirrors `can_cancel_registration` directly above.
  if (!event.registration_open) {
    return <span className="text-xs text-gray-400">
      {opensAt && now < opensAt ? 'Registration not open yet' : 'Registration closed'}
    </span>
  }
  if (full) return <span className="text-xs text-gray-400">Event full</span>

  return (
    <button className="eu-btn-primary text-xs py-1.5 px-3" disabled={busy}
            onClick={() => run(() => events.register(event.event_id), 'You are registered.')}>
      {busy ? 'Registering…' : 'Register'}
    </button>
  )
}
