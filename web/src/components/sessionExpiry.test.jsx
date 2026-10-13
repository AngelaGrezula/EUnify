import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * A SESSION'S CONFIGURED END TIME IS THE OUTER LIMIT.
 *
 * An organizer opened a session manually at 1:38 for a window ending at 1:41.
 * At 1:45 it still read OPEN, and the participant view still offered a
 * check-in, because both screens painted `session_status` - the organizer's
 * last instruction - with nothing applying the end time to it.
 *
 * The server now answers that question itself and reports it as
 * `effective_status`; these pin the screen to the server's answer rather than
 * to the stored intent. The rule is NOT reimplemented here - the view never
 * compares a clock, it reads the field.
 */

const session = (over = {}) => ({
  session_id: 7, session_name: 'Morning Session',
  session_start: '2026-09-18T09:00:00+08:00',
  session_end:   '2026-09-18T12:00:00+08:00',
  require_geofence: false, require_checkout: false,
  ...over,
})

let payload
vi.mock('../api/endpoints', () => ({
  attendance: {
    sessions: vi.fn(async () => ({ data: { data: [payload] } })),
    mine:     vi.fn(async () => ({ data: { data: [] } })),
    checkIn:  vi.fn(), checkOut: vi.fn(),
  },
}))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), default: {} }))
vi.mock('./BrowserQrScanner', () => ({ default: () => null }))
vi.mock('./Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('./ConfirmDialog', () => ({ useConfirm: () => async () => true }))

const { default: ParticipantAttendance } = await import('./ParticipantAttendance')

const wrap = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <ParticipantAttendance eventId={3} enabled />
  </QueryClientProvider>)

beforeEach(() => { payload = null })

describe('participant view follows the effective session status', () => {
  it('a session still inside its window offers the check-in', async () => {
    payload = session({ session_status: 'Open', effective_status: 'Open', has_expired: false })
    wrap()
    expect(await screen.findByText(/open for check-in/i)).toBeTruthy()
    expect(screen.getByRole('button', { name: /scan|check in/i })).toBeTruthy()
  })

  it('a MANUALLY OPENED session past its end time offers nothing', async () => {
    // The organizer's intent is still "Open" - the server says otherwise.
    payload = session({ session_status: 'Open', effective_status: 'Closed', has_expired: true })
    wrap()

    expect(await screen.findByText('Closed')).toBeTruthy()
    expect(screen.queryByText(/open for check-in/i)).toBeNull()
    expect(screen.queryByRole('button', { name: /scan|check in/i })).toBeNull()
  })

  it('an ordinary closed session is unchanged', async () => {
    payload = session({ session_status: 'Closed', effective_status: 'Closed', has_expired: false })
    wrap()
    expect(await screen.findByText('Closed')).toBeTruthy()
    expect(screen.queryByRole('button', { name: /scan|check in/i })).toBeNull()
  })

  it('a payload without the new field still works off session_status', async () => {
    payload = session({ session_status: 'Open' })   // no effective_status at all
    wrap()
    expect(await screen.findByText(/open for check-in/i)).toBeTruthy()
  })
})
