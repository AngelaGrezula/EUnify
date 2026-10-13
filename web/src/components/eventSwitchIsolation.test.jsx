import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * MOVING FROM ONE EVENT TO ANOTHER ON THE SAME PAGE.
 *
 * /events/:id reuses the mounted page, so the Attendance module and the
 * report workspace receive a new eventId without remounting. Nothing selected
 * or typed for the first event may be shown, fetched or kept for the second.
 */

const sessionsByEvent = {
  1: [{ session_id: 11, session_name: 'Alpha Day 1', session_status: 'Closed', effective_status: 'Closed', has_expired: true,
        session_start: '2026-08-19T09:00:00+08:00', session_end: '2026-08-19T12:00:00+08:00', grace_minutes: 15, has_records: true }],
  2: [{ session_id: 22, session_name: 'Bravo Day 1', session_status: 'Closed', effective_status: 'Closed', has_expired: true,
        session_start: '2026-09-01T09:00:00+08:00', session_end: '2026-09-01T12:00:00+08:00', grace_minutes: 15, has_records: true }],
}
const rosterBySession = { 11: 'Ana Alpha', 22: 'Ben Bravo' }
const reportByEvent = {
  1: { report_id: 101, title: 'Alpha', narrative: 'Alpha narrative.' },
  2: { report_id: 202, title: 'Bravo', narrative: 'Bravo narrative.' },
}

const attendance = {
  sessions: vi.fn(async (eventId) => ({ data: { data: sessionsByEvent[eventId] } })),
  records: vi.fn(async (sid) => ({ data: {
    data: [{ attendance_id: sid, user_id: sid, participant_name: rosterBySession[sid], attendance_status: 'Present',
             attendance_method: 'QR', check_in_time: '2026-08-19T09:02:00+08:00', check_out_time: null, manually_corrected: false }],
    meta: { current_page: 1, last_page: 1, total: 1, per_page: 25, from: 1, to: 1, session_total: 1, flagged_total: 0 } } })),
}
const eventReports = {
  forEvent: vi.fn(async (eventId) => {
    const r = reportByEvent[eventId]
    const v = { version_id: r.report_id * 10, version_number: 1, source: 'HumanEdited', narrative: r.narrative, excerpt: r.narrative }
    return { data: { data: { report: {
      report_id: r.report_id, report_status: 'Draft', version_count: 1, event: { event_id: eventId, title: r.title },
      permissions: { can_manage: true, can_approve: true }, analytics: { event: { title: r.title } }, analytics_basis: 'live',
      ai_available: false, current: v, versions: [v], exports: [], stale_figures: [], narrative_check: [] } } } }
  }),
}
vi.mock('../api/endpoints', () => ({
  attendance: new Proxy({}, { get: (_, k) => (...a) => attendance[k]?.(...a) }),
  eventReports: new Proxy({}, { get: (_, k) => (...a) => eventReports[k]?.(...a) }),
}))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), errorCode: () => null, default: {} }))
vi.mock('./Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('./ConfirmDialog', () => ({ useConfirm: () => async () => true }))
vi.mock('./OnlineAttendanceImport', () => ({ default: () => null }))
vi.mock('../hooks/useLiveEventData', () => ({ useLiveEventData: () => ({ data: null }) }))
vi.mock('../hooks/useRealtime', () => ({ useRealtimeConnected: () => true, useRealtimeRefresh: () => {} }))

const { default: AttendanceModule } = await import('./AttendanceModule')
const { default: EventReportWorkspace } = await import('./reports/EventReportWorkspace')

const wrap = (qc, node) => (
  <QueryClientProvider client={qc}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)

beforeEach(() => { Object.values(attendance).forEach((f) => f.mockClear()); Object.values(eventReports).forEach((f) => f.mockClear()) })

describe('Attendance tab', () => {
  it("does not keep the previous event's selected session or roster", async () => {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const { rerender } = render(wrap(qc, <AttendanceModule eventId={1} enabled readOnly eventEnded />))
    await userEvent.setup().click(await screen.findByRole('button', { name: /view roster/i }))
    expect(await screen.findByText('Ana Alpha')).toBeTruthy()

    rerender(wrap(qc, <AttendanceModule eventId={2} enabled readOnly eventEnded />))
    expect(await screen.findByText('Bravo Day 1')).toBeTruthy()
    await waitFor(() => expect(screen.queryByText('Ana Alpha')).toBeNull())
    // Nothing is fetched for event 1's session after the switch.
    const after = attendance.records.mock.calls.length
    await new Promise((r) => setTimeout(r, 30))
    expect(attendance.records.mock.calls.slice(after).filter(([sid]) => sid === 11)).toHaveLength(0)
  })
})

describe('Narrative report tab', () => {
  it("never shows one event's unsaved text in another event's editor", async () => {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const { rerender } = render(wrap(qc, <EventReportWorkspace eventId={1} />))
    const editor = await screen.findByLabelText('Report narrative')
    await waitFor(() => expect(editor.value).toBe('Alpha narrative.'))
    await userEvent.setup().type(editor, ' Unsaved Alpha words.')

    rerender(wrap(qc, <EventReportWorkspace eventId={2} />))
    await waitFor(() => expect(screen.getByLabelText('Report narrative').value).toBe('Bravo narrative.'))
    expect(screen.queryByText(/unsaved changes/i)).toBeNull()
  })
})
