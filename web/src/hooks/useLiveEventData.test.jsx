import { describe, it, expect, vi, beforeEach } from 'vitest'
import { renderHook, waitFor, act } from '@testing-library/react'
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query'

/**
 * LIVE ATTENDANCE TRANSPORT: WEBSOCKET FIRST, POLLING AS THE FALLBACK.
 *
 *   - no socket   -> the 10-second poll carries the screen
 *   - connected   -> NO recurring poll at all; the socket is the transport
 *   - a push refreshes the HEADER AND THE ROSTER, which used to be on
 *     different schedules
 *   - reconnecting asks once for whatever changed while the socket was down
 */

let connected = false
let pushed = null
let statusListener = null
const subscribe = vi.fn((channel, event, handler) => { pushed = handler; return () => {} })
vi.mock('../lib/realtime', () => ({
  subscribe: (...a) => subscribe(...a),
  realtimeStatus: () => (connected ? 'connected' : 'disabled'),
  onRealtimeStatus: (fn) => { statusListener = fn; return () => { statusListener = null } },
}))
const live = vi.fn(async () => ({ data: { data: { present: 3 } } }))
vi.mock('../api/endpoints', () => ({ attendance: { live: (...a) => live(...a) } }))

const { useLiveEventData, FALLBACK_POLL_MS } = await import('./useLiveEventData')

const setup = () => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }) => <QueryClientProvider client={qc}>{children}</QueryClientProvider>
  const hook = renderHook(() => useLiveEventData(7), { wrapper })
  return { qc, hook }
}

const intervalOf = (qc) =>
  qc.getQueryCache().find({ queryKey: ['session-live', 7] }).options.refetchInterval

beforeEach(() => { subscribe.mockClear(); live.mockClear(); pushed = null; statusListener = null })

describe('useLiveEventData', () => {
  it('polls every 10 seconds when no socket is connected', async () => {
    connected = false
    const { qc } = setup()
    await waitFor(() => expect(live).toHaveBeenCalledTimes(1))
    expect(intervalOf(qc)).toBe(FALLBACK_POLL_MS)
    expect(FALLBACK_POLL_MS).toBe(10000)
  })

  it('runs NO recurring poll while the socket is healthy', async () => {
    connected = true
    const { qc } = setup()
    await waitFor(() => expect(live).toHaveBeenCalledTimes(1))
    expect(subscribe).toHaveBeenCalledWith('session.7', 'attendance.updated', expect.any(Function))
    // false, not a longer interval: a healthy socket needs no timer beside it.
    expect(intervalOf(qc)).toBe(false)
  })

  it('subscribes ONCE, not once per screen region', async () => {
    connected = true
    setup()
    await waitFor(() => expect(live).toHaveBeenCalledTimes(1))
    expect(subscribe).toHaveBeenCalledTimes(1)
  })

  it('a push refreshes the roster as well as the counters', async () => {
    connected = true
    // The roster is a real, mounted query, exactly as AttendanceModule renders
    // it - the bug was that nothing ever invalidated this key.
    const roster = vi.fn(async () => [])
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const wrapper = ({ children }) => <QueryClientProvider client={qc}>{children}</QueryClientProvider>
    renderHook(() => {
      useLiveEventData(7)
      useQuery({ queryKey: ['records', 7], queryFn: roster })
    }, { wrapper })

    await waitFor(() => expect(live).toHaveBeenCalledTimes(1))
    await waitFor(() => expect(roster).toHaveBeenCalledTimes(1))

    await act(async () => { pushed({ session_id: 7 }) })

    await waitFor(() => expect(live).toHaveBeenCalledTimes(2))     // header
    await waitFor(() => expect(roster).toHaveBeenCalledTimes(2))   // roster, same push
  })

  it('catches up once when the socket comes back', async () => {
    connected = false
    const { qc } = setup()
    await waitFor(() => expect(live).toHaveBeenCalledTimes(1))
    expect(intervalOf(qc)).toBe(FALLBACK_POLL_MS)

    connected = true
    await act(async () => { statusListener('connected') })

    await waitFor(() => expect(live).toHaveBeenCalledTimes(2))  // one catch-up read
    await waitFor(() => expect(intervalOf(qc)).toBe(false))     // and the poll stops
  })
})
