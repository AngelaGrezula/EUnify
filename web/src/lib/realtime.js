import api, { apiBase, errorMessage } from '../api/client'

/**
 * LIVE UPDATES OVER WEBSOCKETS (Laravel Reverb, through Laravel Echo).
 *
 * OPTIONAL BY DESIGN. Everything in EUnify already works over plain HTTP; a
 * socket only tells an open screen "something changed - fetch again" sooner.
 * So:
 *   - with VITE_REVERB_APP_KEY unset, nothing is loaded and subscribe() is a
 *     no-op - screens keep their normal polling;
 *   - the socket libraries are imported lazily, only when configured;
 *   - a connection that drops or never opens just leaves polling in charge.
 *
 * Messages carry ids only. Data is always re-read through the authorized API,
 * so a channel never becomes a second way to read anything.
 *
 * Private channels are authorized at POST /api/broadcasting/auth with the same
 * bearer token as every other request (the api client adds it).
 */

const listeners = new Set()
let echoPromise = null
let warned = false
let status = 'disabled'   // disabled | connecting | connected | unavailable

/** The last reason a subscription was refused, for the screen to show once. */
let lastProblem = null
export const realtimeProblem = () => lastProblem

/**
 * A PLACEHOLDER IS NOT A CONFIGURATION.
 *
 * `.env.example` values copied verbatim (your_reverb_app_key, changeme, ...)
 * used to count as "configured", so the browser dialled a Reverb server that
 * was never started and pusher-js retried for ever - filling the console with
 * ERR_CONNECTION_REFUSED that looked like an application fault. Only a real
 * key turns realtime on; anything else leaves the app on HTTP polling.
 */
const PLACEHOLDER = /^(your[_-]|changeme|placeholder|xxx|reverb[_-]?app[_-]?key$)/i

export const realtimeConfigured = () => {
  const key = (import.meta.env.VITE_REVERB_APP_KEY ?? '').trim()
  return key !== '' && !PLACEHOLDER.test(key)
}

export const realtimeStatus = () => status

/** Be told when the connection state changes. Returns an unsubscribe function. */
export function onRealtimeStatus(fn) {
  listeners.add(fn)
  return () => listeners.delete(fn)
}

function setStatus(next) {
  if (status === next) return
  status = next
  listeners.forEach((fn) => { try { fn(next) } catch { /* a listener never breaks the socket */ } })
}

/**
 * POST /api/broadcasting/auth, derived from the API base (…/api/v1 -> …/api).
 *
 * Derived from the base the client ACTUALLY resolved, not from the raw
 * environment variable. Reading the variable here meant that when the client
 * fell back to a same-origin path - because the configured address was this
 * machine's loopback and the page was being served to a different device -
 * this one request still went to that loopback and failed on its own.
 */
export function authUrl(base = apiBase) {
  return String(base || '/api/v1').replace(/\/v\d+\/?$/, '') + '/broadcasting/auth'
}

/**
 * AUTHORIZE ONE PRIVATE CHANNEL.
 *
 * Exported so it can be tested without a browser or a socket, because this is
 * where the reported failure lived.
 *
 * Laravel answers a permitted subscription with a SIGNATURE:
 *     {"auth":"<app key>:<hmac of socket_id:channel>"}
 * Echo puts that string in the pusher:subscribe frame and Reverb verifies it.
 *
 * THE BUG: a backend running BROADCAST_CONNECTION=null answers 200 with an
 * EMPTY BODY - Laravel's NullBroadcaster::auth() is an empty method. This code
 * passed that straight to Echo, which sent
 *     {"event":"pusher:subscribe","data":{"channel":"private-session.2"}}
 * because JSON.stringify drops `auth: undefined`. Reverb had nothing to verify:
 *     Connection is unauthorized  /  Connection Closed
 * and the only visible symptom was a channel that never subscribed.
 *
 * A 200 without a signature is now a FAILURE. Nothing is ever subscribed with
 * a missing signature, and the server's own message (the backend sends a hint
 * naming the setting to change) is kept for the screen to show.
 */
export async function authorizeChannel(channelName, socketId, post = api.post) {
  let res
  try {
    res = await post(authUrl(), { socket_id: socketId, channel_name: channelName }, { baseURL: '' })
  } catch (e) {
    const detail = e?.response?.data?.error?.details?.hint
    lastProblem = detail ? `${errorMessage(e)} ${detail}` : errorMessage(e)
    throw new Error(lastProblem)
  }

  const data = res?.data
  if (!data || typeof data.auth !== 'string' || data.auth === '') {
    lastProblem =
      'The server accepted the live-updates request but returned no signature, '
      + 'so the subscription would be rejected. This usually means BROADCAST_CONNECTION '
      + 'is not set to a live driver on the backend.'
    throw new Error(lastProblem)
  }

  lastProblem = null
  return data
}

