import { useState, useEffect } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Trash2 } from 'lucide-react'
import { surveys, surveyTemplates } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { useToast } from './Toast'
import { useConfirm } from './ConfirmDialog'
import SurveyAnswerForm from './SurveyAnswerForm'

/**
 * THE SURVEY TAB.
 *
 * The whole survey experience lives inside the event's Survey tab - there is no
 * separate survey-builder screen. Questions can be edited and deleted while the
 * survey has no responses; once anyone has answered, the backend refuses changes
 * (409 SURVEY_HAS_RESPONSES) because editing a question would invalidate
 * responses already given.
 */
/** One wording for every successful survey save. */
const SAVED_MESSAGE = 'Survey changes saved successfully.'

const TYPES = [
  { value: 'Rating',         label: 'Rating' },
  { value: 'ShortText',      label: 'Short Text' },
  { value: 'MultipleChoice', label: 'Multiple Choice' },
]

/**
 * Preset survey categories.
 *
 * Mirrors config('eunify.survey_categories') on the server, which is the
 * authority: the API rejects anything outside its own list, so a drift here
 * surfaces immediately as a 422 rather than silently saving a bad value.
 */
const CATEGORIES = ['Venue', 'Speaker', 'Program / Content', 'Organization', 'Facilities', 'Overall Event']

/** Scales the API accepts. Deliberately closed. */
const RATING_SCALES = [5, 10]

/**
 * Question editor fields.
 *
 * MUST stay at module scope. It was previously declared inside SurveyModule,
 * which made it a NEW component type on every render - so React unmounted and
 * remounted the inputs on each keystroke and focus was lost after one
 * character. Hoisting it keeps the same element type across renders, so the
 * input keeps focus and typing works normally.
 */
function QuestionEditor({ value, onChange }) {
  return (
  <>
    <div className="grid grid-cols-1 md:grid-cols-3 gap-4 mb-3">
      <div><label className="eu-label">Question Type</label>
        <select className="eu-input" value={value.question_type}
                onChange={(e) => onChange({ ...value, question_type: e.target.value })}>
          {TYPES.map((x) => <option key={x.value} value={x.value}>{x.label}</option>)}
        </select></div>
      <div className="md:col-span-2"><label className="eu-label">Question Text</label>
        <input className="eu-input" value={value.question_text} placeholder="Enter your question here…"
               onChange={(e) => onChange({ ...value, question_text: e.target.value })}/></div>
    </div>

    <div className="grid grid-cols-1 md:grid-cols-3 gap-4 mb-3">
      <div><label className="eu-label">Category</label>
        <select className="eu-input" value={value.category ?? ''}
                onChange={(e) => onChange({ ...value, category: e.target.value || null })}>
          <option value="">No category</option>
          {CATEGORIES.map((c) => <option key={c} value={c}>{c}</option>)}
        </select>
        <p className="text-[11px] text-gray-500 mt-1">Questions are grouped by category for the participant.</p>
      </div>

      {/* A scale belongs to a Rating question and to nothing else. */}
      {value.question_type === 'Rating' && (
        <div><label className="eu-label">Rating Scale</label>
          <select className="eu-input" value={value.rating_scale ?? 5}
                  onChange={(e) => onChange({ ...value, rating_scale: Number(e.target.value) })}>
            {RATING_SCALES.map((n) => <option key={n} value={n}>1 – {n}</option>)}
          </select>
          <p className="text-[11px] text-gray-500 mt-1">Results are reported against this scale.</p>
        </div>
      )}
    </div>

    {value.question_type === 'MultipleChoice' && (
      <div className="bg-white rounded-lg p-3 border mb-3">
        <label className="eu-label">Choices</label>
        {value.options.map((o, i) => (
          <div key={i} className="flex items-center gap-2 mb-2">
            <input type="radio" disabled />
            <input className="eu-input" value={o} placeholder={`Option ${i + 1}`}
                   onChange={(e) => {
                     const n = [...value.options]; n[i] = e.target.value
                     onChange({ ...value, options: n })
                   }}/>
            <button className="text-gray-400 hover:text-red-600" type="button"
                    onClick={() => onChange({ ...value, options: value.options.filter((_, x) => x !== i) })}>
              <Trash2 size={15}/>
            </button>
          </div>
        ))}
        <button type="button" className="text-sm text-maroon hover:underline"
                onClick={() => onChange({ ...value, options: [...value.options, ''] })}>
          Add another choice…
        </button>
      </div>
    )}
  </>
)
}


