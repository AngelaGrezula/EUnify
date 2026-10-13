import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Trash2 } from 'lucide-react'
import { surveyTemplates } from '../../api/endpoints'
import { errorMessage } from '../../api/client'
import { useAuth } from '../../hooks/useAuth'
import { useToast } from '../../components/Toast'
import { useConfirm } from '../../components/ConfirmDialog'

/**
 * SURVEY TEMPLATE MANAGEMENT.
 *
 * One screen serving both audiences, because the underlying object is the same
 * and only ownership differs:
 *
 *   ADMINISTRATOR — creates and edits SYSTEM templates (institution-wide).
 *   ORGANIZER     — creates and edits MY TEMPLATES (their own).
 *
 * An organizer can see system templates but cannot edit them; the Edit control
 * is replaced by Duplicate, which is the intended path — copy, then customise
 * your copy. The server enforces this independently, so hiding the button is a
 * courtesy rather than the protection.
 */

const CATEGORIES = ['Venue', 'Speaker', 'Program / Content', 'Organization', 'Facilities', 'Overall Event']
const TYPES = ['Rating', 'ShortText', 'MultipleChoice']

const blankQuestion = {
  question_text: '', question_type: 'Rating', category: '',
  rating_scale: 5, is_required: true, options: ['', ''],
}

