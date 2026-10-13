import { describe, it, expect, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * ONLINE GUEST ATTENDANCE — every session, as recorded, with nothing to press.
 *
 * The guest Online branch used to render the guest's LATEST attendance record
 * alone. Present at session 1 and Absent at session 2 therefore read "Absent"
 * on Details while the card - which asks the server whether ANY qualifying
 * record exists - read ATTENDED. The branch now renders the same session list
 * the on-ground branch uses, from the existing guest sessions route, read-only.
 */

vi.mock('../api/endpoints', () => ({
  attendance: { sessions: vi.fn(), mine: vi.fn(async () => ({ data: { data: [] } })),
                checkIn: vi.fn(), checkOut: vi.fn() },
}))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), default: {} }))
vi.mock('./BrowserQrScanner', () => ({ default: () => null }))
vi.mock('./Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('./ConfirmDialog', () => ({ useConfirm: () => async () => true }))

const { default: ParticipantAttendance } = await import('./ParticipantAttendance')

/** Two sessions, as /guest/events/{id}/sessions reports them for ONE guest. */
const SESSIONS = [
  { session_id: 1, session_name: 'Morning Session',
    session_start: '2026-09-18T09:00:00+08:00', session_end: '2026-09-18T11:00:00+08:00',
    session_status: 'Closed', require_geofence: false, require_checkout: true,
    my_attendance: { status: 'Present', method: 'Online Report',
                     check_in_time: '2026-09-18T09:02:00+08:00', check_out_time: null } },
  { session_id: 2, session_name: 'Afternoon Session',
    session_start: '2026-09-18T13:00:00+08:00', session_end: '2026-09-18T15:00:00+08:00',
    session_status: 'Open', require_geofence: false, require_checkout: true,
    my_attendance: { status: 'Absent', method: 'Online Report',
                     check_in_time: null, check_out_time: null } },
  { session_id: 3, session_name: 'Closing Session',
    session_start: '2026-09-18T16:00:00+08:00', session_end: '2026-09-18T17:00:00+08:00',
    session_status: 'Open', require_geofence: false, require_checkout: false,
    my_attendance: null },
]

const NOTE = 'Join using the same email address associated with your guest profile.'

const guestApi = {
  sessions: vi.fn(async () => ({ data: { data: SESSIONS } })),
  checkIn:  vi.fn(),
  checkOut: vi.fn(),
}

const renderOnline = (sessions = SESSIONS) => {
  guestApi.sessions.mockResolvedValueOnce({ data: { data: sessions } })
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <ParticipantAttendance eventId={9} enabled api={guestApi}
        statusFor={(s) => s.my_attendance?.status}
        checkedOutFor={(s) => !!s.my_attendance?.check_out_time}
        readOnly note={NOTE} />
    </QueryClientProvider>
  )
}

const card = (name) => screen.getByText(name).closest('.border')

describe('online guest attendance — read-only, per session', () => {
  it('A: reports EVERY session as recorded, not only the latest record', async () => {
    renderOnline()
    await screen.findByText('Morning Session')

    // Present at the first, Absent at the second - both visible, each on its
    // own session. The latest row (Absent) no longer stands in for the event.
    expect(within(card('Morning Session')).getByText('Present')).toBeTruthy()
    expect(within(card('Afternoon Session')).getByText('Absent')).toBeTruthy()
    expect(within(card('Closing Session')).getByText('Not recorded')).toBeTruthy()
  })

  it('A: offers no Check In and no Check Out on an online event', async () => {
    renderOnline()
    await screen.findByText('Morning Session')

    // Session 3 is Open with no record and session 1 needs a check-out: both
    // would show an action on-ground. Online, neither may appear.
    expect(screen.queryByRole('button', { name: /check in/i })).toBeNull()
    expect(screen.queryByRole('button', { name: /check out/i })).toBeNull()
    expect(screen.queryByText(/open for check-in/i)).toBeNull()
  })

  it('B: shows the attendance note inside the Attendance section', async () => {
    renderOnline()
    const heading = await screen.findByRole('heading', { name: 'Attendance' })
    const note = screen.getByTestId('attendance-note')

    expect(note.textContent).toBe(NOTE)
    expect(heading.parentElement.contains(note)).toBe(true)
  })

  it('B: still shows the note when nothing has been recorded yet', async () => {
    renderOnline([])
    expect(await screen.findByText(/nothing recorded yet/i)).toBeTruthy()
    expect(screen.getByTestId('attendance-note').textContent).toBe(NOTE)
  })
})
