import { NavLink, Outlet, useNavigate } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { LayoutGrid, Calendar, User, LogOut, Moon, Sun } from 'lucide-react'
import { useState, useEffect } from 'react'
import { guest } from '../api/endpoints'
import emblem from '../assets/eunify_emblem.png'

/**
 * The GUEST app shell.
 *
 * Deliberately the same shell as AppShell - fixed maroon sidebar, the same
 * NavLink styling, the same top bar with the dark-mode toggle, the same
 * `ml-56` main column and `p-8` content padding - because a guest is using
 * EUnify, not a separate lightweight site. Only the contents differ.
 *
 * What is ABSENT is absent for a reason, not for simplicity:
 *   Reports / Survey Templates / Administration - staff functions a guest has
 *     no counterpart to.
 *   The notification bell - guests have no notifications table row; showing a
 *     permanently empty bell would be a decoration that lies.
 *   Global search - it searches the university event index, which is not the
 *     guest's discovery scope.
 *
 * It cannot reuse AppShell directly because AppShell is built on useAuth(),
 * which is the UNIVERSITY session: a guest has no user record, no roles and no
 * avatar route, so every identity read in it would come back empty.
 */
export default function GuestShell() {
  const navigate = useNavigate()

  const [dark, setDark] = useState(() => localStorage.getItem('eunify_dark') === '1')
  useEffect(() => {
    document.documentElement.classList.toggle('dark', dark)
    localStorage.setItem('eunify_dark', dark ? '1' : '0')
  }, [dark])

  const { data: me } = useQuery({
    queryKey: ['guest-me'],
    queryFn: async () => (await guest.me()).data.data,
    retry: false,
  })

  const signOut = async () => {
    try { await guest.logout() } catch { /* token may already be revoked */ }
    localStorage.removeItem('eunify_guest_token')
    navigate('/login', { replace: true })
  }

  const link = ({ isActive }) =>
    `flex items-center gap-3 px-4 py-3 mx-3 rounded-lg transition ${
      isActive ? 'bg-maroon-light text-gold font-semibold' : 'text-white/85 hover:bg-white/10'
    }`

  const initial = (me?.full_name ?? 'G').trim().charAt(0).toUpperCase()

  return (
    <div className="flex min-h-screen">
      <aside className="w-56 bg-maroon flex flex-col fixed inset-y-0">
        <div className="px-6 py-6 flex items-center gap-3">
          <span className="w-9 h-9 rounded-full bg-white flex items-center justify-center overflow-hidden shrink-0">
            {/* Icon-only emblem (tightly cropped, transparent): the "EUnify" name is
                the text beside it, so it is not repeated inside the circle. */}
            <img src={emblem} alt="" className="w-[72%] h-[72%] object-contain" />
          </span>
          <span className="text-white text-xl font-bold">EUnify</span>
        </div>

        <nav className="flex-1 space-y-1 mt-2">
          <NavLink to="/guest/dashboard" className={link}><LayoutGrid size={18}/> Dashboard</NavLink>
          <NavLink to="/guest/events" className={link}><Calendar size={18}/> Events</NavLink>
          <NavLink to="/guest/account" className={link}><User size={18}/> Account</NavLink>
        </nav>

        <button onClick={signOut}
          className="flex items-center gap-3 px-6 py-4 text-white/85 hover:bg-white/10 border-t border-white/10">
          <LogOut size={18}/> Sign Out
        </button>
        <div className="px-6 py-4 text-[11px] text-white/50">© 2026 EUnify Portal</div>
      </aside>

      <div className="flex-1 ml-56">
        <header className="h-16 bg-white border-b flex items-center px-6 gap-4 sticky top-0 z-10">
          <div className="flex-1" />
          <button onClick={() => setDark((d) => !d)}
                  className="p-2 text-gray-600 hover:text-maroon" title="Toggle theme">
            {dark ? <Sun size={18}/> : <Moon size={18}/>}
          </button>
          <div className="flex items-center gap-3 pl-4 border-l">
            <div className="text-right leading-tight">
              <div className="text-sm font-semibold">{me?.full_name ?? 'Guest'}</div>
              {/* Where a university user's roles appear. A guest has no role,
                  so this states what they are instead of showing nothing. */}
              <div className="text-[11px] text-gray-500">
                {me?.participant_type ?? 'Guest Participant'}
              </div>
            </div>
            <div className="w-9 h-9 rounded-full bg-maroon text-white flex items-center justify-center font-semibold">
              {initial}
            </div>
          </div>
        </header>

        <main className="p-8"><Outlet /></main>
      </div>
    </div>
  )
}
