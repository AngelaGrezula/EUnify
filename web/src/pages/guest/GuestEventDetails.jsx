import { useState, useEffect } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { ArrowLeft } from 'lucide-react'
import { guest } from '../../api/endpoints'
import { errorMessage } from '../../api/client'
import ParticipantAttendance from '../../components/ParticipantAttendance'
import ParticipantCertificate from '../../components/ParticipantCertificate'
import SurveyAnswerForm from '../../components/SurveyAnswerForm'
import { EventStatusPill } from '../../components/EventCard'

/**
 * The guest routes, shaped like the university ones the participant components
 * expect. Both sets are thin entrances to the SAME AttendanceService and
 * CertificateService, so handing these over lets a guest render the participant
 * screens themselves rather than a lookalike.
 */
const guestAttendanceApi = {
  sessions: guest.sessions,
  checkIn:  guest.checkIn,
  checkOut: guest.checkOut,
}

const guestCertificateApi = {
  eligibility: guest.certificate,
  download:    guest.downloadCertificate,
}

const guestSurveyApi = { submit: guest.submitSurvey }

/**
 * GUEST EVENT VIEW — the participant event view with guest permissions.
 *
 * STRUCTURE IS THE POINT. The internal participant sees one card with a tab
 * strip across the top — Details · Flow · Attendance · Survey · Certificate —
 * and the same tab styling, the same `p-8` body and the same section headings
 * appear here. A guest is looking at an EUnify event, not a guest-flavoured
 * summary of one, so the earlier single-scroll page has been replaced.
 *
 * The tab lives in the URL (?tab=Flow), exactly as the participant view does,
 * so a reload or a shared link lands on the same tab.
 *
 * ORGANIZER CONTROLS ARE ABSENT, NOT HIDDEN: /guest/events/{id} assembles no
 * edit, publish, hold, cancel, collaborator or targeting data at all, so no
 * client mistake can reveal one. Registration, attendance eligibility, survey
 * eligibility and certificate requirements are server judgements this page
 * states rather than computes.
 */

const TABS = ['Details', 'Flow', 'Attendance', 'Survey', 'Certificate']

/**
 * A guest who may only DISCOVER the event still gets the read-only tabs. The
 * participant view does the same thing for an event they cannot take part in.
 */
const VIEW_ONLY_TABS = ['Details', 'Flow']

export default function GuestEventDetails() {
  const { eventId } = useParams()
  const navigate = useNavigate()
  const qc = useQueryClient()
  const [searchParams, setSearchParams] = useSearchParams()
  const [busy, setBusy]   = useState(false)
  const [error, setError] = useState(null)

  const { data: e, isLoading, error: loadError } = useQuery({
    queryKey: ['guest-event', eventId],
    queryFn: async () => (await guest.event(eventId)).data.data,
    retry: false,
  })

  const available = e?.can_participate === false ? VIEW_ONLY_TABS : TABS
  const tabParam  = searchParams.get('tab')
  const tab       = available.includes(tabParam) ? tabParam : 'Details'

  const setTab = (next) => {
    const params = new URLSearchParams(searchParams)
    if (next === 'Details') params.delete('tab')
    else params.set('tab', next)
    setSearchParams(params, { replace: true })
  }

  /**
   * The poster needs the guest token, so it is fetched as a blob and turned
   * into an object URL rather than pointed at by a plain <img src>. The URL is
   * revoked on unmount so the blob is not retained for the life of the tab.
   */
  const [posterUrl, setPosterUrl] = useState(null)
  useEffect(() => {
    if (!e?.has_poster) return
    let url = null
    let cancelled = false
    guest.poster(eventId)
      .then((res) => {
        if (cancelled) return
        url = URL.createObjectURL(res.data)
        setPosterUrl(url)
      })
      .catch(() => { /* a missing poster simply does not render */ })
    return () => { cancelled = true; if (url) URL.revokeObjectURL(url) }
  }, [eventId, e?.has_poster])

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['guest-event', eventId] })
    qc.invalidateQueries({ queryKey: ['guest-sessions', eventId] })
    qc.invalidateQueries({ queryKey: ['guest-events'] })
    qc.invalidateQueries({ queryKey: ['guest-dashboard'] })
  }

  const register = async () => {
    setBusy(true); setError(null)
    try { await guest.registerForEvent(eventId); refresh() }
    catch (err) { setError(errorMessage(err)) }
    finally { setBusy(false) }
  }

  const Back = () => (
    <button onClick={() => navigate('/guest/events')}
            className="flex items-center gap-2 text-sm text-maroon hover:underline mb-4">
      <ArrowLeft size={15}/> Back to events
    </button>
  )

  if (isLoading) return <div><Back /><p className="text-gray-400">Loading event…</p></div>

  if (loadError) return (
    <div>
      <Back />
      <div className="eu-card p-10 text-center">
        <h2 className="text-lg font-bold text-maroon mb-2">Event unavailable</h2>
        <p className="text-sm text-gray-600">{errorMessage(loadError)}</p>
      </div>
    </div>
  )

  return (
    <div>
      <Back />

      <div className="flex items-start justify-between gap-4 mb-1">
        <h1 className="text-3xl font-bold text-maroon">{e.title}</h1>
        <div className="flex flex-col items-end gap-1.5 shrink-0">
          {/* The shared lifecycle, as the card on the Events tab uses it: an
              event past its end time reads ENDED, never a green ONGOING. */}
          <EventStatusPill event={e} effective />
          <span className="eu-pill bg-gray-50 text-gray-600 border">
            {e.event_mode === 'On-Ground' ? '● ON-GROUND'
              : e.event_mode === 'Online' ? '● ONLINE' : '● HYBRID'}
          </span>
        </div>
      </div>
      <p className="text-gray-500 mb-6">{e.category ?? 'Uncategorised'}</p>

      {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      {/* The participant view's tab strip, unchanged in styling. */}
      <div className="eu-card">
        <div className="flex border-b">
          {available.map((t) => (
            <button key={t} onClick={() => setTab(t)}
              className={`px-6 py-4 text-sm font-semibold flex items-center gap-2 ${
                tab === t ? 'text-maroon border-b-2 border-maroon' : 'text-gray-500 hover:text-gray-700'}`}>
              {t}
            </button>
          ))}
        </div>

        <div className="p-8">
          {tab === 'Details' && (
            <GuestDetails event={e} posterUrl={posterUrl}
                          onRegister={register} busy={busy} />
          )}

          {tab === 'Flow' && <GuestFlow event={e} />}

          {tab === 'Attendance' && <GuestAttendance event={e} eventId={eventId} />}

          {tab === 'Survey' && <GuestSurveyTab event={e} onDone={refresh} />}

          {tab === 'Certificate' && <GuestCertificateTab event={e} eventId={eventId} />}
        </div>
      </div>
    </div>
  )
}

