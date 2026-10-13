import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import { guest } from '../../api/endpoints'
import EventCalendar from '../../components/EventCalendar'

/**
 * GUEST DASHBOARD — the participant Dashboard with guest data.
 *
 * It renders the SAME EventCalendar component the participant dashboard uses,
 * so the month grid, the category colours, the multi-day rule and the legend
 * filter are literally the same code rather than a guest-flavoured copy.
 *
 * The "Your participation" summary that used to sit beside the calendar has
 * been REMOVED while that section is reviewed separately. It is not relocated
 * anywhere else on this page.
 *
 * DISCOVERY IS WIDER THAN PARTICIPATION HERE, deliberately. The calendar shows
 * every event the guest may SEE — including a Public event whose organizer
 * turned external participation off. That event is still openable, because a
 * public university event should be readable by the public; what it does not
 * get is a join action. The server decides both, and this screen renders the
 * answer rather than re-deriving it.
 */
export default function GuestDashboard() {
  const navigate = useNavigate()
  const [cursor, setCursor] = useState(new Date())

  const from = new Date(cursor.getFullYear(), cursor.getMonth(), 1)
  const to   = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0, 23, 59)

  const { data: cal } = useQuery({
    queryKey: ['guest-calendar', from.toISOString()],
    queryFn: async () =>
      (await guest.calendar({ from: from.toISOString(), to: to.toISOString() })).data.data,
  })

  const { data: dash } = useQuery({
    queryKey: ['guest-dashboard'],
    queryFn: async () => (await guest.dashboard()).data.data,
  })

  const awaiting = (dash?.past ?? []).filter(
    (e) => (e.survey && e.survey.eligible && !e.survey.already_submitted)
        || (e.certificate?.enabled && e.certificate.eligible))

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon">Dashboard Overview</h1>
      <p className="text-gray-500 mb-6">Welcome to the Centralized Event Calendar.</p>

      <EventCalendar
        events={cal?.events ?? []}
        categories={cal?.categories ?? []}
        cursor={cursor}
        onCursorChange={setCursor}
        /* Every discoverable event opens. Participation is a separate question
           and is answered inside the details view. */
        onOpenEvent={(e) => navigate(`/guest/events/${e.event_id}`)}
        legendNote="Event categories used across university events.">

        {/* The actions a guest would otherwise have to hunt for, surfaced the
            way Recent Announcements is surfaced for a participant. */}
        <div className="eu-card p-6">
          <h3 className="font-semibold mb-4">Needs your attention</h3>
          {awaiting.length === 0 && (
            <p className="text-sm text-gray-400">Nothing waiting on you.</p>
          )}
          <div className="space-y-3 max-h-72 overflow-y-auto">
            {awaiting.map((e) => (
              <button key={e.event_id}
                      onClick={() => navigate(`/guest/events/${e.event_id}`)}
                      className="w-full text-left border rounded-lg p-3 hover:border-maroon/40 transition">
                <div className="text-sm font-medium">{e.title}</div>
                <div className="text-[11px] text-gray-600">
                  {e.survey && e.survey.eligible && !e.survey.already_submitted && 'Survey available'}
                  {e.survey && e.survey.eligible && !e.survey.already_submitted
                    && e.certificate?.eligible && ' · '}
                  {e.certificate?.enabled && e.certificate.eligible && 'Certificate ready'}
                </div>
              </button>
            ))}
          </div>
        </div>
      </EventCalendar>
    </div>
  )
}
