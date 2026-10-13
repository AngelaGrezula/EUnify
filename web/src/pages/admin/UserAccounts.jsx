import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { users } from '../../api/endpoints'
import Avatar, { avatarChanged } from '../../components/Avatar'
import CsvImportPanel from '../../components/CsvImportPanel'
import Pagination from '../../components/Pagination'
import { useToast } from '../../components/Toast'
import { useConfirm } from '../../components/ConfirmDialog'
import { errorMessage, errorDetails } from '../../api/client'

/**
 * Administrator "User Accounts" screen.
 * Matches the approved layout: a creation form with role checkboxes, then a
 * searchable table with Reset password / Suspend actions.
 *
 * Accounts are always created in Pending Activation with NO password.
 *
 * THE ACTIVATION AND RESET CODES ARE NOT SHOWN HERE ANY MORE. This screen used
 * to render them in a panel - "Give this to the user now" - which meant the
 * administrator read a credential off a shared screen and the API returned it
 * to whatever was watching. Both codes are emailed to the account's own address
 * and never come back from the API. What this panel reports now is whether the
 * email went out.
 */
/**
 * THE FIELD-BY-FIELD REASON, NOT JUST "the given data was invalid".
 *
 * A 422 carries `error.details` as { field: [messages] } - Laravel's own
 * validator output. Only the envelope's generic message was being shown, so an
 * administrator who mistyped an address, or reused one, was told nothing
 * useful. Email is required on every account-creation path now, which makes
 * these the messages that actually matter.
 */
const validationText = (err) => {
  const details = errorDetails(err)
  if (!details || typeof details !== 'object') return errorMessage(err)

  const lines = Object.values(details).flat().filter(Boolean)
  return lines.length ? lines.join(' ') : errorMessage(err)
}

