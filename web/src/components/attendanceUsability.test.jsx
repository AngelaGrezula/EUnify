import { describe, it, expect, vi } from 'vitest'
import { render, screen, fireEvent } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * Online QR attendance on the web, shared pagination controls, and the
 * report's stale-figure warning.
 */

vi.mock('../api/endpoints', () => ({
  attendance: { sessions: vi.fn(), mine: vi.fn(async () => ({ data: { data: [] } })),
                checkIn: vi.fn(), checkOut: vi.fn() },
}))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), default: {} }))
vi.mock('./BrowserQrScanner', () => ({ default: () => <div data-testid="scanner" /> }))
vi.mock('./Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('./ConfirmDialog', () => ({ useConfirm: () => async () => true }))

const { default: ParticipantAttendance } = await import('./ParticipantAttendance')
const { default: Pagination } = await import('./Pagination')
const { StaleFigures } = await import('./reports/ReportAnalytics')

const ONLINE_SESSIONS = [
  { session_id: 7, session_name: 'Webinar check-in',
    session_start: '2026-10-12T09:00:00+08:00', session_end: '2026-10-12T11:00:00+08:00',
    session_status: 'Open', effective_status: 'Open', require_geofence: false, require_checkout: false },
  { session_id: 8, session_name: 'Online Attendance',
    session_start: '2026-10-12T09:00:00+08:00', session_end: '2026-10-12T11:00:00+08:00',
    session_status: 'Closed', effective_status: 'Closed', require_geofence: false, require_checkout: false },
]

const renderParticipant = (props) => {
  const api = { sessions: vi.fn(async () => ({ data: { data: ONLINE_SESSIONS } })), checkIn: vi.fn(), checkOut: vi.fn() }
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <ParticipantAttendance eventId={5} enabled api={api} statusFor={() => undefined} {...props} />
    </QueryClientProvider>
  )
}

describe('online events use the QR workflow (no longer forced read-only)', () => {
  it('an open online session offers check-in, and says it is open', async () => {
    renderParticipant({ note: 'When the organizer opens a session, check in by scanning the code shown in the meeting.' })
    expect(await screen.findByText('Open for check-in')).toBeTruthy()
    expect(screen.queryByText('Not recorded')).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: /check in to this session/i }))
    expect(screen.getByTestId('scanner')).toBeTruthy()
  })

  it('a closed session offers nothing to press', async () => {
    renderParticipant({})
    await screen.findByText('Online Attendance')
    expect(screen.getAllByRole('button', { name: /check in to this session/i })).toHaveLength(1)
  })
})

describe('pagination controls report the server\'s meta', () => {
  it('shows the range, the page and disables the ends', () => {
    const onPage = vi.fn()
    render(<Pagination meta={{ current_page: 1, last_page: 3, total: 57, per_page: 20, from: 1, to: 20 }}
                       onPage={onPage} noun="events" />)
    expect(screen.getByTestId('pagination-summary').textContent).toBe('Showing 1–20 of 57 events · Page 1 of 3')
    expect(screen.getByRole('button', { name: /previous/i }).disabled).toBe(true)
    fireEvent.click(screen.getByRole('button', { name: /next/i }))
    expect(onPage).toHaveBeenCalledWith(2)
  })

  it('says when there is nothing', () => {
    render(<Pagination meta={{ current_page: 1, last_page: 1, total: 0 }} onPage={() => {}} noun="users" />)
    expect(screen.getByTestId('pagination-summary').textContent).toBe('No users')
  })
})

describe('report: figures that moved since the narrative was saved', () => {
  it('lists each changed figure', () => {
    render(<StaleFigures items={[{ metric: 'attendance.attended', label: 'Attended', saved: 9, live: 10 }]} />)
    expect(screen.getByTestId('stale-figures').textContent).toMatch(/Attended: 9 → 10/)
  })
  it('renders nothing when nothing moved', () => {
    const { container } = render(<StaleFigures items={[]} />)
    expect(container.textContent).toBe('')
  })
})
