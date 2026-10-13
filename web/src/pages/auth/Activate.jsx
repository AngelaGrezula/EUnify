import { useState } from 'react'
import { useNavigate, Link } from 'react-router-dom'
import { auth } from '../../api/endpoints'
import { errorMessage } from '../../api/client'

/**
 * Account activation.
 * The administrator issues a one-time code; the USER sets their own permanent
 * password here. The administrator never knows it.
 */
export default function Activate() {
  const navigate = useNavigate()
  const [form, setForm] = useState({ token: '', password: '', password_confirmation: '' })
  const [error, setError] = useState(null)
  const [done, setDone]   = useState(false)

  const submit = async (e) => {
    e.preventDefault(); setError(null)
    try { await auth.activate(form); setDone(true) }
    catch (err) { setError(errorMessage(err)) }
  }

  if (done) return (
    <div className="min-h-screen flex items-center justify-center">
      <div className="eu-card p-8 max-w-sm text-center">
        <h2 className="text-xl font-bold text-maroon mb-2">Account activated</h2>
        <p className="text-sm text-gray-600 mb-6">You can now sign in with your new password.</p>
        <button className="eu-btn-primary w-full" onClick={() => navigate('/login')}>Go to sign in</button>
      </div>
    </div>
  )

  return (
    <div className="min-h-screen flex items-center justify-center p-8">
      <form onSubmit={submit} className="eu-card p-8 w-full max-w-sm">
        <h2 className="text-2xl font-bold text-maroon mb-1">Activate your account</h2>
        <p className="text-sm text-gray-500 mb-6">Enter the one-time code from your administrator.</p>

        {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

        <label className="eu-label">Activation code</label>
        <input className="eu-input mb-4 font-mono tracking-wider" required value={form.token}
               onChange={(e) => setForm({ ...form, token: e.target.value.toUpperCase() })} />

        <label className="eu-label">New password</label>
        <input className="eu-input mb-1" type="password" required value={form.password}
               onChange={(e) => setForm({ ...form, password: e.target.value })} />
        <p className="text-[11px] text-gray-500 mb-4">
          At least 8 characters, with upper case, lower case, and a digit.
        </p>

        <label className="eu-label">Confirm password</label>
        <input className="eu-input mb-6" type="password" required value={form.password_confirmation}
               onChange={(e) => setForm({ ...form, password_confirmation: e.target.value })} />

        <button className="eu-btn-primary w-full">Activate</button>
        <Link to="/login" className="block text-center text-sm text-maroon mt-4 hover:underline">Back to sign in</Link>
      </form>
    </div>
  )
}
