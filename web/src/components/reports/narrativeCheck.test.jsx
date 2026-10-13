import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * THE REPORT PAGE: DAY-BY-DAY ATTENDANCE AND A SIMPLE REVIEW.
 *
 *  - Visual analytics show each day's own Present/Late/Absent/Excused records
 *    and attendees - never a combined event-wide status chart that reads like
 *    people. Both audit tables stay.
 *  - A date outside the event's recorded dates is shown as a data issue.
 *  - There is no sentence-by-sentence "Narrative check" panel and no extra
 *    confirmation: Finalize is one request. The stale-figure protection stays,
 *    as one short message.
 */

const daily = [
  { day: 1, date: '2026-10-05', date_label: 'Oct 5, 2026', sessions: ['Day 1'], session_count: 1, outside_event_dates: false,
    records_by_status: { Present: 7, Late: 1, Absent: 0, Excused: 0 }, record_count: 8, attended: 8 },
  { day: 2, date: '2026-10-06', date_label: 'Oct 6, 2026', sessions: ['Day 2'], session_count: 1, outside_event_dates: false,
    records_by_status: { Present: 7, Late: 2, Absent: 0, Excused: 0 }, record_count: 9, attended: 9 },
  { day: 3, date: '2026-10-07', date_label: 'Oct 7, 2026', sessions: ['Day 3'], session_count: 1, outside_event_dates: false,
    records_by_status: { Present: 6, Late: 0, Absent: 1, Excused: 0 }, record_count: 7, attended: 6 },
]
const sessions = daily.map((d, i) => ({ session_id: i + 1, session_name: `Day ${d.day}`, date: d.date,
  ...d.records_by_status, total: d.record_count, attended: d.attended }))
const analytics = {
  event: { title: 'Cybersecurity Awareness Week', date_label: 'Oct 5-7, 2026', category: 'Workshop', event_mode: 'On-Ground', venue: 'Hall' },
  registration: { applicable: true, registered: 10 },
  attendance: { applicable: true, session_count: 3, attended: 9, registered_attended: 9, attendance_rate: 90, record_count: 24,
    attended_every_session: 5, records_by_status: { Present: 20, Late: 3, Absent: 1, Excused: 0 }, daily, sessions },
  survey: { applicable: false, reason: 'Surveys were not enabled for this event.' },
}
const SAVED = { version_id: 12, version_number: 2, source: 'HumanEdited', saved_by: 'Maria',
  narrative: 'The three-day workshop drew 9 distinct attendees.', excerpt: 'The three-day', ai: null }

let payload
const api = { forEvent: vi.fn(async () => ({ data: { data: payload } })), finalize: vi.fn(), save: vi.fn(), generate: vi.fn() }
vi.mock('../../api/endpoints', () => ({ eventReports: new Proxy({}, { get: (_, k) => (...a) => api[k]?.(...a) }) }))
vi.mock('../../api/client', () => ({
  errorMessage: (e) => e?.response?.data?.error?.message ?? String(e),
  errorCode: (e) => e?.response?.data?.error?.code,
}))
vi.mock('../ConfirmDialog', () => ({ useConfirm: () => async () => true }))
vi.mock('../Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('../../hooks/useRealtime', () => ({ useRealtimeRefresh: () => {}, useRealtimeConnected: () => false }))

const { default: EventReportWorkspace } = await import('./EventReportWorkspace')
const { AttendanceChart } = await import('./ReportAnalytics')

const report = (over = {}) => ({
  report_id: 7, report_status: 'Draft', version_count: 2,
  event: { event_id: 3, title: 'Cybersecurity Awareness Week', date_label: 'Oct 5-7, 2026' },
  permissions: { can_manage: true, can_approve: true }, analytics, analytics_basis: 'live',
  ai_available: true, current: SAVED, versions: [SAVED], exports: [], stale_figures: [], ...over,
})
const renderTab = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <EventReportWorkspace eventId={3} />
  </QueryClientProvider>)
const refusal = (code, message, details, status) => Object.assign(new Error(message),
  { response: { status, data: { success: false, error: { code, message, details } } } })

beforeEach(() => { Object.values(api).forEach((f) => f.mockReset?.()); api.forEvent.mockImplementation(async () => ({ data: { data: payload } })) })

