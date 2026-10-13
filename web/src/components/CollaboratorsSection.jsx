import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { events, users } from '../api/endpoints'
import { errorMessage } from '../api/client'

/**
 * COLLABORATORS — a section of the event's Details tab.
 *
 * Deliberately NOT a separate tab. The events list keeps its COLLABORATIONS tab
 * for the *invited person* to accept or decline; this section is where the main
 * organizer manages who is invited. Two different jobs, two different places.
 *
 * Reuses the existing model exactly:
 *   event_collaborators  (junction)  + collaborator_types (admin preset)
 * with the three permission flags the schema already defines. No new table,
 * no new column, no new permission concept.
 *
 * Permissions only take effect once the collaborator ACCEPTS. A Pending
 * collaborator can see the invitation and nothing else.
 */
export default function CollaboratorsSection({ eventId, readOnly, collaboratorTypes = [], ensureSaved }) {
  const qc = useQueryClient()
  const [error, setError]     = useState(null)
  const [search, setSearch]   = useState('')
  const [results, setResults] = useState([])
  const [picked, setPicked]   = useState(null)
  const [editingId, setEdit]  = useState(null)
  const [editDraft, setEditDraft] = useState({})
  const [confirmId, setConfirmId] = useState(null)
  const [confirmPurge, setConfirmPurge] = useState(null)
  const [form, setForm] = useState({
    collaborator_type_id: '',
    can_edit_event: false,
    can_manage_attendance: false,
    can_manage_survey: false,
  })

  const { data } = useQuery({
    queryKey: ['collaborators', eventId],
    queryFn: async () => (await events.collaborators(eventId)).data.data,
    enabled: !!eventId,
  })

  // Show the picker even before the event exists; adding one persists the draft.
  const list = eventId ? (data ?? []) : []

  const refresh = () => qc.invalidateQueries({ queryKey: ['collaborators', eventId] })

  const runSearch = async () => {
    setError(null)
    if (search.trim().length < 2) { setResults([]); return }
    try { setResults((await users.lookup(search.trim())).data.data) }
    catch (e) { setError(errorMessage(e)) }
  }

  const add = async () => {
    setError(null)
    // #2 - persist the draft on demand rather than demanding a manual save.
    const id = eventId ?? (ensureSaved ? await ensureSaved() : null)
    if (!id) return
    try {
      await events.addCollaborator(id, { user_id: picked.user_id, ...form })
      setPicked(null); setSearch(''); setResults([])
      setForm({ collaborator_type_id: '', can_edit_event: false,
                can_manage_attendance: false, can_manage_survey: false })
      qc.invalidateQueries({ queryKey: ['collaborators', id] })
    } catch (e) { setError(errorMessage(e)) }
  }

  const remove = async (cid) => {
    setError(null)
    try { await events.removeCollaborator(eventId, cid); setConfirmId(null); refresh() }
    catch (e) { setError(errorMessage(e)); setConfirmId(null) }
  }

  // ITEM 6 - edit an existing collaborator's type and permission flags.
  // Reuses the same POST endpoint, which upserts on (event_id, user_id), so no
  // new route and no new relationship were needed.
  const startEdit = (c) => {
    setEdit(c.event_collaborator_id)
    setEditDraft({
      user_id: c.user?.user_id,
      collaborator_type_id: c.collaborator_type_id ?? '',
      can_edit_event: !!c.can_edit_event,
      can_manage_attendance: !!c.can_manage_attendance,
      can_manage_survey: !!c.can_manage_survey,
    })
  }

  const saveEdit = async () => {
    setError(null)
    try { await events.addCollaborator(eventId, editDraft); setEdit(null); refresh() }
    catch (e) { setError(errorMessage(e)) }
  }

  const STATUS = {
    Pending:  'bg-amber-100 text-amber-800',
    Accepted: 'bg-green-100 text-green-700',
    Declined: 'bg-red-100 text-red-700',
    Revoked:  'bg-gray-200 text-gray-600',
  }

  return (
    <div className="eu-card p-4 bg-gray-50 border">
      <h4 className="font-semibold text-sm mb-1">Collaborators <span className="font-normal text-gray-500">(optional)</span></h4>
      <p className="text-[11px] text-gray-500 mb-3">
        Invite other staff to help run this event. You remain the main organizer.
        Permissions apply only once they accept.
      </p>

      {error && <div className="mb-3 p-2 rounded-lg bg-red-50 text-red-700 text-xs">{error}</div>}

      {list.length > 0 && (
        <div className="space-y-2 mb-4">
          {list.map((c) => (
            <div key={c.event_collaborator_id} className="bg-white border rounded-lg px-3 py-2">
              <div className="flex items-center justify-between">
                <div className="min-w-0">
                  <div className="text-sm font-medium truncate">{c.user?.full_name}</div>
                  <div className="text-[11px] text-gray-500">
                    {c.type}
                    {(c.can_edit_event || c.can_manage_attendance || c.can_manage_survey) && ' \u00b7 '}
                    {[c.can_edit_event && 'edit event',
                      c.can_manage_attendance && 'attendance',
                      c.can_manage_survey && 'survey'].filter(Boolean).join(', ')}
                  </div>
                </div>
                <div className="flex items-center gap-2 shrink-0">
                  <span className={`eu-pill ${STATUS[c.invitation_status] || 'bg-gray-100'}`}>
                    {c.invitation_status}
                  </span>
                  {!readOnly && (
                    ['Revoked','Declined'].includes(c.invitation_status) ? (
                      // 3 - already inactive: the only thing left is to clear
                      // the record. Permissions are already gone.
                      <button className="text-xs text-red-600 hover:underline"
                              onClick={() => setConfirmPurge(c.event_collaborator_id)}>Delete</button>
                    ) : (
                      <>
                        <button className="text-xs text-maroon hover:underline"
                                onClick={() => startEdit(c)}>Edit</button>
                        <button className="text-xs text-red-600 hover:underline"
                                onClick={() => setConfirmId(c.event_collaborator_id)}>Remove</button>
                      </>
                    )
                  )}
                </div>
              </div>

              {/* ITEM 6 - edit type and permissions in place. */}
              {editingId === c.event_collaborator_id && (
                <div className="mt-3 pt-3 border-t">
                  <label className="eu-label">Collaborator type</label>
                  <select className="eu-input mb-2" value={editDraft.collaborator_type_id}
                          onChange={(e) => setEditDraft({ ...editDraft, collaborator_type_id: e.target.value })}>
                    <option value="">Select a type&hellip;</option>
                    {collaboratorTypes.map((ct) => (
                      <option key={ct.collaborator_type_id} value={ct.collaborator_type_id}>{ct.type_name}</option>
                    ))}
                  </select>
                  {[['can_edit_event', 'Can edit event details'],
                    ['can_manage_attendance', 'Can manage attendance'],
                    ['can_manage_survey', 'Can manage survey']].map(([k, lbl]) => (
                    <label key={k} className="flex items-center gap-2 text-sm mb-1">
                      <input type="checkbox" checked={!!editDraft[k]}
                             onChange={(e) => setEditDraft({ ...editDraft, [k]: e.target.checked })}/>
                      {lbl}
                    </label>
                  ))}
                  <div className="flex justify-end gap-2 mt-2">
                    <button className="eu-btn-ghost text-xs" onClick={() => setEdit(null)}>Cancel</button>
                    <button className="eu-btn-primary text-xs"
                            disabled={!editDraft.collaborator_type_id}
                            onClick={saveEdit}>Save changes</button>
                  </div>
                </div>
              )}

              {confirmPurge === c.event_collaborator_id && (
                <div className="mt-3 rounded-lg bg-red-50 border border-red-200 p-3">
                  <p className="text-xs text-red-900 mb-2">
                    <b>Delete this collaborator record?</b> Their access already ended when
                    they were {c.invitation_status.toLowerCase()}. The event and its history
                    are not affected.
                  </p>
                  <div className="flex gap-2">
                    <button className="eu-btn-ghost text-xs" onClick={() => setConfirmPurge(null)}>Cancel</button>
                    <button className="eu-btn text-xs bg-red-600 text-white hover:bg-red-700"
                            onClick={async () => {
                              try {
                                await events.purgeCollaborator(eventId, c.event_collaborator_id)
                                setConfirmPurge(null); refresh()
                              } catch (e) { setError(errorMessage(e)); setConfirmPurge(null) }
                            }}>Delete record</button>
                  </div>
                </div>
              )}

              {confirmId === c.event_collaborator_id && (
                <div className="mt-3 rounded-lg bg-red-50 border border-red-200 p-3">
                  <p className="text-xs text-red-900 mb-2">
                    <b>Remove {c.user?.full_name} from this event?</b> They lose the
                    permissions you granted. The event and its records are not affected.
                  </p>
                  <div className="flex gap-2">
                    <button className="eu-btn-ghost text-xs" onClick={() => setConfirmId(null)}>Cancel</button>
                    <button className="eu-btn text-xs bg-red-600 text-white hover:bg-red-700"
                            onClick={() => remove(c.event_collaborator_id)}>Remove</button>
                  </div>
                </div>
              )}
            </div>
          ))}
        </div>
      )}

      {!readOnly && (
        <div className="bg-white border rounded-lg p-3">
          {!picked ? (
            <>
              <label className="eu-label">Find a user</label>
              <div className="flex gap-2">
                <input className="eu-input" value={search} placeholder="Type a name…"
                       onChange={(e) => setSearch(e.target.value)}
                       onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); runSearch() } }}/>
                <button type="button" className="eu-btn-ghost text-xs" onClick={runSearch}>Search</button>
              </div>

              {results.length > 0 && (
                <div className="mt-2 border rounded-lg divide-y max-h-48 overflow-y-auto">
                  {results.map((u) => (
                    <button key={u.user_id} type="button"
                            className="w-full text-left px-3 py-2 hover:bg-gray-50"
                            onClick={() => { setPicked(u); setResults([]) }}>
                      <div className="text-sm">{u.full_name}</div>
                      <div className="text-[11px] text-gray-500">{u.department || '—'}</div>
                    </button>
                  ))}
                </div>
              )}
              {search.trim().length >= 2 && results.length === 0 && (
                <p className="text-[11px] text-gray-400 mt-2">No matches yet — press Search.</p>
              )}
            </>
          ) : (
            <>
              <div className="flex items-center justify-between mb-3">
                <div>
                  <div className="text-sm font-medium">{picked.full_name}</div>
                  <div className="text-[11px] text-gray-500">{picked.department || '—'}</div>
                </div>
                <button type="button" className="text-xs text-gray-500 hover:text-maroon"
                        onClick={() => setPicked(null)}>Change</button>
              </div>

              <label className="eu-label">Collaborator type</label>
              <select className="eu-input mb-3" value={form.collaborator_type_id}
                      onChange={(e) => setForm({ ...form, collaborator_type_id: e.target.value })}>
                <option value="">Select a type…</option>
                {collaboratorTypes.map((ct) => (
                  <option key={ct.collaborator_type_id} value={ct.collaborator_type_id}>
                    {ct.type_name}
                  </option>
                ))}
              </select>

              <label className="eu-label">Permissions</label>
              <label className="flex items-center gap-2 text-sm mb-1">
                <input type="checkbox" checked={form.can_edit_event}
                       onChange={(e) => setForm({ ...form, can_edit_event: e.target.checked })}/>
                Can edit event details
              </label>
              <label className="flex items-center gap-2 text-sm mb-1">
                <input type="checkbox" checked={form.can_manage_attendance}
                       onChange={(e) => setForm({ ...form, can_manage_attendance: e.target.checked })}/>
                Can manage attendance
              </label>
              <label className="flex items-center gap-2 text-sm mb-3">
                <input type="checkbox" checked={form.can_manage_survey}
                       onChange={(e) => setForm({ ...form, can_manage_survey: e.target.checked })}/>
                Can manage survey
              </label>
              <p className="text-[11px] text-gray-500 mb-3">
                Only the main organizer can publish the event, regardless of these settings.
              </p>

              <button type="button" className="eu-btn-primary text-xs w-full"
                      disabled={!form.collaborator_type_id} onClick={add}>
                Send collaboration request
              </button>
            </>
          )}
        </div>
      )}
    </div>
  )
}
