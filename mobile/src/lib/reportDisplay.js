/**
 * EVENT REPORT DISPLAY RULES (mobile) — presentation of the server snapshot.
 *
 * Pure functions, no React, so they are testable with node --test. Every value
 * comes from the report's `analytics` as the API sent it; nothing is totalled
 * here. A metric the server marks { applicable: false } becomes 'N/A' with its
 * reason - never a 0, which would claim "nobody" where the truth is "not
 * measured".
 */

export const reportStatusLabel = (s) => (s === 'Finalized' ? 'Finalized · Approved' : s ?? '')

export const versionSourceLabel = (source) =>
  source === 'AIGenerated' ? 'Google Gemini draft (not yet reviewed)' : 'Organizer-saved'

/** The four headline figures: [{ label, value, hint }]. */
export function summaryCards(analytics) {
  const reg = analytics?.registration ?? {}
  const att = analytics?.attendance ?? {}
  const srv = analytics?.survey ?? {}
  const NA = 'N/A'
  return [
    { label: 'Registered', value: reg.applicable ? String(reg.registered) : NA,
      hint: reg.applicable ? null : reg.reason ?? null },
    { label: 'Attended', value: att.applicable ? String(att.attended) : NA,
      hint: att.applicable ? 'People with a Present or Late record' : att.reason ?? null },
    { label: 'Attendance rate',
      value: att.applicable && att.attendance_rate != null ? `${att.attendance_rate}%` : NA,
      hint: att.applicable ? (att.attendance_rate != null ? null : att.attendance_rate_reason ?? null) : att.reason ?? null },
    { label: 'Survey responses', value: srv.applicable ? String(srv.response_count) : NA,
      hint: srv.applicable ? srv.note ?? null : srv.reason ?? null },
  ]
}

/**
 * Bar rows with a 0-1 fill fraction. `full` measures a row against its own
 * scale (a rating out of 5 or 10); otherwise rows share the largest value.
 */
export function barRows(rows) {
  const max = Math.max(1, ...rows.map((r) => Number(r.value) || 0))
  return rows.map((r) => {
    const full = r.full > 0 ? r.full : max
    return { ...r, fraction: Math.min(1, (Number(r.value) || 0) / full) }
  })
}

/** Present / Late / Absent / Excused, or null when attendance does not apply. */
export function attendanceBars(attendance) {
  if (!attendance?.applicable) return null
  const s = attendance.records_by_status ?? {}
  return barRows(['Present', 'Late', 'Absent', 'Excused'].map((k) => ({ label: k, value: s[k] ?? 0 })))
}

/** Registered vs registered-and-attended, or null when either does not apply. */
export function registrationBars(registration, attendance) {
  if (!registration?.applicable || !attendance?.applicable) return null
  return barRows([
    { label: 'Registered', value: registration.registered },
    { label: 'Registered & attended', value: attendance.registered_attended ?? 0 },
  ])
}

/** The approved narrative as paragraphs. */
export const paragraphs = (text) =>
  String(text ?? '').split(/\n\s*\n/).map((p) => p.trim()).filter(Boolean)
