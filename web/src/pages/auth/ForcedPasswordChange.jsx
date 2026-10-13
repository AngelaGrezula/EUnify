import { useState } from 'react'
import { useAuth } from '../../hooks/useAuth'
import { auth } from '../../api/endpoints'
import { errorMessage } from '../../api/client'

/**
 * SIGNED IN WITH AN ADMINISTRATOR'S TEMPORARY PASSWORD.
 *
 * Shown in place of whatever page was requested, for as long as the account
 * carries must_change_password. It is the same POST /auth/change-password the
 * profile screen uses - no second form and no second endpoint - presented on
 * its own so there is nothing else to do here.
 *
 * THE SERVER IS THE ONE ENFORCING THIS. EnsurePasswordChanged refuses every
 * other route while the flag is set, so this screen is a courtesy that saves
 * the user from bouncing off 403s, not the control itself.
 *
 * Changing the password revokes every refresh token for the account, which
 * includes this session's, so the only honest ending is to sign in again. That
 * is said plainly rather than letting the session die quietly a few minutes
 * later.
 */
export default function ForcedPasswordChange() {
  const { user, logout } = useAuth()
  const [form, setForm] = useState({ current_password: '', password: '', password_confirmation: '' })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const [done, setDone] = useState(false)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true); setError(null)
    try {
      await auth.changePassword(form)
      setDone(true)
    } catch (err) {
      setError(errorMessage(err))
    } finally { setBusy(false) }
  }

  if (done) return (
    <div className="min-h-screen flex items-center justify-center p-6 bg-gray-50">
      <div className="eu-card p-8 w-full max-w-md text-center">
        <h1 className="text-xl font-bold text-maroon mb-2">Password changed</h1>
        <p className="text-sm text-gray-600 mb-6">
          Please sign in again with the password you just chose.
        </p>
        <button className="eu-btn-primary w-full" onClick={logout}>Go to sign in</button>
      </div>
    </div>
  )

  return (
    <div className="min-h-screen flex items-center justify-center p-6 bg-gray-50">
      <form onSubmit={submit} className="eu-card p-8 w-full max-w-md" data-testid="forced-password-change">
        <h1 className="text-xl font-bold text-maroon mb-1">Choose your own password</h1>
        <p className="text-sm text-gray-600 mb-5">
          An administrator gave you a temporary password
          {user?.first_name ? `, ${user.first_name}` : ''}. Choose your own before continuing &mdash;
          nothing else is available until you do.
        </p>

        {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm" role="alert">{error}</div>}

        <label className="eu-label" htmlFor="fpc-current">Temporary password</label>
        <input id="fpc-current" className="eu-input mb-4" type="password" required
               autoComplete="current-password" value={form.current_password}
               onChange={(e) => setForm({ ...form, current_password: e.target.value })}/>

        <label className="eu-label" htmlFor="fpc-new">New password</label>
        <input id="fpc-new" className="eu-input mb-1" type="password" required
               autoComplete="new-password" value={form.password}
               onChange={(e) => setForm({ ...form, password: e.target.value })}/>
        <p className="text-[11px] text-gray-500 mb-4">
          At least 8 characters, with upper case, lower case, and a digit.
        </p>

        <label className="eu-label" htmlFor="fpc-confirm">Confirm new password</label>
        <input id="fpc-confirm" className="eu-input mb-5" type="password" required
               autoComplete="new-password" value={form.password_confirmation}
               onChange={(e) => setForm({ ...form, password_confirmation: e.target.value })}/>

        <button className="eu-btn-primary w-full" disabled={busy}>
          {busy ? 'Saving…' : 'Set my password'}
        </button>

        <button type="button" className="text-xs text-gray-500 hover:underline mt-4 w-full"
                onClick={logout}>Sign out instead</button>
      </form>
    </div>
  )
}
