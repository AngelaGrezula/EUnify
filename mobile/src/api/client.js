import axios from 'axios'
import * as SecureStore from 'expo-secure-store'

/**
 * Mobile API client.
 *
 * The refresh token is kept in SecureStore (Keychain on iOS, Keystore on
 * Android) rather than AsyncStorage, because it is a long-lived credential.
 * The access token is held in memory only and never persisted.
 */
const BASE = process.env.EXPO_PUBLIC_API_BASE_URL || 'http://10.0.2.2:8000/api/v1'
const REFRESH_KEY = 'eunify_refresh'

const api = axios.create({
  baseURL: BASE,
  headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  timeout: 15000,
})

let accessToken = null
export const setAccessToken = (t) => { accessToken = t }
export const saveRefreshToken = (t) => SecureStore.setItemAsync(REFRESH_KEY, t)
export const loadRefreshToken = () => SecureStore.getItemAsync(REFRESH_KEY)
export const clearSession = async () => {
  accessToken = null
  await SecureStore.deleteItemAsync(REFRESH_KEY).catch(() => {})
}

api.interceptors.request.use((config) => {
  if (accessToken) config.headers.Authorization = `Bearer ${accessToken}`
  return config
})

let onSessionLost = () => {}
export const setSessionLostHandler = (fn) => { onSessionLost = fn }

/** The server actually said "no": 401/403 to the refresh itself. */
export class AuthUnauthorized extends Error {}

/**
 * Only a refusal ends a session. A dropped connection, a timeout or a 502 says
 * nothing about whether the session is still valid, so it must not sign anyone
 * out - on a phone those are constant.
 */
export const isUnauthorized = (e) =>
  e instanceof AuthUnauthorized || e?.response?.status === 401 || e?.response?.status === 403

/**
 * ONE REFRESH AT A TIME, FOR THE WHOLE APP.
 *
 * The backend rotates refresh tokens and treats a second presentation of an
 * already-rotated token as theft, revoking every session the user has. Both the
 * interceptor below and AuthContext's boot used to POST /auth/refresh directly,
 * so two of them could present the same stored token and get the user signed
 * out of everything - including the web app. Every refresh now shares this one
 * in-flight promise, so a stored token is presented exactly once.
 */
let refreshing = null

export function refreshSession() {
  if (refreshing) return refreshing

  refreshing = (async () => {
    const refresh = await loadRefreshToken()
    if (!refresh) throw new AuthUnauthorized('No stored session.')

    const { data } = await axios.post(`${BASE}/auth/refresh`, { refresh_token: refresh })
    // Store the rotated pair before the slot is released.
    setAccessToken(data.data.access_token)
    await saveRefreshToken(data.data.refresh_token)
    return data.data
  })().finally(() => { refreshing = null })

  return refreshing
}

api.interceptors.response.use(
  (r) => r,
  async (error) => {
    const original = error.config
    // #20 - same guard as web: do not refresh-and-replay the auth endpoints.
    const isAuthEndpoint = /\/auth\/(login|refresh|activate|forgot-password|reset-password|guest-access)$/
      .test(original?.url || '')

    if (error.response?.status === 401 && !isAuthEndpoint && !original._retried) {
      original._retried = true
      try {
        const fresh = await refreshSession()
        original.headers.Authorization = `Bearer ${fresh.access_token}`
        return api(original)
      } catch (e) {
        // Keep the stored token unless the server refused it, so a tunnel or a
        // dropped signal does not cost the user their session.
        if (isUnauthorized(e)) {
          await clearSession()
          onSessionLost()
        }
      }
    }
    return Promise.reject(error)
  }
)

export const errorMessage = (e) =>
  e?.response?.data?.error?.message || e?.message || 'Something went wrong.'
export const errorCode = (e) => e?.response?.data?.error?.code

export default api
