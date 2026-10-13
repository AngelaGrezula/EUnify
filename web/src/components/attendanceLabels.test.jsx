import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * WHAT THE ORGANIZER IS TOLD, PER EVENT MODE.
 *
 * Every mode now shows the same compact session card: "Attendance - Checked
 * In: X / Y" and the session name. The Online "Attendance Report (this
 * session) - Recorded Attendees" card, its meeting-report explanation, the
 * green "Live Attendance" card and the event-wide "Attended at least one of X
 * sessions" line are gone. While the event runs, one plain line says how the
 * figure refreshes - never "WebSocket". The realtime subscription and the
 * meeting-report upload are unchanged.
 */

let mode = 'On-Ground'
let connected = true

const api = {
  sessions: vi.fn(async () => ({ data: { data: [{
    session_id: 2, session_name: 'Main Session', session_status: 'Open',
    effective_status: 'Open', has_expired: false,
    session_start: '2026-10-04T09:00:00+08:00', session_end: '2026-10-04T12:00:00+08:00',
    grace_minutes: 15, require_geofence: false, require_checkout: false, has_records: true,
  }] } })),
  records: vi.fn(async () => ({ data: { data: [] } })),
}
vi.mock('../api/endpoints', () => ({ attendance: new Proxy({}, { get: (_, k) => (...a) => api[k]?.(...a) }) }))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), default: {} }))
vi.mock('./Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('./ConfirmDialog', () => ({ useConfirm: () => async () => true }))
vi.mock('./OnlineAttendanceImport', () => ({ default: () => <div data-testid="online-import" /> }))
vi.mock('react-router-dom', () => ({ useNavigate: () => vi.fn() }))
// The live figures the header renders. The hook itself is unchanged; this only
// supplies its output so the wording can be asserted.
vi.mock('../hooks/useLiveEventData', () => ({
  useLiveEventData: () => ({ data: { signed_in_count: 1, expected_count: 4, present_count: 1, late_count: 0 } }),
}))
vi.mock('../hooks/useRealtime', () => ({ useRealtimeConnected: () => connected }))

const { default: AttendanceModule } = await import('./AttendanceModule')

const openRoster = async () => {
  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <AttendanceModule eventId={3} enabled eventMode={mode} />
    </QueryClientProvider>)
  await userEvent.setup().click(await screen.findByRole('button', { name: /view roster/i }))
  return screen.findByTestId('attendance-summary')
}

beforeEach(() => { connected = true })

const OLD = ['Attendance Report', 'Recorded Attendees', 'Live Attendance', 'Attended at least one',
             'meeting report', 'WebSocket', 'Signed-in', 'LIVE']

describe.each(['Online', 'On-Ground', 'Hybrid'])('%s session', (m) => {
  beforeEach(() => { mode = m; connected = true })

  it('uses the compact card with the session name, and none of the old wording', async () => {
    const summary = await openRoster()
    expect(summary.textContent).toMatch(/^Attendance — Checked In: 1 \/ 4/)
    expect(screen.getByTestId('attendance-summary-session').textContent).toBe('Main Session')
    for (const t of OLD) expect(document.body.textContent).not.toContain(t)
    expect(screen.queryByTestId('event-wide-attendance')).toBeNull()
  })

  it('says plainly how the figure refreshes while the event runs', async () => {
    await openRoster()
    expect(screen.getByTestId('live-transport').textContent).toBe('Updating automatically')
  })

  it('falls back to plain wording when the live connection is down', async () => {
    connected = false
    await openRoster()
    expect(screen.getByTestId('live-transport').textContent).toBe('Updating periodically')
  })

  it(m === 'On-Ground' ? 'has no meeting-report upload' : 'still offers the meeting-report upload', async () => {
    await openRoster()
    expect(!!screen.queryByTestId('online-import')).toBe(m !== 'On-Ground')
  })
})
