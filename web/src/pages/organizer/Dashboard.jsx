import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import FloatingCreateButton from '../../components/FloatingCreateButton'
import { events, notifications } from '../../api/endpoints'
import { useAuth } from '../../hooks/useAuth'
import EventCalendar, { pad } from '../../components/EventCalendar'

/**
 * Dashboard Overview - reproduces the approved layout: a month calendar grid,
 * a "Calendars Legend" panel, a Recent Announcements feed, and a gold circular
 * FAB for the primary create action.
 *
 * The calendar grid and legend now live in components/EventCalendar so the
 * guest dashboard renders the SAME calendar rather than a simplified copy.
 * Behaviour here is unchanged: staff still open any event and still get the
 * click-a-day shortcut into Create Event.
 */
export default function Dashboard() {
  const navigate = useNavigate()
  const { hasRole } = useAuth()

  // The month is owned here because the calendar feed is fetched one month at
  // a time, exactly as before: stepping to another month refetches it.
  const [cursor, setCursor] = useState(new Date())
  const from = new Date(cursor.getFullYear(), cursor.getMonth(), 1)
  const to   = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0, 23, 59)

  const { data: monthEvents = [] } = useQuery({
    queryKey: ['calendar', from.toISOString()],
    queryFn: async () =>
      (await events.calendar({ from: from.toISOString(), to: to.toISOString() })).data.data,
  })

  const { data: ref } = useQuery({
    queryKey: ['event-reference'],
    queryFn: async () => (await events.reference()).data.data,
  })
  const categories = ref?.categories ?? []

  const { data: feed = [] } = useQuery({
    queryKey: ['announcements'],
    queryFn: async () => (await notifications.list()).data.data,
  })

  const isStaff = hasRole('Organizer') || hasRole('Administrator')

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon">Dashboard Overview</h1>
      <p className="text-gray-500 mb-6">Welcome to the Centralized Event Calendar.</p>

      <EventCalendar
        events={monthEvents}
        categories={categories}
        cursor={cursor}
        onCursorChange={setCursor}
        onOpenEvent={(e) => navigate(`/events/${e.event_id}`)}
        /* An event the viewer cannot take part in is calendar-only: shown for
           awareness, but the open action is blocked so no participant workflow
           and no unauthorized request can start. Staff always open. */
        canOpenEvent={(e) => isStaff || e.can_participate !== false}
        onSelectDay={hasRole('Organizer')
          ? (d) => {
              const local = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T09:00`
              navigate(`/events/new?date=${encodeURIComponent(local)}`)
            }
          : undefined}>

        <div className="eu-card p-6">
          <h3 className="font-semibold mb-4">Recent Announcements</h3>
          <div className="space-y-3 max-h-72 overflow-y-auto">
            {feed.length === 0 && <p className="text-sm text-gray-400">No announcements yet.</p>}
            {feed.slice(0, 8).map((n) => (
              <div key={n.notification_id} className="border rounded-lg p-3">
                <div className="text-[11px] text-gray-500">
                  {new Date(n.created_at).toLocaleDateString()}
                </div>
                <div className="text-sm font-medium">{n.title}</div>
                <div className="text-xs text-gray-600">{n.message}</div>
              </div>
            ))}
          </div>
        </div>
      </EventCalendar>

      {hasRole('Organizer') && (
        <FloatingCreateButton onClick={() => navigate('/events/new')} />
      )}
    </div>
  )
}
