import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * THE PAST-EVENT ATTENDANCE CARD, THROUGH THE REAL PAGE.
 *
 * The earlier test handed AttendanceModule eventEnded directly, so it passed
 * while the application - where EventForm decides that value - still showed
 * the old "Attendance Report (this session) - Recorded Attendees" card. These
 * render the REAL EventForm as the event's organizer, open the Attendance tab
 * and the roster, and read the card the organizer actually gets. Only the
 * network and the realtime transport are stubbed.
 *
 * The last block renders AttendanceModule WITHOUT eventEnded, as a parent that
 * never passes it would: the server's live figures say whether the event has
 * ended, so the card no longer depends on that prop arriving.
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

const OLD_CARD = ['Attendance Report (this session)', 'Recorded Attendees', 'Attended at least one',
                  'organizer-uploaded meeting report']

const expectPastCard = (card, figure, sessionName) => {
  expect(card.textContent).toContain(`Attendance — Checked In: ${figure}`)
  expect(screen.getByTestId('attendance-summary-session').textContent).toBe(sessionName)
  for (const t of OLD_CARD) expect(document.body.textContent).not.toContain(t)
  expect(screen.queryByTestId('event-wide-attendance')).toBeNull()
  expect(screen.queryByTestId('live-transport')).toBeNull()
}

beforeEach(() => {
  // The live figures as the server sends them - with event_ended withheld,
  // so these tests prove EventForm's own eventEnded reaches the module.
  live = { scope: 'session', session_count: 2, event_attended_count: 3, signed_in_count: 2, expected_count: 3 }
})

describe('organizer Attendance tab, real EventForm', () => {
  it('past Online event, two sessions: the compact card, not the old report card', async () => {
    currentEvent = baseEvent({ event_mode: 'Online' })
    sessions = [session(11, 'Day 1 webinar'), session(12, 'Day 2 webinar')]
    expectPastCard(await openAttendanceRoster(), '2 / 3', 'Day 1 webinar')
  })

  it('past Online event still stored as Ongoing: the end time decides', async () => {
    currentEvent = baseEvent({ event_mode: 'Online', event_status: 'Ongoing' })
    sessions = [session(11, 'Webinar')]
    live = { ...live, session_count: 1, event_attended_count: 2 }
    expectPastCard(await openAttendanceRoster(), '2 / 3', 'Webinar')
  })

  it('past On-Ground event', async () => {
    currentEvent = baseEvent({ event_mode: 'On-Ground', venue_text: 'Hall' })
    sessions = [session(21, 'Morning'), session(22, 'Afternoon')]
    expectPastCard(await openAttendanceRoster(), '2 / 3', 'Morning')
  })

  it('past Hybrid event', async () => {
    currentEvent = baseEvent({ event_mode: 'Hybrid', venue_text: 'Hall' })
    sessions = [session(31, 'Main')]
    expectPastCard(await openAttendanceRoster(), '2 / 3', 'Main')
  })

  it('an ONGOING Online event uses the same compact card, with a refresh line', async () => {
    currentEvent = baseEvent({ event_mode: 'Online', event_status: 'Ongoing',
      end_datetime: new Date(Date.now() + 2 * HOUR).toISOString() })
    sessions = [session(41, 'Live webinar', 'Open')]
    const card = await openAttendanceRoster()
    expect(card.textContent).toContain('Attendance — Checked In: 2 / 3')
    for (const t of OLD_CARD) expect(document.body.textContent).not.toContain(t)
    expect(screen.getByTestId('live-transport').textContent).toBe('Updating automatically')
  })
})

describe('when a parent does not pass eventEnded', () => {
  const renderBare = async (mode) => {
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <MemoryRouter><AttendanceModule eventId={31} enabled eventMode={mode} readOnly /></MemoryRouter>
      </QueryClientProvider>)
    await userEvent.setup().click((await screen.findAllByRole('button', { name: /view roster/i }))[0])
    return screen.findByTestId('attendance-summary')
  }

  it('the server\'s event_ended selects the past card for an Online event', async () => {
    sessions = [session(11, 'Webinar')]
    live = { ...live, event_ended: true }
    expectPastCard(await renderBare('Online'), '2 / 3', 'Webinar')
  })

  it('and an event the server says is still running gets the same card, plus the refresh line', async () => {
    sessions = [session(11, 'Webinar', 'Open')]
    live = { ...live, event_ended: false }
    const card = await renderBare('Online')
    expect(card.textContent).toContain('Attendance — Checked In: 2 / 3')
    expect(card.textContent).not.toContain('Recorded Attendees')
    expect(screen.getByTestId('live-transport')).toBeTruthy()
  })
})
