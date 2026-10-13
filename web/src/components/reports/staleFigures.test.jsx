import { describe, it, expect } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { StaleFigures } from './ReportAnalytics'

/**
 * THE "FIGURES CHANGED" NOTICE NAMES WHAT MOVED.
 *
 * The server now compares every figure the report can state - per day, per
 * session, per question - so the notice must say which day, session or
 * question changed, grouped so it stays readable, without flooding the screen.
 */

const dayShift = [
  { metric: 'day:2026-08-19.d.records_by_status.Present', scope: 'day', label: 'Day 1 (Aug 19, 2026) — Present records', saved: 7, live: 8 },
  { metric: 'day:2026-08-19.d.records_by_status.Late', scope: 'day', label: 'Day 1 (Aug 19, 2026) — Late records', saved: 1, live: 0 },
  { metric: 'session:12.s.Present', scope: 'session', label: 'Session "Closing Workshop" (Aug 20, 2026) — Present records', saved: 5, live: 4 },
  { metric: 'question:9.q.average', scope: 'question', label: 'Question "Content" (survey "Workshop evaluation") — Average', saved: 4.5, live: 5 },
]

describe('stale figures notice', () => {
  it('names the exact day, session and question, grouped by scope', () => {
    render(<StaleFigures items={dayShift} />)
    const box = screen.getByTestId('stale-figures')
    expect(box.textContent).toContain('What changed (4)')
    expect(box.textContent).toContain('save it again before finalizing')
    const rows = within(box).getAllByTestId('figure-change')
    expect(rows.map((r) => r.dataset.scope)).toEqual(['day', 'day', 'session', 'question'])
    expect(box.textContent).toContain('Day 1 (Aug 19, 2026) — Present records: 7 → 8')
    expect(box.textContent).toContain('Session "Closing Workshop" (Aug 20, 2026) — Present records: 5 → 4')
    expect(box.textContent).toContain('Question "Content" (survey "Workshop evaluation") — Average: 4.5 → 5')
    for (const head of ['By day', 'By session', 'By question']) expect(box.textContent).toContain(head)
  })

  it('event-wide changes come first; older entries without a scope count as event-wide', () => {
    render(<StaleFigures items={[dayShift[0], { metric: 'attendance.attended', label: 'Attended', saved: 9, live: 10 }]} />)
    const rows = within(screen.getByTestId('stale-figures')).getAllByTestId('figure-change')
    expect(rows[0].textContent).toContain('Attended: 9 → 10')
    expect(rows[0].textContent).toContain('Event-wide')
  })

  it('a long list shows its first entries and offers the rest', async () => {
    const many = Array.from({ length: 12 }, (_, i) => ({
      metric: `session:${i}.s.Present`, scope: 'session', label: `Session "S${i}" — Present records`, saved: i, live: i + 1 }))
    render(<StaleFigures items={many} />)
    expect(screen.getAllByTestId('figure-change')).toHaveLength(8)
    await userEvent.setup().click(screen.getByRole('button', { name: 'Show all 12 changes' }))
    expect(screen.getAllByTestId('figure-change')).toHaveLength(12)
  })

  it('nothing is shown when nothing changed', () => {
    const { container } = render(<StaleFigures items={[]} />)
    expect(container.textContent).toBe('')
  })
})
