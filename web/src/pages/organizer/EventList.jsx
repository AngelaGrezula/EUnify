import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { Pencil } from 'lucide-react'
import FloatingCreateButton from '../../components/FloatingCreateButton'
import { events } from '../../api/endpoints'
import { errorMessage } from '../../api/client'
import ParticipantRegisterButton from '../../components/ParticipantRegisterButton'
import CertificateStateBadge from '../../components/CertificateStateBadge'
import EventCard, { StaffRegistrationCount, AttendanceOutcomeBadge } from '../../components/EventCard'
import { isEventPast } from '../../lib/eventLifecycle'
import { isLockedForViewer } from '../../lib/eventPermissions'
import { useAuth } from '../../hooks/useAuth'
import Pagination from '../../components/Pagination'

const PAGE_SIZE = 12
const EMPTY_FILTERS = { event_status: '', event_mode: '', visibility_type: '', category_id: '',
                        department_id: '', date_from: '', date_to: '', relationship: '' }

/** The five tabs come straight from the approved Event Management screen. */
// Staff see every view. Participants see only the three that mean something to
// them - Collaborations and Draft & On-Hold are organizer workflow.
const STAFF_TABS = [
  { key: 'ongoing',        label: 'ON-GOING' },
  { key: 'upcoming',       label: 'UPCOMING' },
  { key: 'past',           label: 'PAST' },
  { key: 'collaborations', label: 'COLLABORATIONS' },
  { key: 'on-hold',        label: 'DRAFT & ON-HOLD' },
]
const PARTICIPANT_TABS = STAFF_TABS.slice(0, 3)

