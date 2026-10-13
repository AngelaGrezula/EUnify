import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { presets } from '../../api/endpoints'
import { errorMessage } from '../../api/client'

/**
 * Administrator-managed institution presets.
 *
 * These are the existing lookup tables the approved design already treats as
 * admin-managed. Before this screen existed they could only be changed by
 * editing MySQL directly. Same tables, same Administrator role — no new
 * permission concept and no generic "preset builder".
 *
 * Deleting a preset that is referenced by real records deactivates it instead,
 * because the foreign keys are ON DELETE RESTRICT and historical events must
 * keep their category, venue and collaborator type.
 */
const TABS = [
  { key: 'event-categories',   label: 'Event Categories', singular: 'Event Category',   labelField: 'category_name',
    extras: [{ name: 'description', label: 'Description', type: 'text' }] },
  { key: 'venues',             label: 'Venues', singular: 'Venue',             labelField: 'venue_name',
    extras: [
      { name: 'building', label: 'Building', type: 'text' },
      { name: 'capacity', label: 'Capacity', type: 'number' },
      { name: 'latitude', label: 'Latitude', type: 'number', step: 'any' },
      { name: 'longitude', label: 'Longitude', type: 'number', step: 'any' },
      { name: 'geofence_radius_meters', label: 'Geofence radius (m)', type: 'number' },
    ] },
  { key: 'collaborator-types', label: 'Collaborator Types', singular: 'Collaborator Type',  labelField: 'type_name',
    extras: [{ name: 'description', label: 'Description', type: 'text' }] },
  { key: 'departments',        label: 'Departments', singular: 'Department',         labelField: 'department_name',
    extras: [{ name: 'department_code', label: 'Code', type: 'text' }] },
  { key: 'classifications',    label: 'Classifications', singular: 'Classification',     labelField: 'classification_name', extras: [] },
  // Accepted sign-up domains. Same shape as every other institutional preset,
  // so it reuses this screen rather than getting one of its own.
  { key: 'email-domains',      label: 'Email Domains', singular: 'Accepted Email Domain', labelField: 'domain',
    extras: [],
    note: 'New accounts must use one of these domains. This applies to manual account '
        + 'creation and to CSV import. Leave the list EMPTY to accept any email domain.' },
]

