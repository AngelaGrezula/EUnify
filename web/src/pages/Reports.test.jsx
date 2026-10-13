import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * EVENT REPORTS.
 *
 * The point of these tests is that REGISTERED and ACTUAL ATTENDEES stay
 * distinct, and that a rating is never shown without its denominator.
 */
const rows = [
  {
    event_id: 1, title: 'Workshop A', category: 'Seminar',
    start_date: '2026-09-15', end_date: '2026-09-17', is_multi_day: true,
    date_label: 'Sept 15-17, 2026',
    registered_participants: 120, actual_attendees: 98,
    event_status: 'Completed',
    rating: { average: 4.6, scale: 5, label: '4.6 / 5', response_count: 40, normalised: false },
  },
  {
    event_id: 2, title: 'Single Day', category: null,
    start_date: '2026-09-20', end_date: '2026-09-20', is_multi_day: false,
    date_label: 'Sep 20, 2026',
    registered_participants: 10, actual_attendees: 3,
    event_status: 'Completed',
    rating: { average: 3.9, scale: 5, label: '3.9 / 5', response_count: 5,
              normalised: true, mixed_scales: true, scales_present: [5, 10] },
  },
]

const eventsFn = vi.fn(async () => ({ data: { data: rows } }))
vi.mock('../api/endpoints', () => ({ reports: { events: (...a) => eventsFn(...a) } }))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e), default: {} }))

const { default: Reports } = await import('./Reports')

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><Reports /></QueryClientProvider>)
}

beforeEach(() => eventsFn.mockClear())

describe('Event Reports', () => {
  it('does not query until a range is generated', () => {
    renderPage()
    expect(eventsFn).not.toHaveBeenCalled()
    expect(screen.getByText(/choose a date range/i)).toBeTruthy()
  })

  it('sends the chosen date range to the API', async () => {
    const user = userEvent.setup()
    renderPage()
    await user.click(screen.getByRole('button', { name: /generate report/i }))

    await waitFor(() => expect(eventsFn).toHaveBeenCalledTimes(1))
    const params = eventsFn.mock.calls[0][0]
    expect(params.from).toMatch(/^\d{4}-\d{2}-\d{2}$/)
    expect(params.to).toMatch(/^\d{4}-\d{2}-\d{2}$/)
  })

  it('shows registered and actual attendees as separate values', async () => {
    const user = userEvent.setup()
    renderPage()
    await user.click(screen.getByRole('button', { name: /generate report/i }))

    await screen.findByText('Workshop A')
    expect(screen.getByText('120')).toBeTruthy()
    expect(screen.getByText('98')).toBeTruthy()
  })

  it('shows a multi-day event as a date range', async () => {
    const user = userEvent.setup()
    renderPage()
    await user.click(screen.getByRole('button', { name: /generate report/i }))

    expect(await screen.findByText('Sept 15-17, 2026')).toBeTruthy()
    expect(screen.getByText('multi-day')).toBeTruthy()
  })

  it('always shows the rating denominator', async () => {
    const user = userEvent.setup()
    renderPage()
    await user.click(screen.getByRole('button', { name: /generate report/i }))

    expect(await screen.findByText('4.6 / 5')).toBeTruthy()
  })

  /** A converted figure must never be presented as if it were native. */
  it('labels a normalised rating as normalised', async () => {
    const user = userEvent.setup()
    renderPage()
    await user.click(screen.getByRole('button', { name: /generate report/i }))

    await screen.findByText('3.9 / 5')
    expect(screen.getByText(/normalised from mixed scales/i)).toBeTruthy()
  })

  it('refuses a backwards range', async () => {
    const user = userEvent.setup()
    renderPage()
    const [start, end] = screen.getAllByDisplayValue(/^\d{4}-\d{2}-\d{2}$/)
    await user.clear(end)
    await user.type(end, '2020-01-01')

    expect(screen.getByRole('button', { name: /generate report/i })).toHaveProperty('disabled', true)
    expect(screen.getByText(/end date cannot be before/i)).toBeTruthy()
  })
})
