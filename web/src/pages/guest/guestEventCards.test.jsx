import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'

/**
 * THE GUEST CARD SHOWS THE SAME CERTIFICATE STATE THE PARTICIPANT CARD DOES.
 *
 * The participant card renders CertificateStateBadge from the event's
 * server-provided `certificate`. The guest listing carried the same field -
 * CertificateService::evaluate() for this guest - but the guest card never
 * rendered it, so an eligible guest saw ATTENDED and no "Certificate ready".
 * Nothing is decided client-side: the badge states `certificate.eligible`.
 */

const hourAgo = () => new Date(Date.now() - 3600_000).toISOString()
const hoursAgo = (h) => new Date(Date.now() - h * 3600_000).toISOString()

const cert = (eligible, missing = []) => ({
  enabled: true, eligible, missing,
  requirements: { registration: false, attendance: true, survey: false },
  satisfied: { registration: true, attendance: eligible, survey: false },
})

const pastEvent = (id, title, over) => ({
  event_id: id, title, event_mode: 'On-Ground', event_status: 'Ongoing',
  start_datetime: hoursAgo(5), end_datetime: hourAgo(), venue: 'Hall',
  registered: true, requires_registration: true, can_participate: true,
  ...over,
})

let payload
vi.mock('../../api/endpoints', () => ({
  guest: {
    events: vi.fn(async () => ({ data: { data: payload } })),
    registerForEvent: vi.fn(),
  },
}))
vi.mock('../../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e) }))

const navigate = vi.fn()
vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual('react-router-dom')
  return { ...actual, useNavigate: () => navigate }
})

const { default: GuestEvents } = await import('./GuestEvents')

const renderPast = async () => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <MemoryRouter><GuestEvents /></MemoryRouter>
    </QueryClientProvider>
  )
  await userEvent.setup().click(await screen.findByRole('button', { name: 'PAST' }))
}

const cardOf = (title) => screen.getByText(title).closest('.eu-card')

beforeEach(() => {
  navigate.mockClear()
  payload = {
    ongoing: [], upcoming: [],
    past: [
      pastEvent(1, 'Eligible Seminar',   { my_attended: true,  certificate: cert(true) }),
      pastEvent(2, 'Missed Seminar',     { my_attended: false, certificate: cert(false, ['attendance']) }),
      pastEvent(3, 'No Certificates',    { my_attended: true,
        certificate: { enabled: false, eligible: false, requirements: [], satisfied: [], missing: [] } }),
    ],
  }
})

describe('guest event card — certificate state from the server', () => {
  it('B: an eligible guest sees ATTENDED and Certificate ready, like the participant card', async () => {
    await renderPast()
    const card = cardOf('Eligible Seminar')
    expect(within(card).getByText('ATTENDED')).toBeTruthy()
    expect(within(card).getByRole('button', { name: 'Certificate ready' })).toBeTruthy()
  })

  it('opens the certificate tab of that event', async () => {
    await renderPast()
    await userEvent.setup().click(within(cardOf('Eligible Seminar'))
      .getByRole('button', { name: 'Certificate ready' }))
    expect(navigate).toHaveBeenCalledWith('/guest/events/1?tab=Certificate')
  })

  it('D: a guest who is not eligible sees no false Certificate ready', async () => {
    await renderPast()
    const card = cardOf('Missed Seminar')
    expect(within(card).getByText('NOT ATTENDED')).toBeTruthy()
    expect(within(card).queryByText('Certificate ready')).toBeNull()
    // The existing not-eligible state: what is outstanding, from the server.
    expect(within(card).getByText(/certificate needs attendance/i)).toBeTruthy()
  })

  it('certificates switched off: attended, and no certificate state at all', async () => {
    await renderPast()
    const card = cardOf('No Certificates')
    expect(within(card).getByText('ATTENDED')).toBeTruthy()
    // Neither badge state - the title itself contains "Certificates".
    expect(within(card).queryByText('Certificate ready')).toBeNull()
    expect(within(card).queryByText(/certificate needs/i)).toBeNull()
  })

  it('ATTENDED alone never implies Certificate ready', async () => {
    payload.past = [pastEvent(4, 'Attended Only', { my_attended: true, certificate: cert(false, ['survey']) })]
    await renderPast()
    const card = cardOf('Attended Only')
    expect(within(card).getByText('ATTENDED')).toBeTruthy()
    expect(within(card).queryByText('Certificate ready')).toBeNull()
  })
})