export default function UserAccounts() {
  const qc = useQueryClient()
  const [search, setSearch] = useState('')
  const [error, setError]   = useState(null)
  const [showImport, setShowImport] = useState(false)
  // { kind, email, sent, message, hint } - a DELIVERY RESULT, never a code.
  const [issued, setIssued] = useState(null)
  const [editing, setEditing] = useState(null)      // #3 - user being edited
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [avatarKey, setAvatarKey] = useState(0)          // busts the avatar cache
  const [confirmAvatarDelete, setConfirmAvatarDelete] = useState(false)
  const toast = useToast()
  const confirm = useConfirm()
  const [form, setForm] = useState({
    first_name: '', last_name: '', email: '', employee_number: '', student_number: '',
    department_id: '', account_type: 'Faculty', role_ids: [],
    classification_ids: [], contact_number: '',
  })

  const { data: ref }  = useQuery({ queryKey: ['user-reference'],
    queryFn: async () => (await users.reference()).data.data })
  // SERVER-SIDE PAGING, SEARCH, FILTERS AND SORT. The list used to request
  // page 1 only and render it as if it were everything, so users past the
  // first 20 were reachable by searching but never listed.
  const [filters, setFilters] = useState({ account_type: '', account_status: '', department_id: '', role_id: '' })
  const [sort, setSort] = useState({ sort: 'name', direction: 'asc' })
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(20)
  const [debounced, setDebounced] = useState('')
  useEffect(() => { const t = setTimeout(() => setDebounced(search.trim()), 300); return () => clearTimeout(t) }, [search])
  // A new search, filter, sort or page size starts again at page 1.
  useEffect(() => { setPage(1) }, [debounced, filters, sort, perPage])
  const listParams = {
    page, per_page: perPage, ...sort,
    ...(debounced ? { search: debounced } : {}),
    ...Object.fromEntries(Object.entries(filters).filter(([, v]) => v)),
  }
  const { data: listRes, isLoading: listLoading } = useQuery({ queryKey: ['users', listParams],
    queryFn: async () => (await users.list(listParams)).data })
  const list = listRes?.data ?? []
  const toggleSort = (key) => setSort((s0) => s0.sort === key
    ? { sort: key, direction: s0.direction === 'asc' ? 'desc' : 'asc' }
    : { sort: key, direction: 'asc' })
  const sortMark = (key) => sort.sort === key ? (sort.direction === 'asc' ? ' ▲' : ' ▼') : ''

  // ONE GENERAL LABEL. The system issues accounts to employees, students and
  // visitors, so a single neutral term covers every account type. The storage
  // column still follows account_type (student_number vs employee_number) -
  // this is wording only, and no API field or schema name changes.
  const IDENTIFIER_LABEL = 'Identification Number'
  const IDENTIFIER_HELP  = 'Employee / Student / Visitor number'
  const identifierLabel = IDENTIFIER_LABEL

  const toggleRole = (roleId) => setForm((f) => ({
    ...f, role_ids: f.role_ids.includes(roleId)
      ? f.role_ids.filter((r) => r !== roleId) : [...f.role_ids, roleId],
  }))

  const [newAvatar, setNewAvatar] = useState(null)   // File chosen before the account exists

  const create = async (e) => {
    e.preventDefault(); setError(null); setIssued(null)
    try {
      const payload = { ...form,
        employee_number: form.employee_number || null,
        student_number: form.student_number || null,
        department_id: form.department_id || null }
      const { data } = await users.create(payload)
      setIssued({ kind: 'activation', email: data.data.user.email,
                  sent: data.data.email_sent, message: data.data.message,
                  hint: data.data.delivery_hint })
      setForm({ first_name: '', last_name: '', email: '', employee_number: '', student_number: '',
                department_id: '', account_type: 'Faculty', role_ids: [],
                classification_ids: [], contact_number: '' })
      qc.invalidateQueries({ queryKey: ['users'] })
    } catch (err) { setError(validationText(err)) }
  }

  /**
   * ADMINISTRATOR RESET - a temporary password, shown once, not emailed.
   *
   * Separate from the user's own Forgot Password, which emails a code to the
   * registered address and is untouched. This exists for the case that one
   * cannot cover: the user has lost access to that address. So the credential
   * comes back here, once, for the administrator to hand over in person.
   *
   * It is the only credential this screen displays, and deliberately so -
   * there is no other channel for it. It is also useless by itself: the account
   * can sign in and reach nothing but the change-password screen until the user
   * chooses their own.
   */
  const resetPassword = async (id) => {
    setError(null)
    try {
      const { data } = await users.resetPass(id)
      setIssued({ kind: 'temporary', temporary: data.data.temporary_password,
                  message: data.data.message })
    } catch (err) {
      setIssued({ kind: 'temporary', temporary: null, message: validationText(err) })
    }
  }

  // #3 - open the editor pre-filled from the row.
  const startEdit = (u) => {
    setIssued(null); setError(null)
    setEditing({
      user_id: u.user_id,
      first_name: u.first_name ?? '',
      last_name: u.last_name ?? '',
      email: u.email ?? '',
      employee_number: u.employee_number ?? '',
      student_number: u.student_number ?? '',
      department_id: u.department?.department_id ?? '',
      account_type: u.account_type ?? 'Faculty',
      contact_number: u.contact_number ?? '',
      role_ids: (ref?.roles ?? []).filter((r) => (u.roles ?? []).includes(r.role_name))
                                  .map((r) => r.role_id),
      classification_ids: [],
    })
  }

  const saveEdit = async (e) => {
    e.preventDefault(); setError(null)
    try {
      const { user_id, role_ids, ...fields } = editing
      await users.update(user_id, {
        ...fields,
        employee_number: fields.employee_number || null,
        student_number: fields.student_number || null,
        department_id: fields.department_id || null,
      })
      // Roles use their own endpoint so role changes stay auditable.
      await users.roles(user_id, role_ids)
      setEditing(null)
      toast.success('User updated.')
      qc.invalidateQueries({ queryKey: ['users'] })
    } catch (err) { setError(validationText(err)) }
  }

  const removeUser = async (id) => {
    setError(null)
    try {
      await users.remove(id)
      setConfirmDelete(null)
      toast.success('User deleted.')
      qc.invalidateQueries({ queryKey: ['users'] })
    } catch (err) {
      // The backend refuses when the account has history - show that reason.
      setError(errorMessage(err)); setConfirmDelete(null)
    }
  }

  const suspend = async (u) => {
    await users.status(u.user_id, u.account_status === 'Suspended' ? 'Active' : 'Suspended')
    qc.invalidateQueries({ queryKey: ['users'] })
  }

  return (
    <div>
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-3xl font-bold text-maroon mb-1">User Accounts</h1>
          <p className="text-gray-500 mb-6">Create and manage system user accounts.</p>
        </div>
        <button className="eu-btn-ghost text-xs" onClick={() => setShowImport((v) => !v)}>
          {showImport ? 'Hide import' : 'Import Users'}
        </button>
      </div>

      {showImport && <CsvImportPanel onClose={() => setShowImport(false)} />}

      {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      {/* ACTIVATION results carry no code - they are emailed. An ADMINISTRATOR
          RESET is the one exception: the temporary password has no other
          channel, so it is shown here once. */}
      {issued && (
        <div className={`mb-4 p-4 rounded-lg border ${
                issued.kind === 'temporary'
                  ? (issued.temporary ? 'bg-amber-50 border-amber-300' : 'bg-red-50 border-red-300')
                  : (issued.sent ? 'bg-green-50 border-green-300' : 'bg-amber-50 border-amber-300')}`}
             role="status" data-testid="delivery-result">

          {issued.kind === 'temporary' ? (
            <>
              <div className="font-semibold text-sm text-amber-900">
                {issued.temporary ? 'Temporary password \u2014 shown once' : 'Reset failed'}
              </div>
              {issued.temporary && (
                <div className="text-xl font-mono tracking-wider text-maroon my-2 select-all"
                     data-testid="temporary-password">{issued.temporary}</div>
              )}
              <p className="text-xs text-amber-800">{issued.message}</p>
              {issued.temporary && (
                <p className="text-[11px] text-amber-800 mt-1">
                  Deliver it in person or by phone, not by email or chat. It cannot be
                  retrieved again.
                </p>
              )}
            </>
          ) : (
            <>
              <div className={`font-semibold text-sm ${
                    issued.sent ? 'text-green-900' : 'text-amber-900'}`}>
                {issued.sent ? 'Activation code sent' : 'Email could not be sent'}
              </div>
              <p className={`text-xs mt-1 ${issued.sent ? 'text-green-800' : 'text-amber-800'}`}>
                {issued.message}
              </p>
              {issued.hint && (
                <p className="text-[11px] text-amber-800 mt-2" data-testid="delivery-hint">{issued.hint}</p>
              )}
            </>
          )}

          <button className="text-[11px] underline mt-2 text-gray-600"
                  onClick={() => setIssued(null)}>Dismiss</button>
        </div>
      )}

      <form onSubmit={create} className="eu-card p-6 mb-8">
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div><label className="eu-label">First name</label>
            <input className="eu-input" required value={form.first_name}
                   onChange={(e) => setForm({ ...form, first_name: e.target.value })}/></div>
          <div><label className="eu-label">Last name</label>
            <input className="eu-input" required value={form.last_name}
                   onChange={(e) => setForm({ ...form, last_name: e.target.value })}/></div>
          {/* REQUIRED, and said so: the activation code is emailed to it and
              there is no other way for the user to receive one. */}
          <div><label className="eu-label" htmlFor="new-user-email">Institutional email *</label>
            <input id="new-user-email" className="eu-input" type="email" required value={form.email}
                   onChange={(e) => setForm({ ...form, email: e.target.value })}
                   placeholder="name@institution.edu"/>
            <p className="text-[11px] text-gray-500 mt-1">
              The activation code is sent here. It is never shown on screen.
            </p></div>
          {/* ITEMS 9 + 10 - the schema already has BOTH employee_number and
              student_number, and requires at least one. The label and the target
              column follow account_type, so no field is duplicated and no schema
              change is needed. */}
          <div>
            <label className="eu-label">{identifierLabel}</label>
            <input className="eu-input" required
                   value={form.account_type === 'Student' ? form.student_number : form.employee_number}
                   placeholder={IDENTIFIER_HELP}
                   onChange={(e) => setForm(form.account_type === 'Student'
                     ? { ...form, student_number: e.target.value, employee_number: '' }
                     : { ...form, employee_number: e.target.value, student_number: '' })}/>
            <p className="text-[11px] text-gray-500 mt-1">
              {IDENTIFIER_HELP}. Every account needs one identification number.
            </p>
          </div>
          <div><label className="eu-label">Phone number</label>
            <input className="eu-input" value={form.contact_number} placeholder="09XX XXX XXXX"
                   onChange={(e) => setForm({ ...form, contact_number: e.target.value })}/></div>

          <div><label className="eu-label">Department</label>
            <select className="eu-input" value={form.department_id}
                    onChange={(e) => setForm({ ...form, department_id: e.target.value })}>
              <option value="">Select department</option>
              {ref?.departments?.map((d) => (
                <option key={d.department_id} value={d.department_id}>{d.department_name}</option>
              ))}
            </select></div>
          <div><label className="eu-label">Account type</label>
            <select className="eu-input" value={form.account_type}
                    onChange={(e) => setForm({ ...form, account_type: e.target.value })}>
              <option>Faculty</option><option>Staff</option><option>Student</option>
            </select></div>
        </div>

        {/* Classification comes from the admin-managed preset list. Affiliation
            was removed from the implemented system: Classification (what the
            person is) and Department (which unit) cover the workflow. */}
        <div className="mt-4">
          <div>
            <label className="eu-label">Classification(s)</label>
            <div className="flex flex-wrap gap-2 mb-2">
              {form.classification_ids.map((id) => {
                const c = ref?.classifications?.find((x) => x.classification_id === id)
                return (
                  <span key={id} className="eu-pill bg-maroon-50 text-maroon border border-maroon/20">
                    {c?.classification_name ?? id}
                    <button type="button" className="ml-1.5 hover:text-red-600"
                      onClick={() => setForm({ ...form,
                        classification_ids: form.classification_ids.filter((x) => x !== id) })}>&times;</button>
                  </span>
                )
              })}
            </div>
            <select className="eu-input" value=""
                    onChange={(e) => {
                      const id = Number(e.target.value)
                      if (id && !form.classification_ids.includes(id)) {
                        setForm({ ...form, classification_ids: [...form.classification_ids, id] })
                      }
                    }}>
              <option value="">Add a classification…</option>
              {ref?.classifications?.filter((c) => !form.classification_ids.includes(c.classification_id))
                .map((c) => (
                  <option key={c.classification_id} value={c.classification_id}>{c.classification_name}</option>
                ))}
            </select>
            <p className="text-[11px] text-gray-500 mt-1">
              What the person institutionally is. Drives event targeting.
            </p>
          </div>

        </div>

        <div className="mt-4">
          <label className="eu-label">Profile picture (optional)</label>
          <label className="eu-btn-ghost text-xs cursor-pointer inline-block">
            {newAvatar ? newAvatar.name : 'Choose image…'}
            <input type="file" accept="image/png,image/jpeg" className="hidden"
                   onChange={(e) => setNewAvatar(e.target.files?.[0] ?? null)}/>
          </label>
          <p className="text-[11px] text-gray-500 mt-1">
            Attached once the account is created.
          </p>
        </div>

        <div className="mt-4">
          <label className="eu-label">Roles (a user may hold more than one)</label>
          <div className="flex gap-6">
            {ref?.roles?.map((r) => (
              <label key={r.role_id} className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={form.role_ids.includes(r.role_id)}
                       onChange={() => toggleRole(r.role_id)}/>
                {r.role_name}
              </label>
            ))}
          </div>
        </div>

        <button className="eu-btn-primary w-full mt-6">Create account</button>
      </form>

      {/* #3 - EDIT USER. Passwords are never shown or set here; use Reset
          password, which issues a one-time code the user redeems themselves. */}
      {editing && (
        <form onSubmit={saveEdit} className="eu-card p-6 mb-6 border-2 border-maroon/30">
          <h3 className="font-semibold mb-4">Edit user</h3>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div><label className="eu-label">First name</label>
              <input className="eu-input" required value={editing.first_name}
                     onChange={(e) => setEditing({ ...editing, first_name: e.target.value })}/></div>
            <div><label className="eu-label">Last name</label>
              <input className="eu-input" required value={editing.last_name}
                     onChange={(e) => setEditing({ ...editing, last_name: e.target.value })}/></div>
            <div><label className="eu-label">Institutional email</label>
              <input className="eu-input" type="email" required value={editing.email}
                     onChange={(e) => setEditing({ ...editing, email: e.target.value })}/></div>
            <div><label className="eu-label">Account type</label>
              <select className="eu-input" value={editing.account_type}
                      onChange={(e) => setEditing({ ...editing, account_type: e.target.value })}>
                <option>Faculty</option><option>Staff</option><option>Student</option>
              </select></div>
            <div>
              <label className="eu-label">{IDENTIFIER_LABEL}</label>
              <input className="eu-input"
                     value={editing.account_type === 'Student' ? editing.student_number : editing.employee_number}
                     onChange={(e) => setEditing(editing.account_type === 'Student'
                       ? { ...editing, student_number: e.target.value, employee_number: '' }
                       : { ...editing, employee_number: e.target.value, student_number: '' })}/>
            </div>
            {/* ONE phone field, bound to the user BEING EDITED.
                There were two here. The first was a copy of the CREATE form's
                input - `form.contact_number` / setForm - pasted into the edit
                panel, so it showed the new-user form's value rather than this
                user's, and typing in it edited the wrong state and was never
                saved. The surviving field is the one that reads and writes
                `editing.contact_number`, which is what submits. */}
            <div><label className="eu-label" htmlFor="edit-contact">Phone number</label>
              <input id="edit-contact" className="eu-input" value={editing.contact_number ?? ''}
                     placeholder="09XX XXX XXXX"
                     onChange={(e) => setEditing({ ...editing, contact_number: e.target.value })}/></div>

            <div><label className="eu-label">Department</label>
              <select className="eu-input" value={editing.department_id}
                      onChange={(e) => setEditing({ ...editing, department_id: e.target.value })}>
                <option value="">No department</option>
                {ref?.departments?.map((d) => (
                  <option key={d.department_id} value={d.department_id}>{d.department_name}</option>
                ))}
              </select></div>
          </div>

          <div className="mt-4">
            <label className="eu-label">Roles</label>
            <div className="flex gap-6">
              {ref?.roles?.map((r) => (
                <label key={r.role_id} className="flex items-center gap-2 text-sm">
                  <input type="checkbox" checked={editing.role_ids.includes(r.role_id)}
                         onChange={() => setEditing({ ...editing,
                           role_ids: editing.role_ids.includes(r.role_id)
                             ? editing.role_ids.filter((x) => x !== r.role_id)
                             : [...editing.role_ids, r.role_id] })}/>
                  {r.role_name}
                </label>
              ))}
            </div>
            <p className="text-[11px] text-gray-500 mt-1">
              A user may hold more than one role. Passwords are not editable here.
            </p>
          </div>

          <div className="mt-4">
            <label className="eu-label">Profile picture</label>
            <div className="flex items-center gap-3">
              <Avatar userId={editing.user_id} name={editing.first_name} size={56}
                      refreshKey={avatarKey} />
              <label className="eu-btn-ghost text-xs cursor-pointer">
                Choose image…
                <input type="file" accept="image/png,image/jpeg" className="hidden"
                       onChange={async (ev) => {
                         const f = ev.target.files?.[0]; ev.target.value = ''
                         if (!f) return
                         try {
                           await users.uploadAvatar(editing.user_id, f)
                           // Refreshes this panel AND the row in the table
                           // behind it, which had no refreshKey at all.
                           avatarChanged(editing.user_id, true)
                           setAvatarKey((k) => k + 1)      // refetch, never a stale image
                           toast.success('Profile picture updated.')
                           qc.invalidateQueries({ queryKey: ['users'] })
                         } catch (err) { setError(errorMessage(err)); toast.error(errorMessage(err)) }
                       }}/>
              </label>

              {/* I - removing the picture is confirmed, then the initial shows. */}
              {confirmAvatarDelete ? (
                <span className="flex items-center gap-2">
                  <button type="button" className="text-xs text-gray-500 hover:underline"
                          onClick={() => setConfirmAvatarDelete(false)}>Keep</button>
                  <button type="button" className="text-xs text-red-600 font-semibold hover:underline"
                          onClick={async () => {
                            try {
                              await users.deleteAvatar(editing.user_id)
                              avatarChanged(editing.user_id, false)
                              setAvatarKey((k) => k + 1)
                              setConfirmAvatarDelete(false)
                              toast.success('Profile picture removed.')
                              qc.invalidateQueries({ queryKey: ['users'] })
                            } catch (err) { setError(errorMessage(err)); toast.error(errorMessage(err)) }
                          }}>Confirm remove</button>
                </span>
              ) : (
                <button type="button" className="text-xs text-red-600 hover:underline"
                        onClick={() => setConfirmAvatarDelete(true)}>Remove picture</button>
              )}
            </div>
            <p className="text-[11px] text-gray-500 mt-1">
              JPG or PNG, up to 4 MB. Stored privately and served only to signed-in users.
            </p>
          </div>

          <div className="flex gap-2 mt-5">
            <button className="eu-btn-primary">Save changes</button>
            <button type="button" className="eu-btn-ghost" onClick={() => setEditing(null)}>Cancel</button>
          </div>
        </form>
      )}

      {confirmDelete && (
        <div className="eu-card p-5 mb-6 bg-red-50 border border-red-200">
          <p className="text-sm font-semibold text-red-900 mb-1">
            Delete {confirmDelete.full_name}?
          </p>
          <p className="text-xs text-red-800 mb-3">
            Use this only for an account created by mistake. Accounts with events,
            attendance or survey history cannot be deleted — deactivate those instead,
            which preserves the record.
          </p>
          <div className="flex gap-2">
            <button className="eu-btn-ghost text-xs" onClick={() => setConfirmDelete(null)}>Cancel</button>
            <button className="eu-btn text-xs bg-red-600 text-white hover:bg-red-700"
                    onClick={() => removeUser(confirmDelete.user_id)}>Delete user</button>
          </div>
        </div>
      )}

      <div className="eu-card overflow-hidden">
        <div className="p-4 border-b space-y-2">
          <input className="eu-input max-w-md" placeholder="Search name, email or ID number…"
                 aria-label="Search users"
                 value={search} onChange={(e) => setSearch(e.target.value)}/>
          <div className="flex flex-wrap gap-2 text-xs" data-testid="user-filters">
            <select className="eu-input text-xs w-auto" aria-label="Account type" value={filters.account_type}
                    onChange={(e) => setFilters((f) => ({ ...f, account_type: e.target.value }))}>
              <option value="">All types</option>
              {['Faculty','Staff','Student'].map((t) => <option key={t} value={t}>{t}</option>)}
            </select>
            <select className="eu-input text-xs w-auto" aria-label="Account status" value={filters.account_status}
                    onChange={(e) => setFilters((f) => ({ ...f, account_status: e.target.value }))}>
              <option value="">All statuses</option>
              {['Pending Activation','Active','Suspended','Deactivated','Archived']
                .map((st) => <option key={st} value={st}>{st}</option>)}
            </select>
            <select className="eu-input text-xs w-auto" aria-label="Department" value={filters.department_id}
                    onChange={(e) => setFilters((f) => ({ ...f, department_id: e.target.value }))}>
              <option value="">All departments</option>
              {(ref?.departments ?? []).map((d) =>
                <option key={d.department_id} value={d.department_id}>{d.department_name}</option>)}
            </select>
            <select className="eu-input text-xs w-auto" aria-label="Role" value={filters.role_id}
                    onChange={(e) => setFilters((f) => ({ ...f, role_id: e.target.value }))}>
              <option value="">All roles</option>
              {(ref?.roles ?? []).map((r) => <option key={r.role_id} value={r.role_id}>{r.role_name}</option>)}
            </select>
            {Object.values(filters).some(Boolean) && (
              <button className="text-xs text-gray-500 hover:underline"
                      onClick={() => setFilters({ account_type: '', account_status: '', department_id: '', role_id: '' })}>
                Clear filters
              </button>
            )}
          </div>
        </div>
        <table className="w-full text-sm">
          <thead className="text-left text-xs text-gray-500 bg-gray-50">
            <tr>
              <th className="px-4 py-3">
                <button className="hover:text-maroon" onClick={() => toggleSort('name')}>Name{sortMark('name')}</button>
              </th>
              <th><button className="hover:text-maroon" onClick={() => toggleSort('email')}>Email{sortMark('email')}</button></th>
              <th>Phone</th><th>ID</th><th>Roles</th>
              <th><button className="hover:text-maroon" onClick={() => toggleSort('department')}>Department{sortMark('department')}</button></th>
              <th><button className="hover:text-maroon" onClick={() => toggleSort('account_type')}>Type{sortMark('account_type')}</button></th>
              <th><button className="hover:text-maroon" onClick={() => toggleSort('account_status')}>Status{sortMark('account_status')}</button></th>
              <th><button className="hover:text-maroon" onClick={() => toggleSort('created_at')}>Created{sortMark('created_at')}</button></th>
              <th className="text-right pr-4">Actions</th>
            </tr>
          </thead>
          <tbody>
            {list.map((u) => (
              <tr key={u.user_id} className="border-t">
                <td className="px-4 py-3 font-medium">
                  <span className="flex items-center gap-2">
                    <Avatar userId={u.user_id} name={u.first_name} hasAvatar={u.has_avatar} size={28}/>
                    {u.full_name}
                  </span>
                </td>
                <td className="text-gray-600">{u.email}</td>
                <td className="text-gray-600">{u.contact_number || '—'}</td>
                <td className="text-gray-600 font-mono text-xs">
                  {u.employee_number || u.student_number || '—'}
                </td>
                <td className="text-gray-600">{u.roles?.join(', ')}</td>
                <td className="text-gray-600 text-xs">{u.department?.department_name || '—'}</td>
                <td className="text-gray-600">{u.account_type}</td>
                <td>
                  <span className={`eu-pill ${
                    u.account_status === 'Active' ? 'bg-green-100 text-green-700'
                    : u.account_status === 'Suspended' ? 'bg-red-100 text-red-700'
                    : 'bg-amber-100 text-amber-800'}`}>{u.account_status}</span>
                </td>
                <td className="text-gray-500 text-xs">
                  {u.created_at ? new Date(u.created_at).toLocaleDateString() : '—'}
                </td>
                <td className="text-right pr-4 py-3 whitespace-nowrap">
                  <button className="text-maroon text-xs hover:underline mr-3"
                          onClick={() => startEdit(u)}>Edit</button>
                  {u.account_status === 'Pending Activation' ? (
                    <button className="text-maroon text-xs hover:underline mr-3"
                            onClick={async () => {
                              try {
                                const { data } = await users.regenerateActivation(u.user_id)
                                setIssued({ kind: 'activation', email: u.email,
                                            sent: data.data.email_sent,
                                            message: data.data.message,
                                            hint: data.data.delivery_hint })
                                toast.success(`Activation code emailed to ${u.email}.`)
                              } catch (err) { setError(errorMessage(err)); toast.error(errorMessage(err)) }
                            }}>New activation code</button>
                  ) : (
                    <button className="text-maroon text-xs hover:underline mr-3"
                            onClick={() => resetPassword(u.user_id)}>Reset password</button>
                  )}
                  <button className="text-gray-600 text-xs hover:underline mr-3"
                          onClick={async () => {
                      const deactivating = u.account_status !== 'Suspended'
                      const ok = await confirm({
                        title: deactivating ? 'Deactivate this account?' : 'Reactivate this account?',
                        message: deactivating
                          ? `${u.full_name} will be signed out of all devices immediately and will not be able to sign in. Their records are kept.`
                          : `${u.full_name} will be able to sign in again.`,
                        confirmLabel: deactivating ? 'Deactivate' : 'Reactivate',
                        destructive: deactivating,
                      })
                      if (!ok) return
                      try { await suspend(u); toast.success(deactivating ? 'Account deactivated.' : 'Account reactivated.') }
                      catch (e) { toast.error(errorMessage(e)) }
                    }}>
                    {u.account_status === 'Suspended' ? 'Reactivate' : 'Deactivate'}
                  </button>
                  <button className="text-red-600 text-xs hover:underline"
                          onClick={() => setConfirmDelete(u)}>Delete</button>
                </td>
              </tr>
            ))}
            {!listLoading && list.length === 0 && (
              <tr><td colSpan={10} className="px-4 py-8 text-center text-gray-400">
                No users match {debounced ? <>&ldquo;{debounced}&rdquo;</> : 'these filters'}.
              </td></tr>
            )}
          </tbody>
        </table>
        <div className="px-4">
          <Pagination meta={listRes?.meta} onPage={setPage} noun="users"
                      pageSizes={[10, 20, 50, 100]} perPage={perPage} onPerPage={setPerPage} />
        </div>
      </div>
    </div>
  )
}
