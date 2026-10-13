import { describe, it, expect } from 'vitest'
import { render, screen } from '@testing-library/react'
import { AttendanceChart, SummaryCards } from './reports/ReportAnalytics'

/**
 * "Checked In 9/10" (the selected session) beside "10 attended, 100%" (the
 * whole event): both screens now say which one they are counting.
 */

// Ten registered; each day recorded nine, a different person missing each day.
// (The Attendance tab no longer shows an event-wide line; see attendanceLabels.)

const ATTENDANCE = {
  applicable: true, session_count: 2, attended: 10, attended_every_session: 8,
  attended_basis: 'distinct participants with a Present or Late record in at least one session',
  registered_attended: 10, attendance_rate: 100,
  records_by_status: { Present: 14, Late: 4, Absent: 0, Excused: 0 },
  sessions: [
    { session_name: 'Day 1', Present: 7, Late: 2, Absent: 0, Excused: 0, attended: 9 },
    { session_name: 'Day 2', Present: 7, Late: 2, Absent: 0, Excused: 0, attended: 9 },
  ],
}

describe('Narrative Report: records versus people, per session and overall', () => {
  it('Attended is described as at least one session', () => {
    render(<SummaryCards analytics={{ registration: { applicable: true, registered: 10 },
      attendance: ATTENDANCE, survey: { applicable: false, reason: 'n/a' } }} />)
    expect(screen.getAllByText(/at least one session/i).length).toBeGreaterThan(0)
    expect(screen.getByText('100%')).toBeTruthy()
    // The rate states its denominator.
    expect(screen.getByText(/10 of 10 registered participants attended at least one session/)).toBeTruthy()
  })

  it('the session table shows each session\'s people (the Checked In figure)', () => {
    render(<AttendanceChart attendance={ATTENDANCE} />)
    const rows = screen.getByTestId('session-table').querySelectorAll('tbody tr')
    expect([...rows].map((r) => r.lastChild.textContent)).toEqual(['9', '9'])
    // Records stay records - per session (this fixture has no per-day figures),
    // never as one combined event-wide status chart that reads like people.
    expect(screen.queryByRole('img', { name: /attendance records by status/i })).toBeNull()
    expect(screen.getAllByTestId('day-card-summary').map((c) => c.textContent)).toEqual(
      ATTENDANCE.sessions.map((s) => `${(s.total ?? (s.Present + s.Late + s.Absent + s.Excused))} attendance records · ${s.attended} people attended`))
    expect(document.body.textContent).toMatch(/10 attended at least one session; 8 attended\s+every session/)
  })

  it('an older saved version without the field falls back to Present + Late', () => {
    const old = { ...ATTENDANCE, attended_every_session: undefined,
      sessions: ATTENDANCE.sessions.map(({ attended, ...r }) => r) }
    render(<AttendanceChart attendance={old} />)
    const rows = screen.getByTestId('session-table').querySelectorAll('tbody tr')
    expect([...rows].map((r) => r.lastChild.textContent)).toEqual(['9', '9'])
  })
})