async function connect() {
  if (!realtimeConfigured()) return null
  if (echoPromise) return echoPromise

  setStatus('connecting')
  echoPromise = (async () => {
    try {
      const [{ default: Echo }, { default: Pusher }] = await Promise.all([
        import('laravel-echo'), import('pusher-js'),
      ])
      const env = import.meta.env
      const scheme = env.VITE_REVERB_SCHEME || 'http'
      const viaViteProxy = env.VITE_REVERB_VIA_VITE_PROXY === 'true'
      const pageUsesTLS = window.location.protocol === 'https:'
      const pagePort = Number(
        window.location.port || (pageUsesTLS ? 443 : 80)
      )

      console.log('[EUnify Reverb diagnostic]', {
        pageHost: window.location.hostname,
        pageProtocol: window.location.protocol,
        pagePort,
        viaViteProxy,
        envReverbHost: env.VITE_REVERB_HOST,
        envReverbPort: env.VITE_REVERB_PORT,
        envProxyFlag: env.VITE_REVERB_VIA_VITE_PROXY,
      })

      const echo = new Echo({
        broadcaster: 'reverb',
        Pusher,

        key: env.VITE_REVERB_APP_KEY,

        wsHost: viaViteProxy
          ? window.location.hostname
          : (env.VITE_REVERB_HOST || window.location.hostname),

        wsPort: viaViteProxy
          ? pagePort
          : Number(env.VITE_REVERB_PORT || 8080),

        wssPort: viaViteProxy
          ? pagePort
          : Number(env.VITE_REVERB_WSS_PORT || 443),

        forceTLS: viaViteProxy
          ? pageUsesTLS
          : scheme === 'https:',

        enabledTransports: ['ws', 'wss'],
        authorizer: (channel) => ({
          authorize: (socketId, callback) => {
            authorizeChannel(channel.name, socketId)
              .then((data) => callback(null, data))
              .catch((err) => callback(err, null))
          },
        }),
      })

      const conn = echo.connector?.pusher?.connection
      conn?.bind('connected', () => setStatus('connected'))
      // GIVE UP QUIETLY RATHER THAN RETRY FOR EVER. If the socket server is not
      // running, one failure is enough: we disconnect, say so once, and the
      // screens carry on polling. Without this pusher-js reconnects on a loop
      // and every attempt prints a console error.
      const giveUp = (why) => {
        setStatus('unavailable')
        try { echo.disconnect() } catch { /* already gone */ }
        if (!warned) { warned = true
          console.info(`EUnify: live updates unavailable (${why}); using periodic refresh instead.`) }
      }
      conn?.bind('unavailable',  () => giveUp('server unreachable'))
      conn?.bind('failed',       () => giveUp('connection failed'))
      conn?.bind('error',        () => giveUp('connection error'))
      return echo
    } catch {
      setStatus('unavailable')
      return null
    }
  })()
  return echoPromise
}

/**
 * Listen for `event` on the private `channel`. Returns an unsubscribe function.
 * Never throws: if realtime is off or broken the handler simply never fires,
 * and the caller's polling carries on.
 */
export function subscribe(channel, event, handler) {
  if (!realtimeConfigured() || !channel) return () => {}

  let cancelled = false
  let sub = null
  connect().then((echo) => {
    if (!echo || cancelled) return
    try {
      sub = echo.private(channel)
      sub.listen(`.${event}`, handler)
      // A REFUSED CHANNEL IS NOT A DEAD SOCKET. Previously nothing listened for
      // this, so an unauthorized subscription was invisible: the screen just
      // never updated. Report it once and fall back to polling for this
      // screen, WITHOUT tearing down a connection other channels may be using.
      sub.error?.((e) => {
        const why = lastProblem ?? e?.error ?? 'subscription refused'
        setStatus('unavailable')
        if (!warned) { warned = true
          console.info(`EUnify: live updates unavailable for ${channel} (${why}); using periodic refresh instead.`) }
      })
    } catch { /* stay on polling */ }
  })

  return () => {
    cancelled = true
    try { sub?.stopListening(`.${event}`, handler) } catch { /* ignore */ }
  }
}
