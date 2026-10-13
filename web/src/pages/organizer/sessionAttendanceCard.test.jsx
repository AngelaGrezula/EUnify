import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * THE SESSION ATTENDANCE CARD, THROUGH THE REAL PAGE, IN EVERY MODE AND STATE.
 *
 * Renders the production EventForm at /events/:id as the event's organizer,
 * opens the Attendance tab and a session's roster - the same path an organizer
 * takes - for Online, On-Ground and Hybrid events that are upcoming, ongoing
 * and past. Nothing here hands the attendance module a condition the page
 * should decide; only the network and the realtime transport are stubbed.
 *
 * Every case: "Attendance - Checked In: X / Y", the session name, the roster
 * below it, and none of the old card ("Attendance Report (this session)",
 * "Recorded Attendees", "Attended at least one of X sessions", the
 * meeting-report explanation, "Live Attendance").
 */

const HOUR = 3600_000
let currentEvent
let sessions = []
let live = {}

const session = (id, name, status = 'Closed') => ({
  session_id: id, session_name: name, session_status: status, effective_status: status,
  has_expired: status === 'Closed', is_open: status === 'Open',
  session_start: new Date(Date.now() - 3 * HOUR).toISOString(),
  session_end: new Date(Date.now() - 2 * HOUR).toISOString(),
  grace_minutes: 15, require_geofence: false, require_checkout: false, has_records: true,
})

vi.mock('../../api/endpoints', () => ({
  events: {
    reference: vi.fn(async () => ({ data: { data: {
      categories: [{ category_id: 1, category_name: 'Seminar' }],
      venues: [], collaborator_types: [], classifications: [], departments: [],
    } } })),
    get: vi.fn(async () => ({ data: { data: currentEvent } })),
    programItems: vi.fn(async () => ({ data: { data: [] } })),
    conflicts: vi.fn(async () => ({ data: { data: { checked: false } } })),
    create: vi.fn(), update: vi.fn(), publish: vi.fn(), status: vi.fn(),
    upload: vi.fn(), deleteAttachment: vi.fn(), remove: vi.fn(),
    downloadAttachment: vi.fn(async () => ({ data: new Blob() })),
    register: vi.fn(), cancelRegistration: vi.fn(),
  },
  config: { get: vi.fn(async () => ({ data: { data: {} } })) },
  attendance: {
    qr: vi.fn(),
    sessions: vi.fn(async () => ({ data: { data: sessions } })),
    records: vi.fn(async () => ({ data: {
      data: [{ attendance_id: 1, user_id: 5, participant_name: 'Ana', attendance_status: 'Present',
        attendance_method: 'QR', check_in_time: new Date(Date.now() - 3 * HOUR).toISOString(),
        check_out_time: null, manually_corrected: false }],
      meta: { current_page: 1, last_page: 1, total: 1, per_page: 25, from: 1, to: 1, session_total: 1, flagged_total: 0 },
    } })),
  },
}))
vi.mock('../../api/client', () => ({
  errorMessage: (e) => String(e), errorDetails: () => [], errorCode: () => null, default: {},
}))
vi.mock('../../hooks/useAuth', () => ({
  useAuth: () => ({ user: { user_id: 7, roles: ['Organizer'] }, hasRole: (r) => r === 'Organizer' }),
}))
vi.mock('../../components/Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('../../components/ConfirmDialog', () => ({ useConfirm: () => async () => true }))
vi.mock('../../hooks/useLiveEventData', () => ({ useLiveEventData: () => ({ data: live }) }))
vi.mock('../../hooks/useRealtime', () => ({
  useRealtimeConnected: () => true, useRealtimeRefresh: () => {}, useRealtime: () => {},
}))
// Tab bodies other than Attendance are not under test here.
vi.mock('../../components/OnlineAttendanceImport', () => ({ default: () => <div data-testid="online-import" /> }))
vi.mock('../../components/CollaboratorsSection', () => ({ default: () => <div /> }))
vi.mock('../../components/SurveyModule', () => ({ default: () => <div /> }))
vi.mock('../../components/CertificateModule', () => ({ default: () => <div /> }))
vi.mock('../../components/EventLifecycleActions', () => ({ default: () => <div /> }))

const { default: EventForm } = await import('./EventForm')
const { default: AttendanceModule } = await import('../../components/AttendanceModule')

const baseEvent = (over) => ({
  event_id: 31, title: 'Webinar on Assessment', description: 'd', event_status: 'Completed',
  event_mode: 'Online', category: 'Seminar', category_id: 1, venue_id: null, visibility_type: 'Public',
  start_datetime: new Date(Date.now() - 4 * HOUR).toISOString(),
  end_datetime: new Date(Date.now() - HOUR).toISOString(),
  meeting_link: 'https://meet.example.com/x', organizer: 'Owner', is_owner: true,
  can_manage_lifecycle: true, can_participate: false, my_collaboration: null,
  enable_attendance: true, enable_surveys: false, enable_certificates: false, enable_registration: true,
  registered_count: 3, attachments: [], ...over,
})

async function openAttendanceRoster() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={['/events/31']}>
        <Routes><Route path="/events/:id" element={<EventForm />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>)
  const user = userEvent.setup()
  await user.click(await screen.findByRole('button', { name: 'Attendance' }))
  const buttons = await screen.findAllByRole('button', { name: /view roster/i })
  await user.click(buttons[0])
  return screen.findByTestId('attendance-summary')
}


