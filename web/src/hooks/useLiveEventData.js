import { useEffect, useRef } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { attendance } from '../api/endpoints'
import { useRealtimeConnected, useRealtimeRefresh } from './useRealtime'

/**
 * Live attendance data for the organizer's monitoring views.
 *
 * WEBSOCKET FIRST, POLLING ONLY AS A FALLBACK.
 *
 *   connected     -> the socket is the transport; NO recurring poll runs
 *   disconnected  -> a 10-second poll takes over
 *   reconnected   -> one catch-up refetch, then the poll stops again
 *
 * Two things were wrong before. The counters in the header refetched on a
 * push, but the ROSTER did not subscribe to anything at all - it had neither a
 * socket handler nor an interval, so the table sat still while the header moved
 * and only caught up when something else happened to invalidate it. And the
 * poll kept running at a one-minute "safety net" alongside a healthy socket,
 * which is the duplicate transport this was meant to remove.
 *
 * Both now hang off the SAME existing `attendance.updated` broadcast: one
 * subscription, one channel, no second realtime architecture and no second
 * timer. The message still carries ids only - the figures and the roster rows
 * are always refetched through the authorized endpoints.
 */
export const FALLBACK_POLL_MS = 10000

/** Queries that an attendance change makes stale. Kept together so the header
 *  and the roster can never again refresh on different schedules. */
export const liveQueryKeys = (sessionId) => [
  ['session-live', sessionId],
  ['records', sessionId],
]

export function useLiveEventData(sessionId, { enabled = true, intervalMs = FALLBACK_POLL_MS } = {}) {
  const connected = useRealtimeConnected()
  const qc        = useQueryClient()
  const active    = enabled && !!sessionId

  useRealtimeRefresh(sessionId ? `session.${sessionId}` : null, 'attendance.updated',
                     liveQueryKeys(sessionId), { enabled: active })

  // CATCH UP ON RECONNECT. While the socket was down the poll was covering us;
  // the moment it comes back the poll stops, so ask once for anything that
  // changed in the gap rather than waiting for the next push.
  const wasConnected = useRef(connected)
  useEffect(() => {
    if (active && connected && !wasConnected.current) {
      liveQueryKeys(sessionId).forEach((queryKey) => qc.invalidateQueries({ queryKey }))
    }
    wasConnected.current = connected
  }, [connected, active, sessionId, qc])

  return useQuery({
    queryKey: ['session-live', sessionId],
    queryFn: async () => (await attendance.live(sessionId)).data.data,
    enabled: active,
    // false, not a smaller number: a healthy socket needs no timer at all.
    refetchInterval: connected ? false : intervalMs,
    refetchIntervalInBackground: false,
  })
}
