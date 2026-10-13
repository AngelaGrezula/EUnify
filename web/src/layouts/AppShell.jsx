import { NavLink, Outlet, useNavigate, useLocation } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { LayoutGrid, Calendar, FileText, User, LogOut, Search, Moon, Sun, Bell, Users, ScrollText, SlidersHorizontal, ClipboardList } from 'lucide-react'
import { useState, useEffect } from 'react'
import Avatar from '../components/Avatar'
import emblem from '../assets/eunify_emblem.png'
import { useAuth } from '../hooks/useAuth'
import { notifications } from '../api/endpoints'

/**
 * The app shell reproduces the approved web design: a fixed maroon sidebar
 * (Dashboard / Events / Reports / Account) with Log Out pinned to the bottom,
 * and a top bar carrying global search, a dark-mode toggle, a notification
 * bell with an unread dot, and a user chip showing name + job title.
 *
 * The sidebar items are identical for every role - the CONTENTS of each page
 * differ by role. That matches the screenshots, where the administrator and
 * organizer portals share the same four navigation entries.
 */
export default function AppShell() {
  const { user, logout, hasRole } = useAuth()
  const navigate = useNavigate()
  // #18 - remember the choice and apply it on load, so the toggle is not lost
  // on every navigation.
  const [dark, setDark] = useState(() => localStorage.getItem('eunify_dark') === '1')
  useEffect(() => {
    document.documentElement.classList.toggle('dark', dark)
    localStorage.setItem('eunify_dark', dark ? '1' : '0')
  }, [dark])

  const [bellOpen, setBellOpen] = useState(false)
  const qc = useQueryClient()

  const { data: list } = useQuery({
    queryKey: ['notification-list'],
    queryFn: async () => (await notifications.list()).data.data,
    enabled: bellOpen,
  })

  const { data: unread } = useQuery({
    queryKey: ['unread'],
    queryFn: async () => (await notifications.unreadCount()).data.data.unread,
    refetchInterval: 30000,
  })

  const toggleDark = () => setDark((d) => !d)

  // GLOBAL SEARCH. The box was a bare <input> with no handler, so typing did
  // nothing. It now drives /events?search=, where the server matches title,
  // speaker or date within the events this user may already see (search only
  // narrows the authorized listing). Debounced while typing; Enter searches
  // immediately; clearing the box clears the search.
  const location = useLocation()
  const urlSearch = location.pathname === '/events'
    ? (new URLSearchParams(location.search).get('search') || '') : ''
  const [term, setTerm] = useState(urlSearch)
  useEffect(() => { setTerm(urlSearch) }, [urlSearch])
  const runSearch = (value) => {
    const q = value.trim()
    if (q === urlSearch.trim()) return
    if (!q && location.pathname !== '/events') return
    navigate(q ? `/events?search=${encodeURIComponent(q)}` : '/events',
             { replace: location.pathname === '/events' })
  }
  useEffect(() => {
    if (term === urlSearch) return
    const t = setTimeout(() => runSearch(term), 400)
    return () => clearTimeout(t)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [term])

  const link = ({ isActive }) =>
    `flex items-center gap-3 px-4 py-3 mx-3 rounded-lg transition ${
      isActive ? 'bg-maroon-light text-gold font-semibold' : 'text-white/85 hover:bg-white/10'
    }`

  return (
    <div className="flex min-h-screen">
      <aside className="w-56 bg-maroon flex flex-col fixed inset-y-0">
        <div className="px-6 py-6 flex items-center gap-3">
          {/* Primary navigation brand. White pill keeps the maroon mark legible
              on the maroon sidebar in both light and dark themes. */}
          <span className="w-9 h-9 rounded-full bg-white flex items-center justify-center overflow-hidden shrink-0">
            {/* Icon-only emblem (tightly cropped, transparent): the "EUnify" name is
                the text beside it, so it is not repeated inside the circle. */}
            <img src={emblem} alt="" className="w-[72%] h-[72%] object-contain" />
          </span>
          <span className="text-white text-xl font-bold">EUnify</span>
        </div>

        <nav className="flex-1 space-y-1 mt-2">
          <NavLink to="/dashboard" className={link}><LayoutGrid size={18}/> Dashboard</NavLink>
          <NavLink to="/events" className={link}><Calendar size={18}/> Events</NavLink>
          {/* Reports is a staff view. Participants have no Sprint 1-3 reporting
              function, and the mobile participant app has no equivalent tab, so
              it is hidden for them rather than shown as an empty page. */}
          {(hasRole('Organizer') || hasRole('Administrator')) && (
            <NavLink to="/reports" className={link}><FileText size={18}/> Reports</NavLink>
          )}
          {/* Both staff roles reach the same screen; it shows system templates
              read-only to organizers and editable to administrators. */}
          {(hasRole('Organizer') || hasRole('Administrator')) && (
            <NavLink to="/survey-templates" className={link}>
              <ClipboardList size={18}/> Survey Templates
            </NavLink>
          )}
          <NavLink to="/account" className={link}><User size={18}/> Account</NavLink>

          {hasRole('Administrator') && (
            <>
              <div className="px-6 pt-5 pb-1 text-[10px] uppercase tracking-widest text-gold/70">Administration</div>
              <NavLink to="/admin/users" className={link}><Users size={18}/> User Accounts</NavLink>
              <NavLink to="/admin/presets" className={link}><SlidersHorizontal size={18}/> Presets</NavLink>
              <NavLink to="/admin/activity" className={link}><ScrollText size={18}/> Activity Log</NavLink>
            </>
          )}
        </nav>

        <button
          onClick={async () => { await logout(); navigate('/login') }}
          className="flex items-center gap-3 px-6 py-4 text-white/85 hover:bg-white/10 border-t border-white/10">
          <LogOut size={18}/> Log Out
        </button>
        <div className="px-6 py-4 text-[11px] text-white/50">© 2026 EUnify Portal</div>
      </aside>

      <div className="flex-1 ml-56">
        <header className="h-16 bg-white border-b flex items-center px-6 gap-4 sticky top-0 z-10">
          <div className="flex-1 max-w-xl relative">
            <Search size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"/>
            <input className="w-full pl-9 pr-3 py-2 bg-gray-50 rounded-lg text-sm border border-transparent focus:border-maroon/30 focus:outline-none"
                   aria-label="Search events"
                   value={term}
                   onChange={(e) => setTerm(e.target.value)}
                   onKeyDown={(e) => { if (e.key === 'Enter') runSearch(term) }}
                   maxLength={100}
                   placeholder="Search events by title, speaker, or date (e.g. Oct 12, 2026)…" />
          </div>
          <div className="flex-1" />
          <button onClick={toggleDark} className="p-2 text-gray-600 hover:text-maroon" title="Toggle theme">
            {dark ? <Sun size={18}/> : <Moon size={18}/>}
          </button>
          {/* #18 - the bell now opens a real list, marks items read, and
              navigates to the related event. Uses the existing endpoints. */}
          <div className="relative">
            <button className="p-2 text-gray-600 hover:text-maroon relative" title="Notifications"
                    onClick={() => setBellOpen((o) => !o)}>
              <Bell size={18}/>
              {unread > 0 && <span className="absolute top-1.5 right-1.5 w-2 h-2 bg-red-500 rounded-full" />}
            </button>

            {bellOpen && (
              <div className="absolute right-0 mt-2 w-80 eu-card border z-20 max-h-96 overflow-y-auto">
                <div className="flex items-center justify-between px-4 py-2.5 border-b">
                  <span className="text-sm font-semibold">Notifications</span>
                  <button className="text-[11px] text-maroon hover:underline"
                          onClick={async () => {
                            await notifications.markAllRead()
                            qc.invalidateQueries({ queryKey: ['unread'] })
                            qc.invalidateQueries({ queryKey: ['notification-list'] })
                          }}>Mark all read</button>
                </div>

                {(list ?? []).length === 0 && (
                  <p className="px-4 py-6 text-sm text-gray-400 text-center">Nothing yet.</p>
                )}

                {(list ?? []).map((n) => (
                  <button key={n.notification_id}
                          className={`w-full text-left px-4 py-3 border-b last:border-0 hover:bg-gray-50 ${
                            n.read_at ? '' : 'bg-maroon-50'}`}
                          onClick={async () => {
                            if (!n.read_at) {
                              await notifications.markRead(n.notification_id)
                              qc.invalidateQueries({ queryKey: ['unread'] })
                              qc.invalidateQueries({ queryKey: ['notification-list'] })
                            }
                            setBellOpen(false)
                            if (n.related_event_id) navigate(`/events/${n.related_event_id}`)
                          }}>
                    <div className="text-[10px] uppercase tracking-wide text-gold font-semibold">
                      {n.notification_type}
                    </div>
                    <div className="text-sm font-medium">{n.title}</div>
                    <div className="text-xs text-gray-600">{n.message}</div>
                    <div className="text-[10px] text-gray-400 mt-1">
                      {new Date(n.created_at).toLocaleString()}
                    </div>
                  </button>
                ))}
              </div>
            )}
          </div>
          <div className="flex items-center gap-3 pl-4 border-l">
            <div className="text-right leading-tight">
              <div className="text-sm font-semibold">{user?.full_name}</div>
              {/* Job title is a DISPLAY field, not an RBAC role. */}
              {/* 9 - ROLE information only. job_title is not a role and all
                  assigned roles are shown, never just the first. */}
              <div className="text-[11px] text-gray-500">{(user?.roles ?? []).join(', ')}</div>
            </div>
            {/* P6 - the GLOBAL header shows the real picture, same private
                avatar route as the profile page.
                The refreshKey here used to be read from localStorage DURING
                RENDER, which never re-runs when the value changes - so the
                header kept the old face until a full reload. Avatar now
                subscribes to its own change signal, so an upload on any screen
                updates this one too and there is nothing to thread through. */}
            <Avatar userId={user?.user_id} name={user?.first_name}
                    hasAvatar={user?.has_avatar} size={36} />
          </div>
        </header>

        <main className="p-8"><Outlet /></main>
      </div>
    </div>
  )
}
