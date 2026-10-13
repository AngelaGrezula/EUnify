import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Routes, Route, useLocation } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * ISSUE 3 - Events -> Attendance -> Open QR -> Back to Attendance must return
 * to the ATTENDANCE tab, not Details.
 *
 * ISSUE 1 - an Organizer editing an event they own must see the same lifecycle
 * controls an Administrator sees.
 *
 * These render the REAL EventForm and QrDisplay against the real router, so
 * they exercise the actual tab/navigation state rather than a reimplementation.
 */

// ---- doubles for everything the form talks to, so the test stays about state

const OWNED_EVENT = {
  event_id: 12,
  title: 'Leadership Seminar',
  description: 'd',
  event_status: 'Draft',
  event_mode: 'On-Ground',
  category_id: 1,
  venue_id: null,
  visibility_type: 'Internal',
  start_datetime: '2026-10-01T09:00:00+08:00',
  end_datetime: '2026-10-01T12:00:00+08:00',
  is_owner: true,
  can_manage_lifecycle: true,
  my_collaboration: null,
  enable_attendance: true,
  enable_surveys: true,
  enable_registration: false,
  attachments: [],
}

let currentEvent = OWNED_EVENT

vi.mock('../../api/endpoints', () => ({
  events: {
    reference: vi.fn(async () => ({ data: { data: {
      categories: [{ category_id: 1, category_name: 'Seminar' }],
      venues: [], collaborator_types: [], classifications: [], departments: [],
    } } })),
    get: vi.fn(async () => ({ data: { data: currentEvent } })),
    create: vi.fn(), update: vi.fn(), publish: vi.fn(), status: vi.fn(),
    upload: vi.fn(), deleteAttachment: vi.fn(),
    conflicts: vi.fn(async () => ({ data: { data: { checked: false } } })),
    remove: vi.fn(),
  },
  attendance: { qr: vi.fn(async () => ({ data: { data: {
    event_id: 12, token_value: 'tok', short_code: 'ABC123',
    rotation_seconds: 60, seconds_remaining: 42,
  } } })) },
}))

vi.mock('../../api/client', () => ({
  errorMessage: (e) => String(e), errorDetails: () => [], errorCode: () => null,
  default: {},
}))

let roles = ['Organizer']
vi.mock('../../hooks/useAuth', () => ({
  useAuth: () => ({
    user: { user_id: 7, roles },
    hasRole: (r) => roles.includes(r),
  }),
}))

const toast = { success: vi.fn(), error: vi.fn() }
vi.mock('../../components/Toast', () => ({ useToast: () => toast }))
vi.mock('../../components/ConfirmDialog', () => ({
  useConfirm: () => async () => true,
}))

// Child modules are mocked so this test stays about tab and navigation state.
vi.mock('../../components/AttendanceModule', () => ({
  default: () => <div data-testid="attendance-module" />,
}))
vi.mock('../../components/CollaboratorsSection', () => ({ default: () => <div /> }))
vi.mock('../../components/ParticipantAttendance', () => ({ default: () => <div /> }))
// Stands in for the real module's contract: register a committer with the
// event form, exactly as SurveyModule does via onRegisterSave.
const surveyCommit = vi.fn(async () => true)
vi.mock('../../components/SurveyModule', () => ({
  default: ({ onRegisterSave }) => {
    const { useEffect } = require('react')
    useEffect(() => {
      onRegisterSave?.('survey', surveyCommit)
      return () => onRegisterSave?.('survey', null)
    }, [onRegisterSave])
    return <div data-testid="survey-module" />
  },
}))
vi.mock('../../components/EventLifecycleActions', () => ({
  default: () => <div data-testid="lifecycle-actions" />,
}))
vi.mock('../../hooks/useLiveEventData', () => ({ useLiveEventData: () => ({ data: null }) }))
vi.mock('qrcode.react', () => ({ QRCodeSVG: () => <svg data-testid="qr" /> }))

const { default: EventForm } = await import('./EventForm')
const { default: QrDisplay } = await import('./QrDisplay')

/** Surfaces the live router location so tests can assert on the URL itself. */
function LocationProbe() {
  const location = useLocation()
  return <span data-testid="location">{location.pathname + location.search}</span>
}

const currentUrl = () => screen.getByTestId('location').textContent

function renderAt(path) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={[path]}>
        <LocationProbe />
        <Routes>
          <Route path="/events/:id" element={<EventForm />} />
          <Route path="/sessions/:sessionId/qr" element={<QrDisplay />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>
  )
}

/**
 * The footer renders in a default state before the event query resolves, so any
 * assertion about permissions must wait for the loaded event first - otherwise
 * it passes against that transient state instead of the real grants.
 */