/* ------------------------------------------------------------------ Details */

/**
 * Mirrors the participant Details tab: a label/value list in a divided card,
 * the description above it and the poster beneath.
 */
function GuestDetails({ event: e, posterUrl, onRegister, busy }) {
  const rows = [
    ['Category', e.category],
    ['Starts', e.start_datetime && new Date(e.start_datetime).toLocaleString()],
    ['Ends', e.end_datetime && new Date(e.end_datetime).toLocaleString()],
    ['Mode', e.event_mode],
    ['Venue', e.venue || (e.event_mode === 'Online' ? 'Online' : null)],
    ['Speaker', e.speakers],
    ['Organizer', e.organizer],
    ['Registration', e.requires_registration
      ? (e.registered ? 'You are registered' : 'Registration required')
      : 'Not required'],
    ['Attendance', e.enable_attendance ? 'Attendance is taken' : 'Not taken'],
    ['Survey', e.survey ? 'Evaluation survey after the event' : null],
  ].filter(([, v]) => v)

  return (
    <div className="max-w-3xl">
      {e.description && (
        <p className="text-sm text-gray-700 mb-5 whitespace-pre-line">{e.description}</p>
      )}

      <div className="eu-card divide-y">
        {rows.map(([k, v]) => (
          <div key={k} className="flex px-4 py-2.5">
            <span className="w-40 text-xs text-gray-500 font-semibold shrink-0">{k}</span>
            <span className="text-sm">{v}</span>
          </div>
        ))}

        {/* The meeting link IS the event, so it appears once registered. */}
        {e.meeting_link && (
          <div className="flex px-4 py-2.5">
            <span className="w-40 text-xs text-gray-500 font-semibold shrink-0">Meeting link</span>
            <span className="text-sm">
              {e.registered
                ? <a href={e.meeting_link} target="_blank" rel="noreferrer"
                     className="text-maroon hover:underline break-all">{e.meeting_link}</a>
                : <span className="text-gray-500">Available once you are registered.</span>}
            </span>
          </div>
        )}
      </div>

      {/* REGISTRATION IS A SEPARATE QUESTION FROM PARTICIPATION.
          `can_participate` only says the guest is allowed to take part in this
          event; it does NOT say the organizer asks anyone to register. An event
          that opens itself to external participants but takes no registration —
          walk in, check in at the door — must therefore show no Register button
          at all, and previously did, because the button was drawn from
          `can_participate` alone. It now requires `requires_registration`,
          which is the organizer's own setting as reported by the server.

          When registration is not required the fact is stated, so the absence
          of a button reads as an answer rather than as a missing control. */}
      <div className="mt-5">
        {e.registered ? (
          <span className="eu-pill bg-green-100 text-green-700">REGISTERED</span>
        ) : !e.can_participate ? (
          /* Discoverable but not joinable — the server states why. */
          <p className="text-sm text-amber-800">{e.participation_blocked_reason}</p>
        ) : e.requires_registration ? (
          <button className="eu-btn-primary text-sm" disabled={busy} onClick={onRegister}>
            {busy ? 'Registering…' : 'Register'}
          </button>
        ) : (
          <p className="text-sm text-gray-600">
            No registration is required for this event
            {e.enable_attendance ? ' — attendance is taken on the day.' : '.'}
          </p>
        )}
      </div>

      {/* The participant view keeps the poster slot visible either way, so the
          absence of a poster reads as "none uploaded" rather than as a gap. */}
      <div className="mt-5">
        {posterUrl
          ? <img src={posterUrl} alt={`${e.title} poster`}
                 className="w-full object-contain max-h-[26rem] bg-gray-50 rounded-lg border" />
          : <div className="rounded-lg border bg-gray-50 py-16 text-center text-sm text-gray-400">
              No poster available
            </div>}
      </div>
    </div>
  )
}