export default function SurveyTemplates() {
  const qc = useQueryClient()
  const toast = useToast()
  const confirm = useConfirm()
  const { hasRole } = useAuth()
  const isAdmin = hasRole('Administrator')

  const [error, setError]       = useState(null)
  const [openId, setOpenId]     = useState(null)
  const [newName, setNewName]   = useState('')
  const [question, setQuestion] = useState(blankQuestion)
  const [editQid, setEditQid]   = useState(null)
  const [editDraft, setEditDraft] = useState(blankQuestion)
  const [meta, setMeta]         = useState(null)   // template title/description edit

  const { data, isLoading } = useQuery({
    queryKey: ['survey-templates'],
    queryFn: async () => (await surveyTemplates.list()).data.data,
  })

  const { data: detail } = useQuery({
    queryKey: ['survey-template', openId],
    queryFn: async () => (await surveyTemplates.get(openId)).data.data,
    enabled: !!openId,
  })

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['survey-templates'] })
    if (openId) qc.invalidateQueries({ queryKey: ['survey-template', openId] })
  }

  const run = async (fn, success) => {
    setError(null)
    try { await fn(); refresh(); if (success) toast.success(success) }
    catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
  }

  const create = () => {
    if (!newName.trim()) return
    run(async () => { await surveyTemplates.create({ template_name: newName.trim() }); setNewName('') },
        isAdmin ? 'System template created.' : 'Template created.')
  }

  const duplicate = async (t) => {
    const name = `${t.template_name} (copy)`
    run(() => surveyTemplates.duplicate(t.template_id, name), `Copied to your templates as "${name}".`)
  }

  const remove = async (t) => {
    const ok = await confirm({
      title: `Delete "${t.template_name}"?`,
      message: 'Surveys already created from this template are not affected.',
      confirmLabel: 'Delete template', destructive: true,
    })
    if (!ok) return
    run(async () => { await surveyTemplates.remove(t.template_id); if (openId === t.template_id) setOpenId(null) },
        'Template deleted.')
  }

  const startEditQuestion = (q) => {
    setEditQid(q.template_question_id)
    setEditDraft({
      question_text: q.question_text,
      question_type: q.question_type,
      category: q.category || '',
      rating_scale: q.rating_scale ?? 5,
      is_required: !!q.is_required,
      options: q.options_json?.length ? q.options_json : ['', ''],
    })
  }

  const saveQuestion = (templateId) => run(async () => {
    await surveyTemplates.updateQuestion(templateId, editQid, {
      question_text: editDraft.question_text,
      question_type: editDraft.question_type,
      category: editDraft.category || null,
      is_required: editDraft.is_required,
      ...(editDraft.question_type === 'Rating' ? { rating_scale: editDraft.rating_scale } : {}),
      ...(editDraft.question_type === 'MultipleChoice'
        ? { options: editDraft.options.filter(Boolean) } : {}),
    })
    setEditQid(null)
  }, 'Question updated.')

  /** Reorder by swapping display_order with the neighbour. */
  const move = (templateId, list, index, delta) => {
    const target = list[index + delta]
    if (!target) return
    const current = list[index]
    run(async () => {
      await surveyTemplates.updateQuestion(templateId, current.template_question_id,
        { display_order: target.display_order })
      await surveyTemplates.updateQuestion(templateId, target.template_question_id,
        { display_order: current.display_order })
    })
  }

  const saveMeta = (t) => run(async () => {
    await surveyTemplates.update(t.template_id, {
      template_name: meta.template_name, description: meta.description || null,
    })
    setMeta(null)
  }, 'Template updated.')

  const addQuestion = () => {
    if (!question.question_text.trim()) return
    run(async () => {
      await surveyTemplates.addQuestion(openId, {
        question_text: question.question_text,
        question_type: question.question_type,
        category: question.category || null,
        is_required: question.is_required,
        ...(question.question_type === 'Rating' ? { rating_scale: question.rating_scale } : {}),
        ...(question.question_type === 'MultipleChoice'
          ? { options: question.options.filter(Boolean) } : {}),
      })
      setQuestion(blankQuestion)
    }, 'Question added.')
  }

  /** Editable when it is yours, or when you are an administrator and it is a system template. */
  const canEdit = (t) => (t.is_system ? isAdmin : true)

  const Section = ({ title, note, list, system }) => (
    <div className="mb-8">
      <h2 className="text-sm font-semibold text-maroon uppercase tracking-wide mb-1">{title}</h2>
      <p className="text-[11px] text-gray-500 mb-3">{note}</p>

      {(list ?? []).length === 0 && <p className="text-sm text-gray-400">None yet.</p>}

      {(list ?? []).map((t) => (
        <div key={t.template_id} className="eu-card p-4 mb-2">
          <div className="flex items-center justify-between gap-3">
            <div>
              <div className="font-medium text-sm">
                {t.template_name}
                {system && <span className="ml-2 eu-pill bg-gold-light text-maroon">System</span>}
              </div>
              {t.description && <div className="text-[11px] text-gray-500">{t.description}</div>}
              <div className="text-[11px] text-gray-400">{t.questions?.length ?? 0} question(s)</div>
            </div>

            <div className="flex items-center gap-3 shrink-0">
              <button className="text-xs text-maroon hover:underline"
                      onClick={() => setOpenId(openId === t.template_id ? null : t.template_id)}>
                {openId === t.template_id ? 'Close' : 'Questions'}
              </button>

              {/* An organizer copies a system template instead of editing it. */}
              {!canEdit(t) && (
                <button className="text-xs text-maroon hover:underline"
                        onClick={() => duplicate(t)}>Duplicate</button>
              )}

              {canEdit(t) && (
                <button className="text-xs text-maroon hover:underline"
                        onClick={() => setMeta(meta?.template_id === t.template_id ? null : {
                          template_id: t.template_id,
                          template_name: t.template_name,
                          description: t.description || '',
                        })}>Rename</button>
              )}

              {canEdit(t) && (
                <button className="text-xs text-red-600 hover:underline"
                        onClick={() => remove(t)}>Delete</button>
              )}
            </div>
          </div>

          {meta?.template_id === t.template_id && (
            <div className="mt-3 bg-gray-50 rounded-lg p-3 grid grid-cols-1 md:grid-cols-3 gap-3 items-end">
              <div><label className="eu-label">Title</label>
                <input className="eu-input" value={meta.template_name}
                       onChange={(e) => setMeta({ ...meta, template_name: e.target.value })}/></div>
              <div><label className="eu-label">Description</label>
                <input className="eu-input" value={meta.description}
                       onChange={(e) => setMeta({ ...meta, description: e.target.value })}/></div>
              <div className="flex gap-2">
                <button className="eu-btn-primary text-xs" onClick={() => saveMeta(t)}>Save</button>
                <button className="eu-btn-ghost text-xs" onClick={() => setMeta(null)}>Cancel</button>
              </div>
            </div>
          )}

          {openId === t.template_id && (
            <div className="mt-4 border-t pt-3">
              {(detail?.questions ?? []).map((q, qi, qarr) => (
                <div key={q.template_question_id} className="py-1.5 border-b last:border-0">
                  {editQid === q.template_question_id ? (
                    <div className="bg-white border rounded-lg p-3">
                      <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
                        <div className="md:col-span-2"><label className="eu-label">Question</label>
                          <input className="eu-input" value={editDraft.question_text}
                                 onChange={(e) => setEditDraft({ ...editDraft, question_text: e.target.value })}/></div>
                        <div><label className="eu-label">Type</label>
                          <select className="eu-input" value={editDraft.question_type}
                                  onChange={(e) => setEditDraft({ ...editDraft, question_type: e.target.value })}>
                            {TYPES.map((x) => <option key={x} value={x}>{x}</option>)}
                          </select></div>
                        <div><label className="eu-label">Category</label>
                          <select className="eu-input" value={editDraft.category}
                                  onChange={(e) => setEditDraft({ ...editDraft, category: e.target.value })}>
                            <option value="">No category</option>
                            {CATEGORIES.map((c) => <option key={c} value={c}>{c}</option>)}
                          </select></div>
                      </div>
                      <div className="grid grid-cols-1 md:grid-cols-4 gap-3 mt-3">
                        {editDraft.question_type === 'Rating' && (
                          <div><label className="eu-label">Rating scale</label>
                            <select className="eu-input" value={editDraft.rating_scale}
                                    onChange={(e) => setEditDraft({ ...editDraft, rating_scale: Number(e.target.value) })}>
                              <option value={5}>1 – 5</option><option value={10}>1 – 10</option>
                            </select></div>
                        )}
                        {editDraft.question_type === 'MultipleChoice' && (
                          <div className="md:col-span-3"><label className="eu-label">Choices (comma separated)</label>
                            <input className="eu-input" value={editDraft.options.join(', ')}
                                   onChange={(e) => setEditDraft({
                                     ...editDraft, options: e.target.value.split(',').map((x) => x.trim()) })}/></div>
                        )}
                        <div className="flex items-end">
                          <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={editDraft.is_required}
                                   onChange={(e) => setEditDraft({ ...editDraft, is_required: e.target.checked })}/>
                            Required
                          </label>
                        </div>
                      </div>
                      <div className="flex gap-2 mt-3">
                        <button className="eu-btn-primary text-xs"
                                onClick={() => saveQuestion(t.template_id)}>Save question</button>
                        <button className="eu-btn-ghost text-xs" onClick={() => setEditQid(null)}>Cancel</button>
                      </div>
                    </div>
                  ) : (
                    <div className="flex items-start justify-between gap-3">
                      <div>
                        <div className="text-sm">{q.question_text}</div>
                        <div className="text-[11px] text-gray-500">
                          {q.question_type}
                          {q.category && <> · {q.category}</>}
                          {q.question_type === 'Rating' && <> · 1–{q.rating_scale ?? 5}</>}
                          {q.is_required ? ' · required' : ' · optional'}
                        </div>
                      </div>
                      {canEdit(t) && (
                        <div className="flex items-center gap-2 shrink-0">
                          <button className="text-gray-400 hover:text-maroon disabled:opacity-30"
                                  disabled={qi === 0}
                                  onClick={() => move(t.template_id, qarr, qi, -1)}>↑</button>
                          <button className="text-gray-400 hover:text-maroon disabled:opacity-30"
                                  disabled={qi === qarr.length - 1}
                                  onClick={() => move(t.template_id, qarr, qi, 1)}>↓</button>
                          <button className="text-xs text-maroon hover:underline"
                                  onClick={() => startEditQuestion(q)}>Edit</button>
                          <button className="text-gray-400 hover:text-red-600"
                                  onClick={() => run(() =>
                                    surveyTemplates.deleteQuestion(t.template_id, q.template_question_id),
                                    'Question removed.')}>
                            <Trash2 size={15} />
                          </button>
                        </div>
                      )}
                    </div>
                  )}
                </div>
              ))}
              {(detail?.questions ?? []).length === 0 && (
                <p className="text-xs text-gray-400">No questions yet.</p>
              )}

              {canEdit(t) && (
                <div className="mt-4 bg-gray-50 rounded-lg p-3">
                  <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
                    <div className="md:col-span-2">
                      <label className="eu-label">Question</label>
                      <input className="eu-input" value={question.question_text}
                             onChange={(e) => setQuestion({ ...question, question_text: e.target.value })} />
                    </div>
                    <div><label className="eu-label">Type</label>
                      <select className="eu-input" value={question.question_type}
                              onChange={(e) => setQuestion({ ...question, question_type: e.target.value })}>
                        {TYPES.map((x) => <option key={x} value={x}>{x}</option>)}
                      </select></div>
                    <div><label className="eu-label">Category</label>
                      <select className="eu-input" value={question.category}
                              onChange={(e) => setQuestion({ ...question, category: e.target.value })}>
                        <option value="">No category</option>
                        {CATEGORIES.map((c) => <option key={c} value={c}>{c}</option>)}
                      </select></div>
                  </div>

                  <div className="grid grid-cols-1 md:grid-cols-4 gap-3 mt-3">
                    {question.question_type === 'Rating' && (
                      <div><label className="eu-label">Rating scale</label>
                        <select className="eu-input" value={question.rating_scale}
                                onChange={(e) => setQuestion({ ...question, rating_scale: Number(e.target.value) })}>
                          <option value={5}>1 – 5</option>
                          <option value={10}>1 – 10</option>
                        </select></div>
                    )}
                    {question.question_type === 'MultipleChoice' && (
                      <div className="md:col-span-3"><label className="eu-label">Choices (comma separated)</label>
                        <input className="eu-input" value={question.options.join(', ')}
                               onChange={(e) => setQuestion({
                                 ...question, options: e.target.value.split(',').map((x) => x.trim()) })} />
                      </div>
                    )}
                    <div className="flex items-end">
                      <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={question.is_required}
                               onChange={(e) => setQuestion({ ...question, is_required: e.target.checked })} />
                        Required
                      </label>
                    </div>
                  </div>

                  <button className="eu-btn-primary text-xs mt-3" onClick={addQuestion}
                          disabled={!question.question_text.trim()}>Add question</button>
                </div>
              )}
            </div>
          )}
        </div>
      ))}
    </div>
  )

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon mb-1">Survey Templates</h1>
      <p className="text-gray-500 mb-6">
        {isAdmin
          ? 'Manage institution-wide system templates and your own.'
          : 'Reuse a system template, or build and keep your own.'}
      </p>

      {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      <div className="eu-card p-4 mb-6 flex flex-wrap items-end gap-3">
        <div className="flex-1 min-w-[220px]">
          <label className="eu-label">
            {isAdmin ? 'New system template name' : 'New template name'}
          </label>
          <input className="eu-input" value={newName} placeholder="E.g., Workshop Evaluation"
                 onChange={(e) => setNewName(e.target.value)} />
        </div>
        <button className="eu-btn-primary" onClick={create} disabled={!newName.trim()}>
          Create template
        </button>
      </div>

      {isLoading && <p className="text-sm text-gray-400">Loading templates…</p>}

      <Section title="System templates" list={data?.system} system
               note={isAdmin
                 ? 'Available to every organizer. Only administrators can change these.'
                 : 'Provided by the institution. Duplicate one to make an editable copy of your own.'} />

      <Section title="My templates" list={data?.mine}
               note="Yours alone. Other organizers cannot see or use them." />
    </div>
  )
}
