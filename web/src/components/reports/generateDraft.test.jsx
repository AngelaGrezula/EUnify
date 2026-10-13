import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, act } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * GENERATE DRAFT: ONE REQUEST, AND THE TRUTH ABOUT WHAT HAPPENED.
 *
 *  - a double click sends one request, with an idempotency key
 *  - success shows the saved draft, no error
 *  - a Gemini error (AI_*) says no draft was created
 *  - a lost response / timeout: the report is reloaded and the request's own
 *    draft found - shown as saved, never as a failure
 *  - saved but not reloadable: a "saved" notice, not an error
 *  - nothing found: "could not confirm", never "Gemini failed"
 */

const analytics = {
  event: { title: 'Research Colloquium', date_label: 'Sep 15, 2026' },
  registration: { applicable: true, registered: 4 },
  attendance: { applicable: true, session_count: 1, attended: 3, attendance_rate: 75, record_count: 3,
    records_by_status: { Present: 2, Late: 1, Absent: 0, Excused: 0 }, sessions: [] },
  survey: { applicable: false, reason: 'Surveys were not enabled for this event.' },
}
const report = (over = {}) => ({
  report_id: 7, report_status: 'Draft', version_count: 0, event: { event_id: 3, title: 'Research Colloquium' },
  permissions: { can_manage: true, can_approve: true }, analytics, analytics_basis: 'live', ai_available: true,
  current: null, versions: [], exports: [], stale_figures: [], ...over,
})
const draft = (requestId, n = 1) => ({ version_id: 40 + n, version_number: n, source: 'AIGenerated',
  narrative: 'The colloquium brought researchers together.', excerpt: 'The colloquium', ai: { request_id: requestId, warnings: [] } })

let payload
const api = { forEvent: vi.fn(async () => ({ data: { data: payload } })), generate: vi.fn() }
vi.mock('../../api/endpoints', () => ({ eventReports: new Proxy({}, { get: (_, k) => (...a) => api[k]?.(...a) }) }))
vi.mock('../../api/client', () => ({
  errorMessage: (e) => e?.response?.data?.error?.message ?? e?.message ?? String(e),
  errorCode: (e) => e?.response?.data?.error?.code,
}))
vi.mock('../ConfirmDialog', () => ({ useConfirm: () => async () => true }))
const success = vi.fn()
vi.mock('../Toast', () => ({ useToast: () => ({ success, error: vi.fn() }) }))
vi.mock('../../hooks/useRealtime', () => ({ useRealtimeRefresh: () => {}, useRealtimeConnected: () => false }))

const { default: EventReportWorkspace } = await import('./EventReportWorkspace')

const renderTab = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <EventReportWorkspace eventId={3} />
  </QueryClientProvider>)
const button = () => screen.findByRole('button', { name: /generate draft with google gemini/i })
const failure = (code, message, status, details) => Object.assign(new Error(message),
  { response: { status, data: { success: false, error: { code, message, details } } } })

beforeEach(() => {
  api.forEvent.mockReset(); api.generate.mockReset(); success.mockReset()
  payload = { report: report() }
  api.forEvent.mockImplementation(async () => ({ data: { data: payload } }))
})

describe('generate draft', () => {
  it('a double click sends one request, with an idempotency key, and shows the saved draft', async () => {
    let resolve
    api.generate.mockImplementation(() => new Promise((r) => { resolve = r }))
    renderTab()
    const b = await button()
    await act(async () => { b.click(); b.click() })
    expect(api.generate).toHaveBeenCalledTimes(1)
    const [reportId, requestId] = api.generate.mock.calls[0]
    expect(reportId).toBe(7)
    expect(requestId).toMatch(/^[A-Za-z0-9-]{8,}$/)
    expect((await screen.findByRole('button', { name: /generating with google gemini/i })).disabled).toBe(true)

    const saved = draft(requestId)
    await act(async () => resolve({ data: { data: report({ current: saved, versions: [saved], version_count: 1,
      draft_saved: true, replayed: false, version_id: 41, version_number: 1, warnings: [] }) } }))
    expect(screen.getByLabelText('Report narrative').value).toBe('The colloquium brought researchers together.')
    expect(screen.queryByRole('alert')).toBeNull()
    expect(success).toHaveBeenCalledWith('Draft generated. Review it before saving.')
  })

  it('a Gemini error says no draft was created, and the report is not reloaded behind it', async () => {
    api.generate.mockRejectedValueOnce(failure('AI_UNAVAILABLE',
      'The Google Gemini API is temporarily unavailable (for example, high demand). No draft was created and the report has not changed.',
      503, { draft_saved: false }))
    renderTab()
    await userEvent.setup().click(await button())
    const alert = await screen.findByRole('alert')
    expect(alert.textContent).toContain('No draft was created')
    expect(api.forEvent).toHaveBeenCalledTimes(1)        // the initial load only
  })

  it('a lost response after saving is reconciled: the saved draft is shown, not an error', async () => {
    api.generate.mockImplementationOnce(async (_id, requestId) => {
      const saved = draft(requestId, 3)
      payload = { report: report({ current: saved, versions: [saved], version_count: 3 }) }   // saved on the server
      throw Object.assign(new Error('timeout of 90000ms exceeded'), { code: 'ECONNABORTED' })
    })
    renderTab()
    await userEvent.setup().click(await button())
    expect((await screen.findByTestId('generate-notice')).textContent)
      .toBe('The connection was interrupted, but the draft was saved as version 3.')
    expect(screen.queryByRole('alert')).toBeNull()
    expect(screen.getByLabelText('Report narrative').value).toBe('The colloquium brought researchers together.')
    expect(api.generate).toHaveBeenCalledTimes(1)          // never retried automatically
  })

  it('a draft saved but not reloadable is reported as saved', async () => {
    api.generate.mockResolvedValueOnce({ data: { data: { report_id: 7, draft_saved: true, refresh_failed: true,
      version_id: 42, version_number: 2, warnings: [] } } })
    renderTab()
    await userEvent.setup().click(await button())
    expect((await screen.findByTestId('generate-notice')).textContent).toMatch(/^The draft was saved as version 2, but the updated report could not be loaded/)
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('an unknown outcome with no draft in the history is "could not confirm", never a Gemini failure', async () => {
    api.generate.mockRejectedValueOnce(failure(undefined, 'Request failed with status code 502', 502))
    renderTab()
    await userEvent.setup().click(await button())
    const alert = await screen.findByRole('alert')
    expect(alert.textContent).toMatch(/could not confirm whether a draft was created/)
    expect(alert.textContent).not.toMatch(/Gemini API is temporarily unavailable/)
    expect(api.generate).toHaveBeenCalledTimes(1)
    expect((await button()).disabled).toBe(false)             // the organizer may try again
  })

  it('"already in progress" is shown as such', async () => {
    api.generate.mockRejectedValueOnce(failure('GENERATION_IN_PROGRESS',
      'A draft for this report is already being generated. Wait a moment; it will appear in the version history.', 409))
    renderTab()
    await userEvent.setup().click(await button())
    expect((await screen.findByRole('alert')).textContent).toContain('already being generated')
  })
})
