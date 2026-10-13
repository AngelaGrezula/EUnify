import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * SURVEY EDITOR - explicit Save and success feedback.
 *
 * Every survey change already persisted on its own (add / edit / delete each
 * call the API immediately). What was missing was a visible Save action and any
 * confirmation that the work had been kept. These pin the new action, its
 * feedback, and the permission gate around it.
 */

const SURVEY = {
  survey_id: 9,
  title: 'Post-Event Evaluation',
  survey_status: 'Draft',
  anonymous_mode: true,
  questions: [
    { question_id: 1, question_text: 'How was it?', question_type: 'Rating', options: [] },
  ],
}

let submissionCount = 0

const api = {
  forEvent: vi.fn(async () => ({ data: { data: [{ survey_id: 9 }] } })),
  get: vi.fn(async () => ({ data: { data: SURVEY } })),
  results: vi.fn(async () => ({ data: { data: { submission_count: submissionCount } } })),
  addQuestion: vi.fn(async () => ({ data: { data: {} } })),
  updateQuestion: vi.fn(async () => ({ data: { data: {} } })),
  deleteQuestion: vi.fn(async () => ({})),
  create: vi.fn(), open: vi.fn(), close: vi.fn(),
  accessRequests: vi.fn(async () => ({ data: { data: [] } })),
  responses: vi.fn(async () => ({ data: { data: [], meta: {} } })),
}

vi.mock('../api/endpoints', () => ({ surveys: api }))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), default: {} }))

const toast = { success: vi.fn(), error: vi.fn() }
vi.mock('./Toast', () => ({ useToast: () => toast }))
vi.mock('./ConfirmDialog', () => ({ useConfirm: () => async () => true }))

const { default: SurveyModule } = await import('./SurveyModule')

/** Captures what the module registers with the event form's footer save. */
let registered = new Map()
const registerSave = (key, fn) => { fn ? registered.set(key, fn) : registered.delete(key) }
const surveyCommitter = () => registered.get('survey')

function renderModule(props = {}) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <SurveyModule eventId={12} readOnly={false} onRegisterSave={registerSave} {...props} />
    </QueryClientProvider>
  )
}

// The Save action now lives ONLY in the event footer, never in this module.
const saveButton = () => screen.queryByRole('button', { name: /save changes/i })

/** The editor renders before the survey query resolves, so wait for real data. */
const loadedQuestion = () => screen.findByText(/How was it\?/)

beforeEach(() => {
  submissionCount = 0
  registered = new Map()
  vi.clearAllMocks()
})

describe('collaborator with survey-edit permission', () => {
  it('registers a committer with the event footer instead of its own button', async () => {
    renderModule({ readOnly: false })
    await waitFor(() => expect(surveyCommitter()).toBeTypeOf('function'))
    expect(saveButton()).toBeNull()   // no Save button inside the module
  })

  it('reports nothing to commit when no edit is open', async () => {
    renderModule({ readOnly: false })
    await waitFor(() => expect(surveyCommitter()).toBeTypeOf('function'))
    expect(await surveyCommitter()()).toBe(false)
  })

  it('commits an in-progress question edit through the existing endpoint', async () => {
    const user = userEvent.setup()
    renderModule({ readOnly: false })
    await loadedQuestion()

    // Open the inline editor for the existing question and change its text.
    await user.click(screen.getByRole('button', { name: 'Edit' }))
    const field = await screen.findByDisplayValue('How was it?')
    await user.clear(field)
    await user.type(field, 'How did it go?')

    // Driving the committer is exactly what the footer's SAVE CHANGES does.
    expect(await surveyCommitter()()).toBe(true)

    // The SAME persistence call the inline control already used.
    await waitFor(() => expect(api.updateQuestion).toHaveBeenCalledTimes(1))
    expect(api.updateQuestion).toHaveBeenCalledWith(9, 1,
      expect.objectContaining({ question_text: 'How did it go?' }))
  })

  it('reports failure instead of a false success', async () => {
    const user = userEvent.setup()
    api.updateQuestion.mockRejectedValueOnce(new Error('nope'))
    renderModule({ readOnly: false })
    await loadedQuestion()

    await user.click(screen.getByRole('button', { name: 'Edit' }))
    expect(await surveyCommitter()()).toBe(false)

    await waitFor(() => expect(api.updateQuestion).toHaveBeenCalled())
  })

  it('still saves a single question from the inline control, now with feedback', async () => {
    const user = userEvent.setup()
    renderModule({ readOnly: false })
    await loadedQuestion()

    await user.click(screen.getByRole('button', { name: 'Edit' }))
    await user.click(await screen.findByRole('button', { name: 'Save question' }))

    await waitFor(() => expect(api.updateQuestion).toHaveBeenCalledTimes(1))
    expect(toast.success).toHaveBeenCalledWith('Survey changes saved successfully.')
  })
})

describe('permission gate', () => {
  it('registers nothing for a collaborator without survey-edit permission', async () => {
    renderModule({ readOnly: true })
    await waitFor(() => expect(api.get).toHaveBeenCalled())
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull())
    expect(surveyCommitter()).toBeUndefined()
    expect(saveButton()).toBeNull()
  })

  it('registers nothing once the survey has responses', async () => {
    submissionCount = 3
    renderModule({ readOnly: false })
    await waitFor(() => expect(api.results).toHaveBeenCalled())
    await waitFor(() => expect(surveyCommitter()).toBeUndefined())
  })
})

describe('existing behaviour preserved', () => {
  it('keeps the ADD QUESTION action working on its own', async () => {
    const user = userEvent.setup()
    renderModule({ readOnly: false })
    await loadedQuestion()

    const [newQuestionField] = screen.getAllByPlaceholderText(/question/i)
    await user.type(newQuestionField, 'Anything else?')
    await user.click(screen.getByRole('button', { name: /add question/i }))

    await waitFor(() => expect(api.addQuestion).toHaveBeenCalledTimes(1))
    expect(toast.success).toHaveBeenCalledWith('Question added.')
  })

  it('introduces no anonymous on/off toggle', async () => {
    renderModule({ readOnly: false })
    await waitFor(() => expect(surveyCommitter()).toBeTypeOf('function'))
    expect(screen.queryByRole('checkbox', { name: /anonymous/i })).toBeNull()
    expect(screen.queryByRole('switch')).toBeNull()
  })
})
