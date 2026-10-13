import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import { guest } from '../../api/endpoints'
import { errorMessage } from '../../api/client'
import EventCard, { AttendanceOutcomeBadge } from '../../components/EventCard'
import { isEventPast } from '../../lib/eventLifecycle'
import CertificateStateBadge from '../../components/CertificateStateBadge'

/**
 * GUEST EVENTS — the participant Events tab with guest permissions.
 *
 * Same three tabs (ON-GOING / UPCOMING / PAST), same tab styling, and the same
 * EventCard the participant list renders, so this is the university's event
 * list seen through a guest's permissions rather than a second design.
 *
 * WHAT THIS LIST CONTAINS is the one real difference: the server returns only
 * events the guest may actually JOIN. A Public event with external
 * participation switched off is discoverable on the Dashboard calendar and
 * openable there, but it is not a joinable event and so it is not here. That
 * filtering happens server-side in GuestController::events(); this screen does
 * not re-derive the rule.
 */
const TABS = [
  { key: 'ongoing',  label: 'ON-GOING' },
  { key: 'upcoming', label: 'UPCOMING' },
  { key: 'past',     label: 'PAST' },
]

export default function GuestEvents() {
  const [tab, setTab] = useState('ongoing')
  const [busyId, setBusyId] = useState(null)
  const [error, setError] = useState(null)
  const navigate = useNavigate()
  const qc = useQueryClient()

  const { data, isLoading } = useQuery({
    queryKey: ['guest-events'],
    queryFn: async () => (await guest.events()).data.data,
  })

  const list = data?.[tab] ?? []

  const register = async (eventId) => {
    setBusyId(eventId); setError(null)
    try {
      await guest.registerForEvent(eventId)
      qc.invalidateQueries({ queryKey: ['guest-events'] })
      qc.invalidateQueries({ queryKey: ['guest-dashboard'] })
    } catch (e) { setError(errorMessage(e)) }
    finally { setBusyId(null) }
  }

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon">Events</h1>
      <p className="text-gray-500 mb-6">University events open to guest participants.</p>

      <div className="flex gap-1 border-b mb-6">
        {TABS.map((t) => (
          <button key={t.key} onClick={() => setTab(t.key)}
            className={`px-5 py-3 text-sm font-semibold tracking-wide transition ${
              tab === t.key ? 'text-maroon border-b-2 border-maroon' : 'text-gray-500 hover:text-gray-700'}`}>
            {t.label}
          </button>
        ))}
      </div>

      {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      {isLoading && <p className="text-gray-400">Loading events…</p>}
      {!isLoading && list.length === 0 && (
        <div className="eu-card p-12 text-center text-gray-400">
          No events in this view.
          <div className="text-[11px] mt-2">
            Public events you can view but not join appear on your Dashboard calendar.
          </div>
        </div>
      )}

      <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
        {list.map((e) => (
          <EventCard
            key={e.event_id}
            event={e}
            onOpen={(ev) => navigate(`/guest/events/${ev.event_id}`)}
            effectiveStatus
            subtitle={e.venue ? <p className="text-xs text-gray-500">{e.venue}</p> : null}
            footer={
              <span onClick={(ev) => ev.stopPropagation()} className="flex items-center gap-2 flex-wrap">
                {/* A FINISHED EVENT REPORTS ITS OUTCOME, from the server's
                    my_attended for this guest - the same rule as the guest's
                    mobile card and the participant's web card. REGISTERED
                    used to stay on past events here, as if nothing had
                    happened since signing up. */}
                {isEventPast(e) ? (
                  <AttendanceOutcomeBadge event={e} />
                ) : e.registered ? (
                  <span className="eu-pill bg-green-100 text-green-700">REGISTERED</span>
                ) : /* REGISTRATION ENABLED IS THE CONDITION, not merely being
                       allowed to take part. An event open to external
                       participants that asks nobody to register offers no
                       Register button here either. */
                  e.can_participate && e.requires_registration && tab !== 'past' ? (
                  <button className="eu-btn-primary text-xs py-1"
                          disabled={busyId === e.event_id}
                          onClick={() => register(e.event_id)}>
                    {busyId === e.event_id ? 'Registering…' : 'Register'}
                  </button>
                ) : e.can_participate && !e.requires_registration && tab !== 'past' ? (
                  <span className="text-[11px] text-gray-500">No registration required</span>
                ) : (
                  /* The server said why, so the reason is shown rather than a
                     dead button. */
                  <span className="text-[11px] text-amber-800">
                    {e.participation_blocked_reason ?? 'Registration closed.'}
                  </span>
                )}
                {/* THE SAME CERTIFICATE BADGE THE PARTICIPANT CARD SHOWS, from
                    the same kind of server answer: `certificate` is
                    CertificateService::evaluate() for THIS guest's own
                    participation row, already in the /guest/events payload.
                    The guest card simply never rendered it, so an eligible
                    guest saw ATTENDED with no "Certificate ready" while a
                    participant in the same position saw both. Nothing is
                    decided here. */}
                <CertificateStateBadge
                  certificate={e.certificate}
                  onOpen={() => navigate(`/guest/events/${e.event_id}?tab=Certificate`)} />
              </span>
            }
          />
        ))}
      </div>
    </div>
  )
}