/* --------------------------------------------------------------------- Flow */

/**
 * The participant Flow tab, READ-ONLY.
 *
 * Same "Schedule & Timeline" heading, same per-day sections, same maroon rail
 * with gold markers. The add, edit and delete controls the organizer gets are
 * simply not rendered — and the guest endpoint exposes no write route for them
 * either.
 */
function GuestFlow({ event: e }) {
  const items = e.program_items ?? []

  const pad = (n) => String(n).padStart(2, '0')
  const dayKey = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`

  /**
   * Every calendar day the event runs, built from LOCAL parts only.
   * new Date(iso) parses through UTC, so a 00:00 Manila start would otherwise
   * become the previous day and the list would begin a day early.
   */
  const eventDays = (() => {
    if (!e.start_datetime || !e.end_datetime) return []
    const a = new Date(e.start_datetime), b = new Date(e.end_datetime)
    if (Number.isNaN(a.getTime()) || Number.isNaN(b.getTime())) return []
    const out = []
    const cur  = new Date(a.getFullYear(), a.getMonth(), a.getDate())
    const last = new Date(b.getFullYear(), b.getMonth(), b.getDate())
    while (cur <= last && out.length < 60) {
      out.push(dayKey(cur))
      cur.setDate(cur.getDate() + 1)
    }
    return out
  })()

  const isMultiDay = eventDays.length > 1

  const itemsForDay = (iso, index) => items.filter((p) => {
    const d = (p.event_day || '').slice(0, 10)
    return d === iso || (d === '' && index === 0)
  })

  const prettyDate = (iso) => iso
    ? new Date(`${iso}T00:00:00`).toLocaleDateString(undefined,
        { month: 'long', day: 'numeric', year: 'numeric' })
    : ''

  const dayLabel = (iso) => {
    const idx = eventDays.indexOf(iso)
    const d = new Date(`${iso}T00:00:00`)
    const pretty = d.toLocaleDateString(undefined, { month: 'long', day: 'numeric' })
    return idx >= 0 ? `Day ${idx + 1} — ${pretty}` : pretty
  }

  const fmtTime = (t) => {
    if (!t) return ''
    const [h, m] = String(t).split(':')
    const d = new Date(); d.setHours(Number(h), Number(m) || 0, 0, 0)
    return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
  }

  if (items.length === 0) return (
    <div className="max-w-2xl">
      <h3 className="font-semibold mb-1">Schedule &amp; Timeline</h3>
      <p className="text-sm text-gray-400">
        The organizer has not published a programme for this event yet.
      </p>
    </div>
  )

  return (
    <div className="max-w-2xl">
      <h3 className="font-semibold mb-1">Schedule &amp; Timeline</h3>
      <p className="text-[11px] text-gray-500 mb-4">The published agenda for this event.</p>

      {eventDays.map((iso, index) => {
        const dayItems = itemsForDay(iso, index)
        return (
          <div key={iso} className="mb-6">
            <h4 className="text-xs font-semibold uppercase tracking-wide text-maroon mb-2">
              {isMultiDay ? dayLabel(iso) : prettyDate(iso)}
            </h4>

            <div className="border-l-2 border-maroon/30 pl-6 space-y-3">
              {dayItems.map((p, i) => (
                <div key={i} className="relative">
                  <span className="absolute -left-[31px] top-4 w-2.5 h-2.5 rounded-full bg-gold"/>
                  <div className="rounded-lg p-3 bg-gray-50">
                    <div className="text-xs font-semibold text-gray-500">{fmtTime(p.start_time)}</div>
                    <div className="font-medium">{p.activity}</div>
                    {p.speaker && <div className="text-[11px] text-gray-500">{p.speaker}</div>}
                  </div>
                </div>
              ))}

              {dayItems.length === 0 && (
                <p className="text-sm text-gray-400">No activities scheduled.</p>
              )}
            </div>
          </div>
        )
      })}
    </div>
  )
}

/* --------------------------------------------------------------- Attendance */

/**
 * The participant Attendance tab.
 *
 * EVERY MODE: the same session cards and the same QR / short-code check-in the
 * participant uses, through the same AttendanceService. A session offers
 * Check In whenever the server reports it Open.
 *
 * ONLINE events check in the same way: the organizer opens a session and
 * shows its QR during the meeting. The organizer may ALSO import the meeting
 * platform's report, which records attendance (matched by email) in its own
 * closed "Online Attendance" session; this tab shows those records too. The
 * guest never uploads anything — the import is the organizer's action.
 */
function GuestAttendance({ event: e, eventId }) {
  // EVERY MODE: the participant's own attendance screen, pointed at the guest
  // routes. Same session cards, same QR and short-code check-in, same
  // AttendanceService behind both. Online events used to get a read-only list
  // here, so a session the organizer opened during the meeting could not be
  // checked into; they now use the same workflow, with the attendance note
  // explaining the meeting-report path as well.
  return (
    <ParticipantAttendance
      eventId={eventId}
      enabled={e.enable_attendance !== false}
      api={guestAttendanceApi}
      statusFor={(s) => s.my_attendance?.status}
      /* The guest session list already carries the guest's own record, so
         whether they have checked out is known without a second request. */
      checkedOutFor={(s) => !!s.my_attendance?.check_out_time}
      note={e.event_mode === 'Online' ? e.attendance_note : undefined}
    />
  )
}

/* ------------------------------------------------------------------- Survey */

/**
 * The Survey tab ANSWERS THE SURVEY IN PLACE, exactly as the participant's
 * Survey tab does.
 *
 * It used to show a summary with an "Answer survey" button that navigated away
 * to a standalone page with its own header and its own copy of the form — which
 * is why the guest survey looked nothing like the participant survey. The form
 * is now the SAME COMPONENT the participant answers (components/SurveyAnswerForm),
 * rendered in this tab body, reading and posting through the guest routes.
 */
function GuestSurveyTab({ event: e, onDone }) {
  const surveyId = e.survey?.survey_id

  // The event payload already says whether a survey exists. The full question
  // set is a second, heavier read, so it is only fetched when there is one.
  const { data: survey, isLoading } = useQuery({
    queryKey: ['guest-survey', surveyId],
    queryFn: async () => (await guest.survey(surveyId)).data.data,
    enabled: !!surveyId,
    retry: false,
  })

  if (!e.survey) return (
    <div className="max-w-2xl">
      <h3 className="font-semibold mb-1">Evaluation</h3>
      <p className="text-sm text-gray-500">
        {e.end_datetime && new Date(e.end_datetime) > new Date()
          ? 'The evaluation opens after the event has finished.'
          : 'There is no evaluation survey for this event.'}
      </p>
    </div>
  )

  if (isLoading) return <p className="text-sm text-gray-400">Loading survey…</p>

  return (
    <SurveyAnswerForm
      survey={survey}
      surveyId={surveyId}
      api={guestSurveyApi}
      /* A guest has no organizer appeal route for survey access — that flow is
         a university one — so the locked state explains itself instead. */
      allowAccessRequest={false}
      onDone={onDone}
    />
  )
}

/* -------------------------------------------------------------- Certificate */

/**
 * Eligibility and the outstanding list come from CertificateService through the
 * guest endpoint. The requirement set is whatever the organizer configured —
 * nothing here assumes registration, attendance and survey are all required.
 */
function GuestCertificateTab({ event: e, eventId }) {
  // ParticipantCertificate renders nothing when the organizer has not enabled
  // certificates, which would leave this tab blank. The tab has to say
  // something, so the disabled case is answered here and the component handles
  // every case where a certificate actually exists.
  if (!e.certificate?.enabled) return (
    <div className="max-w-2xl">
      <h3 className="font-semibold mb-1">Certificate of Participation</h3>
      <p className="text-sm text-gray-500">
        The organizer has not enabled certificates for this event.
      </p>
    </div>
  )

  return (
    <div className="max-w-2xl">
      <p className="text-[11px] text-gray-500 mb-3">
        The certificate is issued in the name on your guest profile.
      </p>
      {/* The SAME component the participant sees, reading the SAME
          CertificateService through the guest route. The requirement matrix is
          whatever the organizer configured - nothing here assumes all three. */}
      <ParticipantCertificate eventId={eventId} api={guestCertificateApi} />
    </div>
  )
}
