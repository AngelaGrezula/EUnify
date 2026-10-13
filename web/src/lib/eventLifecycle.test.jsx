import { describe, it, expect } from 'vitest'
import { render, screen } from '@testing-library/react'
import { isEventPast, eventStatusDisplay, attendanceOutcome } from './eventLifecycle'
import EventCard, { EventStatusPill, AttendanceOutcomeBadge } from '../components/EventCard'

/**
 * C — CARD AND DETAILS AGREE ABOUT A FINISHED EVENT, on the web.
 *
 * The cases below are the SAME cases mobile/src/lib/participationStatus.test.mjs
 * pins for its copy of the rule, so the two clients cannot drift apart.
 */

const hourAgo = () => new Date(Date.now() - 3600_000).toISOString()
const inHours = () => new Date(Date.now() + 3 * 3600_000).toISOString()

describe('eventStatusDisplay — parity with the mobile rule', () => {
  it('end passed, still stored Ongoing: ENDED, not live', () => {
    expect(eventStatusDisplay({ event_status: 'Ongoing', end_datetime: hourAgo() }))
      .toEqual({ past: true, live: false, label: 'ENDED' })
  })

  it('end passed, still stored Published: ENDED', () => {
    expect(eventStatusDisplay({ event_status: 'Published', end_datetime: hourAgo() }).label).toBe('ENDED')
  })

  it('genuinely running Ongoing is untouched and live', () => {
    expect(eventStatusDisplay({ event_status: 'Ongoing', end_datetime: inHours() }))
      .toEqual({ past: false, live: true, label: 'ONGOING' })
  })

  it('declared finishes keep their own words', () => {
    for (const st of ['Completed', 'Cancelled', 'Archived']) {
      expect(eventStatusDisplay({ event_status: st, end_datetime: inHours() }))
        .toEqual({ past: true, live: false, label: st.toUpperCase() })
    }
  })

  it('upcoming Published is untouched; no end time is not past', () => {
    expect(eventStatusDisplay({ event_status: 'Published', end_datetime: inHours() }).label).toBe('PUBLISHED')
    expect(isEventPast({ event_status: 'Published', end_datetime: null })).toBe(false)
  })
})

describe('attendanceOutcome — the server fact, never inferred', () => {
  const past = { event_status: 'Ongoing', end_datetime: hourAgo() }

  it('past + my_attended true is ATTENDED; false is NOT_ATTENDED', () => {
    expect(attendanceOutcome({ ...past, my_attended: true })).toBe('ATTENDED')
    expect(attendanceOutcome({ ...past, my_attended: false })).toBe('NOT_ATTENDED')
  })

  it('past with attendance not applicable (null) is neither', () => {
    expect(attendanceOutcome({ ...past, my_attended: null })).toBeNull()
    expect(attendanceOutcome({ ...past })).toBeNull()
  })

  it('an event still running has no outcome, even with a record', () => {
    expect(attendanceOutcome({ event_status: 'Ongoing', end_datetime: inHours(), my_attended: true })).toBeNull()
  })

  it('registration never implies attendance', () => {
    expect(attendanceOutcome({ ...past, registered: true, is_registered: true, my_attended: false }))
      .toBe('NOT_ATTENDED')
  })
})

describe('the pill and the card', () => {
  const finished = { event_id: 1, title: 'Seminar', event_mode: 'On-Ground',
                     event_status: 'Ongoing', start_datetime: hourAgo(), end_datetime: hourAgo(),
                     my_attended: true }

  it('participant/guest card and details pill agree: ENDED, not ONGOING', () => {
    render(<>
      <EventCard event={finished} effectiveStatus />
      <div data-testid="header"><EventStatusPill event={finished} effective /></div>
    </>)
    expect(screen.getAllByText('ENDED')).toHaveLength(2)
    expect(screen.queryByText('ONGOING')).toBeNull()
  })

  it('staff card keeps the stored status it manages', () => {
    render(<EventCard event={finished} />)
    expect(screen.getByText('ONGOING')).toBeTruthy()
    expect(screen.queryByText('ENDED')).toBeNull()
  })

  it('a genuinely running event still reads ONGOING for participants', () => {
    render(<EventStatusPill event={{ ...finished, end_datetime: inHours() }} effective />)
    expect(screen.getByText('ONGOING')).toBeTruthy()
  })

  it('outcome badge: ATTENDED / NOT ATTENDED / nothing', () => {
    const { rerender, container } = render(<AttendanceOutcomeBadge event={finished} />)
    expect(screen.getByText('ATTENDED')).toBeTruthy()
    rerender(<AttendanceOutcomeBadge event={{ ...finished, my_attended: false }} />)
    expect(screen.getByText('NOT ATTENDED')).toBeTruthy()
    rerender(<AttendanceOutcomeBadge event={{ ...finished, my_attended: null }} />)
    expect(container.textContent).toBe('')
  })
})
