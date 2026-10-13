import { Users } from 'lucide-react'
import { eventStatusDisplay, attendanceOutcome } from '../lib/eventLifecycle'

/**
 * THE event card, shared by the participant Events tab and the guest Events
 * tab.
 *
 * Lifted out of EventList unchanged - same date block, same status and mode
 * pills, same footer rule - so a guest browses the institution's events in the
 * institution's own card rather than a lookalike. Callers vary only the footer,
 * because that is the one region whose contents genuinely differ by audience:
 * staff see a registration count and edit shortcuts, a participant sees a
 * register button, a guest sees their own participation state.
 */

export const STATUS_STYLE = {
  Ongoing:   'bg-green-100 text-green-700',
  Published: 'bg-blue-100 text-blue-700',
  'On-Hold': 'bg-amber-100 text-amber-700',
  Draft:     'bg-gray-100 text-gray-600',
  Completed: 'bg-gray-100 text-gray-600',
  Cancelled: 'bg-red-100 text-red-700',
  Archived:  'bg-gray-100 text-gray-600',
  // Not a stored status: the participant-facing label for an event whose end
  // time has passed while its stored status has not caught up.
  Ended:     'bg-gray-100 text-gray-600',
}

/**
 * The event's status pill.
 *
 * `effective` is for PARTICIPANT AND GUEST views: the pill then follows the
 * shared lifecycle (lib/eventLifecycle), so an event past its end time reads
 * ENDED rather than a green ONGOING. Staff views leave it off and see the
 * stored status they manage, exactly as before.
 */
export function EventStatusPill({ event, effective = false }) {
  const stored = event?.event_status ?? ''
  if (!effective) {
    return (
      <span className={`eu-pill ${STATUS_STYLE[stored] || 'bg-gray-100'}`}>
        {stored.toUpperCase()}
      </span>
    )
  }
  const { label } = eventStatusDisplay(event)
  const key = label === 'ENDED' ? 'Ended' : stored
  return <span className={`eu-pill ${STATUS_STYLE[key] || 'bg-gray-100'}`}>{label}</span>
}

/**
 * ATTENDED / NOT ATTENDED on a finished event, from the server's my_attended.
 * Renders nothing before the event ends, or where the event took no attendance.
 */
export function AttendanceOutcomeBadge({ event }) {
  const outcome = attendanceOutcome(event)
  if (outcome === 'ATTENDED') {
    return <span className="eu-pill bg-gray-100 text-gray-700">ATTENDED</span>
  }
  if (outcome === 'NOT_ATTENDED') {
    return <span className="eu-pill bg-gray-50 text-gray-500 border">NOT ATTENDED</span>
  }
  return null
}

export default function EventCard({
  event,
  locked = false,
  onOpen,
  headerExtra = null,
  subtitle = null,
  footer = null,
  // Participant and guest callers pass true; see EventStatusPill.
  effectiveStatus = false,
}) {
  const e = event
  const d = new Date(e.start_datetime)

  return (
    <div role="button" tabIndex={0}
         onClick={() => { if (!locked && onOpen) onOpen(e) }}
         onKeyDown={(ev) => {
           if (ev.key === 'Enter' && !locked && onOpen) onOpen(e)
         }}
         className={`eu-card overflow-hidden transition ${
           locked ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer hover:shadow-lg'}`}>
      <div className="p-5 flex items-start justify-between">
        <div className="text-center border rounded-lg px-3 py-2">
          <div className="text-xl font-bold text-maroon">{d.getDate()}</div>
          <div className="text-[10px] uppercase text-gray-500">
            {d.toLocaleString('en-US', { month: 'short' })}
          </div>
        </div>
        <div className="flex flex-col items-end gap-1.5">
          {headerExtra}
          <EventStatusPill event={e} effective={effectiveStatus} />
          <span className="eu-pill bg-gray-50 text-gray-600 border">
            {e.event_mode === 'On-Ground' ? '● ON-GROUND'
              : e.event_mode === 'Online' ? '● ONLINE' : '● HYBRID'}
          </span>
        </div>
      </div>

      <div className="px-5 pb-4">
        <h3 className="font-semibold mb-2">{e.title}</h3>
        {subtitle}
        <p className="text-xs text-gray-500">{d.toISOString().slice(0, 10)}</p>
      </div>

      {footer && (
        <div className="px-5 py-3 border-t flex items-center justify-between">
          {footer}
        </div>
      )}
    </div>
  )
}

/** The staff footer: registration count. Kept here beside the card it belongs to. */
export function StaffRegistrationCount({ event }) {
  return (
    <span className="text-xs flex items-center gap-1.5 text-gray-700">
      <Users size={13} className="text-gold"/>
      {event.enable_registration
        ? <>Registered: <b>{event.registered_count ?? 0}</b>
            {event.participant_limit ? <> / {event.participant_limit}</> : null}</>
        : <span className="text-gray-500">Open attendance (no registration)</span>}
    </span>
  )
}