export default function EventList() {
  const [searchParams, setSearchParams] = useSearchParams()
  const [tab, setTabState] = useState(searchParams.get('tab') || 'ongoing')
  // THE GLOBAL SEARCH BAR writes ?search= (AppShell). A search looks across
  // every tab the viewer may see - tab "all" on the server - so typing an
  // event's title finds it wherever it currently sits.
  const search = (searchParams.get('search') || '').trim()
  const [filters, setFilters] = useState(EMPTY_FILTERS)
  const [page, setPage] = useState(1)
  const [showFilters, setShowFilters] = useState(false)
  const activeFilters = Object.values(filters).filter(Boolean).length

  // Any change to what is being asked for starts again at page 1.
  useEffect(() => { setPage(1) }, [tab, search, filters])

  const setTab = (key) => {
    setTabState(key)
    if (search) {
      const next = new URLSearchParams(searchParams)
      next.delete('search')
      setSearchParams(next, { replace: true })
    }
  }
  const setFilter = (k, v) => setFilters((f) => ({ ...f, [k]: v }))
  const navigate = useNavigate()
  const { hasRole } = useAuth()
  const isStaff = hasRole('Organizer') || hasRole('Administrator')
  const TABS = isStaff ? STAFF_TABS : PARTICIPANT_TABS
  const qc = useQueryClient()
  // 4 - a non-staff viewer who is not a target participant may SEE the event
  // but must not be able to open a participant workflow for it. A PUBLIC event
  // still opens, read-only: public means everyone may read it, and the server
  // refuses the participation itself. See isLockedForViewer.
  const locked = (e) => isLockedForViewer(e, isStaff)
  const [respondError, setRespondError] = useState(null)
  const [busyId, setBusyId] = useState(null)

  // Accept / Decline a collaboration invitation, via the existing
  // POST /collaborations/{collaborator}/respond endpoint.
  const respond = async (collaboratorId, action) => {
    setBusyId(collaboratorId); setRespondError(null)
    try {
      await events.respondCollaboration(collaboratorId, action)
      qc.invalidateQueries({ queryKey: ['events'] })
    } catch (e) { setRespondError(errorMessage(e)) }
    finally { setBusyId(null) }
  }

  const effectiveTab = search ? 'all' : tab
  const params = {
    tab: effectiveTab, scope: isStaff ? 'staff' : 'participant',
    page, per_page: PAGE_SIZE,
    ...(search ? { search } : {}),
    ...Object.fromEntries(Object.entries(filters).filter(([, v]) => v)),
  }
  const { data: res, isLoading, isError, error } = useQuery({
    // Every parameter is in the key, so a new search, filter or page is a new
    // request - results from the previous query are never shown for it.
    queryKey: ['events', params, isStaff],
    // Web is the STAFF experience for anyone holding Organizer/Administrator,
    // even if they also hold Participant. Mobile asks for scope=participant.
    queryFn: async () => (await events.list(params)).data,
  })
  const list = res?.data ?? []
  const meta = res?.meta

  const { data: reference } = useQuery({
    queryKey: ['event-reference'],
    queryFn: async () => (await events.reference()).data.data,
    staleTime: 5 * 60 * 1000,
  })

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon">Event Management: List of Events</h1>
      <p className="text-gray-500 mb-6">Manage, track, and review university activities.</p>

      <div className="flex gap-1 border-b mb-6">
        {TABS.map((t) => (
          <button key={t.key} onClick={() => setTab(t.key)}
            className={`px-5 py-3 text-sm font-semibold tracking-wide transition ${
              !search && tab === t.key ? 'text-maroon border-b-2 border-maroon' : 'text-gray-500 hover:text-gray-700'}`}>
            {t.label}
          </button>
        ))}
      </div>

      {search && (
        <div className="mb-4 flex items-center gap-3 text-sm" data-testid="search-banner">
          <span>Results for <b>&ldquo;{search}&rdquo;</b> across all events you can see
            (title, speaker or date).</span>
          <button className="text-maroon hover:underline text-xs" onClick={() => setTab(tab)}>
            Clear search
          </button>
        </div>
      )}

      {/* FILTERS - narrow the current tab (or the search); never widen it. */}
      <div className="mb-4">
        <button className="text-xs text-maroon hover:underline" onClick={() => setShowFilters((v) => !v)}
                data-testid="filters-toggle">
          {showFilters ? 'Hide filters' : 'Filters'}{activeFilters ? ` (${activeFilters} active)` : ''}
        </button>
        {activeFilters > 0 && (
          <button className="ml-3 text-xs text-gray-500 hover:underline" onClick={() => setFilters(EMPTY_FILTERS)}>
            Clear filters
          </button>
        )}
        {showFilters && (
          <div className="mt-2 grid grid-cols-2 md:grid-cols-4 gap-2 text-xs" data-testid="event-filters">
            <select className="eu-input text-xs" aria-label="Status" value={filters.event_status}
                    onChange={(e) => setFilter('event_status', e.target.value)}>
              <option value="">Any status</option>
              {['Draft','Published','Ongoing','On-Hold','Completed','Cancelled','Archived']
                .filter((st) => isStaff || !['Draft','On-Hold'].includes(st))
                .map((st) => <option key={st} value={st}>{st}</option>)}
            </select>
            <select className="eu-input text-xs" aria-label="Mode" value={filters.event_mode}
                    onChange={(e) => setFilter('event_mode', e.target.value)}>
              <option value="">Any mode</option>
              {['On-Ground','Online','Hybrid'].map((m) => <option key={m} value={m}>{m}</option>)}
            </select>
            <select className="eu-input text-xs" aria-label="Visibility" value={filters.visibility_type}
                    onChange={(e) => setFilter('visibility_type', e.target.value)}>
              <option value="">Any visibility</option>
              {['Public','Internal','Invitation-Only'].map((v) => <option key={v} value={v}>{v}</option>)}
            </select>
            <select className="eu-input text-xs" aria-label="Category" value={filters.category_id}
                    onChange={(e) => setFilter('category_id', e.target.value)}>
              <option value="">Any category</option>
              {(reference?.categories ?? []).map((c) =>
                <option key={c.category_id} value={c.category_id}>{c.category_name}</option>)}
            </select>
            <select className="eu-input text-xs" aria-label="Department" value={filters.department_id}
                    onChange={(e) => setFilter('department_id', e.target.value)}>
              <option value="">Any department</option>
              {(reference?.departments ?? []).map((d) =>
                <option key={d.department_id} value={d.department_id}>{d.department_name}</option>)}
            </select>
            <label className="flex items-center gap-1">From
              <input type="date" className="eu-input text-xs" value={filters.date_from}
                     onChange={(e) => setFilter('date_from', e.target.value)} />
            </label>
            <label className="flex items-center gap-1">To
              <input type="date" className="eu-input text-xs" value={filters.date_to}
                     onChange={(e) => setFilter('date_to', e.target.value)} />
            </label>
            <select className="eu-input text-xs" aria-label="Relationship" value={filters.relationship}
                    onChange={(e) => setFilter('relationship', e.target.value)}>
              <option value="">Any relationship</option>
              {isStaff && <option value="owned">My events</option>}
              {isStaff && <option value="collaborating">Collaborating</option>}
              <option value="registered">Registered</option>
            </select>
          </div>
        )}
      </div>

      {isLoading && <p className="text-gray-400">Loading events…</p>}
      {isError && (
        <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{errorMessage(error)}</div>
      )}
      {!isLoading && !isError && list.length === 0 && (
        <div className="eu-card p-12 text-center text-gray-400" data-testid="events-empty">
          {search
            ? <>No events match &ldquo;{search}&rdquo;{activeFilters ? ' with these filters' : ''}.</>
            : activeFilters ? 'No events match these filters.' : 'No events in this view.'}
        </div>
      )}

      {respondError && (
        <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{respondError}</div>
      )}

      {tab === 'collaborations' && (
        <p className="text-[11px] text-gray-500 mb-4">
          Invitations you have received, and your own events that have collaborators.
          An event stays view-only until you accept.
        </p>
      )}

      <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
        {list.map((e) => (
          <EventCard
            key={e.event_id}
            event={e}
            locked={locked(e)}
            onOpen={(ev) => navigate(`/events/${ev.event_id}`)}
            effectiveStatus={!isStaff}
            subtitle={<p className="text-xs text-gray-500">{e.organizer}</p>}
            headerExtra={tab === 'collaborations' && (
              e.is_owner
                ? <span className="eu-pill bg-gray-100 text-gray-600 mr-1.5">My event · shared</span>
                : e.my_collaboration && (
                    <span className={`eu-pill mr-1.5 ${
                      e.my_collaboration.invitation_status === 'Pending'
                        ? 'bg-amber-100 text-amber-800'
                        : e.my_collaboration.invitation_status === 'Accepted'
                          ? 'bg-green-100 text-green-700' : 'bg-gray-200 text-gray-600'}`}>
                      {e.my_collaboration.invitation_status === 'Pending'
                        ? 'Invitation pending' : e.my_collaboration.invitation_status}
                    </span>
                  )
            )}
            footer={<>
              {/* B1 - staff see the count; participants never do. For a
                  participant the footer carries the Register action instead,
                  so registering does not require opening the event. */}
              {isStaff ? <StaffRegistrationCount event={e} /> : (
                <span onClick={(ev) => ev.stopPropagation()} className="flex items-center gap-2 flex-wrap">
                  {/* ONCE AN EVENT IS OVER, ATTENDANCE IS THE OUTCOME - the
                      same headline rule as the mobile card. Registration is
                      only how the participant got there, and the register
                      control has nothing left to offer. */}
                  {isEventPast(e)
                    ? <AttendanceOutcomeBadge event={e} />
                    : <ParticipantRegisterButton event={e} />}
                  {/* The certificate state the SERVER reported for this viewer.
                      Previously the card could say SURVEY DONE and nothing
                      about the certificate even when it was ready. */}
                  <CertificateStateBadge
                    certificate={e.certificate}
                    onOpen={() => navigate(`/events/${e.event_id}?tab=Certificate`)} />
                </span>
              )}
              {/* A PENDING invitation shows Accept / Decline instead of the
                  edit shortcut. Opening the card is still allowed - the event
                  is view-only until the invitation is accepted. */}
              {tab === 'collaborations' && e.my_collaboration?.invitation_status === 'Pending' ? (
                <div className="flex gap-2" onClick={(ev) => ev.stopPropagation()}>
                  <button className="text-xs text-gray-600 hover:underline"
                          disabled={busyId === e.my_collaboration.event_collaborator_id}
                          onClick={() => respond(e.my_collaboration.event_collaborator_id, 'decline')}>
                    Decline
                  </button>
                  <button className="eu-btn-primary text-xs py-1"
                          disabled={busyId === e.my_collaboration.event_collaborator_id}
                          onClick={() => respond(e.my_collaboration.event_collaborator_id, 'accept')}>
                    Accept
                  </button>
                </div>
              ) : isStaff && (
                <div className="flex gap-2" onClick={(ev) => ev.stopPropagation()}>
                  <button onClick={() => navigate(`/events/${e.event_id}?tab=Attendance`)}
                          className="text-xs text-maroon hover:underline">Attendance</button>
                  <button onClick={() => navigate(`/events/${e.event_id}`)}
                          title="Edit event"
                          className="text-gray-400 hover:text-maroon"><Pencil size={14}/></button>
                </div>
              )}
            </>}
          />
        ))}
      </div>

      {list.length > 0 && <Pagination meta={meta} onPage={setPage} noun="events" />}

      {hasRole('Organizer') && (
        <FloatingCreateButton onClick={() => navigate('/events/new')} />
      )}
    </div>
  )
}
