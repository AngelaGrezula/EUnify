import React, { createContext, useContext, useEffect, useState } from 'react'
import { setAccessToken, saveRefreshToken, loadRefreshToken, clearSession,
         setSessionLostHandler, refreshSession, isUnauthorized } from '../api/client'
import { auth } from '../api/endpoints'

const AuthContext = createContext(null)

export function AuthProvider({ children }) {
  const [user, setUser]       = useState(null)
  const [loading, setLoading] = useState(true)

  /**
   * Restore the session on launch through the client's single-flight refresh.
   *
   * This used to POST /auth/refresh itself, which could race the interceptor's
   * own refresh over the same stored token. The backend revokes every session
   * when a rotated token is presented twice, so that race signed the user out
   * of the phone AND the web app at random.
   */
  useEffect(() => {
    let cancelled = false
    setSessionLostHandler(() => setUser(null))
    ;(async () => {
      if (!(await loadRefreshToken())) { setLoading(false); return }
      try {
        const data = await refreshSession()
        if (!cancelled) setUser(data.user)
      } catch (e) {
        // Offline or the server is unreachable? Keep the stored token; the
        // next launch can still use it. Only a refusal clears it.
        if (isUnauthorized(e)) await clearSession()
      } finally {
        if (!cancelled) setLoading(false)
      }
    })()
    return () => { cancelled = true }
  }, [])

  const login = async (email, password) => {
    const { data } = await auth.login({ email, password, device_label: 'EUnify Mobile' })
    setAccessToken(data.data.access_token)
    await saveRefreshToken(data.data.refresh_token)
    setUser(data.data.user)
    return data.data.user
  }

  const logout = async () => {
    const refresh = await loadRefreshToken()
    try { await auth.logout(refresh) } catch {}
    await clearSession()
    setUser(null)
  }

  return (
    <AuthContext.Provider value={{ user, loading, login, logout }}>
      {children}
    </AuthContext.Provider>
  )
}

export const useAuth = () => useContext(AuthContext)
