import { describe, it, expect, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * THE GUEST SURVEY TEXT FIELD LOST FOCUS AFTER EVERY CHARACTER.
 *
 * The cause was not the input. The guest survey page declared its page frame as
 * a component INSIDE its own body, so each render produced a new component type;
 * React cannot reconcile a changed type, so it unmounted the whole subtree and
 * mounted a fresh one, destroying the <textarea> that held the caret. Typing one
 * character re-rendered the page, which replaced the field, which dropped focus —
 * so the next character went nowhere until the field was clicked again.
 *
 * These tests pin the BEHAVIOUR rather than the shape of the fix, so they would
 * fail for any future change that reintroduces a remount: a full word must
 * arrive from one uninterrupted `type()`, and the focused element must still be
 * the same DOM node afterwards.
 *
 * `userEvent.type` does not re-focus between keystrokes — it dispatches each one
 * at whatever currently has focus — which is exactly why it reproduces the bug.
 */

const submit = vi.fn(async () => ({ data: { data: {} } }))

vi.mock('../api/endpoints', () => ({
  surveys: {
    submit: (...a) => submit(...a),
    myAccessRequest: vi.fn(async () => ({ data: { data: null } })),
    requestAccess: vi.fn(async () => ({})),
  },
}))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), default: {} }))

const { default: SurveyAnswerForm } = await import('./SurveyAnswerForm')

const SURVEY = {
  survey_id: 9,
  title: 'Post-Event Evaluation',
  accepting: true,
  eligible: true,
  anonymous_mode: true,
  already_submitted: false,
  questions: [
    { question_id: 1, question_type: 'Rating', question_text: 'Rate the venue',
      rating_scale: 5, category: 'Venue', is_required: false, options: [] },
    { question_id: 2, question_type: 'ShortText', question_text: 'Any comments?',
      category: 'Overall Event', is_required: false, options: [] },
  ],
}

const wrap = (ui) => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}>{ui}</QueryClientProvider>)
}

describe('survey answer form — text input keeps focus', () => {
  it('accepts a whole word from one uninterrupted type()', async () => {
    const user = userEvent.setup()
    wrap(<SurveyAnswerForm survey={SURVEY} surveyId={9} allowAccessRequest={false} />)

    const field = screen.getByPlaceholderText('Type your answer…')
    await user.type(field, 'Excellent event')

    // Before the fix this held a single character: every keystroke after the
    // first landed on a detached node.
    expect(field.value).toBe('Excellent event')
  })

  it('keeps the SAME DOM node focused while typing', async () => {
    const user = userEvent.setup()
    wrap(<SurveyAnswerForm survey={SURVEY} surveyId={9} allowAccessRequest={false} />)

    const field = screen.getByPlaceholderText('Type your answer…')
    await user.click(field)
    expect(document.activeElement).toBe(field)

    await user.type(field, 'abc')

    // A remount would replace the element, so the node captured above would no
    // longer be the focused one - and would no longer be in the document.
    expect(document.activeElement).toBe(field)
    expect(screen.getByPlaceholderText('Type your answer…')).toBe(field)
  })

  it('keeps focus when another question changes state mid-answer', async () => {
    const user = userEvent.setup()
    wrap(<SurveyAnswerForm survey={SURVEY} surveyId={9} allowAccessRequest={false} />)

    const field = screen.getByPlaceholderText('Type your answer…')
    await user.type(field, 'Good')

    // Answering the rating re-renders the form from the top.
    await user.click(screen.getByLabelText('4 of 5'))

    await user.type(field, ' venue')
    expect(field.value).toBe('Good venue')
  })
})

describe('survey answer form — shared with the participant', () => {
  it('submits through the api it was given, not a hard-wired route', async () => {
    const guestSubmit = vi.fn(async () => ({ data: { data: {} } }))
    const user = userEvent.setup()

    wrap(<SurveyAnswerForm survey={SURVEY} surveyId={9}
                           api={{ submit: guestSubmit }} allowAccessRequest={false} />)

    await user.type(screen.getByPlaceholderText('Type your answer…'), 'Great')
    await user.click(screen.getByRole('button', { name: /submit response/i }))

    await waitFor(() => expect(guestSubmit).toHaveBeenCalledTimes(1))
    expect(guestSubmit.mock.calls[0][0]).toBe(9)
    expect(guestSubmit.mock.calls[0][1]).toEqual([
      { question_id: 2, answer_text: 'Great' },
    ])
    // The university route must not be touched when a guest answers.
    expect(submit).not.toHaveBeenCalled()
  })

  it('renders the participant question layout: categories, required marker, scale', () => {
    wrap(<SurveyAnswerForm survey={{
      ...SURVEY,
      questions: [{ ...SURVEY.questions[0], is_required: true }],
    }} surveyId={9} allowAccessRequest={false} />)

    expect(screen.getByText('Venue')).toBeTruthy()
    expect(screen.getByText(/Rate the venue/)).toBeTruthy()
    expect(screen.getByText('*')).toBeTruthy()
    // Stars for a 1-5 scale, one button per step.
    expect(screen.getAllByRole('button', { name: /of 5$/ })).toHaveLength(5)
  })

  it('offers a guest no organizer-appeal route when they are not eligible', () => {
    wrap(<SurveyAnswerForm survey={{ ...SURVEY, eligible: false }} surveyId={9}
                           allowAccessRequest={false} />)

    expect(screen.queryByRole('button', { name: /request survey access/i })).toBeNull()
    expect(screen.getByText(/participation in the event was recorded/i)).toBeTruthy()
  })

  it('still offers the participant that route', async () => {
    wrap(<SurveyAnswerForm survey={{ ...SURVEY, eligible: false }} surveyId={9} />)

    expect(await screen.findByRole('button', { name: /request survey access/i }))
      .toBeTruthy()
  })
})
