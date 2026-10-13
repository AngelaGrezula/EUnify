import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * PUBLISH AND CANCEL, ON THE REAL EVENT FORM, THROUGH THE REAL MODAL.
 *
 * The form used to keep confirmPublish / confirmCancelEvent / confirmHold as
 * three independent booleans, each rendering a full-width inline panel beneath
 * the action bar. They could all be open at once. These render the actual
 * EventForm inside the actual ConfirmProvider and pin the replacement:
 * one centred dialog, nothing sent unless it is confirmed.
 */

const EVENT = (over = {}) => ({
  event_id: 12, title: 'Leadership Seminar', description: 'd',
  event_status: 'Draft', event_mode: 'On-Ground', category_id: 1, venue_id: null,
  visibility_type: 'Internal',
  start_datetime: '2026-10-01T09:00:00+08:00', end_datetime: '2026-10-01T12:00:00+08:00',
  is_owner: true, can_manage_lifecycle: true, my_collaboration: null,
  enable_attendance: true, enable_surveys: true, enable_registration: false,
  attachments: [], ...over,
})

let current = EVENT()
const api = {
  reference: vi.fn(async () => ({ data: { data: {
    categories: [{ category_id: 1, category_name: 'Seminar' }],
    venues: [], collaborator_types: [], classifications: [], departments: [],
  } } })),
  get: vi.fn(async () => ({ data: { data: current } })),
  conflicts: vi.fn(async () => ({ data: { data: { checked: false } } })),
  publish: vi.fn(async () => ({ data: { data: current } })),
  status: vi.fn(async () => ({ data: { data: EVENT({ event_status: 'Cancelled' }) } })),
  create: vi.fn(), update: vi.fn(), upload: vi.fn(), deleteAttachment: vi.fn(), remove: vi.fn(),
}
vi.mock('../../api/endpoints', () => ({
  events: new Proxy({}, { get: (_, k) => (...a) => api[k](...a) }),
  attendance: { qr: vi.fn() },
}))
vi.mock('../../api/client', () => ({
  errorMessage: (e) => String(e?.message ?? e), errorDetails: () => [], errorCode: () => null,
  default: {},
}))
vi.mock('../../hooks/useAuth', () => ({
  useAuth: () => ({ user: { user_id: 7, roles: ['Organizer'] }, hasRole: (r) => r === 'Organizer' }),
}))
const toast = { success: vi.fn(), error: vi.fn() }
vi.mock('../../components/Toast', () => ({ useToast: () => toast }))
vi.mock('../../components/AttendanceModule', () => ({ default: () => <div /> }))
vi.mock('../../components/CollaboratorsSection', () => ({ default: () => <div /> }))
vi.mock('../../components/ParticipantAttendance', () => ({ default: () => <div /> }))
vi.mock('../../components/SurveyModule', () => ({ default: () => <div /> }))
vi.mock('../../components/CertificateModule', () => ({ default: () => <div /> }))
vi.mock('../../components/ParticipantCertificate', () => ({ default: () => <div /> }))
vi.mock('../../components/reports/EventReportWorkspace', () => ({ default: () => <div /> }))
vi.mock('../../components/ParticipantRegisterButton', () => ({ default: () => <div /> }))

const { ConfirmProvider } = await import('../../components/ConfirmDialog')
const { default: EventForm } = await import('./EventForm')

const show = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <ConfirmProvider>
      <MemoryRouter initialEntries={['/events/12']}>
        <Routes><Route path="/events/:id" element={<EventForm />} /></Routes>
      </MemoryRouter>
    </ConfirmProvider>
  </QueryClientProvider>)

const loaded = () => screen.findByDisplayValue('Leadership Seminar')
const dialog = () => screen.queryByTestId('confirm-dialog')

beforeEach(() => {
  current = EVENT()
  api.publish.mockClear(); api.status.mockClear(); toast.success.mockClear()
})

describe('publish confirmation', () => {
  it('PUBLISH opens one centred modal and sends nothing yet', async () => {
    show(); await loaded()
    await userEvent.setup().click(screen.getByRole('button', { name: 'PUBLISH' }))

    expect(screen.getByText('Publish this event?')).toBeTruthy()
    expect(dialog().className).toMatch(/fixed/)
    expect(screen.getAllByTestId('confirm-dialog')).toHaveLength(1)
    expect(api.publish).not.toHaveBeenCalled()
  })

  it('dismissing the publish modal publishes nothing', async () => {
    const user = userEvent.setup()
    show(); await loaded()
    await user.click(screen.getByRole('button', { name: 'PUBLISH' }))
    await user.click(screen.getByRole('button', { name: 'Cancel' }))

    await waitFor(() => expect(dialog()).toBeNull())
    expect(api.publish).not.toHaveBeenCalled()
  })

  it('confirming runs the EXISTING publish request', async () => {
    const user = userEvent.setup()
    show(); await loaded()
    await user.click(screen.getByRole('button', { name: 'PUBLISH' }))
    await user.click(screen.getByRole('button', { name: 'Publish event' }))

    await waitFor(() => expect(api.publish).toHaveBeenCalledWith(12))
    expect(api.publish).toHaveBeenCalledTimes(1)
  })

  it('no inline confirmation panel is rendered anywhere on the form', async () => {
    const user = userEvent.setup()
    show(); await loaded()
    await user.click(screen.getByRole('button', { name: 'PUBLISH' }))

    // The question exists exactly once, and only inside the overlay.
    const heading = screen.getByText('Publish this event?')
    expect(dialog().contains(heading)).toBe(true)
    expect(screen.getAllByText('Publish this event?')).toHaveLength(1)
  })
})

describe('cancel confirmation on a published event', () => {
  beforeEach(() => { current = EVENT({ event_status: 'Published' }) })

  it('CANCEL opens a modal offering Keep event, and sends nothing yet', async () => {
    show(); await loaded()
    await userEvent.setup().click(screen.getByRole('button', { name: 'CANCEL' }))

    expect(screen.getByText('Cancel this event?')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Keep event' })).toBeTruthy()
    expect(api.status).not.toHaveBeenCalled()
  })

  it('Keep event closes it and changes nothing', async () => {
    const user = userEvent.setup()
    show(); await loaded()
    await user.click(screen.getByRole('button', { name: 'CANCEL' }))
    await user.click(screen.getByRole('button', { name: 'Keep event' }))

    await waitFor(() => expect(dialog()).toBeNull())
    expect(api.status).not.toHaveBeenCalled()
  })

  it('confirming uses the EXISTING status endpoint and reports once', async () => {
    const user = userEvent.setup()
    show(); await loaded()
    await user.click(screen.getByRole('button', { name: 'CANCEL' }))
    await user.click(screen.getByRole('button', { name: 'Cancel event' }))

    await waitFor(() => expect(api.status).toHaveBeenCalledWith(12, 'Cancelled'))
    expect(api.status).toHaveBeenCalledTimes(1)
    expect(toast.success).toHaveBeenCalledTimes(1)      // no duplicate notification
  })
})