const loadedEvent = () => screen.findByText(/Leadership Seminar/)

/** The single event-level save action in the form footer. */
const saveChanges = () => screen.queryByRole('button', { name: 'SAVE CHANGES' })

/** The tab button carrying the active-tab styling. */
const activeTab = () =>
  screen.getAllByRole('button').find((b) => b.className.includes('border-maroon'))?.textContent

beforeEach(() => {
  roles = ['Organizer']; currentEvent = OWNED_EVENT
  toast.success.mockClear(); toast.error.mockClear(); surveyCommit.mockClear()
})

describe('Issue 3 - QR back navigation', () => {
  it('opens on the Attendance tab from the ?tab= deep link', async () => {
    renderAt('/events/12?tab=Attendance')
    await waitFor(() => expect(activeTab()).toBe('Attendance'))
  })

  it('keeps the tab in the URL when the organizer switches tabs', async () => {
    const user = userEvent.setup()
    renderAt('/events/12')
    await waitFor(() => expect(activeTab()).toBe('Details'))

    await user.click(screen.getByRole('button', { name: 'Attendance' }))
    await waitFor(() => expect(activeTab()).toBe('Attendance'))
    // The Attendance module is what actually mounted, not just a styled tab.
    expect(screen.getByTestId('attendance-module')).toBeTruthy()

    // THE ACTUAL FIX: the tab is in the URL. While it lived only in component
    // state the URL stayed at /events/12, so every navigation away and back
    // lost it and fell through to Details.
    expect(currentUrl()).toBe('/events/12?tab=Attendance')
  })

  it('returns from the QR screen to the Attendance tab, not Details', async () => {
    const user = userEvent.setup()
    renderAt('/sessions/5/qr')

    const back = await screen.findByRole('button', { name: /back to attendance/i })
    await user.click(back)

    // Landed back on the event form, with Attendance active.
    await waitFor(() => expect(activeTab()).toBe('Attendance'))
    expect(activeTab()).not.toBe('Details')
    expect(currentUrl()).toBe('/events/12?tab=Attendance')
  })
})

describe('Event mode - location fields shown per mode', () => {
  // The form renders with its default mode before the event query resolves, so
  // every case must wait for the loaded event before asserting on the fields.
  const loaded = () => screen.findByDisplayValue('Leadership Seminar')
  const venuePreset = () => screen.queryByText('Venue (preset)')
  const venueText   = () => screen.queryByText('Or type a venue')
  const meetingLink = () => screen.queryByText('Meeting link')

  it('On-Ground shows the venue fields and hides the meeting link', async () => {
    currentEvent = { ...OWNED_EVENT, event_mode: 'On-Ground' }
    renderAt('/events/12')
    await loaded()
    expect(venuePreset()).toBeTruthy()
    expect(venueText()).toBeTruthy()
    expect(meetingLink()).toBeNull()
  })

  it('Online shows the meeting link and hides the venue fields', async () => {
    currentEvent = { ...OWNED_EVENT, event_mode: 'Online', meeting_link: 'https://x.test' }
    renderAt('/events/12')
    await loaded()
    expect(meetingLink()).toBeTruthy()
    expect(venuePreset()).toBeNull()
    expect(venueText()).toBeNull()
  })

  it('Hybrid shows both', async () => {
    currentEvent = { ...OWNED_EVENT, event_mode: 'Hybrid', meeting_link: 'https://x.test' }
    renderAt('/events/12')
    await loaded()
    expect(venuePreset()).toBeTruthy()
    expect(venueText()).toBeTruthy()
    expect(meetingLink()).toBeTruthy()
  })

  it('switching mode updates the fields shown', async () => {
    const user = userEvent.setup()
    currentEvent = { ...OWNED_EVENT, event_mode: 'On-Ground' }
    renderAt('/events/12')
    await loaded()
    expect(venuePreset()).toBeTruthy()

    await user.click(screen.getByRole('button', { name: 'Online' }))
    await waitFor(() => expect(venuePreset()).toBeNull())
    expect(meetingLink()).toBeTruthy()

    await user.click(screen.getByRole('button', { name: 'Hybrid' }))
    await waitFor(() => expect(venuePreset()).toBeTruthy())
    expect(meetingLink()).toBeTruthy()
  })
})

