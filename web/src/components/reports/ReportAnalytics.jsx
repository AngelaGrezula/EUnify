import { useState } from 'react'
/**
 * EVENT REPORT ANALYTICS — presentation of the server's snapshot, nothing more.
 *
 * Every figure rendered here comes from the `analytics` object the API returns
 * (EventAnalyticsService on the server). Nothing is totalled, averaged or
 * derived in the browser, so the screen, the PDF and the Google Gemini draft
 * all show the same numbers.
 *
 * NOT APPLICABLE IS SAID, NEVER DRAWN AS ZERO. A metric the server marks
 * { applicable: false } renders its reason instead of a card value or a chart,
 * because an empty bar would claim "nobody" where the truth is "not measured".
 *
 * Charts are deliberately few and plain: single-series horizontal bars with
 * the value printed beside each bar (so colour never carries meaning on its
 * own), a hover title per bar, and the same figures available as a table.
 */

const BAR = '#8B2020'      // brand maroon (light step) - one hue per chart
const BAR_ALT = '#A67D1F'  // brand gold (dark step)
const BAR_SURVEY = '#2F6F4F'

export function NotApplicable({ block, children }) {
  return (
    <p className="text-sm text-gray-500 italic">
      {children ?? 'Not applicable'}{block?.reason ? ` — ${block.reason}` : ''}
    </p>
  )
}

/** Title / date / category / mode / venue. */
export function EventInfo({ event }) {
  if (!event) return null
  const venue = event.event_mode === 'Online'
    ? `Online${event.has_meeting_link ? ' (meeting link provided)' : ''}`
    : (event.venue || '—')
  // THE DAYS SESSIONS RAN, beside the event's dates - shown when they differ
  // (e.g. a two-day attendance schedule on an event recorded as one day), so
  // the report never presents one date while its sessions span two.
  const sched = event.schedule
  const showSessions = sched && sched.session_date_label && sched.session_date_label !== event.date_label
  const rows = [
    ['Event', event.title], ['Date', event.date_label],
    ...(showSessions ? [['Sessions held', sched.session_date_label]] : []),
    ['Category', event.category || '—'],
    ['Mode', event.event_mode || '—'], ['Venue', venue], ['Organizer', event.organizer || '—'],
  ]
  return (
    <>
      <dl className="grid grid-cols-[110px_1fr] gap-y-1.5 text-sm">
        {rows.map(([k, v]) => (
          <div key={k} className="contents">
            <dt className="text-gray-500">{k}</dt><dd>{v}</dd>
          </div>
        ))}
      </dl>
      {sched?.outside_event_dates && (
        <p className="mt-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded p-2"
           data-testid="schedule-mismatch">
          Attendance sessions were held on {sched.session_date_label}, outside the event&rsquo;s recorded
          date ({event.date_label}). Correct the event&rsquo;s start and end dates on the Details tab so
          the event, its sessions and this report agree.
        </p>
      )}
    </>
  )
}

/** The four headline figures. */
export function SummaryCards({ analytics }) {
  const reg = analytics?.registration ?? {}
  const att = analytics?.attendance ?? {}
  const srv = analytics?.survey ?? {}
  const na = <span className="text-gray-400 text-base font-medium">N/A</span>

  const cards = [
    ['Registered participants', reg.applicable ? reg.registered : na,
      reg.applicable ? null : reg.reason],
    ['Attended', att.applicable ? att.attended : na,
      att.applicable ? 'People with a Present or Late record in at least one session' : att.reason],
    ['Attendance rate', att.applicable && att.attendance_rate != null ? `${att.attendance_rate}%` : na,
      att.applicable ? (att.attendance_rate != null
        ? (att.registered_attended != null && reg.applicable
            ? `${att.registered_attended} of ${reg.registered} registered participants attended at least one session`
            : 'Registered participants who attended')
        : att.attendance_rate_reason)
                     : att.reason],
    ['Survey responses', srv.applicable ? srv.response_count : na,
      srv.applicable ? srv.note : srv.reason],
  ]

  return (
    <div className="grid grid-cols-2 md:grid-cols-4 gap-3" data-testid="summary-cards">
      {cards.map(([label, value, hint]) => (
        <div key={label} className="rounded-xl border p-4 text-center">
          <div className="text-2xl font-bold text-maroon tabular-nums">{value}</div>
          <div className="text-xs text-gray-600 mt-1">{label}</div>
          {hint && <div className="text-[10px] text-gray-400 mt-1 leading-tight">{hint}</div>}
        </div>
      ))}
    </div>
  )
}

/**
 * A single-series horizontal bar chart.
 * rows: [{ label, value, full? }] - `full` draws the bar against its own scale
 * (a 4.2 average on a 1-5 question fills 84%), otherwise against the largest value.
 */
