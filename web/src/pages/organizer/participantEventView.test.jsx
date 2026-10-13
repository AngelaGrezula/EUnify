import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * THE INTERNAL PARTICIPANT WEB EVENT VIEW MUST MATCH THE GUEST ONE.
 *
 * The guest event view is the agreed design. Until now the two were compared by
 * reading the code, which is exactly how they drifted apart in the first place:
 * the participant header had no status or mode pills and no category line, the
 * Details tab offered no way to register at all, and there was no meeting-link
 * row.
 *
 * These render the REAL EventForm as a participant and assert the structure the
 * guest view has — so a future change that quietly reverts one of them fails
 * here rather than in a screenshot three passes later.
 *
 * The last test guards the other direction: the ORGANIZER header must NOT pick
 * up the participant treatment. An organizer is working on a form, not reading
 * an event.
 */

/**
 * THE FIXTURE IS A GENUINELY RUNNING EVENT, relative to when the suite runs.
 *
 * It used to be fixed at 2026-09-18 13:23-16:23 while stored as Ongoing. That
 * was running on the day it was written and has been an ENDED event every day
 * since - exactly the stale-status case the participant header must no longer
 * call ONGOING. Anchoring it to "now" keeps every assertion below meaning what
 * it was written to mean; the ended case has its own test.
 */
const HOUR = 3600_000
const PARTICIPANT_EVENT = {
  event_id: 21,
  title: 'test',
  description: 'An event description.',
  event_status: 'Ongoing',
  event_mode: 'On-Ground',
  category: 'Orientation',
  category_id: 1,
  venue: { venue_id: 2, venue_name: 'University Auditorium' },
  venue_id: 2,
  visibility_type: 'Public',
  start_datetime: new Date(Date.now() - HOUR).toISOString(),
  end_datetime:   new Date(Date.now() + 2 * HOUR).toISOString(),
  meeting_link: 'https://meet.example.com/test',
  speakers: 'asdad',
  organizer: 'System Administrator',
  is_owner: false,
  can_manage_lifecycle: false,
  can_participate: true,
  my_collaboration: null,
  enable_attendance: true,
  enable_surveys: true,
  enable_certificates: true,
  enable_registration: true,
  is_registered: false,
  registered_count: 2,
  participant_limit: null,
  attachments: [],
}

let currentEvent = PARTICIPANT_EVENT

vi.mock('../../api/endpoints', () => ({
  events: {
    reference: vi.fn(async () => ({ data: { data: {
      categories: [{ category_id: 1, category_name: 'Orientation' }],
      venues: [], collaborator_types: [], classifications: [], departments: [],
    } } })),
    get: vi.fn(async () => ({ data: { data: currentEvent } })),
    programItems: vi.fn(async () => ({ data: { data: [] } })),
    conflicts: vi.fn(async () => ({ data: { data: { checked: false } } })),
    create: vi.fn(), update: vi.fn(), publish: vi.fn(), status: vi.fn(),
    upload: vi.fn(), deleteAttachment: vi.fn(), remove: vi.fn(),
    downloadAttachment: vi.fn(async () => ({ data: new Blob() })),
    register: vi.fn(), cancelRegistration: vi.fn(),
  },
  config: { get: vi.fn(async () => ({ data: { data: {} } })) },
  attendance: { qr: vi.fn() },
}))

vi.mock('../../api/client', () => ({
  errorMessage: (e) => String(e), errorDetails: () => [], errorCode: () => null,
  default: {},
}))

let roles = ['Participant']
vi.mock('../../hooks/useAuth', () => ({
  useAuth: () => ({ user: { user_id: 7, roles }, hasRole: (r) => roles.includes(r) }),
}))

