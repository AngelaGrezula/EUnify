import { useNavigate } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { guest } from '../../api/endpoints'

/**
 * GUEST ACCOUNT — the participant Profile screen with guest fields only.
 *
 * Same shape as Profile: the identity card on the left, detail cards on the
 * right, the same eu-card / eu-label vocabulary and the same three-column grid.
 *
 * The university fields are not merely hidden — a guest HAS no employee or
 * student number, no department and no role, because a guest is deliberately
 * not a User. Rendering those labels empty would imply an institutional
 * identity that does not exist, so the card shows what a guest actually is.
 *
 * There is no password section either: guest access is a one-time code to a
 * verified address, so there is no credential to change.
 */
export default function GuestAccount() {
  const navigate = useNavigate()

  const { data: me, isLoading } = useQuery({
    queryKey: ['guest-me'],
    queryFn: async () => (await guest.me()).data.data,
  })

  const signOut = async () => {
    try { await guest.logout() } catch { /* token may already be revoked */ }
    localStorage.removeItem('eunify_guest_token')
    navigate('/login', { replace: true })
  }

  const initial = (me?.full_name ?? 'G').trim().charAt(0).toUpperCase()

  const Field = ({ label, value }) => (
    <div>
      <label className="eu-label">{label}</label>
      <div className="eu-input bg-gray-50 text-gray-700">{value || <span className="text-gray-400">—</span>}</div>
    </div>
  )

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon mb-1">Account</h1>
      <p className="text-gray-500 mb-6">Your guest participant profile.</p>

      {isLoading && <p className="text-gray-400">Loading…</p>}

      {!isLoading && (
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <div className="eu-card p-6 text-center">
            <div className="w-24 h-24 rounded-full bg-maroon text-white mx-auto flex items-center
                            justify-center text-3xl font-bold mb-4">
              {initial}
            </div>
            <h2 className="font-bold text-lg">{me?.full_name}</h2>
            <p className="text-sm text-gray-500">{me?.participant_type}</p>
            <span className="eu-pill bg-gray-100 text-gray-600 mt-3 inline-block">
              GUEST PARTICIPANT
            </span>

            <button onClick={signOut}
                    className="eu-btn-ghost w-full mt-6 text-sm">
              Sign out
            </button>
          </div>

          <div className="lg:col-span-2 space-y-6">
            <div className="eu-card p-6">
              <h2 className="font-semibold mb-4">Profile</h2>
              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                <Field label="Full name"     value={me?.full_name} />
                <Field label="Email address" value={me?.email} />
                <Field label="Contact number" value={me?.contact_number} />
                <Field label="Organization / affiliation" value={me?.organization} />
                <Field label="Participant type" value={me?.participant_type} />
              </div>
              <p className="text-[11px] text-gray-500 mt-4">
                These details were provided when you registered as a guest. To have them
                corrected, contact the event organizer.
              </p>
            </div>

            <div className="eu-card p-6">
              <h2 className="font-semibold mb-2">How you sign in</h2>
              <p className="text-sm text-gray-600">
                Guest access uses a one-time verification code sent to your email address.
                There is no password on a guest profile, so there is nothing to change or reset.
              </p>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
