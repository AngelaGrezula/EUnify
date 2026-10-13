import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { auth } from '../../api/endpoints'
import { errorMessage } from '../../api/client'

/**
 * Password recovery — the complete two-step flow.
 *
 * STEP 1  POST /auth/forgot-password  { email }
 *         Always returns the SAME message whether or not the account exists.
 *         That anti-enumeration behaviour is deliberate and is preserved here:
 *         the UI shows the generic message and never reveals whether an account
 *         was found. The code is EMAILED to the account's own address.
 *
 *         It used to arrive in this response as `dev_reset_code` whenever the
 *         backend ran with APP_ENV=local, and this screen typed it into the
 *         form below - so anyone who could submit an email address could reset
 *         that account's password. The field is gone from the API and the code
 *         is only ever in the recipient's inbox.
 *
 * STEP 2  POST /auth/reset-password   { token, password, password_confirmation }
 *         Redeems the one-time code and sets the new password. The backend marks
 *         the credential used and revokes every existing session.
 *
 * Both endpoints already existed; only this step-2 form was missing.
 */
export default function ForgotPassword() {
  const navigate = useNavigate()

  const [step, setStep]       = useState('request')   // 'request' | 'reset' | 'done'
  const [email, setEmail]     = useState('')
  const [notice, setNotice]   = useState(null)        // generic message from step 1
  const [error, setError]     = useState(null)
  const [busy, setBusy]       = useState(false)

  const [form, setForm] = useState({ token: '', password: '', password_confirmation: '' })

  const requestCode = async (e) => {
    e.preventDefault()
    setBusy(true); setError(null)
    try {
      const { data } = await auth.forgot(email)
      // The message is identical for known and unknown emails - never branch on
      // it, and never prefill the code: this screen does not know it.
      setNotice(data.data.message)
      setStep('reset')
    } catch (err) {
      setError(errorMessage(err))
    } finally { setBusy(false) }
  }

  const submitReset = async (e) => {
    e.preventDefault()
    setBusy(true); setError(null)
    try {
      await auth.reset(form)
      setStep('done')
    } catch (err) {
      setError(errorMessage(err))
    } finally { setBusy(false) }
  }

  // ---------- STEP 3: finished ----------
  if (step === 'done') return (
    <div className="min-h-screen flex items-center justify-center p-8">
      <div className="eu-card p-8 w-full max-w-sm text-center">
        <div className="w-16 h-16 rounded-full border-4 border-green-600 text-green-600 text-3xl font-bold flex items-center justify-center mx-auto mb-4">
          &#10003;
        </div>
        <h2 className="text-xl font-bold text-maroon mb-2">Password updated</h2>
        <p className="text-sm text-gray-600 mb-6">
          Your password has been changed and all other sessions were signed out.
          Please sign in with your new password.
        </p>
        <button className="eu-btn-primary w-full" onClick={() => navigate('/login')}>
          Go to sign in
        </button>
      </div>
    </div>
  )

  return (
    <div className="min-h-screen flex items-center justify-center p-8">
      <div className="eu-card p-8 w-full max-w-sm">

        {/* ---------- STEP 1: request a code ---------- */}
        {step === 'request' && (
          <form onSubmit={requestCode}>
            <h2 className="text-2xl font-bold text-maroon mb-1">Reset your password</h2>
            <p className="text-sm text-gray-500 mb-6">We will issue a one-time recovery code.</p>

            {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

            <label className="eu-label">Institutional email</label>
            <input className="eu-input mb-6" type="email" required value={email}
                   onChange={(e) => setEmail(e.target.value)} placeholder="name@institution.edu" />

            <button className="eu-btn-primary w-full" disabled={busy}>
              {busy ? 'Sending\u2026' : 'Send recovery code'}
            </button>
          </form>
        )}

        {/* ---------- STEP 2: redeem the code and set a new password ---------- */}
        {step === 'reset' && (
          <form onSubmit={submitReset}>
            <h2 className="text-2xl font-bold text-maroon mb-1">Enter your code</h2>
            <p className="text-sm text-gray-500 mb-4">
              Enter the one-time recovery code from your email and choose a new password.
              Check your spam folder if it has not arrived.
            </p>

            {/* Generic, non-enumerating confirmation carried over from step 1. */}
            {notice && (
              <div className="mb-4 p-3 rounded-lg bg-green-50 text-green-800 text-sm">{notice}</div>
            )}

            {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

            <label className="eu-label">Recovery code</label>
            <input className="eu-input mb-4 font-mono tracking-wider" required
                   value={form.token} maxLength={12}
                   onChange={(e) => setForm({ ...form, token: e.target.value.toUpperCase().trim() })} />

            <label className="eu-label">New password</label>
            <input className="eu-input mb-1" type="password" required value={form.password}
                   onChange={(e) => setForm({ ...form, password: e.target.value })} />
            <p className="text-[11px] text-gray-500 mb-4">
              At least 8 characters, with upper case, lower case, and a digit.
            </p>

            <label className="eu-label">Confirm new password</label>
            <input className="eu-input mb-6" type="password" required
                   value={form.password_confirmation}
                   onChange={(e) => setForm({ ...form, password_confirmation: e.target.value })} />

            <button className="eu-btn-primary w-full" disabled={busy}>
              {busy ? 'Updating\u2026' : 'Reset password'}
            </button>

            <button type="button"
                    className="w-full text-center text-sm text-gray-500 hover:text-maroon mt-3"
                    onClick={() => { setStep('request'); setError(null) }}>
              Request a new code
            </button>
          </form>
        )}

        <Link to="/login" className="block text-center text-sm text-maroon mt-4 hover:underline">
          Back to sign in
        </Link>
      </div>
    </div>
  )
}
