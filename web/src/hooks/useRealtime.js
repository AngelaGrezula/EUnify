import { useEffect, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { subscribe, realtimeStatus, onRealtimeStatus } from '../lib/realtime'

/** True while a WebSocket connection is actually open. */
export function useRealtimeConnected() {
  const [connected, setConnected] = useState(realtimeStatus() === 'connected')
  useEffect(() => onRealtimeStatus((s) => setConnected(s === 'connected')), [])
  return connected
}

/**
 * Refetch the given queries whenever `event` arrives on `channel`.
 *
 * The message is only a nudge: the data comes from the normal, authorized
 * query. With realtime switched off this subscribes to nothing.
 */
export function useRealtimeRefresh(channel, event, queryKeys, { enabled = true } = {}) {
  const qc = useQueryClient()
  const keys = JSON.stringify(queryKeys)

  useEffect(() => {
    if (!enabled || !channel) return undefined
    return subscribe(channel, event, () => {
      JSON.parse(keys).forEach((queryKey) => qc.invalidateQueries({ queryKey }))
    })
  }, [channel, event, keys, enabled, qc])
}
