import { useState } from 'react'
import emblem from '../../assets/eunify_emblem.png'
import wordmark from '../../assets/text.png'
import { useNavigate, Link } from 'react-router-dom'
import { useAuth } from '../../hooks/useAuth'
import { errorMessage } from '../../api/client'

export default function Login() {
  const { login } = useAuth()
  const navigate = useNavigate()
  const [email, setEmail]       = useState('')
  const [password, setPassword] = useState('')
  const [error, setError]       = useState(null)
  const [busy, setBusy]         = useState(false)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true); setError(null)
    try {
      const user = await login(email, password)
      navigate(user.roles?.includes('Administrator') ? '/admin/users' : '/dashboard')
    } catch (err) {
      // The backend deliberately returns the same message for an unknown email
      // and a wrong password, so we simply surface it.
      setError(errorMessage(err))
    } finally { setBusy(false) }
  }

  return (
    <div className="min-h-screen flex">
      <div className="hidden lg:flex flex-1 bg-maroon items-center justify-center flex-col text-white p-12">
        {/* Brand mark inside a circular frame. The emblem asset is cropped
            tight to the artwork, so 72% of the circle is the emblem itself and
            its corner nodes stay well inside the circle. The wordmark lives in
            the separate text asset below, and the heading is hidden from screen
            readers so the name is not announced twice. */}
        <div className="w-40 h-40 rounded-full bg-white flex items-center justify-center
                        shadow-lg overflow-hidden mb-6">
          <img src={emblem} alt="" aria-hidden="true"
               className="w-[72%] h-[72%] object-contain" />
        </div>

        <img src={wordmark} alt="EUnify" className="w-56 max-w-full mb-6" />
        <h1 className="sr-only">EUnify</h1>
        <p className="text-white/80 max-w-sm text-center">
          Centralized event scheduling, attendance, and evaluation for MSEUF.
        </p>
      </div>

      <div className="flex-1 flex items-center justify-center p-8">
        <form onSubmit={submit} className="w-full max-w-sm">
          <h2 className="text-2xl font-bold text-maroon mb-1">Sign in</h2>
          <p className="text-sm text-gray-500 mb-6">Use your institutional account.</p>

          {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

          <label className="eu-label">Institutional email</label>
          <input className="eu-input mb-4" type="email" value={email} required
                 onChange={(e) => setEmail(e.target.value)} placeholder="name@institution.edu" />

          <label className="eu-label">Password</label>
          <input className="eu-input mb-6" type="password" value={password} required
                 onChange={(e) => setPassword(e.target.value)} />

          <button className="eu-btn-primary w-full" disabled={busy}>
            {busy ? 'Signing in…' : 'Sign in'}
          </button>

          {/* Plain text links, deliberately not buttons: they are secondary to
              Sign in, and giving them button styling competes with it. */}
          <div className="flex justify-between mt-4 text-sm">
            <Link to="/activate" className="text-maroon hover:underline">Activate account</Link>
            <Link to="/forgot-password" className="text-maroon hover:underline">Forgot password?</Link>
          </div>

          {/* GUEST ENTRY. Routes to the existing guest flow - university sign-in
              above is untouched. */}
          <div className="mt-8 pt-5 border-t text-center">
            <p className="text-sm text-gray-500 mb-2">Don't have a University Account?</p>
            <Link to="/guest"
                  className="inline-block text-sm font-semibold text-maroon hover:underline">
              Continue as Guest
            </Link>
          </div>
        </form>
      </div>
    </div>
  )
}
