import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { FAB_SIZE_REM, FAB_OFFSET_REM, FAB_CLEARANCE_REM } from './FloatingCreateButton'

/**
 * THE GOLD "+" NEVER SITS ON THE PAGINATION.
 *
 * The button is fixed to the viewport's bottom-right corner; the Events list
 * ends with right-aligned "Previous / Next". The real pages are rendered here
 * (only the API is stubbed) and the guarantee is checked as layout facts:
 *   - the page ends with a clearance spacer AFTER its last controls,
 *   - that spacer is taller than the corner the button occupies
 *     (its offset + its size), so at the end of the page the controls sit
 *     above the button at any viewport width,
 *   - the button and its offsets honour the device safe-area insets,
 *   - and no page carries its own ad-hoc fixed "+" button without that space.
 */

const list = vi.fn()
vi.mock('../api/endpoints', () => ({
  events: {
    list: (...a) => list(...a),
    reference: vi.fn(async () => ({ data: { data: { categories: [], venues: [], classifications: [], departments: [] } } })),
    calendar: vi.fn(async () => ({ data: { data: [] } })),
    respondCollaboration: vi.fn(),
  },
  notifications: { list: vi.fn(async () => ({ data: { data: [] } })) },
  config: { get: vi.fn(async () => ({ data: { data: {} } })) },
}))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e), errorCode: () => null, default: {} }))
vi.mock('../hooks/useAuth', () => ({
  useAuth: () => ({ user: { user_id: 7, roles: ['Organizer'] }, hasRole: (r) => r === 'Organizer' }),
}))
vi.mock('../hooks/useRealtime', () => ({ useRealtimeConnected: () => true, useRealtimeRefresh: () => {}, useRealtime: () => {} }))

const { default: EventList } = await import('../pages/organizer/EventList')
const { default: Dashboard } = await import('../pages/organizer/Dashboard')

const event = (id) => ({
  event_id: id, title: `Event ${id}`, event_status: 'Published', event_mode: 'On-Ground', category: 'Seminar',
  start_datetime: new Date(Date.now() + 86400000).toISOString(), end_datetime: new Date(Date.now() + 90000000).toISOString(),
  is_owner: true, can_participate: false, registered_count: 0, attachments: [],
})

const page = (node) => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <MemoryRouter>{node}</MemoryRouter>
  </QueryClientProvider>)

const remOf = (css) => Number(/calc\(([\d.]+)rem/.exec(css)?.[1])

beforeEach(() => {
  list.mockReset()
  list.mockResolvedValue({ data: { data: Array.from({ length: 10 }, (_, i) => event(i + 1)),
    meta: { current_page: 1, last_page: 3, total: 25, per_page: 10, from: 1, to: 10 } } })
})

describe('Events list: pagination and the create button', () => {
  it('the page ends with room for the button after Previous / Next', async () => {
    page(<EventList />)
    const pagination = await screen.findByTestId('pagination')
    const next = screen.getByRole('button', { name: /next/i })
    const clearance = screen.getByTestId('fab-clearance')
    const fab = screen.getByTestId('create-fab')

    // Order on the page: the controls, then the reserved space, then the (fixed) button.
    expect(pagination.compareDocumentPosition(clearance) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(next.compareDocumentPosition(clearance) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    // Nothing interactive after the spacer except the button itself.
    let el = clearance.nextElementSibling
    expect(el).toBe(fab)
    expect(fab.contains(next)).toBe(false)

    // The spacer is taller than the corner the button covers.
    const bottom = remOf(fab.style.bottom)
    expect(bottom).toBe(FAB_OFFSET_REM)
    expect(remOf(clearance.style.height)).toBe(FAB_CLEARANCE_REM)
    expect(FAB_CLEARANCE_REM).toBeGreaterThan(bottom + FAB_SIZE_REM)
    // Safe-area insets are part of both the offsets and the reserved space.
    for (const css of [fab.style.bottom, fab.style.right, clearance.style.height]) {
      expect(css).toContain('safe-area-inset-')     // jsdom reorders env() inside calc()
    }
    // Still the same button: same look, same action, an accessible name.
    expect(fab.className).toMatch(/fixed .*w-14 h-14 rounded-full bg-gold/)
    expect(fab.getAttribute('aria-label')).toBe('Create event')
    expect(next.disabled).toBe(false)
  })
})

describe('Dashboard: the same button, the same room', () => {
  it('reserves the corner at the end of the page too', async () => {
    page(<Dashboard />)
    const fab = await screen.findByTestId('create-fab')
    const clearance = screen.getByTestId('fab-clearance')
    expect(clearance.nextElementSibling).toBe(fab)
    expect(remOf(clearance.style.height)).toBeGreaterThan(remOf(fab.style.bottom) + FAB_SIZE_REM)
  })
})

describe('no page carries an ad-hoc fixed "+" without the reserved space', () => {
  it('every fixed bottom-right round button is the shared component', () => {
    const root = join(dirname(fileURLToPath(import.meta.url)), '..')
    const walk = (d) => readdirSync(d).flatMap((f) => {
      const p = join(d, f)
      return statSync(p).isDirectory() ? walk(p) : (/\.jsx$/.test(f) && !/\.test\.jsx$/.test(f) ? [p] : [])
    })
    const offenders = walk(root).filter((p) => !p.endsWith('FloatingCreateButton.jsx'))
      .filter((p) => /className="[^"]*\bfixed\b[^"]*\bbottom-\d+[^"]*\brounded-full\b/.test(readFileSync(p, 'utf8')))
    expect(offenders).toEqual([])
  })
})
