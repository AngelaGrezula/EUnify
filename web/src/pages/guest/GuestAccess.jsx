import { useState } from 'react'
import { useNavigate, Link } from 'react-router-dom'
import logoMark from '../../assets/logo.jpg'
import { guest } from '../../api/endpoints'
import { errorMessage } from '../../api/client'

const TYPES = ['External Participant', 'Guest Speaker', 'Industry Partner', 'Other']

/**
 * GUEST PARTICIPANT ACCESS.
 *
 * EMAIL → ONE-TIME CODE → SESSION.
 *
 * The email only LOCATES an identity; it is not a credential. Knowing an
 * address used to be enough to open that guest's session, which meant anyone
 * who knew where a guest worked could read their certificates. Now the server
 * issues a single-use code to the address and only mints a Sanctum token once
 * that code comes back, so access requires control of the mailbox.
 *
 * A new address takes the same route with a registration step in the middle, so
 * there is exactly one way to obtain a guest session rather than two.
 *
 * THE DEVELOPMENT PANEL below shows the code on screen. That happens only
 * because this deployment has no mail service, and only when the API says so —
 * the server returns the raw code exclusively in a local environment. In
 * production the panel never renders because the field is never sent.
 */
export default function GuestAccess() {
  const navigate = useNavigate()

  // 'email' → lookup · 'register' → new address · 'verify' → redeem the code
  const [step, setStep]   = useState('email')
  const [email, setEmail] = useState('')
  const [code, setCode]   = useState('')
  // Was the code actually emailed? The server says so; this screen never sees
  // the code itself. `dev_verification_code` used to be in that response.
  const [sent, setSent]   = useState(true)
  const [form, setForm]   = useState({
    full_name: '', contact_number: '', organization: '',
    participant_type: 'External Participant',
  })
  const [busy, setBusy]   = useState(false)
  const [error, setError] = useState(null)
  const [notice, setNotice] = useState(null)

  const set = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  /** A challenge response moves us to the code step. */
  const challenge = (data, message) => {
    setEmail(data.email ?? email)
    // verification_sent is false when the mail transport refused the message.
    // Nothing is verified either way - the code is still required - so the
    // screen says to try again rather than pretending an email arrived.
    setSent(data.verification_sent !== false)
    setNotice(data.verification_sent === false ? data.message : message)
    setCode('')
    setStep('verify')
  }

  const lookUp = async (e) => {
    e.preventDefault()
    setBusy(true); setError(null)
    try {
      const { data } = await guest.access(email)

      if (data.data.registered) {
        challenge(data.data, 'We sent a verification code to your email address.')
        return
      }

      // New address. Carry the server's normalised form forward so a
      // differently-cased retype cannot create a second identity.
      setEmail(data.data.email)
      setStep('register')
    } catch (err) { setError(errorMessage(err)) }
    finally { setBusy(false) }
  }

  const register = async (e) => {
    e.preventDefault()
    setBusy(true); setError(null)
    try {
      const { data } = await guest.register({ ...form, email })
      challenge(data.data, 'Profile created. Enter the verification code to continue.')
    } catch (err) { setError(errorMessage(err)) }
    finally { setBusy(false) }
  }

  const verify = async (e) => {
    e.preventDefault()
    setBusy(true); setError(null)
    try {
      const { data } = await guest.verify(email, code)
      // Stored apart from the university token so the two sessions are never
      // confused for one another.
      localStorage.setItem('eunify_guest_token', data.data.token)
      navigate('/guest/dashboard', { replace: true })
    } catch (err) { setError(errorMessage(err)) }
    finally { setBusy(false) }
  }

  const resend = async () => {
    setBusy(true); setError(null)
    try {
      const { data } = await guest.access(email)
      challenge(data.data, 'A new code has been issued. The previous one no longer works.')
    } catch (err) { setError(errorMessage(err)) }
    finally { setBusy(false) }
  }

  return (
    <div className="min-h-screen flex">
      <div className="hidden lg:flex flex-1 bg-maroon items-center justify-center flex-col text-white p-12">
        <div className="w-40 h-40 rounded-full bg-white flex items-center justify-center
                        shadow-lg overflow-hidden mb-6">
          <img src={logoMark} alt="" aria-hidden="true"
               className="w-full h-full object-contain p-3" />
        </div>
        <p className="text-white/80 max-w-sm text-center">
          Join university events as an external participant, guest speaker or partner.
        </p>
      </div>

      <div className="flex-1 flex items-center justify-center p-8">
        {step === 'email' && (
          <form onSubmit={lookUp} className="w-full max-w-sm">
            <h2 className="text-2xl font-bold text-maroon mb-1">Guest Participant</h2>
            <p className="text-sm text-gray-500 mb-6">
              No university account needed. No password required.
            </p>

            {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

            <label className="eu-label" htmlFor="guest-email">Email address *</label>
            <input id="guest-email" className="eu-input mb-1" type="email" value={email} required autoFocus
                   onChange={(e) => setEmail(e.target.value)} />
            <p className="text-[11px] text-gray-500 mb-6">
              We will send a one-time verification code to this address. For online events,
              join the meeting with the same address so your attendance can be matched.
            </p>

            <button className="eu-btn-primary w-full" disabled={busy}>
              {busy ? 'Checking…' : 'Continue'}
            </button>

            <div className="mt-6 text-center">
              <Link to="/login" className="text-sm text-maroon hover:underline">
                Have a university account? Sign in
              </Link>
            </div>
          </form>
        )}

        {step === 'register' && (
          <form onSubmit={register} className="w-full max-w-sm">
            <h2 className="text-2xl font-bold text-maroon mb-1">Guest Registration</h2>
            <p className="text-sm text-gray-500 mb-6">
              We have not seen this email before. Tell us who you are and we will send your
              verification code.
            </p>

            {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

            <label className="eu-label" htmlFor="guest-full-name">Full name *</label>
            <input id="guest-full-name" className="eu-input mb-4" value={form.full_name} required autoFocus
                   onChange={(e) => set('full_name', e.target.value)} />

            <label className="eu-label" htmlFor="guest-email-locked">Email address *</label>
            <div className="flex items-center gap-2 mb-4">
              {/* Read-only: this is the address that was just looked up. Editing
                  it here would register somebody other than the person the
                  lookup answered for. */}
              <input id="guest-email-locked" className="eu-input flex-1 bg-gray-50"
                     type="email" value={email} readOnly />
              <button type="button" onClick={() => { setStep('email'); setError(null) }}
                      className="text-sm text-maroon hover:underline whitespace-nowrap">
                Change
              </button>
            </div>

            <label className="eu-label" htmlFor="guest-contact">Contact number</label>
            <input id="guest-contact" className="eu-input mb-4" value={form.contact_number}
                   onChange={(e) => set('contact_number', e.target.value)} />

            <label className="eu-label" htmlFor="guest-org">Organization / affiliation</label>
            <input id="guest-org" className="eu-input mb-4" value={form.organization}
                   onChange={(e) => set('organization', e.target.value)} />

            <label className="eu-label" htmlFor="guest-type">Participant type *</label>
            <select id="guest-type" className="eu-input mb-6" value={form.participant_type}
                    onChange={(e) => set('participant_type', e.target.value)}>
              {TYPES.map((t) => <option key={t} value={t}>{t}</option>)}
            </select>

            <button className="eu-btn-primary w-full" disabled={busy}>
              {busy ? 'Creating your profile…' : 'Continue'}
            </button>
          </form>
        )}

        {step === 'verify' && (
          <form onSubmit={verify} className="w-full max-w-sm">
            <h2 className="text-2xl font-bold text-maroon mb-1">Enter your code</h2>
            {sent ? (
              <p className="text-sm text-gray-500 mb-4" data-testid="code-sent">
                Verification code sent to your email. Please check your inbox
                at <span className="font-medium">{email}</span>, including your spam folder.
              </p>
            ) : (
              <div className="mb-4 p-3 rounded-lg bg-amber-50 border border-amber-300 text-sm text-amber-900"
                   role="alert" data-testid="code-not-sent">
                {notice || 'We could not send the verification code right now.'}
                {' '}Press <b>Send a new code</b> to try again.
              </div>
            )}

            {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

            <label className="eu-label" htmlFor="guest-code">Verification code *</label>
            <input id="guest-code"
                   className="eu-input mb-2 text-center text-lg font-mono tracking-[0.3em] uppercase"
                   value={code} required autoFocus maxLength={6}
                   onChange={(e) => setCode(e.target.value.toUpperCase())} />
            <p className="text-[11px] text-gray-500 mb-6">
              The code can be used once and expires shortly after it is issued.
            </p>

            <button className="eu-btn-primary w-full" disabled={busy}>
              {busy ? 'Verifying…' : 'Verify and continue'}
            </button>

            <div className="flex justify-between mt-4 text-sm">
              <button type="button" onClick={() => { setStep('email'); setError(null); setSent(true) }}
                      className="text-maroon hover:underline">Use a different email</button>
              <button type="button" onClick={resend} disabled={busy}
                      className="text-maroon hover:underline">Send a new code</button>
            </div>
          </form>
        )}
      </div>
    </div>
  )
}