vi.mock('../../components/Toast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('../../components/ConfirmDialog', () => ({ useConfirm: () => async () => true }))

// The tab BODIES are exercised by their own tests. These stand in so this test
// is about the page structure the participant and the guest share.
vi.mock('../../components/AttendanceModule', () => ({ default: () => <div /> }))
vi.mock('../../components/CollaboratorsSection', () => ({ default: () => <div /> }))
vi.mock('../../components/ParticipantAttendance', () => ({
  default: () => <div data-testid="participant-attendance" />,
}))
vi.mock('../../components/ParticipantCertificate', () => ({
  default: () => <div data-testid="participant-certificate" />,
}))
vi.mock('../../components/SurveyModule', () => ({
  default: ({ participantMode }) => <div data-testid="survey-module"
                                         data-participant={String(!!participantMode)} />,
}))
vi.mock('../../components/CertificateModule', () => ({ default: () => <div /> }))
vi.mock('../../components/EventLifecycleActions', () => ({ default: () => <div /> }))
vi.mock('../../hooks/useLiveEventData', () => ({ useLiveEventData: () => ({ data: null }) }))

const { default: EventForm } = await import('./EventForm')

function renderAt(path = '/events/21') {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={[path]}>
        <Routes><Route path="/events/:id" element={<EventForm />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>
  )
}

beforeEach(() => { roles = ['Participant']; currentEvent = PARTICIPANT_EVENT })

describe('participant web event view — the guest structure', () => {
  it('uses the guest header: back link, title, status and mode pills, category', async () => {
    renderAt()

    expect(await screen.findByRole('button', { name: /back to events/i })).toBeTruthy()

    // WAIT FOR THE LOADED EVENT FIRST. The h1 exists from the first render and
    // reads "Event" while the fetch is in flight, so querying the heading alone
    // races the query and the assertion sees the placeholder.
    const heading = await screen.findByRole('heading', { level: 1, name: 'test' })
    // "Event Form: …" is the ORGANIZER wording and must not reach a participant.
    expect(heading.textContent).not.toMatch(/event form/i)

    // The pills the guest header carries, in the same two-line stack.
    expect(await screen.findByText('ONGOING')).toBeTruthy()
    expect(screen.getByText(/ON-GROUND/)).toBeTruthy()
    // The category subtitle beneath the title. It appears again as a row value
    // inside the Details card, so the subtitle is identified by its position
    // rather than by the text alone.
    const subtitle = heading.parentElement.nextElementSibling
    expect(subtitle.tagName).toBe('P')
    expect(subtitle.textContent).toBe('Orientation')
  })

  it('says ENDED, with no live banner, once the end time has passed', async () => {
    // Stored Ongoing, finished an hour ago: the participant's event card
    // already treats this as past, so the header may not call it ONGOING.
    currentEvent = { ...PARTICIPANT_EVENT,
                     start_datetime: new Date(Date.now() - 4 * HOUR).toISOString(),
                     end_datetime:   new Date(Date.now() - HOUR).toISOString() }
    renderAt()

    await screen.findByRole('heading', { level: 1, name: 'test' })
    expect(await screen.findByText('ENDED')).toBeTruthy()
    expect(screen.queryByText('ONGOING')).toBeNull()
    expect(screen.queryByText(/live event in progress/i)).toBeNull()
  })

  it('still shows the live banner while a participant\'s event is genuinely running', async () => {
    renderAt()
    await screen.findByRole('heading', { level: 1, name: 'test' })
    expect(await screen.findByText(/live event in progress/i)).toBeTruthy()
  })

  it('shows the same five tabs as the guest view, and no organizer tab', async () => {
    renderAt()
    for (const t of ['Details', 'Flow', 'Attendance', 'Survey', 'Certificate']) {
      expect(await screen.findByRole('button', { name: t })).toBeTruthy()
    }
    expect(screen.queryByRole('button', { name: /narrative report/i })).toBeNull()
  })

  it('offers registration on the Details tab, as the guest view does', async () => {
    // registration_open is now REQUIRED for the action to appear. This fixture
    // used to omit it and pass on the client's old local fallback; with that
    // fallback gone, the server state has to be stated explicitly — which is
    // the point, since the fixture now says what the server actually returned.
    currentEvent = { ...PARTICIPANT_EVENT, event_status: 'Published',
                     registration_open: true }
    renderAt()
    // The existing ParticipantRegisterButton, not a second implementation.
    expect(await screen.findByRole('button', { name: /^register$/i })).toBeTruthy()
  })

  it('offers cancellation once registered, while the server allows it', async () => {
    currentEvent = { ...PARTICIPANT_EVENT, is_registered: true, event_status: 'Published',
                     can_cancel_registration: true }
    renderAt()
    expect(await screen.findByText(/\u2713 Registered/)).toBeTruthy()
    expect(await screen.findByRole('button', { name: /^cancel$/i })).toBeTruthy()
  })

  it('offers cancellation on an ONGOING event while the window is open', async () => {
    // The lifecycle no longer blocks cancellation. An organizer who leaves
    // registration open through a running event leaves cancellation open too.
    currentEvent = { ...PARTICIPANT_EVENT, is_registered: true, event_status: 'Ongoing',
                     can_cancel_registration: true }
    renderAt()
    expect(await screen.findByRole('button', { name: /^cancel$/i })).toBeTruthy()
  })

  it('withholds cancellation when the server withholds it, whatever the status', async () => {
    // No local fallback: the flag is the only input, so an Ongoing event with a
    // closed window hides the action for the same reason a finished one does.
    currentEvent = { ...PARTICIPANT_EVENT, is_registered: true, event_status: 'Ongoing',
                     can_cancel_registration: false }
    renderAt()
    expect(await screen.findByText(/\u2713 Registered/)).toBeTruthy()
    expect(screen.queryByRole('button', { name: /^cancel$/i })).toBeNull()
  })

  it('withholds cancellation when the server says the window has closed', async () => {
    // The rule is EventService::cancellationBlockReason's, reported per event.
    // Offering the button here would offer an action the API refuses.
    currentEvent = { ...PARTICIPANT_EVENT, is_registered: true, event_status: 'Published',
                     can_cancel_registration: false }
    renderAt()
    expect(await screen.findByText(/\u2713 Registered/)).toBeTruthy()
    expect(screen.queryByRole('button', { name: /^cancel$/i })).toBeNull()
  })

  it('shows no Register before the server says registration has opened', async () => {
    // registration_open is EventService's window predicate. The button must
    // follow it rather than recomputing the window locally.
    currentEvent = { ...PARTICIPANT_EVENT, event_status: 'Published',
                     registration_open: false,
                     registration_start: '2099-01-01T09:00:00+08:00' }
    renderAt()
    await screen.findByRole('heading', { level: 1, name: 'test' })
    expect(screen.queryByRole('button', { name: /^register$/i })).toBeNull()
    expect(await screen.findByText(/registration not open yet/i)).toBeTruthy()
  })

  it('shows Register when the server says the window is open', async () => {
    currentEvent = { ...PARTICIPANT_EVENT, event_status: 'Published',
                     registration_open: true }
    renderAt()
    expect(await screen.findByRole('button', { name: /^register$/i })).toBeTruthy()
  })

  it('shows Register on an ONGOING event whose window is open', async () => {
    // The registration period governs, not the lifecycle. Guest and internal
    // read the identical condition here - there is no audience parameter.
    currentEvent = { ...PARTICIPANT_EVENT, event_status: 'Ongoing',
                     registration_open: true }
    renderAt()
    expect(await screen.findByRole('button', { name: /^register$/i })).toBeTruthy()
  })

  it('shows no Register on an ONGOING event whose window has closed', async () => {
    currentEvent = { ...PARTICIPANT_EVENT, event_status: 'Ongoing',
                     registration_open: false }
    renderAt()
    await screen.findByRole('heading', { level: 1, name: 'test' })
    expect(screen.queryByRole('button', { name: /^register$/i })).toBeNull()
  })

  it('hides Register when registration_open is MISSING, rather than recomputing it', async () => {
    // THE POINT OF THIS TEST. Everything a local fallback would have needed is
    // present and would have said "open": a registerable status, an opening
    // time in the past and a closing time in the future. If the client still
    // derives the window for itself, Register appears and this fails. The
    // server's field is absent, so the only correct answer is to hide it.
    currentEvent = { ...PARTICIPANT_EVENT, event_status: 'Published',
                     registration_start: '2020-01-01T09:00:00+08:00',
                     registration_end:   '2099-01-01T09:00:00+08:00' }
    delete currentEvent.registration_open

    renderAt()
    await screen.findByRole('heading', { level: 1, name: 'test' })
    expect(screen.queryByRole('button', { name: /^register$/i })).toBeNull()
  })

  it('shows no Register action when the organizer disabled registration', async () => {
    currentEvent = { ...PARTICIPANT_EVENT, event_status: 'Published',
                     enable_registration: false }
    renderAt()
    await screen.findByRole('heading', { level: 1 })
    expect(screen.queryByRole('button', { name: /^register$/i })).toBeNull()
  })

  it('withholds the meeting link until the participant is registered', async () => {
    renderAt()
    expect(await screen.findByText(/available once you are registered/i)).toBeTruthy()
    expect(screen.queryByRole('link', { name: /meet\.example\.com/ })).toBeNull()
  })

  it('shows the meeting link once registered', async () => {
    currentEvent = { ...PARTICIPANT_EVENT, is_registered: true }
    renderAt()
    expect(await screen.findByRole('link', { name: /meet\.example\.com/ })).toBeTruthy()
  })

  it('answers the Certificate tab rather than rendering blank when certificates are off', async () => {
    currentEvent = { ...PARTICIPANT_EVENT, enable_certificates: false }
    renderAt('/events/21?tab=Certificate')
    expect(await screen.findByText(/has not enabled certificates/i)).toBeTruthy()
    expect(screen.queryByTestId('participant-certificate')).toBeNull()
  })

  it('renders the participant certificate when certificates are on', async () => {
    renderAt('/events/21?tab=Certificate')
    expect(await screen.findByTestId('participant-certificate')).toBeTruthy()
  })

  it('renders the survey in participant mode, not the builder', async () => {
    renderAt('/events/21?tab=Survey')
    const survey = await screen.findByTestId('survey-module')
    expect(survey.getAttribute('data-participant')).toBe('true')
  })
})

describe('organizer web event view — unchanged', () => {
  it('keeps the organizer form header and does not adopt the participant one', async () => {
    roles = ['Organizer']
    currentEvent = { ...PARTICIPANT_EVENT, is_owner: true, can_manage_lifecycle: true }
    renderAt()

    const heading = await screen.findByRole('heading', { level: 1 })
    expect(heading.textContent).toMatch(/^Event Form:/)
    // The participant back link wording belongs to the participant view only.
    expect(screen.getByRole('button', { name: /back to events/i }).textContent)
      .toContain('Back to Events')
  })
})

/**
 * AN ORGANIZER WITH NO RELATIONSHIP TO THIS EVENT GETS THE READ-ONLY SCREEN.
 *
 * Holding the Organizer role globally used to be enough to open the full
 * staff-side form on anybody's event - every tab, the collaborators section,
 * the action bar. The backend policies refused every mutation, so the screen
 * offered controls that could only ever fail.
 *
 * These assert the PAGE, not just the resolver: the same header, the same
 * tabs and none of the management affordances a participant is denied. The
 * policy half is covered in
 * backend/tests/Feature/PublicTargetingAndOrganizerAccessTest.php.
 */
describe('organizer with no relationship to the event — read-only', () => {
  /** Somebody else's public event: not owned, no collaboration, no lifecycle. */
  const asStranger = (over = {}) => {
    roles = ['Organizer']
    currentEvent = {
      ...PARTICIPANT_EVENT,
      is_owner: false,
      can_manage_lifecycle: false,
      my_collaboration: null,
      ...over,
    }
  }

  it('gets the participant header, not the event form', async () => {
    asStranger()
    renderAt()

    const heading = await screen.findByRole('heading', { level: 1 })
    expect(heading.textContent).not.toMatch(/^Event Form:/)
    expect(heading.textContent).toBe(PARTICIPANT_EVENT.title)
  })

  it('gets the participant back link, not the staff one', async () => {
    asStranger()
    renderAt()
    await screen.findByRole('heading', { level: 1 })

    expect(screen.getByRole('button', { name: /back to events/i }).textContent)
      .toContain('Back to events')      // lower-case "events" is the participant wording
  })

  it('is offered no staff-only tab', async () => {
    asStranger()
    renderAt()
    await screen.findByRole('heading', { level: 1 })

    // Narrative Report is staff-only and must not appear at all, not even disabled.
    expect(screen.queryByRole('button', { name: /narrative report/i })).toBeNull()
  })

  it('sees the survey in participant mode, never the builder', async () => {
    asStranger()
    renderAt('/events/21?tab=Survey')

    const survey = await screen.findByTestId('survey-module')
    expect(survey.getAttribute('data-participant')).toBe('true')
  })

  it('a public event does not promote them', async () => {
    asStranger({ visibility_type: 'Public' })
    renderAt()

    const heading = await screen.findByRole('heading', { level: 1 })
    expect(heading.textContent).not.toMatch(/^Event Form:/)
  })

  it('an accepted collaboration DOES give them the staff form again', async () => {
    asStranger({ my_collaboration: {
      invitation_status: 'Accepted', can_edit_event: true,
      can_manage_attendance: false, can_manage_survey: false,
    } })
    renderAt()

    const heading = await screen.findByRole('heading', { level: 1 })
    expect(heading.textContent).toMatch(/^Event Form:/)
  })
})
