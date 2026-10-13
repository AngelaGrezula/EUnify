import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { surveys } from '../api/endpoints'
import { errorMessage } from '../api/client'

/**
 * THE SURVEY ANSWER FORM — ONE IMPLEMENTATION, TWO AUDIENCES.
 *
 * This is the form the internal participant has always answered, lifted out of
 * SurveyModule so the guest renders the SAME COMPONENT rather than a second copy
 * of its markup. Container, category headings, question cards, rating controls,
 * text fields, the required asterisk, the anonymity notice and the submit button
 * are therefore identical for both by construction — they cannot drift, because
 * there is only one of each.
 *
 * What differs between the two is the ADDRESS, not the form: `api.submit` points
 * at /surveys/{id}/submit for a participant and /guest/surveys/{id}/submit for a
 * guest. Both are thin entrances to the same survey tables and the same
 * anonymity rule.
 *
 * EVERY COMPONENT IN THIS FILE IS DECLARED AT MODULE SCOPE, and that is load
 * bearing rather than stylistic. A component declared inside another component's
 * body is a NEW COMPONENT TYPE on every render, so React cannot reconcile the
 * old tree with the new one: it unmounts the entire subtree and mounts a fresh
 * one. For a text field that means the DOM node holding the caret is destroyed
 * and replaced after each keystroke, which is exactly the "click the field again
 * after every character" symptom. Keeping these at module scope keeps the
 * element type stable across renders, so the same <textarea> node survives and
 * keeps focus while state changes underneath it.
 */

/**
 * Participant rating control.
 *
 * Stars for 1–5, numbered buttons for 1–10. Module scope for the reason given
 * above: a component declared inside the parent becomes a new type every render
 * and loses state.
 */
export function RatingInput({ scale = 5, value, onPick }) {
  const steps = Array.from({ length: scale }, (_, i) => i + 1)

  if (scale <= 5) {
    return (
      <div className="flex gap-2" role="radiogroup" aria-label={`Rating out of ${scale}`}>
        {steps.map((n) => (
          <button key={n} type="button" aria-label={`${n} of ${scale}`}
                  onClick={() => onPick(n)}
                  className={`w-10 h-10 rounded-lg border text-lg ${
                    value >= n ? 'bg-gold text-white border-gold' : 'bg-white'}`}>
            {value >= n ? '★' : '☆'}
          </button>
        ))}
      </div>
    )
  }

  return (
    <div>
      <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-label={`Rating out of ${scale}`}>
        {steps.map((n) => (
          <button key={n} type="button" aria-label={`${n} of ${scale}`}
                  onClick={() => onPick(n)}
                  className={`w-9 h-9 rounded-lg border text-sm font-medium ${
                    value === n ? 'bg-gold text-white border-gold' : 'bg-white hover:bg-gray-50'}`}>
            {n}
          </button>
        ))}
      </div>
      <p className="text-[11px] text-gray-500 mt-1">1 = lowest, {scale} = highest</p>
    </div>
  )
}

/** The university survey routes. A guest caller replaces this wholesale. */
const participantApi = { submit: surveys.submit }

/**
 * PARTICIPANT / GUEST ANSWER FORM.
 *
 * Read the question, give an answer, submit. No question editing, no status
 * controls, no results — those stay with the organizer.
 *
 * `allowAccessRequest` exists because the "survey locked" escape hatch is a
 * university-only flow: an internal participant whose attendance was missed can
 * ask the organizer to let them in. A guest has no such route on the server, so
 * the guest caller turns it off and the locked state simply explains itself.
 */