export function BarList({ rows, color = BAR, label, format = (v) => v }) {
  const max = Math.max(1, ...rows.map((r) => Number(r.value) || 0))
  return (
    <div role="img" aria-label={`${label}: ${rows.map((r) => `${r.label} ${format(r.value)}`).join(', ')}`}
         className="space-y-1.5">
      {rows.map((r) => {
        const full = r.full > 0 ? r.full : max
        const pct = Math.min(100, ((Number(r.value) || 0) / full) * 100)
        return (
          <div key={r.label} className="grid grid-cols-[minmax(110px,38%)_1fr_48px] items-center gap-2 text-sm"
               title={`${r.label}: ${format(r.value)}${r.full ? ` of ${r.full}` : ''}`}>
            <span className="text-gray-700 truncate">{r.label}</span>
            <span className="h-3 bg-gray-100 rounded-sm overflow-hidden">
              {/* Zero draws nothing rather than a sliver that reads as "some". */}
              {pct > 0 && <span className="block h-full rounded-r" style={{ width: `${pct}%`, background: color }} />}
            </span>
            <span className="text-right tabular-nums font-semibold text-gray-800">{format(r.value)}</span>
          </div>
        )
      })}
    </div>
  )
}

const STATUS = ['Present', 'Late', 'Absent', 'Excused']
const STATUS_COLOR = { Present: '#2f6f4f', Late: '#c9a227', Absent: '#9b2c2c', Excused: '#7a7a8c' }

/**
 * ONE DAY'S ATTENDANCE, from that day's own session records.
 *
 * Records by status as one stacked bar - the parts of THAT DAY'S records,
 * labelled as records - and, separately, the distinct people who attended that
 * day. Nothing here is event-wide: the event's distinct attendees are in the
 * Summary above and are never the sum of these cards.
 */
function DayCard({ title, flagged, byStatus, records, attended, registered }) {
  const total = records ?? STATUS.reduce((n, k) => n + (byStatus?.[k] ?? 0), 0)
  return (
    <div className={`rounded-lg border p-3 ${flagged ? 'border-amber-300 bg-amber-50' : 'border-gray-200'}`}
         data-testid="day-card">
      <div className="text-xs font-semibold text-gray-800">{title}</div>
      {flagged && (
        <div className="text-[11px] text-amber-900" data-testid="day-card-outside">
          Outside the event&rsquo;s recorded dates &mdash; a data issue, not a scheduled day.
        </div>
      )}
      <div role="img" className="flex h-3 w-full rounded-sm overflow-hidden bg-gray-100 my-2"
           aria-label={`${title}: ${total} records - ${STATUS.map((k) => `${k} ${byStatus?.[k] ?? 0}`).join(', ')}`}>
        {total > 0 && STATUS.map((k) => (byStatus?.[k] ?? 0) > 0 && (
          <span key={k} style={{ width: `${((byStatus[k] ?? 0) / total) * 100}%`, background: STATUS_COLOR[k] }} />
        ))}
      </div>
      <div className="flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-gray-700 tabular-nums">
        {STATUS.map((k) => (
          <span key={k} className="flex items-center gap-1">
            <span className="inline-block w-2 h-2 rounded-sm" style={{ background: STATUS_COLOR[k] }} />{k} {byStatus?.[k] ?? 0}
          </span>
        ))}
      </div>
      <div className="mt-1.5 text-[11px] text-gray-600 tabular-nums" data-testid="day-card-summary">
        {total} attendance record{total === 1 ? '' : 's'} &middot;{' '}
        <b className="text-gray-800">{attended} {attended === 1 ? 'person' : 'people'} attended</b>
        {registered != null && <> (of {registered} registered)</>}
      </div>
    </div>
  )
}

/**
 * ATTENDANCE, DAY BY DAY - plus the day and session audit tables.
 *
 * The combined event-wide Present/Late/Absent/Excused bars are gone: across
 * several days they summed records from every session and read like distinct
 * people. Each day now shows its own figures; the event-wide distinct count
 * stays in the Summary. Older saved versions without per-day figures fall back
 * to one card per session.
 */
