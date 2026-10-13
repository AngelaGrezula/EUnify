import axios from 'axios'

/**
 * One axios instance for the whole app.
 *
 * Token model (matches the backend):
 *   access token  - 15 minutes, held in memory only
 *   refresh token - 30 days, rotated on every use
 *
 * The interceptor below transparently refreshes an expired access token and
 * replays the original request, so screens never handle a 401 themselves.
 */
/**
 * WHERE THE API IS, SEEN FROM THE DEVICE RUNNING THE PAGE.
 *
 * `VITE_API_BASE_URL` is inlined by Vite when the page is served or built, so
 * whatever it says is what EVERY browser is told - including one on somebody
 * else's phone. The setup guide has always set it to
 *
 *     VITE_API_BASE_URL=http://127.0.0.1:8000/api/v1
 *
 * which is correct on the developer's own machine and WRONG anywhere else:
 * 127.0.0.1 means "this device", so a phone reaching the site through a tunnel
 * sent its login to its own loopback, where nothing is listening. The page
 * itself loaded (that comes from the tunnel); only the API calls went nowhere,
 * and axios reports a request that never got a response as "Network Error".
 *
 * There is a second, independent reason the same value cannot work over a
 * tunnel: the tunnel serves https, and a browser blocks an http request made
 * from an https page as mixed content before it sends anything at all.
 *
 * So an absolute loopback address is honoured ONLY when the page is itself
 * being served from loopback. Otherwise the app falls back to the SAME-ORIGIN
 * path, which is what the Vite dev proxy ('/api' -> 127.0.0.1:8000) and any
 * real deployment behind one web server already serve. Same origin also means
 * there is no cross-origin request to authorise, so CORS stops being involved.
 *
 * Nothing about authentication changes: the API is bearer-token only, there is
 * no cookie, no CSRF token and no credentialed request to protect.
 *
 * @param env  an import.meta.env-shaped object
 * @param loc  a window.location-shaped object
 */
export function resolveApiBase(env = {}, loc = undefined) {
  const SAME_ORIGIN = '/api/v1'
  const configured = String(env.VITE_API_BASE_URL ?? '').trim()

  if (!configured) return SAME_ORIGIN
  // Already relative: same origin, which is what we want anyway.
  if (configured.startsWith('/')) return configured
  if (!loc) return configured

  let url
  try { url = new URL(configured) } catch { return SAME_ORIGIN }

  const loopback = (host) =>
    host === 'localhost' || host === '127.0.0.1' || host === '0.0.0.0'
    || host === '[::1]' || host === '::1' || host.endsWith('.localhost')

  const pageIsLoopback = loopback(String(loc.hostname ?? ''))

  // An address on THIS device, given to a browser that is not on this device.
  if (loopback(url.hostname) && !pageIsLoopback) return SAME_ORIGIN

  // http from an https page is blocked as mixed content, whatever the host.
  if (url.protocol === 'http:' && String(loc.protocol ?? '') === 'https:') return SAME_ORIGIN

  return configured
}

const api = axios.create({
  baseURL: resolveApiBase(
    import.meta.env,
    typeof window === 'undefined' ? undefined : window.location,
  ),
  headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
})

/** The base actually in use, so realtime.js derives its URL from the same one. */
export const apiBase = api.defaults.baseURL

let accessToken = null
const REFRESH_KEY = 'eunify_refresh'

export const setAccessToken = (t) => { accessToken = t }
export const getRefreshToken = () => localStorage.getItem(REFRESH_KEY)
export const setRefreshToken = (t) =>
  t ? localStorage.setItem(REFRESH_KEY, t) : localStorage.removeItem(REFRESH_KEY)

export const clearSession = () => { accessToken = null; setRefreshToken(null) }

api.interceptors.request.use((config) => {
  if (accessToken) config.headers.Authorization = `Bearer ${accessToken}`
  return config
})