const OLD = ['Attendance Report', 'Recorded Attendees', 'Attended at least one', 'meeting report',
             'organizer-uploaded', 'Live Attendance', 'this session']

const STATES = {
  upcoming: { event_status: 'Published', start: 48, end: 52, session: 'Scheduled' },
  ongoing:  { event_status: 'Ongoing',   start: -1, end: 3,  session: 'Open' },
  past:     { event_status: 'Completed', start: -6, end: -2, session: 'Closed' },
}

const at = (h) => new Date(Date.now() + h * HOUR).toISOString()

const cases = []
for (const mode of ['Online', 'On-Ground', 'Hybrid']) for (const state of Object.keys(STATES)) cases.push([mode, state])

describe.each(cases)('%s event, %s', (mode, state) => {
  beforeEach(() => {
    const st = STATES[state]
    currentEvent = baseEvent({ event_mode: mode, event_status: st.event_status, venue_text: mode === 'Online' ? null : 'Hall',
                               start_datetime: at(st.start), end_datetime: at(st.end) })
    sessions = [
      { ...session(51, 'Opening Session', st.session), session_start: at(st.start + 0.5), session_end: at(st.start + 1.5),
        has_expired: st.session === 'Closed', is_open: st.session === 'Open' },
      { ...session(52, 'Closing Session', st.session), session_start: at(st.start + 2), session_end: at(st.start + 3),
        has_expired: st.session === 'Closed', is_open: st.session === 'Open' },
    ]
    // The server's live figures for the selected session, exactly as sent -
    // event_attended_count included, which the old card used to show.
    live = { scope: 'session', session_count: 2, event_attended_count: 3, signed_in_count: 2, expected_count: 3,
             present_count: 2, late_count: 0, event_ended: state === 'past' }
  })

  it('shows the compact card with the session name above the roster, and nothing of the old card', async () => {
    const card = await openAttendanceRoster()
    expect(card.textContent).toMatch(/^Attendance — Checked In: 2 \/ 3/)
    expect(screen.getByTestId('attendance-summary-session').textContent).toBe('Opening Session')
    for (const t of OLD) expect(document.body.textContent).not.toContain(t)
    expect(screen.queryByTestId('event-wide-attendance')).toBeNull()
    expect(document.body.textContent).not.toMatch(/: 3 \/ 3/)            // the event-wide figure is not shown
    // The roster itself is untouched.
    expect(await screen.findByText('Ana')).toBeTruthy()
    // A refresh line only while the event is not over.
    expect(!!screen.queryByTestId('live-transport')).toBe(state !== 'past')
  })
})