export function AttendanceChart({ attendance, registered = null }) {
  const hasDates = (attendance?.sessions ?? []).some((row) => row.date)
  if (!attendance?.applicable) return <NotApplicable block={attendance} />
  const days = attendance.daily?.length
    ? attendance.daily.map((d) => ({
        key: d.date, flagged: !!d.outside_event_dates || d.day == null,
        title: d.day != null ? `Day ${d.day} · ${d.date_label}` : d.date_label,
        byStatus: d.records_by_status, records: d.record_count, attended: d.attended }))
    : (attendance.sessions ?? []).map((row, i) => ({
        key: `s${i}`, flagged: false, title: row.session_name + (row.date ? ` · ${dayLabel(row.date)}` : ''),
        byStatus: row, records: row.total, attended: row.attended ?? ((row.Present ?? 0) + (row.Late ?? 0)) }))
  return (
    <div className="space-y-3">
      {days.length > 0 && (
        <div className="grid gap-2 sm:grid-cols-2" data-testid="daily-attendance">
          {days.map(({ key, ...d }) => <DayCard key={key} {...d} registered={registered} />)}
        </div>
      )}
      <p className="text-[11px] text-gray-500">
        Each card counts that day&rsquo;s own attendance records. A person present on several days appears
        on each of those days, but only once in &ldquo;Attended&rdquo; above, which counts people present or
        late in at least one session.
        {attendance.session_count > 1 && attendance.attended_every_session != null && (
          <> {attendance.attended} attended at least one session; {attendance.attended_every_session} attended
          every session.</>
        )}
        {attendance.attended_without_registration > 0 && (
          <> {attendance.attended_without_registration} of those attending had no active registration, so they
          count in &ldquo;Attended&rdquo; but not in the attendance rate.</>
        )}
      </p>
      {(attendance.daily ?? []).length > 1 && <DailyTable daily={attendance.daily} />}
      {(attendance.sessions ?? []).length > 1 && (
        <table className="w-full text-xs border" data-testid="session-table">
          <thead className="bg-gray-50 text-gray-500">
            <tr>{['Session', ...(hasDates ? ['Date'] : []), 'Present', 'Late', 'Absent', 'Excused', 'Attended'].map((h) =>
              <th key={h} className="px-2 py-1.5 text-left font-medium">{h}</th>)}</tr>
          </thead>
          <tbody>
            {attendance.sessions.map((row, i) => (
              <tr key={i} className="border-t">
                <td className="px-2 py-1.5">{row.session_name}</td>
                {hasDates && <td className="px-2 py-1.5 whitespace-nowrap">{row.date ? dayLabel(row.date) : '—'}</td>}
                {['Present', 'Late', 'Absent', 'Excused'].map((k) =>
                  <td key={k} className="px-2 py-1.5 tabular-nums">{row[k]}</td>)}
                {/* People in THIS session (Present + Late) - the Attendance
                    tab's "Checked In" for it. Older saved versions predate the
                    field, so it falls back to the same sum. */}
                <td className="px-2 py-1.5 tabular-nums">{row.attended ?? ((row.Present ?? 0) + (row.Late ?? 0))}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

/** "Aug 19, 2026" from a Y-m-d date, without a timezone shift. */
const dayLabel = (ymd) => {
  const [y, m, d] = ymd.split('-').map(Number)
  return new Date(Date.UTC(y, m - 1, d)).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' })
}

/**
 * DAY BY DAY, from the server's own per-date aggregation (attendance.daily):
 * each date's records by status and its distinct attendees. Shown when
 * sessions ran on more than one date, so a narrative's "Day 2" figure can be
 * checked against the day it names. Nothing is summed here.
 */
export function DailyTable({ daily }) {
  return (
    <table className="w-full text-xs border mb-3" data-testid="daily-table">
      <thead className="bg-gray-50 text-gray-500">
        <tr>{['Day', 'Date', 'Present', 'Late', 'Absent', 'Excused', 'Records', 'Attended'].map((h) =>
          <th key={h} className="px-2 py-1.5 text-left font-medium">{h}</th>)}</tr>
      </thead>
      <tbody>
        {daily.map((d) => (
          <tr key={d.date} className="border-t">
            <td className="px-2 py-1.5">{d.day != null ? `Day ${d.day}` : <span className="text-amber-800">Outside recorded dates</span>}</td>
            <td className="px-2 py-1.5 whitespace-nowrap">{d.date_label}</td>
            {['Present', 'Late', 'Absent', 'Excused'].map((k) =>
              <td key={k} className="px-2 py-1.5 tabular-nums">{d.records_by_status?.[k] ?? 0}</td>)}
            <td className="px-2 py-1.5 tabular-nums">{d.record_count}</td>
            <td className="px-2 py-1.5 tabular-nums">{d.attended}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

export function RegistrationVsAttendance({ registration, attendance }) {
  if (!registration?.applicable) return <NotApplicable block={registration} />
  if (!attendance?.applicable) return <NotApplicable block={attendance} />
  return (
    <div className="space-y-2">
      <BarList label="Registration versus attendance" color={BAR_ALT} rows={[
        { label: 'Registered', value: registration.registered },
        { label: 'Registered and attended', value: attendance.registered_attended ?? 0 },
      ]} />
      {attendance.attendance_rate_basis && (
        <p className="text-[11px] text-gray-500">Attendance rate: {attendance.attendance_rate_basis}.</p>
      )}
    </div>
  )
}

export function SurveySummary({ survey }) {
  if (!survey?.applicable) return <NotApplicable block={survey} />
  const ratings = (survey.questions ?? []).filter((q) => q.type === 'Rating' && q.average != null)
  const choices = (survey.questions ?? []).filter((q) => q.type === 'MultipleChoice')
  const texts   = (survey.questions ?? []).filter((q) => !['Rating', 'MultipleChoice'].includes(q.type))
  const r = survey.overall_rating

  return (
    <div className="space-y-4">
      <p className="text-sm">
        {survey.response_count} response(s) to {survey.survey_count} survey(s).
        {r && <> Overall average rating: <b>{r.label}</b>
          {r.normalised && <span className="text-amber-700"> (mixed 1–5 and 1–10 scales, normalised to 5)</span>}.</>}
        {survey.note && <span className="text-gray-500"> {survey.note}</span>}
      </p>
      {ratings.length > 0 && (
        <BarList label="Average rating per question" color={BAR_SURVEY}
                 rows={ratings.map((q) => ({ label: `${q.question} (out of ${q.scale})`, value: q.average, full: q.scale }))} />
      )}
      {choices.map((q) => (
        <div key={q.question}>
          <p className="text-sm font-medium mb-1">{q.question}</p>
          <BarList label={q.question} color={BAR_SURVEY}
                   rows={(q.options ?? []).map((o) => ({ label: o.option, value: o.count }))} />
        </div>
      ))}
      {texts.map((q) => (
        <p key={q.question} className="text-[11px] text-gray-500">
          {q.question}: {q.text_response_count ?? 0} written response(s) — read them on the survey
          results screen; they are not reproduced in the report.
        </p>
      ))}
    </div>
  )
}

/**
 * A DRAFT'S FIGURES MOVED SINCE ITS NARRATIVE WAS SAVED.
 *
 * The draft screen shows live figures; the narrative text was written against
 * the figures saved with the current version. The server lists the headline
 * figures that differ (stale_figures) so the organizer can regenerate or edit
 * the narrative before approving it. Nothing is recomputed here.
 */
const SCOPE_ORDER = ['event', 'day', 'session', 'survey', 'survey_run', 'question']
const SCOPE_TITLE = { event: 'Event-wide', day: 'By day', session: 'By session', survey: 'Survey',
                      survey_run: 'Survey', question: 'By question' }

/**
 * THE FIGURES THAT MOVED, as the server lists them: each one names its day,
 * session, survey or question ("Day 1 (Aug 19, 2026) - Present records: 7 -> 8").
 * Grouped by scope; a long list shows its first entries and offers the rest.
 */
export function FigureChanges({ items, initial = 8, testId = 'figure-changes' }) {
  const [all, setAll] = useState(false)
  if (!items || items.length === 0) return null
  const sorted = [...items].sort((x, y) =>
    SCOPE_ORDER.indexOf(x.scope ?? 'event') - SCOPE_ORDER.indexOf(y.scope ?? 'event'))
  const shown = all ? sorted : sorted.slice(0, initial)
  let lastTitle = null
  return (
    <div data-testid={testId}>
      <ul className="mt-1 list-none pl-0 space-y-0.5">
        {shown.map((f) => {
          const title = SCOPE_TITLE[f.scope ?? 'event'] ?? 'Other'
          const head = title !== lastTitle
          lastTitle = title
          return (
            <li key={f.metric} data-testid="figure-change" data-scope={f.scope ?? 'event'}>
              {head && <div className="font-semibold mt-1">{title}</div>}
              <span className="pl-3 block">{f.label}: {String(f.saved ?? '—')} &rarr; {String(f.live ?? '—')}</span>
            </li>
          )
        })}
      </ul>
      {sorted.length > initial && (
        <button type="button" className="mt-1 underline" onClick={() => setAll(!all)}>
          {all ? 'Show fewer' : `Show all ${sorted.length} changes`}
        </button>
      )}
    </div>
  )
}

export function StaleFigures({ items }) {
  if (!items || items.length === 0) return null
  return (
    <div className="mb-3 p-3 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-900"
         data-testid="stale-figures">
      <b>The event&rsquo;s figures changed after this narrative was saved.</b>{' '}
      Review the narrative and save it again before finalizing.
      <details className="mt-1"><summary className="cursor-pointer">What changed ({items.length})</summary>
        <FigureChanges items={items} />
      </details>
    </div>
  )
}