const emptyQuestion = { question_text: '', question_type: 'MultipleChoice', options: ['', ''],
                        category: null, rating_scale: 5 }

export default function SurveyModule({ eventId, readOnly, participantMode = false, onRegisterSave }) {
  const qc = useQueryClient()
  const toast = useToast()
  const confirm = useConfirm()
  const [error, setError]   = useState(null)
  const [q, setQ]           = useState(emptyQuestion)
  const [editingId, setEdit] = useState(null)
  const [confirmId, setConfirmId] = useState(null)
  const [confirmClose, setConfirmClose] = useState(false)
  const [confirmOpen, setConfirmOpen] = useState(false)
  const [draft, setDraft]   = useState(emptyQuestion)
  const [savingAll, setSavingAll] = useState(false)
  const [showTemplates, setShowTemplates] = useState(false)
  const [saveAsName, setSaveAsName] = useState('')

  /** System templates plus the organizer's own. */
  const { data: templates } = useQuery({
    queryKey: ['survey-templates'],
    queryFn: async () => (await surveyTemplates.list()).data.data,
    enabled: !readOnly && !participantMode,
  })

  const { data: list = [] } = useQuery({
    queryKey: ['event-surveys', eventId],
    queryFn: async () => (await surveys.forEvent(eventId)).data.data,
  })
  const active = list[0]?.survey_id

  const { data: survey } = useQuery({
    queryKey: ['survey', active],
    queryFn: async () => (await surveys.get(active)).data.data,
    enabled: !!active,
  })
  const { data: results } = useQuery({
    queryKey: ['survey-results', active],
    queryFn: async () => (await surveys.results(active)).data.data,
    enabled: !!active,
  })

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['survey', active] })
    qc.invalidateQueries({ queryKey: ['event-surveys', eventId] })
  }

  const hasResponses = (results?.submission_count ?? 0) > 0
  const canEdit = !readOnly && !hasResponses

  const createSurvey = async () => {
    setError(null)
    try {
      await surveys.create(eventId, {
        title: 'Post-Event Evaluation',
        opening_datetime: new Date().toISOString().slice(0, 19).replace('T', ' '),
        closing_datetime: new Date(Date.now() + 7 * 864e5).toISOString().slice(0, 19).replace('T', ' '),
        anonymous_mode: true,
      })
      qc.invalidateQueries({ queryKey: ['event-surveys', eventId] })
    } catch (e) { setError(errorMessage(e)) }
  }

  const payloadOf = (src) => ({
    question_text: src.question_text,
    question_type: src.question_type,
    category: src.category ?? null,
    // Only a Rating question carries a scale; sending one for a text question
    // would be meaningless and the API nulls it anyway.
    ...(src.question_type === 'Rating' ? { rating_scale: src.rating_scale ?? 5 } : {}),
    ...(src.question_type === 'MultipleChoice'
      ? { options: src.options.filter(Boolean) } : {}),
  })

  const addQuestion = async ({ notify = true } = {}) => {
    setError(null)
    try {
      await surveys.addQuestion(active, payloadOf(q))
      setQ(emptyQuestion); refresh()
      if (notify) toast.success('Question added.')
      return true
    } catch (e) {
      setError(errorMessage(e))
      if (notify) toast.error(errorMessage(e))
      return false
    }
  }

  const startEdit = (question) => {
    setEdit(question.question_id)
    setDraft({
      question_text: question.question_text,
      question_type: question.question_type,
      options: question.options?.length ? question.options.map((o) => o.option_text) : ['', ''],
    })
  }

  /**
   * Persist the question currently being edited.
   *
   * This always wrote to the API, but silently: unlike addQuestion and delete
   * it showed no confirmation, so a collaborator had no way to tell whether
   * their contribution had been saved. Returns a boolean so the explicit
   * SAVE CHANGES action below can report one combined result instead of
   * stacking a toast per item.
   */
  const saveEdit = async (qid, { notify = true } = {}) => {
    setError(null)
    try {
      await surveys.updateQuestion(active, qid, payloadOf(draft))
      setEdit(null); refresh()
      if (notify) toast.success(SAVED_MESSAGE)
      return true
    } catch (e) {
      setError(errorMessage(e))
      if (notify) toast.error(errorMessage(e))
      return false
    }
  }

  /**
   * EXPLICIT SAVE for the whole editor.
   *
   * Every survey change already persists the moment it is made - adding,
   * editing and deleting each call the API on their own. What was missing was
   * an explicit action and any confirmation, so the editor gave no signal that
   * work had been kept. This commits whatever is still in progress (an open
   * inline question edit, or a typed but unadded new question) through the
   * SAME endpoints, then confirms once.
   *
   * It introduces no new persistence path and changes no survey behaviour.
   */
  const saveAll = async () => {
    if (savingAll) return false
    setSavingAll(true); setError(null)
    try {
      let changed = false
      if (editingId) {
        if (! await saveEdit(editingId, { notify: false })) return false
        changed = true
      }
      if (q.question_text) {
        if (! await addQuestion({ notify: false })) return false
        changed = true
      }
      if (changed) refresh()
      return changed
    } finally { setSavingAll(false) }
  }

  /**
   * Apply a template to this survey.
   *
   * The API copies BY VALUE, so the resulting questions are this survey's own -
   * editing them afterwards cannot reach back into the template. Confirmed
   * first because applying replaces whatever questions are already here.
   */
  const useTemplate = async (t) => {
    const ok = await confirm({
      title: `Use "${t.template_name}"?`,
      message: 'This replaces the questions currently in this survey with a copy of the template.',
      confirmLabel: 'Use template',
    })
    if (!ok) return
    try {
      await surveyTemplates.applyTo(t.template_id, active)
      setShowTemplates(false); refresh()
      toast.success('Template applied. You can now edit this survey freely.')
    } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
  }

  /** Save the current survey as a personal template. Never touches a system one. */
  const saveAsTemplate = async () => {
    if (!saveAsName.trim()) return
    try {
      await surveyTemplates.saveSurveyAs(active, { template_name: saveAsName.trim() })
      setSaveAsName('')
      qc.invalidateQueries({ queryKey: ['survey-templates'] })
      toast.success('Saved to My Templates.')
    } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
  }

  // REGISTER WITH THE EVENT FORM.
  //
  // The event footer owns the single SAVE CHANGES action, so this module hands
  // it a committer for whatever is still in progress here instead of carrying
  // its own save button. Registration is gated on canEdit, so a viewer without
  // survey permission contributes nothing to the footer save.
  useEffect(() => {
    if (!onRegisterSave) return
    onRegisterSave('survey', canEdit ? saveAll : null)
    return () => onRegisterSave('survey', null)
  }, [onRegisterSave, canEdit, active, editingId, draft, q])

  const removeQuestion = async (qid) => {
    setError(null)
    try { await surveys.deleteQuestion(active, qid); setConfirmId(null); refresh() }
    catch (e) { setError(errorMessage(e)); setConfirmId(null) }
  }

  // PARTICIPANT ANSWER MODE.
  // Same component, same API - the participant answers the survey instead of
  // building it. Question CRUD, status controls and results stay organizer-only.
  if (participantMode) {
    if (!active) return (
      <p className="text-sm text-gray-500">
        No evaluation survey has been published for this event yet.
      </p>
    )
    return <SurveyAnswerForm survey={survey} surveyId={active} onDone={refresh} />
  }

  if (!active) return (
    <div className="text-center py-10">
      <p className="text-gray-500 mb-4">No survey has been created for this event yet.</p>
      {error && <div className="mb-3 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}
      <button className="eu-btn-primary" onClick={createSurvey} disabled={readOnly}>
        Create evaluation survey
      </button>
    </div>
  )

  return (
    <div className="max-w-3xl">
      <h3 className="font-semibold mb-1">In-App Evaluation Questions</h3>
      <p className="text-[11px] text-gray-500 mb-4">{survey?.title}</p>

      {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      {survey?.anonymous_mode && (
        <div className="mb-5 p-4 rounded-lg bg-green-50 border border-green-200 text-sm text-green-900">
          {/* There is no anonymous on/off toggle in this system - surveys are
              always anonymous - so the wording states the fact rather than
              describing a setting that could be turned off. */}
          <b>Responses are anonymous.</b> They are stored with no link to the respondent
          in the data model. You will see aggregate results and unattributed comments only.
        </div>
      )}

      {hasResponses && (
        <div className="mb-5 p-3 rounded-lg bg-amber-50 border border-amber-300 text-sm text-amber-900">
          This survey already has {results.submission_count} response(s), so its questions can
          no longer be added, edited or removed — changing a question would invalidate answers
          already given.
        </div>
      )}

      {canEdit && (
        <div className="mb-5">
          <div className="flex flex-wrap items-center gap-2">
            <button className="eu-btn-ghost text-xs" onClick={() => setShowTemplates((v) => !v)}>
              {showTemplates ? 'Hide templates' : 'Use a template'}
            </button>
            <div className="flex items-center gap-2 ml-auto">
              <input className="eu-input text-xs py-1 w-52" placeholder="Save this survey as…"
                     value={saveAsName} onChange={(e) => setSaveAsName(e.target.value)} />
              <button className="eu-btn-ghost text-xs" onClick={saveAsTemplate}
                      disabled={!saveAsName.trim() || !active}>Save as Template</button>
            </div>
          </div>

          {showTemplates && (
            <div className="mt-3 rounded-lg border bg-gray-50 p-3">
              <p className="text-[11px] text-gray-600 mb-2">
                Applying a template copies its questions into this survey. The template itself is
                never changed by edits you make here.
              </p>

              <div className="text-[11px] font-semibold uppercase tracking-wide text-gray-500 mb-1">
                System templates
              </div>
              {(templates?.system ?? []).length === 0 && (
                <p className="text-xs text-gray-400 mb-2">None available.</p>
              )}
              {(templates?.system ?? []).map((t) => (
                <div key={t.template_id} className="flex items-center justify-between py-1">
                  <span className="text-sm">{t.template_name}</span>
                  <button className="text-xs text-maroon hover:underline"
                          onClick={() => useTemplate(t)}>Use</button>
                </div>
              ))}

              <div className="text-[11px] font-semibold uppercase tracking-wide text-gray-500 mt-3 mb-1">
                My templates
              </div>
              {(templates?.mine ?? []).length === 0 && (
                <p className="text-xs text-gray-400">You have not saved any templates yet.</p>
              )}
              {(templates?.mine ?? []).map((t) => (
                <div key={t.template_id} className="flex items-center justify-between py-1">
                  <span className="text-sm">{t.template_name}</span>
                  <button className="text-xs text-maroon hover:underline"
                          onClick={() => useTemplate(t)}>Use</button>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      <div className="space-y-3 mb-8">
        {/* Grouped by category. The API already returns questions ordered by
            category_order then display_order, so rendering a heading whenever
            the category changes preserves both orders without re-sorting. */}
        {survey?.questions?.map((question, i, arr) => (
          <div key={`grp-${question.question_id}`}>
          {(i === 0 || arr[i - 1].category !== question.category) && (
            <div className="text-[11px] font-semibold tracking-wide text-maroon uppercase mt-4 mb-1">
              {question.category || 'Uncategorised'}
            </div>
          )}
          <div key={question.question_id} className="eu-card p-4">
            {editingId === question.question_id ? (
              <>
                <QuestionEditor value={draft} onChange={setDraft} />
                <div className="flex justify-end gap-2">
                  <button className="eu-btn-ghost text-xs" onClick={() => setEdit(null)}>Cancel</button>
                  <button className="eu-btn-primary text-xs"
                          onClick={() => saveEdit(question.question_id)}>Save question</button>
                </div>
              </>
            ) : (
              <div className="flex items-start justify-between">
                <div>
                  <div className="font-semibold text-sm">{i + 1}. {question.question_text}</div>
                  <div className="text-[11px] uppercase text-gold font-semibold mt-1">
                    Type: {question.question_type}
                  </div>
                  {question.options?.length > 0 && (
                    <ul className="mt-2 text-xs text-gray-600 list-disc pl-5">
                      {question.options.map((o) => <li key={o.option_id}>{o.option_text}</li>)}
                    </ul>
                  )}
                </div>
                {canEdit && (
                  <div className="flex gap-2 shrink-0">
                    <button className="text-xs text-maroon hover:underline"
                            onClick={() => startEdit(question)}>Edit</button>
                    <button className="text-xs text-red-600 hover:underline"
                            onClick={async () => {
                              const ok = await confirm({
                                title: 'Delete this question?',
                                message: question.question_text,
                                confirmLabel: 'Delete question', destructive: true,
                              })
                              if (!ok) return
                              try { await surveys.deleteQuestion(active, question.question_id)
                                    refresh(); toast.success('Question deleted.') }
                              catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
                            }}>Delete</button>
                  </div>
                )}
              </div>
            )}

            {confirmId === question.question_id && (
              <div className="mt-3 rounded-lg bg-red-50 border border-red-200 p-3">
                <p className="text-xs text-red-900 mb-2">Delete this question?</p>
                <div className="flex gap-2">
                  <button className="eu-btn-ghost text-xs" onClick={() => setConfirmId(null)}>Cancel</button>
                  <button className="eu-btn text-xs bg-red-600 text-white hover:bg-red-700"
                          onClick={() => removeQuestion(question.question_id)}>Delete</button>
                </div>
              </div>
            )}
          </div>
          </div>
        ))}
        {survey?.questions?.length === 0 && (
          <p className="text-sm text-gray-400">No questions yet. Add the first one below.</p>
        )}
      </div>

      {canEdit && (
        <div className="eu-card p-6 border-2 border-dashed">
          <h4 className="font-semibold mb-4">+ CREATE NEW QUESTION</h4>
          <QuestionEditor value={q} onChange={setQ} />
          <div className="flex justify-end">
            <button className="eu-btn-primary" onClick={() => addQuestion()} disabled={!q.question_text}>
              [ + ADD QUESTION ]
            </button>
          </div>
        </div>
      )}

      {/* AGGREGATED RESULTS.
          Anonymous throughout: counts, averages and unattributed comments only.
          THE DENOMINATOR ALWAYS TRAVELS WITH THE AVERAGE - 4.5 and 8.7 are not
          comparable unless you know one came from a 1-5 question and the other
          from a 1-10 one. The distribution is drawn across the question's OWN
          scale, never normalised. */}
      {hasResponses && results?.questions?.length > 0 && (
        <div className="mb-8">
          <h3 className="font-semibold text-sm mb-1">Results</h3>
          <p className="text-[11px] text-gray-500 mb-3">
            {results.submission_count} response(s). Responses are anonymous and shown in aggregate.
          </p>

          {results.questions.map((r) => (
            <div key={r.question_id} className="eu-card p-4 mb-3">
              <div className="flex items-start justify-between gap-3">
                <div>
                  {r.category && (
                    <div className="text-[10px] uppercase tracking-wide text-maroon mb-0.5">{r.category}</div>
                  )}
                  <div className="text-sm font-medium">{r.question_text}</div>
                </div>
                {r.question_type === 'Rating' && r.average_label && (
                  <div className="text-right shrink-0">
                    <div className="text-lg font-semibold text-maroon">{r.average_label}</div>
                    <div className="text-[10px] text-gray-500">average</div>
                  </div>
                )}
              </div>

              {r.question_type === 'Rating' && r.distribution && (
                <div className="mt-3 space-y-1">
                  {Object.entries(r.distribution).map(([value, count]) => {
                    const total = r.response_count || 1
                    const pct = Math.round((count / total) * 100)
                    return (
                      <div key={value} className="flex items-center gap-2 text-[11px]">
                        <span className="w-8 text-right text-gray-500">{value}</span>
                        <div className="flex-1 h-2 rounded bg-gray-100 overflow-hidden">
                          <div className="h-2 bg-gold" style={{ width: `${pct}%` }} />
                        </div>
                        <span className="w-10 text-gray-500">{count}</span>
                      </div>
                    )
                  })}
                  <p className="text-[10px] text-gray-400 pt-1">
                    Scale 1–{r.rating_scale}. Values are not converted to another scale.
                  </p>
                </div>
              )}

              {r.question_type === 'MultipleChoice' && (
                <div className="mt-3 space-y-1">
                  {r.options?.map((o) => (
                    <div key={o.option_text} className="flex justify-between text-[11px]">
                      <span>{o.option_text}</span>
                      <span className="text-gray-500">{o.count}</span>
                    </div>
                  ))}
                </div>
              )}

              {r.question_type === 'ShortText' && (
                <div className="mt-3 space-y-1 max-h-48 overflow-y-auto">
                  {r.responses?.length
                    ? r.responses.map((t, i) => (
                        <div key={i} className="text-[11px] bg-gray-50 rounded p-2">{t}</div>
                      ))
                    : <p className="text-[11px] text-gray-400">No written responses.</p>}
                </div>
              )}
            </div>
          ))}
        </div>
      )}

      {/* ISSUE 4 - survey status controls.
          These are a manual override on top of automatic scheduling: a survey
          opens by itself when its event completes and its opening time passes,
          and closes by itself at its closing time. The buttons let an organizer
          act early or late. Only the action that makes sense for the current
          status is enabled, so the controls can no longer look interchangeable. */}
      <div className="eu-card p-4 mt-6 bg-gray-50 border">
        <div className="flex items-center justify-between mb-2">
          <h4 className="font-semibold text-sm">Survey status</h4>
          <span className={`eu-pill ${
            survey?.survey_status === 'Open'   ? 'bg-green-100 text-green-700'
            : survey?.survey_status === 'Closed' ? 'bg-gray-200 text-gray-600'
            : 'bg-amber-100 text-amber-800'}`}>
            {survey?.survey_status}
          </span>
        </div>

        <p className="text-[11px] text-gray-500 mb-3">
          {survey?.survey_status === 'Draft' && (
            <>Not yet collecting responses. It will open automatically once the event
            is Completed and the opening time has passed, or you can open it now.</>
          )}
          {survey?.survey_status === 'Open' && (
            <>Collecting responses. Participants can answer between{' '}
            {survey.opening_datetime ? new Date(survey.opening_datetime).toLocaleString() : '—'} and{' '}
            {survey.closing_datetime ? new Date(survey.closing_datetime).toLocaleString() : '—'}.
            It closes automatically at the closing time.</>
          )}
          {survey?.survey_status === 'Closed' && (
            <>No longer collecting responses. Reopening allows late answers, provided
            the closing time has not already passed.</>
          )}
        </p>

        <div className="flex gap-2">
          <button className="eu-btn-primary text-xs"
                  disabled={readOnly || survey?.survey_status === 'Open' || (survey?.questions?.length ?? 0) === 0}
                  onClick={async () => {
                    const ok = await confirm({
                      title: 'Open this survey for participants?',
                      message: 'Eligible participants will be able to answer it. Once responses arrive, its questions can no longer be edited.',
                      confirmLabel: 'Open survey',
                    })
                    if (!ok) return
                    try { await surveys.open(active); refresh(); toast.success('Survey opened.') }
                    catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
                  }}>
            {survey?.survey_status === 'Closed' ? 'Reopen survey' : 'Open survey now'}
          </button>
          <button className="eu-btn-ghost text-xs"
                  disabled={readOnly || survey?.survey_status !== 'Open'}
                  onClick={async () => {
                    const ok = await confirm({
                      title: 'Close this survey?',
                      message: 'Participants will no longer be able to submit responses. You can reopen it if the closing time has not passed.',
                      confirmLabel: 'Close survey',
                    })
                    if (!ok) return
                    try { await surveys.close(active); refresh(); toast.success('Survey closed.') }
                    catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
                  }}>
            Close survey
          </button>
        </div>

        {(survey?.questions?.length ?? 0) === 0 && (
          <p className="text-[11px] text-amber-800 mt-2">
            Add at least one question before opening the survey.
          </p>
        )}

        {/* #26 - opening publishes the survey to participants, so it is confirmed. */}
        {confirmOpen && (
          <div className="mt-3 rounded-lg bg-amber-50 border border-amber-300 p-3">
            <p className="text-sm font-semibold text-amber-900 mb-1">
              Open this survey for participants?
            </p>
            <p className="text-xs text-amber-800 mb-3">
              Eligible participants will be able to answer it, and its questions can no
              longer be edited once responses arrive.
            </p>
            <div className="flex gap-2">
              <button className="eu-btn-ghost text-xs" onClick={() => setConfirmOpen(false)}>Cancel</button>
              <button className="eu-btn-primary text-xs"
                      onClick={() => { setConfirmOpen(false)
                        surveys.open(active).then(refresh).catch((e) => setError(errorMessage(e))) }}>
                Open survey
              </button>
            </div>
          </div>
        )}

        {/* #15 - closing stops participants answering, so it is confirmed. */}
        {confirmClose && (
          <div className="mt-3 rounded-lg bg-amber-50 border border-amber-300 p-3">
            <p className="text-sm font-semibold text-amber-900 mb-1">Close this survey?</p>
            <p className="text-xs text-amber-800 mb-3">
              Participants will no longer be able to submit responses. You can reopen it
              later if the closing time has not passed.
            </p>
            <div className="flex gap-2">
              <button className="eu-btn-ghost text-xs" onClick={() => setConfirmClose(false)}>Cancel</button>
              <button className="eu-btn-primary text-xs"
                      onClick={() => { setConfirmClose(false)
                        surveys.close(active).then(refresh).catch((e) => setError(errorMessage(e))) }}>
                Close survey
              </button>
            </div>
          </div>
        )}
      </div>

      {/* Organizer queue for survey access requests. */}
      <SurveyAccessRequests surveyId={active} />

      {/* #6 - INDIVIDUAL responses, paginated. Deliberately not summarised
          and deliberately unfiltered. */}
      <SurveyResponses surveyId={active} />

    </div>
  )
}


/**
 * #6 - organizer view of individual survey responses.
 *
 * Response 001, 002, 003 ... with pagination. Clicking one expands its full
 * answers. No filters, no aggregation, no AI.
 *
 * ANONYMITY: for an anonymous survey the API returns no respondent, because the
 * data model holds none. The numbering is positional only.
 */
function SurveyResponses({ surveyId }) {
  const [page, setPage] = useState(1)
  const [open, setOpen] = useState(null)

  const { data, isLoading } = useQuery({
    queryKey: ['survey-responses', surveyId, page],
    queryFn: async () => (await surveys.responses(surveyId, page, 10)).data,
    enabled: !!surveyId,
    keepPreviousData: true,
  })

  const items = data?.data ?? []
  const meta  = data?.meta ?? { current_page: 1, last_page: 1, total: 0, per_page: 10 }

  if (isLoading) return <p className="text-sm text-gray-400 mt-8">Loading responses…</p>

  if (meta.total === 0) return (
    <div className="eu-card p-6 mt-8 text-center text-sm text-gray-500">
      No responses yet.
    </div>
  )

  const from = (meta.current_page - 1) * meta.per_page + 1
  const to   = Math.min(meta.current_page * meta.per_page, meta.total)

  return (
    <div className="eu-card p-6 mt-8">
      <div className="flex items-center justify-between mb-1">
        <h4 className="font-semibold">Responses</h4>
        <span className="text-xs text-gray-500">Showing {from}–{to} of {meta.total}</span>
      </div>
      {meta.anonymous && (
        <p className="text-[11px] text-gray-500 mb-3">
          This survey is anonymous, so responses are numbered rather than named.
        </p>
      )}

      <div className="divide-y border rounded-lg">
        {items.map((r) => (
          <div key={r.reference}>
            <button className="w-full text-left px-4 py-3 hover:bg-gray-50 flex items-center justify-between"
                    onClick={() => setOpen(open === r.reference ? null : r.reference)}>
              <span className="text-sm font-medium">
                Response {r.number}
                {r.respondent && <span className="ml-2 text-gray-500 font-normal">· {r.respondent}</span>}
              </span>
              <span className="text-xs text-gray-400">
                {open === r.reference ? 'Hide' : 'View'}
              </span>
            </button>

            {open === r.reference && (
              <div className="px-4 pb-4 bg-gray-50">
                {r.answers.map((a, i) => (
                  <div key={i} className="py-2 border-b last:border-0">
                    <div className="text-xs text-gray-500">{a.question_text}</div>
                    <div className="text-sm">{a.answer ?? <span className="text-gray-400">No answer</span>}</div>
                  </div>
                ))}
              </div>
            )}
          </div>
        ))}
      </div>

      {meta.last_page > 1 && (
        <div className="flex items-center justify-center gap-1 mt-4">
          <button className="eu-btn-ghost text-xs" disabled={meta.current_page === 1}
                  onClick={() => setPage((p) => p - 1)}>Previous</button>
          {Array.from({ length: meta.last_page }, (_, i) => i + 1).map((n) => (
            <button key={n}
                    className={`text-xs px-2.5 py-1 rounded ${
                      n === meta.current_page ? 'bg-maroon text-white' : 'hover:bg-gray-100'}`}
                    onClick={() => setPage(n)}>{n}</button>
          ))}
          <button className="eu-btn-ghost text-xs" disabled={meta.current_page === meta.last_page}
                  onClick={() => setPage((p) => p + 1)}>Next</button>
        </div>
      )}
    </div>
  )
}


/**
 * ORGANIZER: pending survey access requests.
 *
 * Approving unlocks the survey for that one participant only; rejecting leaves
 * it locked. Both decisions are written to the activity log by the backend.
 */
function SurveyAccessRequests({ surveyId }) {
  const qc = useQueryClient()
  const [busy, setBusy] = useState(null)

  const { data: list = [] } = useQuery({
    queryKey: ['access-requests', surveyId],
    queryFn: async () => (await surveys.accessRequests(surveyId)).data.data,
    enabled: !!surveyId,
  })

  const decide = async (requestId, action) => {
    setBusy(requestId)
    try {
      await surveys.resolveAccess(surveyId, requestId, action)
      qc.invalidateQueries({ queryKey: ['access-requests', surveyId] })
    } finally { setBusy(null) }
  }

  const pending = list.filter((r) => r.request_status === 'Pending')
  if (list.length === 0) return null

  const PILL = {
    Pending:  'bg-amber-100 text-amber-800',
    Approved: 'bg-green-100 text-green-700',
    Rejected: 'bg-gray-200 text-gray-600',
  }

  return (
    <div className="eu-card p-6 mt-8">
      <h4 className="font-semibold mb-1">Survey access requests</h4>
      <p className="text-[11px] text-gray-500 mb-4">
        Participants who could not register or check in, asking to be let in.
        {pending.length > 0 && <b> {pending.length} waiting.</b>}
      </p>

      <div className="divide-y border rounded-lg">
        {list.map((r) => (
          <div key={r.request_id} className="px-4 py-3">
            <div className="flex items-start justify-between gap-3">
              <div className="min-w-0">
                <div className="text-sm font-medium">{r.participant}</div>
                <div className="text-xs text-gray-600 mt-0.5">{r.reason}</div>
                <div className="text-[10px] text-gray-400 mt-1">
                  {new Date(r.created_at).toLocaleString()}
                </div>
              </div>
              <div className="flex flex-col items-end gap-2 shrink-0">
                <span className={`eu-pill ${PILL[r.request_status]}`}>{r.request_status}</span>
                {r.request_status === 'Pending' && (
                  <div className="flex gap-2">
                    <button className="text-xs text-gray-600 hover:underline"
                            disabled={busy === r.request_id}
                            onClick={() => decide(r.request_id, 'reject')}>Reject</button>
                    <button className="text-xs text-green-700 font-semibold hover:underline"
                            disabled={busy === r.request_id}
                            onClick={() => decide(r.request_id, 'approve')}>Approve</button>
                  </div>
                )}
              </div>
            </div>
          </div>
        ))}
      </div>
    </div>
  )
}
