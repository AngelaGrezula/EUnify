import { describe, it, expect, vi } from 'vitest'

/**
 * With VITE_REVERB_APP_KEY unset (the default), realtime is completely inert:
 * no socket library is loaded, subscribe() is a no-op, and nothing throws. The
 * application then runs on HTTP polling exactly as before Sprint 4.
 */
vi.mock('laravel-echo', () => { throw new Error('must not be loaded when realtime is off') })
vi.mock('pusher-js',    () => { throw new Error('must not be loaded when realtime is off') })
vi.mock('../api/client', () => ({
  default: { post: vi.fn() },
  // authUrl() derives from the base the client RESOLVED, not from the raw
  // environment variable - see resolveApiBase() and apiBaseResolution.test.js.
  // '/api/v1' is the same-origin default.
  apiBase: '/api/v1',
  errorMessage: (e) => e?.response?.data?.error?.message ?? e?.message ?? 'Something went wrong.',
}))

const rt = await import('./realtime')

describe('realtime switched off', () => {
  it('is not configured and reports disabled', () => {
    expect(rt.realtimeConfigured()).toBe(false)
    expect(rt.realtimeStatus()).toBe('disabled')
  })

  it('subscribe is a harmless no-op that returns an unsubscribe', async () => {
    const handler = vi.fn()
    const off = rt.subscribe('session.1', 'attendance.updated', handler)
    expect(typeof off).toBe('function')
    expect(() => off()).not.toThrow()
    await new Promise((r) => setTimeout(r, 0))
    expect(handler).not.toHaveBeenCalled()
  })
})

describe('placeholder configuration', () => {
  it('an .env.example placeholder key does not switch realtime on', async () => {
    // The exact value that produced a console full of ERR_CONNECTION_REFUSED.
    for (const key of ['your_reverb_app_key', 'changeme', '  ', 'placeholder']) {
      import.meta.env.VITE_REVERB_APP_KEY = key
      expect(rt.realtimeConfigured()).toBe(false)
    }
    import.meta.env.VITE_REVERB_APP_KEY = ''
  })

  it('a real key does switch it on', () => {
    import.meta.env.VITE_REVERB_APP_KEY = 'f7d2c1a9b3e4'
    expect(rt.realtimeConfigured()).toBe(true)
    import.meta.env.VITE_REVERB_APP_KEY = ''
  })
})

/**
 * PRIVATE-CHANNEL AUTHORIZATION.
 *
 * Reverb refused every subscription with "Connection is unauthorized" and the
 * app fell back to polling with no explanation. The cause was upstream of the
 * socket: POST /api/broadcasting/auth answered 200 with an EMPTY BODY, because
 * Laravel's NullBroadcaster (BROADCAST_CONNECTION=null) has an empty auth()
 * method. This code handed that to Echo, which then sent
 *   {"event":"pusher:subscribe","data":{"channel":"private-session.2"}}
 * - no `auth` at all, since JSON.stringify drops undefined - and Reverb had
 * nothing to verify.
 *
 * These pin the rule: a response without a signature is a FAILURE, never
 * something to subscribe with.
 */
describe('private channel authorization', () => {
  const socketId = '1234.5678'

  const post = (impl) => vi.fn(impl)
  const signed = { auth: 'eunify-key:9f2c…', channel_data: null }

  it('sends the socket id and channel name to the broadcasting auth endpoint', async () => {
    const p = post(async () => ({ data: signed }))
    await rt.authorizeChannel('private-session.2', socketId, p)

    const [url, body] = p.mock.calls[0]
    expect(url).toMatch(/\/broadcasting\/auth$/)
    expect(body).toEqual({ socket_id: socketId, channel_name: 'private-session.2' })
  })

  it('derives the auth URL from the API base, dropping the version segment', () => {
    expect(rt.authUrl()).toMatch(/\/api\/broadcasting\/auth$/)
    expect(rt.authUrl()).not.toMatch(/\/v\d/)
  })

  it('returns the signature when the server signs the subscription', async () => {
    const data = await rt.authorizeChannel('private-session.2', socketId, post(async () => ({ data: signed })))
    expect(data.auth).toBe(signed.auth)
    expect(rt.realtimeProblem()).toBeNull()
  })

  it('REFUSES a 200 with an empty body — the null-driver case', async () => {
    // Exactly what Laravel renders when NullBroadcaster::auth() returns null.
    await expect(rt.authorizeChannel('private-session.2', socketId, post(async () => ({ data: '' }))))
      .rejects.toThrow(/no signature/i)
    expect(rt.realtimeProblem()).toMatch(/BROADCAST_CONNECTION/)
  })

  it('REFUSES a 200 whose body has no auth key', async () => {
    await expect(rt.authorizeChannel('private-session.2', socketId, post(async () => ({ data: { success: true } }))))
      .rejects.toThrow(/no signature/i)
  })

  it('REFUSES an empty auth string', async () => {
    await expect(rt.authorizeChannel('private-session.2', socketId, post(async () => ({ data: { auth: '' } }))))
      .rejects.toThrow(/no signature/i)
  })

  it('keeps the server\'s fix hint when the backend refuses with one', async () => {
    const err = Object.assign(new Error('503'), { response: { status: 503, data: { success: false, error: {
      code: 'REALTIME_DISABLED',
      message: 'Live updates are switched off on this server.',
      details: { hint: 'Set BROADCAST_CONNECTION=reverb in backend/.env, then run: php artisan config:clear' },
    } } } })

    await expect(rt.authorizeChannel('private-session.2', socketId, post(async () => { throw err })))
      .rejects.toThrow(/switched off/i)
    expect(rt.realtimeProblem()).toMatch(/config:clear/)
  })

  it('an unauthorized user is refused and nothing is subscribed', async () => {
    const err = Object.assign(new Error('403'), { response: { status: 403, data: { success: false, error: {
      code: 'FORBIDDEN', message: 'This action is unauthorized.' } } } })

    await expect(rt.authorizeChannel('private-session.6', socketId, post(async () => { throw err })))
      .rejects.toThrow(/unauthorized/i)
  })
})
