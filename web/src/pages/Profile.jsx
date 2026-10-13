import { useState } from 'react'
import { useAuth } from '../hooks/useAuth'
import Avatar, { avatarChanged } from '../components/Avatar'
import { useToast } from '../components/Toast'
import { users, auth } from '../api/endpoints'
import { errorMessage } from '../api/client'

/**
 * Profile & Settings.
 * Institutional fields are LOCKED - they are administrator-managed. The user
 * may change their contact number, their password, and app preferences.
 */
export default function Profile() {
  const [dark, setDark] = useState(() => localStorage.getItem('eunify_dark') === '1')
  const [avatarKey, setAvatarKey] = useState(0)
  const [confirmRemove, setConfirmRemove] = useState(false)
  const [busy, setBusy] = useState(false)
  const toast = useToast()
  const { user, setUser, logout } = useAuth()
  const [msg, setMsg] = useState(null)
  const [err, setErr] = useState(null)
  const [pw, setPw]   = useState({ current_password: '', password: '', password_confirmation: '' })

  const change = async (e) => {
    e.preventDefault(); setErr(null); setMsg(null)
    try { const { data } = await auth.changePassword(pw); setMsg(data.data.message)
          setPw({ current_password: '', password: '', password_confirmation: '' }) }
    catch (e2) { setErr(errorMessage(e2)) }
  }

  const Locked = ({ label, value }) => (
    <div className="mb-3">
      <label className="text-[11px] uppercase tracking-wide text-gray-500">{label}</label>
      <div className="flex items-center justify-between bg-gray-50 border rounded-lg px-3 py-2 text-sm">
        <span>{value || '—'}</span>
        <span className="text-gray-400 text-xs">🔒</span>
      </div>
    </div>
  )

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon mb-1">Profile &amp; Settings</h1>
      <p className="text-gray-500 mb-6">Manage your personal information and application preferences.</p>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="eu-card p-6 text-center">
          {/* 3 - the ACTUAL uploaded picture, via the private avatar route.
              Avatar falls back to the initial when there is none, and
              refreshKey forces a refetch after upload/delete so no stale
              image survives. */}
          <div className="flex justify-center mb-3">
            <Avatar userId={user?.user_id} name={user?.first_name}
                    hasAvatar={user?.has_avatar} size={96} refreshKey={avatarKey} />
          </div>

          {/* Upload / remove the picture. Removal is confirmed, and each
              action bumps refreshKey so the image never comes from cache. */}
          <div className="flex items-center justify-center gap-3 mb-3 text-xs">
            <label className="text-maroon hover:underline cursor-pointer">
              Change picture
              <input type="file" accept="image/png,image/jpeg" className="hidden"
                     onChange={async (ev) => {
                       const f = ev.target.files?.[0]; ev.target.value = ''
                       if (!f || busy) return
                       setBusy(true)
                       try {
                         await users.uploadAvatar(user.user_id, f)
                         // ONE SIGNAL, EVERY AVATAR. This replaces a local
                         // refreshKey plus a localStorage value that the header
                         // read at render time and therefore never noticed.
                         avatarChanged(user.user_id, true)
                         // And the signed-in record, so has_avatar is right
                         // after navigating away and back without a reload.
                         setUser?.((u) => (u ? { ...u, has_avatar: true } : u))
                         setAvatarKey((k) => k + 1)
                         toast.success('Profile picture updated.')
                       } catch (e) { toast.error(errorMessage(e)) }
                       finally { setBusy(false) }
                     }}/>
            </label>

            {confirmRemove ? (
              <span className="flex items-center gap-2">
                <button className="text-gray-500 hover:underline"
                        onClick={() => setConfirmRemove(false)}>Keep</button>
                <button className="text-red-600 font-semibold hover:underline" disabled={busy}
                        onClick={async () => {
                          if (busy) return
                          setBusy(true)
                          try {
                            await users.deleteAvatar(user.user_id)
                            avatarChanged(user.user_id, false)
                            setUser?.((u) => (u ? { ...u, has_avatar: false } : u))
                            setAvatarKey((k) => k + 1)
                            toast.success('Profile picture removed.')
                          } catch (e) { toast.error(errorMessage(e)) }
                          finally { setBusy(false); setConfirmRemove(false) }
                        }}>Confirm remove</button>
              </span>
            ) : (
              <button className="text-red-600 hover:underline"
                      onClick={() => setConfirmRemove(true)}>Remove picture</button>
            )}
          </div>
          <h2 className="font-bold text-lg">{user?.full_name}</h2>
          {/* 9 - roles only, and every assigned role. */}
          <span className="eu-pill bg-gold-light text-maroon mt-1 mb-5">
            {(user?.roles ?? []).join(', ') || 'No role assigned'}
          </span>

          <div className="text-left mt-4">
            <Locked label="Email address"   value={user?.email}/>
            <Locked label="Phone number"    value={user?.contact_number}/>
            <Locked label="Department"      value={user?.department?.department_name}/>
            <Locked
              label="Identification Number"
              value={user?.employee_number || user?.student_number}/>
          </div>
          <p className="text-[11px] text-gray-400 mt-2">
            Locked fields are managed by an administrator.
          </p>
        </div>

        <div className="lg:col-span-2 space-y-6">
          <form onSubmit={change} className="eu-card p-6">
            <h3 className="font-semibold mb-4">🔐 Security Settings</h3>
            {msg && <div className="mb-3 p-3 rounded-lg bg-green-50 text-green-800 text-sm">{msg}</div>}
            {err && <div className="mb-3 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{err}</div>}

            <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
              <div><label className="eu-label">Current password</label>
                <input type="password" className="eu-input" required value={pw.current_password}
                       onChange={(e) => setPw({ ...pw, current_password: e.target.value })}/></div>
              <div><label className="eu-label">New password</label>
                <input type="password" className="eu-input" required value={pw.password}
                       onChange={(e) => setPw({ ...pw, password: e.target.value })}/></div>
              <div><label className="eu-label">Confirm</label>
                <input type="password" className="eu-input" required value={pw.password_confirmation}
                       onChange={(e) => setPw({ ...pw, password_confirmation: e.target.value })}/></div>
            </div>
            <button className="eu-btn-primary mt-4">[ CHANGE PASSWORD ]</button>
          </form>

          <div className="eu-card p-6">
            <h3 className="font-semibold mb-4">🔔 Application Preferences</h3>
            <Toggle label="In-app Notifications" desc="Show badges and dropdown alerts." defaultOn/>
            {/* 7 - the real dark-mode preference, not a decorative switch.
                Writes the same localStorage key AppShell reads and toggles the
                document class immediately, so the whole UI responds. */}
            <label className="flex items-start justify-between py-3 cursor-pointer">
              <span>
                <span className="block text-sm font-medium">Dark Mode</span>
                <span className="block text-[11px] text-gray-500">Switch to a dark UI theme.</span>
              </span>
              {/* 14 - a real switch with a visible ON/OFF state, not a checkbox. */}
              <button type="button" role="switch" aria-checked={dark}
                      aria-label="Dark mode"
                      onClick={() => {
                        const on = !dark
                        setDark(on)
                        document.documentElement.classList.toggle('dark', on)
                        localStorage.setItem('eunify_dark', on ? '1' : '0')
                      }}
                      className={`relative w-12 h-7 rounded-full transition shrink-0 mt-0.5 ${
                        dark ? 'bg-green-600' : 'bg-gray-300'}`}>
                <span className={`absolute top-1 w-5 h-5 rounded-full bg-white shadow transition-all ${
                  dark ? 'left-6' : 'left-1'}`}/>
              </button>
            </label>
            <p className="text-[11px] text-gray-400 mt-3">
              Email alerts are not available: EUnify uses in-system notifications only.
            </p>
          </div>

          <div className="eu-card p-6">
            <h3 className="font-semibold mb-3">Devices</h3>
            <p className="text-sm text-gray-500 mb-4">
              Signing out of all devices immediately revokes every active session, including mobile.
            </p>
            <button className="eu-btn-ghost" onClick={() => auth.logoutAll().then(logout)}>
              Log out all devices
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}

function Toggle({ label, desc, defaultOn }) {
  const [on, setOn] = useState(!!defaultOn)
  return (
    <div className="flex items-center justify-between py-3 border-b last:border-0">
      <div><div className="text-sm font-medium">{label}</div>
           <div className="text-xs text-gray-500">{desc}</div></div>
      <button onClick={() => setOn(!on)}
        className={`w-11 h-6 rounded-full transition ${on ? 'bg-green-500' : 'bg-gray-300'}`}>
        <span className={`block w-5 h-5 bg-white rounded-full shadow transition ${on ? 'ml-5' : 'ml-0.5'}`}/>
      </button>
    </div>
  )
}