describe('Event-level SAVE CHANGES for collaborators', () => {
  const collaborator = (grants) => ({
    ...OWNED_EVENT, is_owner: false, can_manage_lifecycle: false,
    my_collaboration: { invitation_status: 'Accepted', ...grants },
  })
  const lifecycle = () => [
    screen.queryByRole('button', { name: 'PUBLISH' }),
    screen.queryByRole('button', { name: 'PUT ON HOLD' }),
    screen.queryByRole('button', { name: 'CANCEL' }),
  ]

  it('shows it to a survey-only collaborator, on the Survey tab', async () => {
    currentEvent = collaborator({ can_manage_survey: true })
    renderAt('/events/12?tab=Survey')
    await loadedEvent()
    await waitFor(() => expect(saveChanges()).toBeTruthy())
    expect(lifecycle().every((b) => b === null)).toBe(true)
  })

  it('shows the SAME footer button while on the Details tab', async () => {
    currentEvent = collaborator({ can_manage_survey: true })
    renderAt('/events/12')
    await loadedEvent()
    await waitFor(() => expect(saveChanges()).toBeTruthy())
    // Exactly one Save action in the whole form - the footer one.
    expect(screen.getAllByRole('button', { name: /save changes/i })).toHaveLength(1)
  })

  it('shows it to an attendance-only collaborator', async () => {
    currentEvent = collaborator({ can_manage_attendance: true })
    renderAt('/events/12?tab=Attendance')
    await loadedEvent()
    await waitFor(() => expect(saveChanges()).toBeTruthy())
    expect(lifecycle().every((b) => b === null)).toBe(true)
  })

  it('shows it to a collaborator holding several edit permissions', async () => {
    currentEvent = collaborator({
      can_edit_event: true, can_manage_attendance: true, can_manage_survey: true,
    })
    renderAt('/events/12')
    await loadedEvent()
    await waitFor(() => expect(saveChanges()).toBeTruthy())
    expect(lifecycle().every((b) => b === null)).toBe(true)
  })

  it('hides it from a collaborator with no edit permission at all', async () => {
    currentEvent = collaborator({})
    renderAt('/events/12')
    await screen.findByDisplayValue('Leadership Seminar')
    await waitFor(() => expect(saveChanges()).toBeNull())
    expect(lifecycle().every((b) => b === null)).toBe(true)
  })

  it('hides it from a pending collaborator', async () => {
    currentEvent = {
      ...OWNED_EVENT, is_owner: false, can_manage_lifecycle: false,
      my_collaboration: { invitation_status: 'Pending', can_edit_event: true },
    }
    renderAt('/events/12')
    await waitFor(() => expect(saveChanges()).toBeNull())
  })

  it('drives the registered module committer and confirms the save', async () => {
    const user = userEvent.setup()
    currentEvent = collaborator({ can_manage_survey: true })
    renderAt('/events/12?tab=Survey')
    await loadedEvent()
    await waitFor(() => expect(saveChanges()).toBeTruthy())

    await user.click(saveChanges())

    // The footer persisted through the module's OWN handler, not a second
    // save system, and reported one clear success.
    await waitFor(() => expect(surveyCommit).toHaveBeenCalledTimes(1))
    expect(toast.success).toHaveBeenCalledWith('Changes saved successfully.')
  })

  it('leaves the owner footer as PUBLISH + SAVE DRAFT, not SAVE CHANGES', async () => {
    currentEvent = OWNED_EVENT
    renderAt('/events/12')
    await loadedEvent()
    await waitFor(() => expect(screen.queryByRole('button', { name: 'PUBLISH' })).toBeTruthy())
    expect(screen.getByRole('button', { name: 'SAVE DRAFT' })).toBeTruthy()
    expect(saveChanges()).toBeNull()
  })
})

describe('Issue 1 - lifecycle controls in the rendered form', () => {
  it('shows PUBLISH and SAVE DRAFT to the organizer who owns the event', async () => {
    renderAt('/events/12')
    expect(await screen.findByRole('button', { name: 'PUBLISH' })).toBeTruthy()
    expect(screen.getByRole('button', { name: 'SAVE DRAFT' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'SAVE CHANGES' })).toBeNull()
  })

  it('shows an administrator exactly the same controls', async () => {
    roles = ['Administrator']
    currentEvent = { ...OWNED_EVENT, is_owner: false, can_manage_lifecycle: true }
    renderAt('/events/12')
    expect(await screen.findByRole('button', { name: 'PUBLISH' })).toBeTruthy()
    expect(screen.getByRole('button', { name: 'SAVE DRAFT' })).toBeTruthy()
  })

  it('gives a collaborator SAVE CHANGES only - no lifecycle controls', async () => {
    currentEvent = {
      ...OWNED_EVENT,
      is_owner: false,
      can_manage_lifecycle: false,
      my_collaboration: { invitation_status: 'Accepted', can_edit_event: true },
    }
    renderAt('/events/12')
    await loadedEvent()
    await waitFor(() => expect(saveChanges()).toBeTruthy())
    expect(screen.queryByRole('button', { name: 'PUBLISH' })).toBeNull()
    expect(screen.queryByTestId('lifecycle-actions')).toBeNull()
  })
})