/**
 * WHY USERS WERE BEING KICKED OUT AT RANDOM.
 *
 * The backend rotates refresh tokens and detects reuse: presenting a token that
 * has already been rotated away means two parties hold it, so AuthService
 * revokes EVERY session for that user. That is correct and stays exactly as it
 * is - it is the client's job not to present the same token twice.
 *
 * It was presenting it twice. The interceptor de-duplicated concurrent
 * refreshes with a local variable, but AuthProvider's boot called
 * POST /auth/refresh DIRECTLY, outside that guard. So two refreshes could run
 * against the same stored token - and under React StrictMode the boot effect
 * runs twice on every mount, which makes it two on purpose. The loser presented
 * a token the winner had just rotated away, the backend read that as theft, and
 * every session the user had anywhere was revoked. It looked random because it
 * depended on which request landed first.
 *
 * refreshSession() is now the ONLY way this app refreshes. Every caller shares
 * one in-flight promise, so one stored token is presented exactly once.
 */
/** The server actually said "no": 401/403 to the refresh itself. */
export class AuthUnauthorized extends Error {}

let refreshing = null

export function refreshSession() {
  if (refreshing) return refreshing

  const token = getRefreshToken()
  if (!token) return Promise.reject(new AuthUnauthorized('No stored session.'))

  refreshing = api.post('/auth/refresh', { refresh_token: token })
    .then(({ data }) => {
      // Store the rotated pair BEFORE releasing the slot, so a caller that
      // arrives the moment this resolves cannot read the superseded token.
      setAccessToken(data.data.access_token)
      setRefreshToken(data.data.refresh_token)
      return data.data
    })
    .finally(() => { refreshing = null })

  return refreshing
}

/**
 * Did this failure mean the session is invalid, or only that we could not ask?
 *
 * A dropped connection, a timeout, a restarting dev server or a 502 says
 * nothing about whether the session is still good, so it must NOT sign anyone
 * out. Only an answer from the server that the credentials are not accepted
 * does that.
 */
export const isUnauthorized = (e) =>
  e instanceof AuthUnauthorized || e?.response?.status === 401 || e?.response?.status === 403

/**
 * Notified only when the session is genuinely gone, so React can route to the
 * login screen itself. The old code assigned window.location.href, which threw
 * away every open screen - including when the cause was a transient failure on
 * a background poll.
 */
const sessionLostListeners = new Set()
export const onSessionLost = (fn) => { sessionLostListeners.add(fn); return () => sessionLostListeners.delete(fn) }
const sessionLost = () => { clearSession(); sessionLostListeners.forEach((fn) => { try { fn() } catch { /* never break the caller */ } }) }

api.interceptors.response.use(
  (r) => r,
  async (error) => {
    const original = error.config
    const status = error.response?.status

    // #20 - never run the refresh-and-replay path for the auth endpoints
    // themselves. A failed login returning 401 used to trigger an extra
    // /auth/refresh AND a replayed /auth/login, so a single mistyped password
    // consumed up to three of the five allowed attempts and users hit
    // "Too many attempts" during ordinary use. Brute-force protection is
    // unchanged; the client simply stops amplifying each attempt.
    const isAuthEndpoint = /\/auth\/(login|refresh|activate|forgot-password|reset-password|guest-access)$/
      .test(original?.url || '')

    if (status === 401 && !isAuthEndpoint && !original._retried && getRefreshToken()) {
      original._retried = true
      try {
        const fresh = await refreshSession()
        original.headers.Authorization = `Bearer ${fresh.access_token}`
        return api(original)
      } catch (e) {
        // Only a real refusal ends the session. A network failure leaves the
        // stored token alone so the next attempt - or a reload - recovers it.
        if (isUnauthorized(e)) sessionLost()
        return Promise.reject(e)
      }
    }
    return Promise.reject(error)
  }
)

/** Every backend error uses the same envelope, so unwrap it in one place. */
/**
 * A readable message for any failure.
 *
 * 413 is handled explicitly because it is the one status the APPLICATION never
 * sends: the web server or PHP rejects an oversized body before Laravel runs,
 * so the response is the proxy's HTML error page and there is no
 * error.message to read. Falling through would surface axios's
 * "Request failed with status code 413", which tells an organizer nothing about
 * what to do. See deploy/uploads.md for the server limits involved.
 */
export const errorMessage = (e) => {
  if (e?.response?.status === 413) {
    return e?.response?.data?.error?.message
        || 'That file is too large for the server to accept. '
         + 'Please use a smaller file, or ask your administrator to raise the upload limit.'
  }

  return e?.response?.data?.error?.message || e?.message || 'Something went wrong.'
}
export const errorCode = (e) => e?.response?.data?.error?.code
export const errorDetails = (e) => e?.response?.data?.error?.details

export default api
