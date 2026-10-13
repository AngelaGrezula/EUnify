import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes } from 'react-router-dom'

/**
 * THE ORGANIZER HAS THE FINAL SAY - pinned at the screen.
 *
 *   - a Google Gemini draft is shown as unreviewed and cannot be finalized
 *   - saving sends the organizer's text and the version it was based on
 *   - a failed AI call or a version conflict never loses the editor's text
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

let current
const api = {
  get: vi.fn(async () => ({ data: { data: current } })),
  save: vi.fn(), generate: vi.fn(), finalize: vi.fn(), restore: vi.fn(),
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
vi.mock('../../components/ConfirmDialog', () => ({ useConfirm: () => confirmSpy }))
vi.mock('../../components/Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('../../hooks/useRealtime', () => ({ useRealtimeRefresh: () => {}, useRealtimeConnected: () => false }))

const { default: ReportWorkspace } = await import('./ReportWorkspace')

const renderPage = () => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={['/reports/7']}>
        <Routes><Route path="/reports/:reportId" element={<ReportWorkspace />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>
  )
}

const fail = (code, message, status = 503) => Object.assign(new Error(message),
  { response: { status, data: { success: false, error: { code, message } } } })

beforeEach(() => {
  Object.values(api).forEach((f) => f.mockClear?.())
  confirmSpy.mockClear(); confirmAnswer = true
  URL.createObjectURL = vi.fn(() => 'blob:x'); URL.revokeObjectURL = vi.fn()
  HTMLAnchorElement.prototype.click = vi.fn()   // jsdom cannot navigate to a download
})

describe('report workspace — organizer final authority', () => {
  it('renders the analytics and the current narrative in the editor', async () => {
    current = reportWith({ current: SAVED, versions: [SAVED] })
    renderPage()
    expect(await screen.findByRole('heading', { name: 'Research Colloquium' })).toBeTruthy()
    expect(screen.getByText('60%')).toBeTruthy()
    expect(screen.getByLabelText('Report narrative').value).toBe(SAVED.narrative)
  })

  it('an unreviewed Gemini draft is labelled as such and cannot be finalized', async () => {
    current = reportWith({ current: AI_DRAFT, versions: [AI_DRAFT] })
    renderPage()
    expect(await screen.findByText(/unreviewed google gemini draft/i)).toBeTruthy()
    expect(screen.getByRole('button', { name: /finalize/i }).disabled).toBe(true)
  })

  it('accepting the draft saves it as the organizer, based on that version', async () => {
    current = reportWith({ current: AI_DRAFT, versions: [AI_DRAFT] })
    api.save.mockResolvedValueOnce({ data: { data: reportWith({ current: SAVED, versions: [SAVED, AI_DRAFT] }) } })
    renderPage()
    await userEvent.setup().click(await screen.findByRole('button', { name: /accept & save this draft/i }))
    expect(api.save).toHaveBeenCalledWith(7, AI_DRAFT.narrative, 11)
    await waitFor(() => expect(screen.getByRole('button', { name: /finalize/i }).disabled).toBe(false))
  })

  it('the organizer edit is what gets saved', async () => {
    current = reportWith({ current: AI_DRAFT, versions: [AI_DRAFT] })
    api.save.mockResolvedValueOnce({ data: { data: reportWith({ current: SAVED, versions: [SAVED, AI_DRAFT] }) } })
    const user = userEvent.setup()
    renderPage()
    const box = await screen.findByLabelText('Report narrative')
    await user.clear(box)
    await user.type(box, 'My own wording.')
    expect(screen.getByText('Unsaved changes')).toBeTruthy()
    // Finalize stays blocked while there are unsaved edits.
    expect(screen.getByRole('button', { name: /finalize/i }).disabled).toBe(true)
    await user.click(screen.getByRole('button', { name: /save narrative/i }))
    expect(api.save).toHaveBeenCalledWith(7, 'My own wording.', 11)
  })

  it('a Gemini failure keeps the unsaved text and says nothing changed', async () => {
    current = reportWith({ current: SAVED, versions: [SAVED] })
    api.generate.mockRejectedValueOnce(fail('AI_UNAVAILABLE', 'The Google Gemini API could not be reached.'))
    const user = userEvent.setup()
    renderPage()
    const box = await screen.findByLabelText('Report narrative')
    await user.type(box, ' Extra sentence.')
    await user.click(screen.getByRole('button', { name: /regenerate draft/i }))
    // Asked specifically about the UNSAVED text before anything was sent.
    expect(confirmSpy).toHaveBeenCalledWith(expect.objectContaining({ title: 'Replace your unsaved text?' }))
    expect(await screen.findByRole('alert')).toBeTruthy()
    expect(screen.getByText(/could not be reached/i)).toBeTruthy()
    expect(screen.getByText(/nothing was changed/i)).toBeTruthy()
    expect(box.value).toBe(SAVED.narrative + ' Extra sentence.')
  })

  it('declining the regenerate prompt sends nothing', async () => {
    current = reportWith({ current: SAVED, versions: [SAVED] })
    confirmAnswer = false
    renderPage()
    await userEvent.setup().click(await screen.findByRole('button', { name: /regenerate draft/i }))
    expect(api.generate).not.toHaveBeenCalled()
  })

  it('a version conflict keeps the text in the editor', async () => {
    current = reportWith({ current: SAVED, versions: [SAVED] })
    api.save.mockRejectedValueOnce(fail('VERSION_CONFLICT', 'This report changed since you opened it.', 409))
    const user = userEvent.setup()
    renderPage()
    const box = await screen.findByLabelText('Report narrative')
    await user.type(box, ' Mine.')
    await user.click(screen.getByRole('button', { name: /save narrative/i }))
    expect(await screen.findByText(/your text is still in the editor/i)).toBeTruthy()
    expect(box.value).toBe(SAVED.narrative + ' Mine.')
  })

  it('without a Gemini key the draft button is disabled and manual writing works', async () => {
    current = reportWith({ ai_available: false })
    renderPage()
    expect((await screen.findByRole('button', { name: /generate draft with google gemini/i })).disabled).toBe(true)
    expect(screen.getByText(/not configured on this server/i)).toBeTruthy()
    expect(screen.getByLabelText('Report narrative').disabled).toBe(false)
  })

  it('a finalized report is read-only and exports the PDF', async () => {
    current = reportWith({ report_status: 'Finalized', analytics_basis: 'saved_with_version', current: SAVED, versions: [SAVED, AI_DRAFT] })
    renderPage()
    expect(await screen.findByTestId('narrative-readonly')).toBeTruthy()
    expect(screen.queryByLabelText('Report narrative')).toBeNull()
    expect(screen.getByTestId('report-status').textContent).toMatch(/finalized · approved/i)
    expect(screen.getByText(/figures as approved with version 2/i)).toBeTruthy()
    await userEvent.setup().click(screen.getByRole('button', { name: /export pdf/i }))
    expect(api.pdf).toHaveBeenCalledWith(7)
  })

  it('a draft cannot be exported', async () => {
    current = reportWith({ current: SAVED, versions: [SAVED] })
    renderPage()
    expect((await screen.findByRole('button', { name: /export pdf/i })).disabled).toBe(true)
  })

  it('a collaborator without approval rights cannot finalize', async () => {
    current = reportWith({ current: SAVED, versions: [SAVED], permissions: { can_manage: true, can_approve: false } })
    renderPage()
    await screen.findByLabelText('Report narrative')
    expect(screen.queryByRole('button', { name: /finalize/i })).toBeNull()
  })

  it('a viewer without manage rights sees no editor', async () => {
    current = reportWith({ current: SAVED, versions: [SAVED], permissions: { can_manage: false, can_approve: false } })
    renderPage()
    expect(await screen.findByTestId('narrative-readonly')).toBeTruthy()
    expect(screen.queryByRole('button', { name: /generate/i })).toBeNull()
  })
})
