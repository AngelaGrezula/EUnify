import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * PAST EVENTS SHOW ONE ATTENDANCE CARD, WHATEVER THEIR MODE.
 *
 * A past Online event used to get its own card - "Attendance Report (this
 * session) - Recorded Attendees: 2", then "Attended at least one of 2
 * sessions: 3 (the report's 'Attended')", then a note about meeting reports -
 * two counts with different scopes side by side. Every past event now shows
 * the single session figure regular past events show; the roster below and
 * the Narrative Report keep the rest.
 */

let mode = 'Online'
let sessions = []
let live = {}

const api = {
  sessions: vi.fn(async () => ({ data: { data: sessions } })),
  records: vi.fn(async () => ({ data: { data: [{ attendance_id: 1, user_id: 5, participant_name: 'Ana',
    attendance_status: 'Present', attendance_method: 'Online Report', check_in_time: '2026-08-19T09:02:00+08:00',
    check_out_time: null, manually_corrected: false }],
    meta: { current_page: 1, last_page: 1, total: 1, per_page: 25, from: 1, to: 1, session_total: 1, flagged_total: 0 } } })),
}
vi.mock('../api/endpoints', () => ({ attendance: new Proxy({}, { get: (_, k) => (...a) => api[k]?.(...a) }) }))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), default: {} }))
vi.mock('./Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('./ConfirmDialog', () => ({ useConfirm: () => async () => true }))
vi.mock('./OnlineAttendanceImport', () => ({ default: () => <div data-testid="online-import" /> }))
vi.mock('react-router-dom', () => ({ useNavigate: () => vi.fn() }))
vi.mock('../hooks/useLiveEventData', () => ({ useLiveEventData: () => ({ data: live }) }))
vi.mock('../hooks/useRealtime', () => ({ useRealtimeConnected: () => true }))

const { default: AttendanceModule } = await import('./AttendanceModule')

const session = (id, name) => ({
  session_id: id, session_name: name, session_status: 'Closed', effective_status: 'Closed', has_expired: true,
  session_start: '2026-08-19T09:00:00+08:00', session_end: '2026-08-19T12:00:00+08:00',
  grace_minutes: 15, require_geofence: false, require_checkout: false, has_records: true,
})

const openPastRoster = async () => {
  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <AttendanceModule eventId={3} enabled eventMode={mode} eventEnded readOnly />
    </QueryClientProvider>)
  const buttons = await screen.findAllByRole('button', { name: /view roster/i })
  await userEvent.setup().click(buttons[0])
  return screen.findByTestId('attendance-summary')
}

const expectTheOnePastCard = (card, text) => {
  expect(card.textContent).toContain(text)
  for (const banned of ['Attendance Report', 'Recorded Attendees', 'Attended at least one',
                        'meeting report', 'Live Attendance', 'this session']) {
    expect(document.body.textContent).not.toContain(banned)
  }
  expect(screen.queryByTestId('event-wide-attendance')).toBeNull()
  expect(screen.queryByTestId('live-transport')).toBeNull()
}

describe('past Online event', () => {
  beforeEach(() => { mode = 'Online' })

  it('single session: the familiar card with the session figure', async () => {
    sessions = [session(11, 'Webinar')]
    live = { scope: 'session', session_count: 1, event_attended_count: 2, signed_in_count: 2, expected_count: 3 }
    const card = await openPastRoster()
    expectTheOnePastCard(card, 'Attendance — Checked In: 2 / 3')
    expect(screen.getByTestId('attendance-summary-session').textContent).toBe('Webinar')
  })

  it('multi-session, session count differs from event-wide attendees: only the session figure is shown', async () => {
    sessions = [session(11, 'Day 1'), session(12, 'Day 2')]
    // 2 recorded in the selected session, 3 people across both sessions.
    live = { scope: 'session', session_count: 2, event_attended_count: 3, signed_in_count: 2, expected_count: 3 }
    const card = await openPastRoster()
    expectTheOnePastCard(card, 'Attendance — Checked In: 2 / 3')
    expect(card.textContent).not.toMatch(/\b3 \(|: 3\b(?! )/)
  })

  it('the detailed roster is still there for the organizer', async () => {
    sessions = [session(11, 'Webinar')]
    live = { scope: 'session', session_count: 1, event_attended_count: 1, signed_in_count: 1, expected_count: 1 }
    await openPastRoster()
    expect(await screen.findByText('Ana')).toBeTruthy()
    expect(screen.getByText('Online Report')).toBeTruthy()
  })
})

describe('regular past events use the same card', () => {
  it('On-Ground, multi-session', async () => {
    mode = 'On-Ground'
    sessions = [session(21, 'Morning'), session(22, 'Afternoon')]
    live = { scope: 'session', session_count: 2, event_attended_count: 10, signed_in_count: 9, expected_count: 10 }
    const card = await openPastRoster()
    expectTheOnePastCard(card, 'Attendance — Checked In: 9 / 10')
  })

  it('Hybrid, single session', async () => {
    mode = 'Hybrid'
    sessions = [session(31, 'Main')]
    live = { scope: 'session', session_count: 1, event_attended_count: 4, signed_in_count: 4, expected_count: 5 }
    const card = await openPastRoster()
    expectTheOnePastCard(card, 'Attendance — Checked In: 4 / 5')
  })
})
