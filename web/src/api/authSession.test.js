import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

/**
 * WHY THE USER WAS BEING SIGNED OUT AT RANDOM.
 *
 * The backend rotates refresh tokens and revokes EVERY session for a user when
 * an already-rotated token is presented again (AuthService::refresh - reuse
 * detection). That is deliberate, and these tests do not touch it.
 *
 * The client was presenting the same token twice: AuthProvider's boot called
 * POST /auth/refresh directly, outside the interceptor's de-duplication, and
 * React StrictMode runs that effect twice. Whichever request lost the race
 * handed the backend a revoked token, the backend read it as theft, and the
 * user lost every session they had.
 *
 * Pinned here:
 *   1. concurrent refreshes present ONE token ONCE
 *   2. a transient failure (no response) does NOT sign anyone out
 *   3. a real 401 DOES
 */

let post
vi.mock('axios', () => {
  const instance = {
    defaults: {},
    interceptors: { request: { use: vi.fn() }, response: { use: vi.fn((ok, err) => { instance._onError = err }) } },
    post: (...a) => post(...a),
  }
  const create = vi.fn(() => instance)
  return { default: { create }, create }
})

const store = {}
beforeEach(() => {
  vi.resetModules()
  for (const k of Object.keys(store)) delete store[k]
  global.localStorage = {
    getItem: (k) => (k in store ? store[k] : null),
    setItem: (k, v) => { store[k] = String(v) },
    removeItem: (k) => { delete store[k] },
  }
  post = vi.fn()
})
afterEach(() => { vi.restoreAllMocks() })

const load = async () => await import('./client')

const ok = (n) => ({ data: { data: {
  access_token: `A${n}`, refresh_token: `R${n}`, user: { user_id: 1, first_name: 'Maria' },
} } })

/** The server answered: these credentials are not accepted. */
const unauthorized = () => Object.assign(new Error('Unauthenticated.'),
  { response: { status: 401, data: { error: { code: 'UNAUTHENTICATED' } } } })

/** No answer at all - server restarting, Wi-Fi dropped, request timed out. */
const transient = () => Object.assign(new Error('Network Error'), { code: 'ERR_NETWORK' })

describe('refresh token rotation is presented exactly once', () => {
  it('collapses concurrent refreshes into a SINGLE request', async () => {
    const { refreshSession, setRefreshToken } = await load()
    setRefreshToken('R0')

    let resolve
    post.mockImplementationOnce(() => new Promise((r) => { resolve = r }))

    // Boot and an interceptor retry, firing together - the exact race that
    // triggered the backend's reuse detection.
    const a = refreshSession()
    const b = refreshSession()
    resolve(ok(1))
    const [ra, rb] = await Promise.all([a, b])

    expect(post).toHaveBeenCalledTimes(1)
    expect(post).toHaveBeenCalledWith('/auth/refresh', { refresh_token: 'R0' })
    expect(ra.access_token).toBe('A1')
    expect(rb.access_token).toBe('A1')   // both callers get the same rotation
  })

  it('never presents a token the server has already rotated away', async () => {
    const { refreshSession, setRefreshToken, getRefreshToken } = await load()
    setRefreshToken('R0')

    post.mockResolvedValueOnce(ok(1))
    await Promise.all([refreshSession(), refreshSession(), refreshSession()])
    expect(getRefreshToken()).toBe('R1')

    // A later, separate refresh uses the ROTATED token, not the spent one.
    post.mockResolvedValueOnce(ok(2))
    await refreshSession()
    expect(post).toHaveBeenLastCalledWith('/auth/refresh', { refresh_token: 'R1' })
    expect(post).toHaveBeenCalledTimes(2)
  })

  it('stores the rotated pair before releasing the slot', async () => {
    const { refreshSession, setRefreshToken, getRefreshToken } = await load()
    setRefreshToken('R0')
    post.mockResolvedValueOnce(ok(1))
    await refreshSession()
    expect(getRefreshToken()).toBe('R1')
  })
})

describe('a transient failure is not a sign-out', () => {
  it('keeps the stored session when the server cannot be reached', async () => {
    const { refreshSession, setRefreshToken, getRefreshToken, isUnauthorized } = await load()
    setRefreshToken('R0')

    post.mockRejectedValueOnce(transient())
    const err = await refreshSession().catch((e) => e)

    expect(isUnauthorized(err)).toBe(false)
    expect(getRefreshToken()).toBe('R0')   // still signed in; the next try recovers
  })

  it('a 5xx is also transient', async () => {
    const { isUnauthorized } = await load()
    expect(isUnauthorized(Object.assign(new Error('Bad gateway'), { response: { status: 502 } }))).toBe(false)
  })

  it('recovers on the next attempt after a transient failure', async () => {
    const { refreshSession, setRefreshToken, getRefreshToken } = await load()
    setRefreshToken('R0')

    post.mockRejectedValueOnce(transient())
    await refreshSession().catch(() => {})

    post.mockResolvedValueOnce(ok(1))
    await refreshSession()
    expect(getRefreshToken()).toBe('R1')
  })
})

describe('a real refusal still ends the session', () => {
  it('401 on the refresh is treated as unauthorized', async () => {
    const { refreshSession, setRefreshToken, isUnauthorized } = await load()
    setRefreshToken('R0')

    post.mockRejectedValueOnce(unauthorized())
    const err = await refreshSession().catch((e) => e)
    expect(isUnauthorized(err)).toBe(true)
  })

  it('403 is unauthorized too', async () => {
    const { isUnauthorized } = await load()
    expect(isUnauthorized(Object.assign(new Error('Forbidden'), { response: { status: 403 } }))).toBe(true)
  })

  it('with no stored token at all, refreshing is unauthorized and sends nothing', async () => {
    const { refreshSession, isUnauthorized } = await load()
    const err = await refreshSession().catch((e) => e)
    expect(isUnauthorized(err)).toBe(true)
    expect(post).not.toHaveBeenCalled()
  })

  it('onSessionLost fires for a genuine 401 and clears the stored token', async () => {
    const mod = await load()
    mod.setRefreshToken('R0')
    mod.setAccessToken('A0')

    const lost = vi.fn()
    mod.onSessionLost(lost)

    post.mockRejectedValueOnce(unauthorized())   // the /auth/refresh attempt
    const failed = Object.assign(new Error('Unauthenticated.'),
      { response: { status: 401 }, config: { url: '/events', headers: {} } })

    await mod.default._onError(failed).catch(() => {})

    expect(lost).toHaveBeenCalledTimes(1)
    expect(mod.getRefreshToken()).toBeNull()
  })

  it('a transient refresh failure does NOT fire onSessionLost', async () => {
    const mod = await load()
    mod.setRefreshToken('R0')

    const lost = vi.fn()
    mod.onSessionLost(lost)

    post.mockRejectedValueOnce(transient())
    const failed = Object.assign(new Error('Unauthenticated.'),
      { response: { status: 401 }, config: { url: '/events', headers: {} } })

    await mod.default._onError(failed).catch(() => {})

    expect(lost).not.toHaveBeenCalled()
    expect(mod.getRefreshToken()).toBe('R0')   // the session survives
  })
})
