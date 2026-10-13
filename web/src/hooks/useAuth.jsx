import { createContext, useContext, useEffect, useState } from 'react'
import { setAccessToken, setRefreshToken, getRefreshToken, clearSession,
         refreshSession, isUnauthorized, onSessionLost } from '../api/client'
import { auth } from '../api/endpoints'

const AuthContext = createContext(null)

export function AuthProvider({ children }) {
  const [user, setUser]       = useState(null)
  const [loading, setLoading] = useState(true)

  /**
   * On boot, exchange the stored refresh token for a live session.
   *
   * This used to POST /auth/refresh itself, outside the API client's
   * de-duplication - so it raced the interceptor, and under StrictMode raced
   * ITSELF. Because the backend revokes every session when a rotated token is
   * presented twice, that race signed the user out at random. It now goes
   * through refreshSession(), which guarantees one presentation per token.
   */
  useEffect(() => {
    let cancelled = false

    const boot = async () => {
      if (!getRefreshToken()) { setLoading(false); return }
      try {
        const data = await refreshSession()
        if (!cancelled) setUser(data.user)
      } catch (e) {
        // A refusal ends the session. Anything else - server restarting,
        // network down, timeout - says nothing about the session, so the
        // stored token is KEPT and the next load can use it.
        if (isUnauthorized(e)) clearSession()
      } finally {
        if (!cancelled) setLoading(false)
      }
    }
    boot()
    return () => { cancelled = true }
  }, [])

  // A genuinely dead session clears the user; <Protected> then routes to the
  // login screen. No window.location assignment, so a transient failure on a
  // background query can no longer wipe the screen the user is working on.
  useEffect(() => onSessionLost(() => setUser(null)), [])

  const login = async (email, password) => {
    const { data } = await auth.login({ email, password, device_label: navigator.userAgent.slice(0, 100) })
    setAccessToken(data.data.access_token)
    setRefreshToken(data.data.refresh_token)
    setUser(data.data.user)
    return data.data.user
  }

  const logout = async () => {
    try { await auth.logout(getRefreshToken()) } catch { /* logging out anyway */ }
    clearSession(); setUser(null)
  }

  const hasRole = (role) => !!user?.roles?.includes(role)

  return (
    <AuthContext.Provider value={{ user, setUser, loading, login, logout, hasRole }}>
      {children}
    </AuthContext.Provider>
  )
}

export const useAuth = () => useContext(AuthContext)
