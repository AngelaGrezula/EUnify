import React, { createContext, useCallback, useContext, useEffect, useState } from 'react'
import * as SecureStore from 'expo-secure-store'
import { guest } from '../api/endpoints'

/**
 * The guest session, held once for the whole guest area.
 *
 * The guest screens previously each read the token out of SecureStore for
 * every call, which meant four screens repeating the same async read and each
 * deciding for itself what to do when it came back empty. This mirrors what
 * AuthContext does for a university session: one place holds the token and the
 * profile, one place clears them on sign-out.
 *
 * Deliberately SEPARATE from AuthContext rather than folded into it. A guest
 * has no user record, no roles and no refresh token, and the two sessions are
 * stored under different keys precisely so one can never be mistaken for the
 * other.
 */
const GuestContext = createContext(null)

export const GUEST_TOKEN_KEY = 'eunify_guest_token'

/**
 * Did the SERVER reject this session, or did the request merely fail?
 *
 * 401 is an unusable token: expired, revoked, or never valid. 403 GUEST_ONLY /
 * GUEST_SUSPENDED is a guest the server will no longer serve. Everything else -
 * a timeout, an offline device, a 500 - says nothing about the session and must
 * not end it, because signing someone out over a dropped packet is its own bug.
 */
export function isSessionRejection(error) {
  const status = error?.response?.status
  if (status === 401) return true
  if (status !== 403) return false
  const code = error?.response?.data?.error?.code
  return code === 'GUEST_ONLY' || code === 'GUEST_SUSPENDED'
}

export function GuestProvider({ children }) {
  const [token, setToken]     = useState(null)
  const [profile, setProfile] = useState(null)
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    (async () => {
      try {
        const t = await SecureStore.getItemAsync(GUEST_TOKEN_KEY)
        if (t) {
          setToken(t)
          try {
            const { data } = await guest.me(t)
            setProfile(data.data)
          } catch (e) {
            // A REVOKED OR EXPIRED TOKEN IS NOT A SESSION, so it is dropped
            // rather than left as a half-signed-in state.
            //
            // BUT ONLY WHEN THE SERVER SAID SO. This used to discard the token
            // on ANY failure, so opening the app without signal - or against a
            // backend that was briefly down - destroyed a perfectly valid
            // session and the guest had to request a new one-time code by
            // email. A transient failure now leaves the token alone; the
            // profile is fetched again on the next screen that asks for it.
            if (isSessionRejection(e)) {
              await SecureStore.deleteItemAsync(GUEST_TOKEN_KEY)
              setToken(null)
            }
          }
        }
      } finally { setLoading(false) }
    })()
  }, [])

  /**
   * Begin a verified guest session.
   *
   * THE PROFILE COMES FROM THE VERIFY RESPONSE when the caller has it, because
   * /guest/verify already returns it alongside the token. Fetching it again
   * immediately afterwards added a second request that could fail on its own -
   * and when it did, the previous code set the profile to null while keeping
   * the token, which is precisely the half-signed-in state that renders as
   * "Guest" with every field blank. There is no longer a window in which a
   * session exists without the identity that came with it.
   */
  const signIn = useCallback(async (newToken, knownProfile = null) => {
    await SecureStore.setItemAsync(GUEST_TOKEN_KEY, newToken)
    setToken(newToken)
    if (knownProfile) { setProfile(knownProfile); return }
    try {
      const { data } = await guest.me(newToken)
      setProfile(data.data)
    } catch {
      // No identity means no usable session. Clearing it produces a real
      // signed-out state rather than a blank one.
      await SecureStore.deleteItemAsync(GUEST_TOKEN_KEY)
      setToken(null); setProfile(null)
    }
  }, [])

  /**
   * Drop the local session.
   *
   * Used when the SERVER has already rejected the token (expired, revoked, or
   * the guest suspended), so there is nothing to revoke - only local state to
   * clear. Clearing `token` is what returns the app to the unauthenticated
   * stack: RootNavigator selects the guest area on this value, so a session
   * that has ended can no longer leave the guest sitting on a blank account
   * screen inside an area they are no longer signed in to.
   */
  const endSession = useCallback(async () => {
    await SecureStore.deleteItemAsync(GUEST_TOKEN_KEY).catch(() => {})
    setToken(null)
    setProfile(null)
  }, [])

  const signOut = useCallback(async () => {
    // REVOKE FIRST, while the token still exists to revoke with. The server
    // deletes the access token, so the old token cannot be replayed afterwards;
    // clearing local state alone would leave a live session behind.
    try { if (token) await guest.logout(token) } catch { /* may already be revoked */ }
    await endSession()
  }, [token, endSession])

  const refreshProfile = useCallback(async () => {
    if (!token) return
    try {
      const { data } = await guest.me(token)
      setProfile(data.data)
    } catch (e) {
      // A REJECTED TOKEN IS THE END OF THE SESSION, not a failed refresh.
      // Anything else - a dropped connection, a timeout - leaves the last known
      // profile in place, so a moment without signal never blanks the identity.
      if (isSessionRejection(e)) await endSession()
    }
  }, [token, endSession])

  return (
    <GuestContext.Provider value={{ token, profile, loading, signIn, signOut,
                                    refreshProfile, endSession, isSessionRejection }}>
      {children}
    </GuestContext.Provider>
  )
}

export const useGuest = () => useContext(GuestContext) ?? {}
