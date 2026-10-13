import { describe, it, expect } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import {
  SummaryCards, AttendanceChart, RegistrationVsAttendance, SurveySummary, BarList,
} from './ReportAnalytics'

/**
 * The analytics display renders the server's figures and nothing else, and
 * never draws "not applicable" as a zero.
 */

const ANALYTICS = {
  registration: { applicable: true, registered: 5 },
  attendance: {
    applicable: true, session_count: 2, attended: 4, registered_attended: 3,
    attendance_rate: 60, attendance_rate_basis: 'registered participants with a Present or Late record, out of all registered participants',
    records_by_status: { Present: 4, Late: 1, Absent: 2, Excused: 1 },
    sessions: [
      { session_name: 'Morning', Present: 2, Late: 1, Absent: 1, Excused: 0 },
      { session_name: 'Afternoon', Present: 2, Late: 0, Absent: 1, Excused: 1 },
    ],
  },
  survey: {
    applicable: true, survey_count: 1, response_count: 3,
    overall_rating: { label: '4.33 / 5', normalised: false },
    questions: [
      { question: 'Overall', type: 'Rating', average: 3, scale: 5 },
      { question: 'Speaker', type: 'Rating', average: 9, scale: 10 },
      { question: 'Track', type: 'MultipleChoice', options: [{ option: 'A', count: 2 }, { option: 'B', count: 1 }] },
      { question: 'Comments', type: 'Text', text_response_count: 2 },
    ],
  },
}

const NONE = {
  registration: { applicable: false, registered: null, reason: 'Registration was not required for this event.' },
  attendance: { applicable: false, reason: 'Attendance was not taken for this event.' },
  survey: { applicable: false, reason: 'Surveys were not enabled for this event.' },
}

describe('summary cards', () => {
  it('shows the server figures', () => {
    render(<SummaryCards analytics={ANALYTICS} />)
    const cards = screen.getByTestId('summary-cards')
    expect(within(cards).getByText('5')).toBeTruthy()
    expect(within(cards).getByText('4')).toBeTruthy()
    expect(within(cards).getByText('60%')).toBeTruthy()
    expect(within(cards).getByText('3')).toBeTruthy()
  })

  it('says N/A with the reason, never 0, when a metric does not apply', () => {
    render(<SummaryCards analytics={NONE} />)
    const cards = screen.getByTestId('summary-cards')
    expect(within(cards).getAllByText('N/A')).toHaveLength(4)
    expect(within(cards).queryByText('0')).toBeNull()
    expect(within(cards).getByText(/registration was not required/i)).toBeTruthy()
  })

  it('no attendance rate without a registered total', () => {
    render(<SummaryCards analytics={{ ...ANALYTICS, attendance: { ...ANALYTICS.attendance,
      attendance_rate: null, attendance_rate_reason: 'Registration was not required, so there is no registered total to compare against.' } }} />)
    expect(screen.queryByText('60%')).toBeNull()
    expect(screen.getByText(/no registered total/i)).toBeTruthy()
  })
})

describe('charts use the report data', () => {
  it('attendance shows each session\'s own status counts (older versions without per-day figures) and the session table', () => {
    render(<AttendanceChart attendance={ANALYTICS.attendance} />)
    // No combined event-wide status chart.
    expect(screen.queryByRole('img', { name: /attendance records by status/i })).toBeNull()
    const charts = screen.getAllByRole('img').map((c) => c.getAttribute('aria-label'))
    expect(charts).toEqual(['Morning: 4 records - Present 2, Late 1, Absent 1, Excused 0',
                            'Afternoon: 4 records - Present 2, Late 0, Absent 1, Excused 1'])
    expect(screen.getByTestId('session-table')).toBeTruthy()
  })

  it('no chart at all when attendance does not apply', () => {
    render(<AttendanceChart attendance={NONE.attendance} />)
    expect(screen.queryByRole('img')).toBeNull()
    expect(screen.getByText(/attendance was not taken/i)).toBeTruthy()
  })

  it('registration vs attendance compares the two server figures', () => {
    render(<RegistrationVsAttendance registration={ANALYTICS.registration} attendance={ANALYTICS.attendance} />)
    expect(screen.getByRole('img').getAttribute('aria-label'))
      .toBe('Registration versus attendance: Registered 5, Registered and attended 3')
  })

  it('a rating bar is measured against its own scale', () => {
    const { container } = render(<BarList label="r" rows={[
      { label: 'Overall', value: 3, full: 5 }, { label: 'Speaker', value: 9, full: 10 }]} />)
    const bars = [...container.querySelectorAll('span[style]')].map((b) => b.style.width)
    expect(bars).toEqual(['60%', '90%'])
  })

  it('a zero draws no bar', () => {
    const { container } = render(<BarList label="z" rows={[{ label: 'Late', value: 0 }, { label: 'Present', value: 2 }]} />)
    expect(container.querySelectorAll('span[style]')).toHaveLength(1)
  })

  it('survey summary: rating, choices, and free text only as a count', () => {
    render(<SurveySummary survey={ANALYTICS.survey} />)
    expect(screen.getByText('4.33 / 5')).toBeTruthy()
    expect(screen.getByText(/2 written response\(s\)/)).toBeTruthy()
    expect(screen.getByText('Track')).toBeTruthy()
  })
})
