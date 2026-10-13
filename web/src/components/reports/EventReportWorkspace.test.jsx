import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * THE EVENT'S NARRATIVE REPORT TAB.
 *
 * The workspace lives INSIDE the event, so it is loaded by event id and the
 * report is always that event's. Pinned here:
 *
 *   - an unfinished event cannot start a report, and says why (server's reason)
 *   - a finished event starts its report from this tab
 *   - a Gemini draft is shown as unreviewed and cannot be finalized
 *   - a failed AI call keeps the editor's text and shows the server's fix hint
 *   - regenerating over unsaved text asks first
 *   - a finalized report is read-only and exportable
 */

const analytics = {
  event: { title: 'Research Colloquium', date_label: 'Sep 15, 2026', category: 'Seminar', event_mode: 'On-Ground', venue: 'Auditorium' },
  registration: { applicable: true, registered: 5 },
  attendance: { applicable: true, session_count: 1, attended: 3, registered_attended: 3, attendance_rate: 60,
    records_by_status: { Present: 3, Late: 0, Absent: 2, Excused: 0 }, sessions: [] },
  survey: { applicable: false, reason: 'Surveys were not enabled for this event.' },
}

const version = (id, n, source, narrative, extra = {}) => ({
  version_id: id, version_number: n, source, narrative, saved_by: 'Maria Santos',
  saved_at: '2026-09-20T19:00:00+08:00', excerpt: narrative.slice(0, 40), ai: null, ...extra,
})

const reportWith = (over = {}) => ({
  report_id: 7, report_status: 'Draft', version_count: 1,
  event: { event_id: 3, title: 'Research Colloquium', date_label: 'Sep 15, 2026' },
  permissions: { can_manage: true, can_approve: true },
  analytics, analytics_basis: 'live', ai_available: true, ai_provider: 'Google Gemini API',
  current: null, versions: [], exports: [],
  ...over,
})

const AI_DRAFT = version(11, 1, 'AIGenerated', 'Of 5 registered participants, 3 attended.',
  { ai: { warnings: [], ungrounded_numbers: [] } })
const SAVED = version(12, 2, 'HumanEdited', 'Of the 5 registered participants, 3 attended (60%).')

/** What GET /events/{id}/report returns. */
let payload
const api = {
  forEvent: vi.fn(async () => ({ data: { data: payload } })),
  start: vi.fn(), save: vi.fn(), generate: vi.fn(), finalize: vi.fn(), restore: vi.fn(),
  reopen: vi.fn(), archive: vi.fn(), unarchive: vi.fn(), version: vi.fn(),
  pdf: vi.fn(async () => ({ data: new Blob(['%PDF']), headers: { 'content-disposition': 'attachment; filename="r.pdf"' } })),
}
vi.mock('../../api/endpoints', () => ({ eventReports: new Proxy({}, { get: (_, k) => (...a) => api[k](...a) }) }))
vi.mock('../../api/client', () => ({
  errorMessage: (e) => e?.response?.data?.error?.message ?? String(e),
  errorCode: (e) => e?.response?.data?.error?.code,
}))
let confirmAnswer = true
const confirmSpy = vi.fn(async () => confirmAnswer)
vi.mock('../ConfirmDialog', () => ({ useConfirm: () => confirmSpy }))
vi.mock('../Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('../../hooks/useRealtime', () => ({ useRealtimeRefresh: () => {}, useRealtimeConnected: () => false }))

const { default: EventReportWorkspace } = await import('./EventReportWorkspace')

const renderTab = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <EventReportWorkspace eventId={3} />
  </QueryClientProvider>)

const fail = (code, message, status = 503, details = null) => Object.assign(new Error(message),
  { response: { status, data: { success: false, error: { code, message, details } } } })

beforeEach(() => {
  Object.values(api).forEach((f) => f.mockClear?.())
  confirmSpy.mockClear(); confirmAnswer = true
  URL.createObjectURL = vi.fn(() => 'blob:x'); URL.revokeObjectURL = vi.fn()
  HTMLAnchorElement.prototype.click = vi.fn()
})

describe('report generation lives inside the event', () => {
  it('loads the report by EVENT, not by report id', async () => {
    payload = { report: reportWith({ current: SAVED, versions: [SAVED] }), can_create: false, blocked_reason: null }
    renderTab()
    await screen.findByLabelText('Report narrative')
    expect(api.forEvent).toHaveBeenCalledWith(3)
  })

  it('an unfinished event cannot start a report and is told why', async () => {
    payload = { report: null, can_create: false, can_manage: true,
      blocked_reason: 'This event has not finished yet. A report can be written once it is over.' }
    renderTab()
    expect(await screen.findByTestId('report-blocked')).toBeTruthy()
    expect(screen.getByText(/has not finished yet/i)).toBeTruthy()
    expect(screen.queryByRole('button', { name: /start narrative report/i })).toBeNull()
    expect(screen.queryByLabelText('Report narrative')).toBeNull()
    expect(api.start).not.toHaveBeenCalled()
  })

  it('a finished event starts its report from this tab', async () => {
    payload = { report: null, can_create: true, can_manage: true, blocked_reason: null }
    api.start.mockResolvedValueOnce({ data: { data: reportWith() } })
    renderTab()
    await userEvent.setup().click(await screen.findByRole('button', { name: /start narrative report/i }))
    expect(api.start).toHaveBeenCalledWith(3)
    await waitFor(() => expect(screen.getByLabelText('Report narrative')).toBeTruthy())
  })

  it('a viewer who cannot manage is not offered the start action', async () => {
    payload = { report: null, can_create: false, can_manage: false, blocked_reason: null }
    renderTab()
    expect(await screen.findByText(/do not have permission to start one/i)).toBeTruthy()
  })
})

describe('organizer final authority', () => {
  it('an unreviewed Gemini draft is labelled and cannot be finalized', async () => {
    payload = { report: reportWith({ current: AI_DRAFT, versions: [AI_DRAFT] }) }
    renderTab()
    expect(await screen.findByText(/unreviewed google gemini draft/i)).toBeTruthy()
    expect(screen.getByRole('button', { name: /finalize/i }).disabled).toBe(true)
  })

  it('accepting the draft saves it as the organizer, based on that version', async () => {
    payload = { report: reportWith({ current: AI_DRAFT, versions: [AI_DRAFT] }) }
    api.save.mockResolvedValueOnce({ data: { data: reportWith({ current: SAVED, versions: [SAVED, AI_DRAFT] }) } })
    renderTab()
    await userEvent.setup().click(await screen.findByRole('button', { name: /accept & save this draft/i }))
    expect(api.save).toHaveBeenCalledWith(7, AI_DRAFT.narrative, 11)
    await waitFor(() => expect(screen.getByRole('button', { name: /finalize/i }).disabled).toBe(false))
  })

  it('the organizer edit is what gets saved', async () => {
    payload = { report: reportWith({ current: AI_DRAFT, versions: [AI_DRAFT] }) }
    api.save.mockResolvedValueOnce({ data: { data: reportWith({ current: SAVED, versions: [SAVED, AI_DRAFT] }) } })
    const user = userEvent.setup()
    renderTab()
    const box = await screen.findByLabelText('Report narrative')
    await user.clear(box)
    await user.type(box, 'My own wording.')
    expect(screen.getByText('Unsaved changes')).toBeTruthy()
    expect(screen.getByRole('button', { name: /finalize/i }).disabled).toBe(true)
    await user.click(screen.getByRole('button', { name: /save narrative/i }))
    expect(api.save).toHaveBeenCalledWith(7, 'My own wording.', 11)
  })

  it('a Gemini failure keeps unsaved text and shows the server\'s fix hint', async () => {
    payload = { report: reportWith({ current: SAVED, versions: [SAVED] }) }
    api.generate.mockRejectedValueOnce(fail('AI_TLS_ERROR',
      'EUnify could not establish a secure connection to the Google Gemini API from this server.', 503,
      { hint: 'Set GEMINI_CA_BUNDLE to cacert.pem, then run: php artisan config:clear' }))
    const user = userEvent.setup()
    renderTab()
    const box = await screen.findByLabelText('Report narrative')
    await user.type(box, ' Extra sentence.')
    await user.click(screen.getByRole('button', { name: /regenerate draft/i }))
    expect(confirmSpy).toHaveBeenCalledWith(expect.objectContaining({ title: 'Replace your unsaved text?' }))
    expect(await screen.findByRole('alert')).toBeTruthy()
    expect(screen.getByText(/secure connection/i)).toBeTruthy()
    expect(screen.getByTestId('error-hint').textContent).toMatch(/GEMINI_CA_BUNDLE/)
    expect(screen.getByText(/nothing was changed/i)).toBeTruthy()
    expect(box.value).toBe(SAVED.narrative + ' Extra sentence.')
  })

  it('declining the regenerate prompt sends nothing', async () => {
    payload = { report: reportWith({ current: SAVED, versions: [SAVED] }) }
    confirmAnswer = false
    renderTab()
    await userEvent.setup().click(await screen.findByRole('button', { name: /regenerate draft/i }))
    expect(api.generate).not.toHaveBeenCalled()
  })

  it('a version conflict keeps the text in the editor', async () => {
    payload = { report: reportWith({ current: SAVED, versions: [SAVED] }) }
    api.save.mockRejectedValueOnce(fail('VERSION_CONFLICT', 'This report changed since you opened it.', 409))
    const user = userEvent.setup()
    renderTab()
    const box = await screen.findByLabelText('Report narrative')
    await user.type(box, ' Mine.')
    await user.click(screen.getByRole('button', { name: /save narrative/i }))
    expect(await screen.findByText(/your text is still in the editor/i)).toBeTruthy()
    expect(box.value).toBe(SAVED.narrative + ' Mine.')
  })

  it('without a Gemini key the draft button is disabled and manual writing works', async () => {
    payload = { report: reportWith({ ai_available: false }) }
    renderTab()
    expect((await screen.findByRole('button', { name: /generate draft with google gemini/i })).disabled).toBe(true)
    expect(screen.getByText(/not configured on this server/i)).toBeTruthy()
    expect(screen.getByLabelText('Report narrative').disabled).toBe(false)
  })

  it('a finalized report is read-only and exports the PDF', async () => {
    payload = { report: reportWith({ report_status: 'Finalized', analytics_basis: 'saved_with_version',
      current: SAVED, versions: [SAVED, AI_DRAFT] }) }
    renderTab()
    expect(await screen.findByTestId('narrative-readonly')).toBeTruthy()
    expect(screen.queryByLabelText('Report narrative')).toBeNull()
    expect(screen.getByTestId('report-status').textContent).toMatch(/finalized · approved/i)
    await userEvent.setup().click(screen.getByRole('button', { name: /export pdf/i }))
    expect(api.pdf).toHaveBeenCalledWith(7)
  })

  it('a draft cannot be exported', async () => {
    payload = { report: reportWith({ current: SAVED, versions: [SAVED] }) }
    renderTab()
    expect((await screen.findByRole('button', { name: /export pdf/i })).disabled).toBe(true)
  })

  it('a collaborator without approval rights cannot finalize', async () => {
    payload = { report: reportWith({ current: SAVED, versions: [SAVED], permissions: { can_manage: true, can_approve: false } }) }
    renderTab()
    await screen.findByLabelText('Report narrative')
    expect(screen.queryByRole('button', { name: /finalize/i })).toBeNull()
  })

  it('a viewer without manage rights sees no editor', async () => {
    payload = { report: reportWith({ current: SAVED, versions: [SAVED], permissions: { can_manage: false, can_approve: false } }) }
    renderTab()
    expect(await screen.findByTestId('narrative-readonly')).toBeTruthy()
    expect(screen.queryByRole('button', { name: /generate/i })).toBeNull()
  })
})
