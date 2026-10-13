import { describe, it, expect } from 'vitest'
import { render, screen } from '@testing-library/react'
import { EventInfo, AttendanceChart } from './ReportAnalytics'

/** The report states the days sessions ran, and the total of attendance records. */
describe('event information: schedule', () => {
  const base = { title: 'Seminar', category: 'Seminar', event_mode: 'On-Ground', venue: 'Hall', organizer: 'O' }

  it('a two-day event shows its two-day date, with no extra row when sessions agree', () => {
    render(<EventInfo event={{ ...base, date_label: 'Aug 19-20, 2026',
      schedule: { session_dates: ['2026-08-19', '2026-08-20'], session_date_label: 'Aug 19-20, 2026', outside_event_dates: false } }} />)
    expect(screen.getByText('Aug 19-20, 2026')).toBeTruthy()
    expect(screen.queryByText('Sessions held')).toBeNull()
    expect(screen.queryByTestId('schedule-mismatch')).toBeNull()
  })

  it('a one-day event whose sessions ran on two days says so and asks for the dates to be corrected', () => {
    render(<EventInfo event={{ ...base, date_label: 'Aug 19, 2026',
      schedule: { session_dates: ['2026-08-19', '2026-08-20'], session_date_label: 'Aug 19-20, 2026', outside_event_dates: true } }} />)
    expect(screen.getByText('Sessions held')).toBeTruthy()
    expect(screen.getByText('Aug 19-20, 2026')).toBeTruthy()
    expect(screen.getByTestId('schedule-mismatch').textContent).toMatch(/outside the event’s recorded\s+date \(Aug 19, 2026\)/)
  })
})

describe('attendance chart: records versus people', () => {
  it('states the total number of records separately from attendees', () => {
    render(<AttendanceChart attendance={{ applicable: true, session_count: 2, record_count: 14, attended: 8,
      attended_every_session: 6, records_by_status: { Present: 12, Late: 2, Absent: 0, Excused: 0 },
      sessions: [{ session_name: 'Day 1', Present: 6, Late: 1, Absent: 0, Excused: 0, attended: 7 },
                 { session_name: 'Day 2', Present: 6, Late: 1, Absent: 0, Excused: 0, attended: 7 }] }} />)
    // Each session's own records and people; no combined 14-record headline.
    expect(screen.getAllByTestId('day-card-summary').map((c) => c.textContent))
      .toEqual(['7 attendance records · 7 people attended', '7 attendance records · 7 people attended'])
    expect(document.body.textContent).not.toMatch(/14 attendance records/)
    expect(document.body.textContent).toMatch(/8 attended at least one session; 6 attended\s+every session/)
  })
})