describe('visual analytics: day by day', () => {
  it('shows each day with its own status records and attendees, and no combined event-wide status chart', async () => {
    payload = { report: report() }
    renderTab()
    const cards = await screen.findAllByTestId('day-card')
    expect(cards.map((c) => within(c).getByRole('img').getAttribute('aria-label'))).toEqual([
      'Day 1 · Oct 5, 2026: 8 records - Present 7, Late 1, Absent 0, Excused 0',
      'Day 2 · Oct 6, 2026: 9 records - Present 7, Late 2, Absent 0, Excused 0',
      'Day 3 · Oct 7, 2026: 7 records - Present 6, Late 0, Absent 1, Excused 0',
    ])
    expect(within(cards[1]).getByTestId('day-card-summary').textContent).toBe('9 attendance records · 9 people attended (of 10 registered)')
    // The event-wide totals (20 Present, 3 Late across all days) are not drawn as status bars.
    expect(screen.queryByRole('img', { name: /attendance records by status/i })).toBeNull()
    expect(screen.queryByRole('img', { name: /Present 20/ })).toBeNull()
    // Both audit tables remain.
    expect(within(screen.getByTestId('daily-table')).getAllByRole('row')).toHaveLength(4)
    expect(within(screen.getByTestId('session-table')).getAllByRole('row')).toHaveLength(4)
  })

  it('a date outside the recorded event dates is a flagged data issue, not "Day 4"', () => {
    const stray = { day: null, date: '2026-10-08', date_label: 'Oct 8, 2026', sessions: ['Day 4'], session_count: 1,
      outside_event_dates: true, records_by_status: { Present: 7, Late: 0, Absent: 0, Excused: 0 }, record_count: 7, attended: 7 }
    render(<AttendanceChart attendance={{ ...analytics.attendance, daily: [...daily, stray] }} registered={10} />)
    const cards = screen.getAllByTestId('day-card')
    expect(cards).toHaveLength(4)
    expect(within(cards[3]).getByTestId('day-card-outside').textContent).toMatch(/Outside the event.s recorded dates/)
    expect(cards[3].textContent).toMatch(/^Oct 8, 2026/)
    expect(screen.queryByText(/Day 4 ·/)).toBeNull()
    expect(within(screen.getByTestId('daily-table')).getByText('Outside recorded dates')).toBeTruthy()
  })

  it('scales to many days and hundreds of participants without summing them', () => {
    const many = Array.from({ length: 6 }, (_, i) => ({ day: i + 1, date: `2026-10-${String(12 + i).padStart(2, '0')}`,
      date_label: `Oct ${12 + i}, 2026`, sessions: [`D${i + 1}`], session_count: 1, outside_event_dates: false,
      records_by_status: { Present: 480 + i, Late: 25, Absent: 10, Excused: 3 }, record_count: 518 + i, attended: 505 + i }))
    render(<AttendanceChart attendance={{ ...analytics.attendance, attended: 540, daily: many, sessions: [] }} registered={560} />)
    const cards = screen.getAllByTestId('day-card')
    expect(cards).toHaveLength(6)
    expect(within(cards[5]).getByTestId('day-card-summary').textContent).toBe('523 attendance records · 510 people attended (of 560 registered)')
    expect(document.body.textContent).not.toContain('3045')                     // the sum of the days' attendees
  })

  it('a one-day schedule has one card and no day table', () => {
    render(<AttendanceChart attendance={{ ...analytics.attendance, daily: daily.slice(0, 1), sessions: sessions.slice(0, 1) }} />)
    expect(screen.getAllByTestId('day-card')).toHaveLength(1)
    expect(screen.queryByTestId('daily-table')).toBeNull()
  })
})

describe('review and finalize', () => {
  it('has no narrative-check panel, and finalizing is a single request', async () => {
    payload = { report: report({ narrative_check: [{ type: 'wrong_day', claim: 'x', message: 'y' }] }) }
    api.finalize.mockResolvedValueOnce({ data: { data: report({ report_status: 'Finalized' }) } })
    renderTab()
    await userEvent.setup().click(await screen.findByRole('button', { name: /finalize & approve/i }))
    expect(screen.queryByTestId('narrative-check')).toBeNull()
    expect(screen.queryByText(/statements? to review/i)).toBeNull()
    expect(api.finalize).toHaveBeenCalledTimes(1)
    expect(api.finalize).toHaveBeenCalledWith(7)
    expect(screen.queryByTestId('finalize-reviewed')).toBeNull()
  })

  it('shows one plain review reminder above the draft, and no diagnostics', async () => {
    const AI = { ...SAVED, version_id: 13, version_number: 3, source: 'AIGenerated',
      ai: { provider: 'Google Gemini API', warnings: [] } }
    payload = { report: report({ current: AI, versions: [AI, SAVED] }) }
    renderTab()
    expect((await screen.findByTestId('review-reminder')).textContent)
      .toBe('Before finalizing, verify the event details, attendance figures and survey results in this narrative.')
    expect(screen.queryByTestId('ai-warnings')).toBeNull()
    expect(screen.queryByTestId('narrative-check')).toBeNull()
    expect(document.body.textContent).not.toMatch(/not in EUnify|Check this statement/)
    expect(document.body.textContent).toMatch(/every date, count, percentage and rating is written by EUnify/)
  })

  it('an outdated draft shows one short message, with the details folded away', async () => {
    payload = { report: report({ stale_figures: [
      { metric: 'day:2026-10-06.d.records_by_status.Late', scope: 'day', label: 'Day 2 (Oct 6, 2026) — Late records', saved: 1, live: 2 },
      { metric: 'attendance.attended', scope: 'event', label: 'Attended', saved: 8, live: 9 }] }) }
    renderTab()
    const box = await screen.findByTestId('stale-figures')
    expect(box.textContent).toMatch(/^The event.s figures changed after this narrative was saved\. Review the narrative and save it again before finalizing\./)
    expect(box.querySelector('details')).toBeTruthy()
    expect(box.querySelector('details').hasAttribute('open')).toBe(false)
    expect(within(box).getByText('What changed (2)')).toBeTruthy()
  })

  it('finalizing an outdated draft is still refused and says what changed', async () => {
    payload = { report: report() }
    api.finalize.mockRejectedValueOnce(refusal('FIGURES_CHANGED', "The event's figures changed after this narrative was saved.",
      { figures: [{ metric: 'day:2026-10-05.d.records_by_status.Present', scope: 'day',
                    label: 'Day 1 (Oct 5, 2026) — Present records', saved: 7, live: 8 }] }, 409))
    renderTab()
    await userEvent.setup().click(await screen.findByRole('button', { name: /finalize & approve/i }))
    const alert = await screen.findByRole('alert')
    expect(alert.textContent).toContain("The event's figures changed after this narrative was saved.")
    expect(within(alert).getByTestId('finalize-figures').textContent).toContain('Day 1 (Oct 5, 2026) — Present records: 7 → 8')
    expect(api.finalize).toHaveBeenCalledTimes(1)
  })
})