export default function SurveyAnswerForm({
  survey, surveyId, onDone,
  api = participantApi,
  allowAccessRequest = true,
}) {
  const [answers, setAnswers] = useState({})
  const [error, setError] = useState(null)
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState(false)

  if (!survey) return <p className="text-sm text-gray-500">Loading survey…</p>

  if (done || survey.already_submitted) return (
    <div className="text-center py-10">
      <div className="w-14 h-14 rounded-full border-4 border-green-600 text-green-600 text-2xl font-bold flex items-center justify-center mx-auto mb-3">
        &#10003;
      </div>
      <h4 className="font-semibold mb-1">Response submitted</h4>
      <p className="text-sm text-gray-500">Thank you for answering this survey.</p>
    </div>
  )

  // Not eligible: explain why, and offer the controlled exception path where the
  // audience has one.
  if (survey.eligible === false) {
    return allowAccessRequest
      ? <SurveyLocked surveyId={surveyId} />
      : (
        <div className="eu-card p-6 text-center">
          <p className="text-sm text-gray-600">
            This evaluation is for people whose participation in the event was recorded.
          </p>
        </div>
      )
  }

  if (!survey.accepting) return (
    <div className="eu-card p-6 text-center">
      <p className="text-sm text-gray-600">
        This survey is not currently accepting responses.
      </p>
      {survey.survey_status && (
        <p className="text-[11px] text-gray-500 mt-1">Status: {survey.survey_status}</p>
      )}
    </div>
  )

  const setAnswer = (qid, patch) =>
    setAnswers((a) => ({ ...a, [qid]: { question_id: qid, ...a[qid], ...patch } }))

  const submit = async () => {
    setError(null)
    const missing = survey.questions.filter((q) => q.is_required && !answers[q.question_id])
    if (missing.length) { setError('Please answer all required questions.'); return }
    setBusy(true)
    try {
      await api.submit(surveyId, Object.values(answers))
      setDone(true); onDone?.()
    } catch (e) { setError(errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <div className="max-w-2xl">
      <h3 className="font-semibold mb-1">{survey.title}</h3>
      {survey.anonymous_mode && (
        <div className="mb-4 p-3 rounded-lg bg-green-50 border border-green-200 text-sm text-green-900">
          <b>This survey is anonymous.</b> Your answers are stored with no link to
          your identity. We record only that you responded, so you are not asked twice.
        </div>
      )}

      {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      {/* Grouped by category, using the order the API already applied. A legacy
          survey whose questions have no category renders under a single neutral
          heading. */}
      {survey.questions?.map((q, i, arr) => (
        <div key={q.question_id}>
        {(i === 0 || arr[i - 1].category !== q.category) && q.category && (
          <div className="text-[11px] font-semibold uppercase tracking-wide text-maroon mt-4 mb-1">
            {q.category}
          </div>
        )}
        <div className="eu-card p-4 mb-3">
          <div className="font-medium text-sm mb-2">
            {i + 1}. {q.question_text}
            {q.is_required && <span className="text-red-600"> *</span>}
          </div>

          {/* RATING UI FOLLOWS THE QUESTION'S OWN SCALE.
              1–5 reads naturally as stars. Ten stars do not — nobody counts
              past about five — so a 1–10 question uses numbered buttons where
              the chosen value is unambiguous. The stored value is numeric
              either way. */}
          {q.question_type === 'Rating' && (
            <RatingInput scale={q.rating_scale ?? 5}
                         value={answers[q.question_id]?.rating_value}
                         onPick={(n) => setAnswer(q.question_id, { rating_value: n })} />
          )}

          {q.question_type === 'ShortText' && (
            <textarea className="eu-input" rows={3} placeholder="Type your answer…"
                      value={answers[q.question_id]?.answer_text || ''}
                      onChange={(e) => setAnswer(q.question_id, { answer_text: e.target.value })}/>
          )}

          {q.question_type === 'MultipleChoice' && q.options?.map((o) => (
            <label key={o.option_id} className="flex items-center gap-2 text-sm mb-1.5">
              <input type="radio" name={`q${q.question_id}`}
                     checked={answers[q.question_id]?.selected_option_id === o.option_id}
                     onChange={() => setAnswer(q.question_id, { selected_option_id: o.option_id })}/>
              {o.option_text}
            </label>
          ))}
        </div>
        </div>
      ))}

      <button className="eu-btn-primary" onClick={submit} disabled={busy}>
        {busy ? 'Submitting…' : 'Submit response'}
      </button>
    </div>
  )
}

/**
 * Survey locked, with a controlled way out.
 *
 * The participant explains why they could not register or check in, and the
 * organizer approves or rejects. Approval unlocks the survey for that one
 * participant. This is never a self-service bypass.
 */
export function SurveyLocked({ surveyId }) {
  const qc = useQueryClient()
  const [reason, setReason] = useState('')
  const [error, setError] = useState(null)
  const [busy, setBusy] = useState(false)
  const [asking, setAsking] = useState(false)

  const { data: req } = useQuery({
    queryKey: ['my-access-request', surveyId],
    queryFn: async () => (await surveys.myAccessRequest(surveyId)).data.data,
    enabled: !!surveyId,
  })

  const submit = async () => {
    setBusy(true); setError(null)
    try {
      await surveys.requestAccess(surveyId, reason)
      setAsking(false); setReason('')
      qc.invalidateQueries({ queryKey: ['my-access-request', surveyId] })
    } catch (e) { setError(errorMessage(e)) }
    finally { setBusy(false) }
  }

  const STATUS = {
    Pending:  { cls: 'bg-amber-50 border-amber-300 text-amber-900',
                msg: 'Your request is waiting for the organizer to review.' },
    Approved: { cls: 'bg-green-50 border-green-200 text-green-900',
                msg: 'Your request was approved. Reload this page to answer the survey.' },
    Rejected: { cls: 'bg-red-50 border-red-200 text-red-900',
                msg: 'Your request was not approved. Speak to the organizer if you think this is a mistake.' },
  }[req?.request_status]

  return (
    <div className="eu-card p-6 max-w-lg mx-auto text-center">
      <div className="text-3xl mb-2">🔒</div>
      <h4 className="font-semibold mb-1">Survey locked</h4>
      <p className="text-sm text-gray-600 mb-4">
        This survey is for people who took part in the event — you need to be
        registered, or to have your attendance recorded.
      </p>

      {STATUS && (
        <div className={`mb-4 p-3 rounded-lg border text-sm text-left ${STATUS.cls}`}>
          <b>Request {req.request_status.toLowerCase()}.</b> {STATUS.msg}
          {req.reason && <div className="text-xs mt-1 opacity-80">Your reason: {req.reason}</div>}
        </div>
      )}

      {error && <div className="mb-3 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      {!req || req.request_status === 'Rejected' ? (
        asking ? (
          <div className="text-left">
            <label className="eu-label">Why should you be given access?</label>
            <textarea className="eu-input mb-1" rows={3} value={reason}
                      placeholder="For example: I attended but the QR would not scan on my phone."
                      onChange={(e) => setReason(e.target.value)} />
            <p className="text-[11px] text-gray-500 mb-3">
              At least 10 characters. The organizer sees this and decides.
            </p>
            <div className="flex gap-2 justify-end">
              <button className="eu-btn-ghost text-xs" onClick={() => setAsking(false)}>Cancel</button>
              <button className="eu-btn-primary text-xs" disabled={busy || reason.trim().length < 10}
                      onClick={submit}>
                {busy ? 'Sending…' : 'Send request'}
              </button>
            </div>
          </div>
        ) : (
          <button className="eu-btn-primary" onClick={() => setAsking(true)}>
            Request Survey Access
          </button>
        )
      ) : null}
    </div>
  )
}
