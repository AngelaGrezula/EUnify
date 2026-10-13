import { Routes, Route, Navigate } from 'react-router-dom'
import { useAuth } from './hooks/useAuth'
import AppShell from './layouts/AppShell'
import Login from './pages/auth/Login'
import Activate from './pages/auth/Activate'
import ForgotPassword from './pages/auth/ForgotPassword'
import ForcedPasswordChange from './pages/auth/ForcedPasswordChange'
import Dashboard from './pages/organizer/Dashboard'
import EventList from './pages/organizer/EventList'
import EventForm from './pages/organizer/EventForm'
import QrDisplay from './pages/organizer/QrDisplay'
import UserAccounts from './pages/admin/UserAccounts'
import ActivityLogPage from './pages/admin/ActivityLog'
import Presets from './pages/admin/Presets'
import GuestShell from './layouts/GuestShell'
import GuestAccess from './pages/guest/GuestAccess'
import GuestDashboard from './pages/guest/GuestDashboard'
import GuestEvents from './pages/guest/GuestEvents'
import GuestEventDetails from './pages/guest/GuestEventDetails'
import GuestAccount from './pages/guest/GuestAccount'
import GuestSurvey from './pages/guest/GuestSurvey'
import SurveyTemplates from './pages/admin/SurveyTemplates'
import Profile from './pages/Profile'
import ReportsHub from './pages/reports/ReportsHub'
import ReportRedirect from './pages/reports/ReportRedirect'

function Protected({ children, roles }) {
  const { user, loading } = useAuth()
  if (loading) return <div className="p-10 text-center text-gray-500">Loading…</div>
  if (!user) return <Navigate to="/login" replace />

  /**
   * A TEMPORARY PASSWORD REACHES ONE SCREEN AND NOTHING ELSE.
   *
   * When an administrator issues one, must_change_password is set, and the
   * server's EnsurePasswordChanged middleware already refuses every route but
   * change-password. This saves the user from bouncing off 403s on whatever
   * page they landed on: the same form, shown in place of it. No redirect, so
   * the address they were heading for is still where they return to after
   * signing in again.
   */
  if (user.must_change_password) return <ForcedPasswordChange />

  if (roles && !roles.some((r) => user.roles?.includes(r))) {
    return <div className="p-10 text-center text-maroon">You do not have access to this page.</div>
  }
  return children
}

export default function App() {
  return (
    <Routes>
      <Route path="/login" element={<Login />} />
      <Route path="/activate" element={<Activate />} />
      <Route path="/forgot-password" element={<ForgotPassword />} />

      <Route element={<Protected><AppShell /></Protected>}>
        <Route path="/" element={<Navigate to="/dashboard" replace />} />
        <Route path="/dashboard" element={<Dashboard />} />
        <Route path="/events" element={<EventList />} />
        <Route path="/events/new" element={<Protected roles={['Organizer','Administrator']}><EventForm /></Protected>} />
        <Route path="/events/:id" element={<EventForm />} />
        <Route path="/sessions/:sessionId/qr" element={<Protected roles={['Organizer','Administrator']}><QrDisplay /></Protected>} />
        {/* Reports: the report library (Sprint 4) and the event activity listing.
            Staff only, matching the navigation; the API enforces the same. */}
        <Route path="/reports" element={<Protected roles={['Organizer','Administrator']}><ReportsHub /></Protected>} />
        {/* A report is worked on inside its event; an old /reports/:id link
            lands on that event's Narrative Report tab. */}
        <Route path="/reports/:reportId" element={<Protected roles={['Organizer','Administrator']}><ReportRedirect /></Protected>} />
        {/* Both audiences use this screen: administrators manage system
            templates, organizers manage their own. The page and the API both
            enforce which is which. */}
        <Route path="/survey-templates"
               element={<Protected roles={['Organizer','Administrator']}><SurveyTemplates /></Protected>} />
        <Route path="/account" element={<Profile />} />
        <Route path="/admin/users" element={<Protected roles={['Administrator']}><UserAccounts /></Protected>} />
        <Route path="/admin/presets" element={<Protected roles={['Administrator']}><Presets /></Protected>} />
        <Route path="/admin/activity" element={<Protected roles={['Administrator']}><ActivityLogPage /></Protected>} />
      </Route>

      {/* GUEST AREA. Outside the university shell: a guest has no role, no
          sidebar and no university session, so it must not pass through the
          protected layout. */}
      <Route path="/guest" element={<GuestAccess />} />

      {/* The guest area runs inside its own shell, which mirrors the
          participant AppShell: same sidebar, same top bar, same content
          padding. Dashboard / Events / Account are the guest's three areas. */}
      <Route element={<GuestShell />}>
        <Route path="/guest/dashboard" element={<GuestDashboard />} />
        <Route path="/guest/events" element={<GuestEvents />} />
        <Route path="/guest/events/:eventId" element={<GuestEventDetails />} />
        <Route path="/guest/account" element={<GuestAccount />} />

        {/* The guest-facing entrance to the EXISTING survey architecture, not a
            second survey system: the page renders whatever the server described
            and posts back through the same service.

            INSIDE THE SHELL, deliberately. It used to sit outside it with a
            bespoke maroon header of its own, which is why the guest survey did
            not look like the participant survey — the difference was the
            container, not the form. A participant answers a survey inside the
            event's Survey tab, within the normal application chrome, and now so
            does a guest. This route survives as a deep link; the ordinary way
            in is the Survey tab of the event. */}
        <Route path="/guest/surveys/:surveyId" element={<GuestSurvey />} />
      </Route>

      <Route path="*" element={<Navigate to="/dashboard" replace />} />
    </Routes>
  )
}