export default function Presets() {
  const qc = useQueryClient()
  const [tabKey, setTabKey] = useState(TABS[0].key)
  const [form, setForm]     = useState({})
  const [editingId, setEdit] = useState(null)
  const [confirmId, setConfirmId] = useState(null)
  const [error, setError]   = useState(null)
  const [notice, setNotice] = useState(null)

  const tab = TABS.find((t) => t.key === tabKey)

  const { data: rows = [] } = useQuery({
    queryKey: ['presets', tabKey],
    queryFn: async () => (await presets.list(tabKey)).data.data,
  })

  const refresh = () => qc.invalidateQueries({ queryKey: ['presets', tabKey] })
  const reset = () => { setForm({}); setEdit(null) }

  const switchTab = (key) => { setTabKey(key); reset(); setError(null); setNotice(null) }

  const submit = async (e) => {
    e.preventDefault(); setError(null); setNotice(null)
    const payload = { [tab.labelField]: form.label, ...form.extras }
    try {
      if (editingId) await presets.update(tabKey, editingId, payload)
      else           await presets.create(tabKey, payload)
      reset(); refresh()
    } catch (err) { setError(errorMessage(err)) }
  }

  const startEdit = (row) => {
    setEdit(row.id)
    setForm({ label: row.label, extras: Object.fromEntries(tab.extras.map((x) => [x.name, row[x.name] ?? ''])) })
  }

  const remove = async (row) => {
    setError(null); setNotice(null)
    try {
      const { data } = await presets.remove(tabKey, row.id)
      setNotice(data.data.message)
      setConfirmId(null)
      refresh()
    } catch (err) { setError(errorMessage(err)) }
  }

  const toggleActive = async (row) => {
    setError(null)
    try { await presets.update(tabKey, row.id, { is_active: !row.is_active }); refresh() }
    catch (err) { setError(errorMessage(err)) }
  }

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon mb-1">Institution Presets</h1>
      <p className="text-gray-500 mb-6">
        Manage the lists that appear in event creation and user management.
      </p>

      <div className="flex flex-wrap gap-1 border-b mb-6">
        {TABS.map((t) => (
          <button key={t.key} onClick={() => switchTab(t.key)}
            className={`px-4 py-3 text-sm font-semibold transition ${
              tabKey === t.key ? 'text-maroon border-b-2 border-maroon' : 'text-gray-500 hover:text-gray-700'}`}>
            {t.label}
          </button>
        ))}
      </div>

      {tab?.note && (
        <div className="mb-4 p-3 rounded-lg bg-blue-50 border border-blue-200 text-xs text-blue-900">
          {tab.note}
        </div>
      )}

      {error &&  <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}
      {notice && <div className="mb-4 p-3 rounded-lg bg-amber-50 border border-amber-300 text-amber-900 text-sm">{notice}</div>}

      <form onSubmit={submit} className="eu-card p-6 mb-8">
        <h3 className="font-semibold mb-4">
          {editingId ? `Edit ${tab.singular}` : `Add ${tab.singular}`}
        </h3>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className="eu-label">Name</label>
            <input className="eu-input" required value={form.label ?? ''}
                   onChange={(e) => setForm({ ...form, label: e.target.value })}/>
          </div>
          {tab.extras.map((x) => (
            <div key={x.name}>
              <label className="eu-label">{x.label}</label>
              <input className="eu-input" type={x.type} step={x.step}
                     value={form.extras?.[x.name] ?? ''}
                     onChange={(e) => setForm({
                       ...form, extras: { ...form.extras, [x.name]: e.target.value },
                     })}/>
            </div>
          ))}
        </div>

        {tabKey === 'venues' && (
          <p className="text-[11px] text-gray-500 mt-3">
            Latitude and longitude are optional, but a venue needs them before an
            attendance session can require a location check. Take the reading while
            standing at the venue.
          </p>
        )}

        <div className="flex gap-2 mt-5">
          <button className="eu-btn-primary">{editingId ? 'Save changes' : `Add ${tab.singular}`}</button>
          {editingId && <button type="button" className="eu-btn-ghost" onClick={reset}>Cancel</button>}
        </div>
      </form>

      <div className="eu-card overflow-hidden">
        <table className="w-full text-sm">
          <thead className="text-left text-xs text-gray-500 bg-gray-50">
            <tr>
              <th className="px-4 py-3">Name</th>
              {tab.extras.map((x) => <th key={x.name}>{x.label}</th>)}
              <th>Status</th>
              <th className="text-right pr-4">Actions</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr key={row.id} className={`border-t ${row.is_active ? '' : 'opacity-50'}`}>
                <td className="px-4 py-3 font-medium">{row.label}</td>
                {tab.extras.map((x) => (
                  <td key={x.name} className="text-gray-600">{row[x.name] ?? '—'}</td>
                ))}
                <td>
                  <span className={`eu-pill ${row.is_active ? 'bg-green-100 text-green-700' : 'bg-gray-200 text-gray-600'}`}>
                    {row.is_active ? 'Active' : 'Inactive'}
                  </span>
                </td>
                <td className="text-right pr-4 py-3 whitespace-nowrap">
                  <button className="text-maroon text-xs hover:underline mr-3"
                          onClick={() => startEdit(row)}>Edit</button>
                  <button className="text-gray-600 text-xs hover:underline mr-3"
                          onClick={() => toggleActive(row)}>
                    {row.is_active ? 'Deactivate' : 'Reactivate'}
                  </button>
                  <button className="text-red-600 text-xs hover:underline"
                          onClick={() => setConfirmId(row.id)}>Delete</button>
                </td>
              </tr>
            )).flatMap((tr, i) => {
              const row = rows[i]
              return confirmId === row.id ? [tr, (
                <tr key={`c-${row.id}`} className="border-t bg-red-50">
                  <td colSpan={3 + tab.extras.length} className="px-4 py-3">
                    <p className="text-xs text-red-900 mb-2">
                      Delete &ldquo;{row.label}&rdquo;? If it is used by existing records it will be
                      deactivated instead, so history stays intact.
                    </p>
                    <div className="flex gap-2">
                      <button className="eu-btn-ghost text-xs" onClick={() => setConfirmId(null)}>Cancel</button>
                      <button className="eu-btn text-xs bg-red-600 text-white hover:bg-red-700"
                              onClick={() => remove(row)}>Delete</button>
                    </div>
                  </td>
                </tr>
              )] : [tr]
            })}
            {rows.length === 0 && (
              <tr><td colSpan={3 + tab.extras.length} className="py-8 text-center text-gray-400">
                Nothing here yet.
              </td></tr>
            )}
          </tbody>
        </table>
      </div>

      <p className="text-[11px] text-gray-500 mt-3">
        Deleting a preset that existing records already point at will deactivate it
        instead — it disappears from the pickers while history stays intact.
      </p>
    </div>
  )
}
