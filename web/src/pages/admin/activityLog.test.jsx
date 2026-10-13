import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * THE AUDIT TRAIL IS READ ONE PAGE AT A TIME, FROM THE SERVER.
 *
 * The page used to call the endpoint with no arguments: no page parameter, no
 * filters, and the response's meta discarded. It showed whatever the first page
 * happened to be and there was no way to reach the second.
 *
 * Pinned here: every control becomes a server query parameter, and nothing is
 * filtered or paged in the browser.
 */

const list = vi.fn()
vi.mock('../../api/endpoints', () => ({ activityLogs: { list: (...a) => list(...a) } }))

const { default: ActivityLogPage } = await import('./ActivityLog')

const rows = (n, from = 1) => Array.from({ length: n }, (_, i) => ({
  log_id: from + i,
  actor: 'Maria Santos',
  action_type: 'attendance.manual_recorded',
  action_label: 'Manual recorded',
  module_name: 'Attendance',
  description: `Attendance manually changed for participant #${from + i}`,
  ip_address: '10.0.0.4',
  created_at: '2026-10-04T10:00:00+08:00',
}))

const reply = (items, meta = {}) => ({ data: {
  data: items,
  meta: {
    current_page: 1, last_page: 1, per_page: 25, total: items.length,
    filters: {
      modules: ['Events', 'Attendance', 'Reporting'],
      actions: [
        { value: 'attendance.manual_recorded', label: 'Manual recorded' },
        { value: 'event.published', label: 'Published' },
      ],
    },
    ...meta,
  },
} })

const show = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <ActivityLogPage />
  </QueryClientProvider>)

/** The parameters of the most recent request. */
const sent = () => list.mock.calls.at(-1)?.[0] ?? {}

beforeEach(() => { list.mockReset(); list.mockResolvedValue(reply(rows(3))) })

describe('server-side pagination', () => {
  it('asks for a page, and renders only the page it was given', async () => {
    list.mockResolvedValue(reply(rows(25), { last_page: 4, total: 92 }))
    show()

    await screen.findByText('Attendance manually changed for participant #1')
    expect(sent().page).toBe(1)
    expect(screen.getAllByRole('row')).toHaveLength(26)        // 25 rows + header
    expect(screen.getByTestId('log-count').textContent).toMatch(/92 entries/)
    expect(screen.getByTestId('log-page').textContent).toMatch(/Page 1 of 4/)
  })

  it('Next requests the NEXT page from the server', async () => {
    list.mockResolvedValue(reply(rows(25), { last_page: 4, total: 92 }))
    show()
    await screen.findByTestId('log-page')

    await userEvent.setup().click(screen.getByRole('button', { name: 'Next' }))
    await waitFor(() => expect(sent().page).toBe(2))
  })

  it('Previous is unavailable on the first page', async () => {
    list.mockResolvedValue(reply(rows(25), { last_page: 4, total: 92 }))
    show()
    await screen.findByTestId('log-page')
    expect(screen.getByRole('button', { name: 'Previous' }).disabled).toBe(true)
  })

  it('a single page shows no pager at all', async () => {
    show()
    await screen.findByText(/participant #1/)
    expect(screen.queryByTestId('log-page')).toBeNull()
  })
})

describe('filters query the backend', () => {
  it('module, action and actor are sent as parameters', async () => {
    const user = userEvent.setup()
    show()
    await screen.findByText(/participant #1/)

    await user.selectOptions(screen.getByLabelText('Module'), 'Attendance')
    await waitFor(() => expect(sent().module_name).toBe('Attendance'))

    await user.selectOptions(screen.getByLabelText('Action'), 'event.published')
    await waitFor(() => expect(sent().action_type).toBe('event.published'))

    await user.type(screen.getByLabelText('Actor'), 'Maria')
    await waitFor(() => expect(sent().actor).toBe('Maria'))
  })

  it('the date range is sent as from and to', async () => {
    show()
    await screen.findByText(/participant #1/)

    const user = userEvent.setup()
    await user.type(screen.getByLabelText('From'), '2026-10-01')
    await waitFor(() => expect(sent().from).toBe('2026-10-01'))
    await user.type(screen.getByLabelText('To'), '2026-10-04')
    await waitFor(() => expect(sent().to).toBe('2026-10-04'))
  })

  it('filter options come from the server, not a hardcoded list', async () => {
    show()
    await screen.findByText(/participant #1/)
    expect(screen.getByRole('option', { name: 'Reporting' })).toBeTruthy()
    expect(screen.getByRole('option', { name: 'Manual recorded' })).toBeTruthy()
  })

  it('changing a filter returns to page one', async () => {
    list.mockResolvedValue(reply(rows(25), { last_page: 4, total: 92 }))
    const user = userEvent.setup()
    show()
    await screen.findByTestId('log-page')

    await user.click(screen.getByRole('button', { name: 'Next' }))
    await waitFor(() => expect(sent().page).toBe(2))

    await user.selectOptions(screen.getByLabelText('Module'), 'Events')
    await waitFor(() => expect(sent().page).toBe(1))
  })

  it('empty filters are not sent', async () => {
    show()
    await screen.findByText(/participant #1/)
    expect(sent()).toEqual({ page: 1 })
  })

  it('clearing restores the unfiltered query', async () => {
    const user = userEvent.setup()
    show()
    await screen.findByText(/participant #1/)

    await user.selectOptions(screen.getByLabelText('Module'), 'Attendance')
    await waitFor(() => expect(sent().module_name).toBe('Attendance'))

    await user.click(screen.getByRole('button', { name: /clear filters/i }))
    await waitFor(() => expect(sent()).toEqual({ page: 1 }))
  })
})

describe('the table reads as an audit trail', () => {
  it('shows a readable action label and keeps the code available', async () => {
    show()
    const cells = await screen.findAllByTitle('attendance.manual_recorded')
    expect(cells[0].textContent).toBe('Manual recorded')
    // The raw code is not what an administrator reads.
    expect(screen.queryByText('attendance.manual_recorded')).toBeNull()
  })

  it('says that routine activity is not recorded here', async () => {
    show()
    expect(await screen.findByText(/routine activity/i)).toBeTruthy()
  })

  it('an empty result is explained rather than left blank', async () => {
    list.mockResolvedValue(reply([], { total: 0 }))
    show()
    expect(await screen.findByText(/no administrative activity recorded yet/i)).toBeTruthy()
  })
})
