import { useState } from 'react'
import { events } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { useToast } from './Toast'
import { useConfirm } from './ConfirmDialog'

/**
 * WHAT EACH ACTION ASKS BEFORE IT RUNS.
 *
 * Kept as data so the question, the body and the button label for a lifecycle
 * change live in one place. `destructive` picks the red treatment, and
 * `cancelLabel` stops a cancellation dialog reading "Cancel / Cancel".
 */
const CONFIRMATION = {
  delete:      (status) => ({
    title: status === 'Draft' ? 'Delete this draft event?' : 'Delete this event?',
    message: 'This cannot be undone from the interface. If any records depend on it, '
           + 'the server will refuse.',
    confirmLabel: 'Delete event', cancelLabel: 'Keep event', destructive: true,
  }),
  'Cancelled': () => ({
    title: 'Cancel this event?',
    message: 'Participants will see the event as Cancelled. This cannot be reversed.',
    confirmLabel: 'Cancel event', cancelLabel: 'Keep event', destructive: true,
  }),
  'On-Hold':   () => ({
    title: 'Put this event on hold?',
    message: 'It stops appearing as an active event until you resume it.',
    confirmLabel: 'Put on hold', cancelLabel: 'Keep it active',
  }),
  'Published': () => ({
    title: 'Resume this event?',
    message: 'It becomes visible and active again for its audience.',
    confirmLabel: 'Resume event',
  }),
  'Completed': () => ({
    title: 'Mark this event completed?',
    message: 'It becomes read-only, and any draft survey may open for responses.',
    confirmLabel: 'Mark completed',
  }),
}

/**
 * Organizer lifecycle actions for an existing event.
 *
 * Uses the EXISTING POST /events/{id}/status endpoint and the transitions the
 * backend already allows:
 *
 *   Draft      -> Published | Cancelled        (+ Delete, see below)
 *   Published  -> Ongoing | On-Hold | Cancelled
 *   On-Hold    -> Published | Cancelled
 *   Ongoing    -> Completed | On-Hold
 *   Completed  -> Archived
 *   Cancelled  -> Archived
 *
 * Delete uses the existing DELETE /events/{id}. The backend soft-deletes and
 * applies its own authorization and history rules - this only surfaces the
 * action for a Draft, where nothing depends on the event yet.
 *
 * Every destructive action asks for confirmation first, and confirming sends
 * exactly one request.
 *
 * THE CONFIRMATION IS A CENTRED MODAL, NOT AN INLINE PANEL. This used to render
 * its question as a full-width strip inside the action bar, and the event form
 * rendered its own strips for Publish, Cancel and Put on hold from separate
 * booleans - so several could stand open at once, down the page, with the form
 * still live underneath. Everything now goes through the shared confirm()
 * dialog, which holds a single dialog at provider level: one at a time, and the
 * newest replaces the previous one. The requests, the endpoints and the
 * authorization are untouched.
 */
export default function EventLifecycleActions({ saved, onChanged, onError, navigate }) {
  const [busy, setBusy] = useState(false)
  const toast = useToast()
  const confirm = useConfirm()

  if (!saved?.event_id) return null
  const status = saved.event_status

  const act = async (next) => {
    if (busy) return
    if (! await confirm(CONFIRMATION[next](status))) return   // dismissed: nothing is sent

    setBusy(true); onError?.(null)
    try {
      const { data } = await events.status(saved.event_id, next)
      onChanged?.(data.data)
      toast.success({
        'On-Hold':  'Event put on hold.',
        'Published':'Event resumed.',
        'Completed':'Event marked completed.',
        'Cancelled':'Event cancelled.',
      }[next] ?? 'Event updated.')
    } catch (e) { onError?.(errorMessage(e)) }
    finally { setBusy(false) }
  }

  const remove = async () => {
    if (busy) return
    if (! await confirm(CONFIRMATION.delete(status))) return   // dismissed: nothing is sent

    setBusy(true); onError?.(null)
    try {
      await events.remove(saved.event_id)
      toast.success('Event deleted.')
      navigate('/events')
    } catch (e) { onError?.(errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <div className="mr-auto flex flex-wrap items-center gap-2">
      {/* A1 - every state change is confirmed, because each one is visible to
          participants. Opening a form is never confirmed. */}
      {status === 'Published' && (
        <button className="eu-btn-ghost text-xs" disabled={busy}
                onClick={() => act('On-Hold')}>Put On Hold</button>
      )}
      {status === 'On-Hold' && (
        <button className="eu-btn-ghost text-xs" disabled={busy}
                onClick={() => act('Published')}>Resume (Publish)</button>
      )}
      {status === 'Ongoing' && (
        <button className="eu-btn-ghost text-xs" disabled={busy}
                onClick={() => act('Completed')}>Mark Completed</button>
      )}
      {['Published', 'On-Hold'].includes(status) && (
        <button className="text-xs text-red-600 hover:underline px-2" disabled={busy}
                onClick={() => act('Cancelled')}>Cancel Event</button>
      )}

      {/* A2 / A6 - a Draft, or a finished event created by mistake, can be
          deleted by authorised staff. The backend still applies its own
          history protections and refuses if records depend on it. */}
      {['Draft', 'Completed', 'Cancelled', 'Archived'].includes(status) && (
        <button className="text-xs text-red-600 hover:underline px-2" disabled={busy}
                onClick={remove}>
          {status === 'Draft' ? 'Delete Draft' : 'Delete Event'}
        </button>
      )}
      {/* No inline confirmation panel is rendered here any more - the question
          is the shared centred modal, raised by act() and remove() above. */}
    </div>
  )
}
