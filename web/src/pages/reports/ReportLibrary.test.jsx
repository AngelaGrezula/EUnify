import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'

/**
 * THE GLOBAL REPORTS TAB IS A LIBRARY, NOT A WORKSPACE.
 *
 * It lists the reports the server returns for this user as cards - event,
 * version, stored status, date - with download/open. It must NOT contain the
 * analytics, the Gemini generation, the narrative editor or approval: those
 * live inside the event's own Narrative Report tab, and opening a card goes
 * there.
 */

const ROWS = [
  { report_id: 1, report_status: 'Draft', version_count: 2, updated_at: '2026-09-20T10:00:00+08:00',
    event: { event_id: 10, title: 'Event A', date_label: 'Sep 1, 2026', category: 'Seminar' },
    current_version: { version_id: 5, version_number: 2, source: 'AIGenerated' },
    permissions: { can_manage: true, can_approve: true } },
  { report_id: 2, report_status: 'Finalized', version_count: 3, updated_at: '2026-09-19T10:00:00+08:00',
    event: { event_id: 11, title: 'Event B', date_label: 'Sep 5, 2026' },
    current_version: { version_id: 9, version_number: 3, source: 'HumanEdited' },
    permissions: { can_manage: true, can_approve: true } },
  { report_id: 3, report_status: 'Archived', version_count: 1, updated_at: '2026-09-01T10:00:00+08:00',
    event: { event_id: 12, title: 'Event C', date_label: 'Aug 1, 2026' },
    current_version: { version_id: 11, version_number: 1, source: 'HumanEdited' },
    permissions: { can_manage: false, can_approve: false } },
]

const library = vi.fn(async () => ({ data: { data: ROWS } }))
const pdf = vi.fn(async () => ({ data: new Blob(['%PDF']), headers: { 'content-disposition': 'attachment; filename="r.pdf"' } }))
const start = vi.fn()
vi.mock('../../api/endpoints', () => ({
  eventReports: { library: (...a) => library(...a), pdf: (...a) => pdf(...a), start: (...a) => start(...a) },
}))
vi.mock('../../api/client', () => ({ errorMessage: (e) => String(e) }))
const navigate = vi.fn()
vi.mock('react-router-dom', async () => ({ ...(await vi.importActual('react-router-dom')), useNavigate: () => navigate }))

const { default: ReportLibrary } = await import('./ReportLibrary')

const renderPage = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <MemoryRouter><ReportLibrary /></MemoryRouter>
  </QueryClientProvider>)

beforeEach(() => {
  library.mockClear(); start.mockClear(); navigate.mockClear(); pdf.mockClear()
  URL.createObjectURL = vi.fn(() => 'blob:x'); URL.revokeObjectURL = vi.fn()
  HTMLAnchorElement.prototype.click = vi.fn()
})

describe('global reports library', () => {
  it('shows a card per report with event, version, status and date', async () => {
    renderPage()
    const a = await screen.findByTestId('report-card-1')
    expect(within(a).getByText('Event A')).toBeTruthy()
    expect(within(a).getByText(/Report v2/)).toBeTruthy()
    expect(within(a).getByText('Draft')).toBeTruthy()
    expect(within(screen.getByTestId('report-card-2')).getByText('Finalized · Approved')).toBeTruthy()
    expect(within(screen.getByTestId('report-card-3')).getByText('Archived')).toBeTruthy()
  })

  it('is a library only: no analytics, no Gemini, no editor, no approval', async () => {
    renderPage()
    await screen.findByTestId('report-card-1')
    expect(screen.queryByLabelText('Report narrative')).toBeNull()
    expect(screen.queryByRole('button', { name: /generate/i })).toBeNull()
    expect(screen.queryByRole('button', { name: /finalize|approve/i })).toBeNull()
    expect(screen.queryByRole('button', { name: /start report/i })).toBeNull()
    expect(screen.queryByText(/attendance rate/i)).toBeNull()
    expect(start).not.toHaveBeenCalled()
  })

  it('downloads the PDF of a finalized report', async () => {
    renderPage()
    const b = await screen.findByTestId('report-card-2')
    await userEvent.setup().click(within(b).getByRole('button', { name: /download pdf/i }))
    expect(pdf).toHaveBeenCalledWith(2)
  })

  it('a draft offers no PDF - it is continued inside its event', async () => {
    renderPage()
    const a = await screen.findByTestId('report-card-1')
    expect(within(a).queryByRole('button', { name: /download pdf/i })).toBeNull()
    await userEvent.setup().click(within(a).getByRole('button', { name: /continue in event/i }))
    expect(navigate).toHaveBeenCalledWith('/events/10?tab=Narrative%20Report')
  })

  it('opening a card goes to that event\'s Narrative Report tab', async () => {
    renderPage()
    const c = await screen.findByTestId('report-card-3')
    await userEvent.setup().click(within(c).getByRole('button', { name: 'Event C' }))
    expect(navigate).toHaveBeenCalledWith('/events/12?tab=Narrative%20Report')
  })

  it('filters by report status through the server', async () => {
    renderPage()
    await screen.findByTestId('report-card-1')
    await userEvent.setup().click(screen.getByRole('tab', { name: 'Archived' }))
    await waitFor(() => expect(library).toHaveBeenLastCalledWith({ status: 'Archived' }))
  })

  it('searches by event title', async () => {
    renderPage()
    await screen.findByTestId('report-card-1')
    await userEvent.setup().type(screen.getByLabelText('Search reports by event'), 'Event C')
    await waitFor(() => expect(screen.queryByTestId('report-card-1')).toBeNull())
    expect(screen.getByTestId('report-card-3')).toBeTruthy()
  })
})
