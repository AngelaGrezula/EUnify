import { test, describe, mock } from 'node:test'
import assert from 'node:assert/strict'

/**
 * THE PHONE MUST NOT COST THE USER THEIR OTHER SESSIONS.
 *
 * The backend revokes EVERY session for a user when an already-rotated refresh
 * token is presented again (reuse detection in AuthService::refresh). The
 * mobile client used to refresh from two places - the response interceptor and
 * AuthContext's launch restore - each posting /auth/refresh directly. Two of
 * those with one stored token looked like theft to the backend, and the user
 * was signed out of the phone AND the web app.
 *
 * Both now share refreshSession(). These run the REAL client module, with only
 * SecureStore and the network stubbed.
 */

let posted = []
let nextResponses = []
let secure = {}

mock.module('expo-secure-store', {
  namedExports: {
    setItemAsync: async (k, v) => { secure[k] = v },
    getItemAsync: async (k) => secure[k] ?? null,
    deleteItemAsync: async (k) => { delete secure[k] },
  },
})

const fakeAxios = {
  create: () => ({
    defaults: {},
    interceptors: { request: { use: () => {} }, response: { use: () => {} } },
  }),
  post: async (url, body) => {
    posted.push({ url, body })
    const next = nextResponses.shift()
    if (next instanceof Error) throw next
    return next
  },
}
mock.module('axios', { defaultExport: fakeAxios, namedExports: { ...fakeAxios } })

const client = await import('./client.js')

const reset = () => { posted = []; nextResponses = []; secure = {} }

const ok = (n) => ({ data: { data: {
  access_token: `A${n}`, refresh_token: `R${n}`, user: { user_id: 1 },
} } })

const unauthorized = () => Object.assign(new Error('Unauthenticated.'), { response: { status: 401 } })
const offline = () => Object.assign(new Error('Network Error'), { code: 'ERR_NETWORK' })

describe('mobile refresh presents one token exactly once', () => {
  test('concurrent refreshes send a SINGLE request', async () => {
    reset()
    secure.eunify_refresh = 'R0'
    nextResponses = [ok(1)]

    const [a, b, c] = await Promise.all([
      client.refreshSession(), client.refreshSession(), client.refreshSession(),
    ])

    assert.equal(posted.length, 1, 'one stored token must be presented once')
    assert.equal(posted[0].body.refresh_token, 'R0')
    assert.equal(a.access_token, 'A1')
    assert.equal(b.access_token, 'A1')
    assert.equal(c.access_token, 'A1')
    assert.equal(secure.eunify_refresh, 'R1', 'the rotated token is stored')
  })

  test('a later refresh uses the rotated token, never the spent one', async () => {
    reset()
    secure.eunify_refresh = 'R0'
    nextResponses = [ok(1), ok(2)]

    await client.refreshSession()
    await client.refreshSession()

    assert.equal(posted.length, 2)
    assert.equal(posted[1].body.refresh_token, 'R1')
  })
})

describe('mobile keeps the session through a transient failure', () => {
  test('going offline does not clear the stored token', async () => {
    reset()
    secure.eunify_refresh = 'R0'
    nextResponses = [offline()]

    const err = await client.refreshSession().catch((e) => e)

    assert.equal(client.isUnauthorized(err), false)
    assert.equal(secure.eunify_refresh, 'R0', 'still signed in')
  })

  test('the next attempt recovers', async () => {
    reset()
    secure.eunify_refresh = 'R0'
    nextResponses = [offline(), ok(1)]

    await client.refreshSession().catch(() => {})
    await client.refreshSession()

    assert.equal(secure.eunify_refresh, 'R1')
  })

  test('a real 401 is still unauthorized', async () => {
    reset()
    secure.eunify_refresh = 'R0'
    nextResponses = [unauthorized()]

    const err = await client.refreshSession().catch((e) => e)
    assert.equal(client.isUnauthorized(err), true)
  })

  test('no stored token is unauthorized and sends nothing', async () => {
    reset()
    const err = await client.refreshSession().catch((e) => e)
    assert.equal(client.isUnauthorized(err), true)
    assert.equal(posted.length, 0)
  })
})
