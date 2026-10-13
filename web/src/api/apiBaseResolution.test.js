import { describe, it, expect } from 'vitest'
import { readFileSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { resolveApiBase } from './client'
import { authUrl } from '../lib/realtime'

/**
 * WHY SIGN-IN FAILED FROM SOMEBODY ELSE'S PHONE, AND THE PAGE DID NOT.
 *
 * The site was exposed through a Cloudflare quick tunnel to the Vite dev server.
 * The page loaded on a remote phone; sign-in said "Network Error".
 *
 * The page loads because its HTML and JavaScript come down the tunnel. The API
 * calls do not, because `VITE_API_BASE_URL` is inlined by Vite at serve time and
 * the setup guide sets it to an absolute
 *
 *     http://127.0.0.1:8000/api/v1
 *
 * 127.0.0.1 is whatever device is running the code. On the developer's laptop
 * that is Laravel; on the phone it is the phone, where nothing listens on 8000.
 * The request gets no response, and axios reports exactly that as
 * "Network Error" - an error with `message` and no `response`, which is what
 * errorMessage() then shows.
 *
 * A SECOND, INDEPENDENT REASON the same value cannot work: the tunnel serves
 * https and the configured address is http. A browser refuses active mixed
 * content before it opens a socket, so even a publicly reachable http API would
 * have failed.
 *
 * NOT CORS. A CORS failure needs the request to reach the server and come back
 * without the right header. Here nothing is listening, or the browser never
 * dispatches. (config/cors.php is already permissive and
 * supports_credentials is false, so a reached server would have answered.)
 *
 * NOT cookies, sessions or CSRF. EnsureFrontendRequestsAreStateful is
 * deliberately not registered on the backend; the API is bearer-token only, the
 * refresh token lives in localStorage and nothing sends credentials
 * cross-origin.
 *
 * The fix is to resolve the base against the page actually being displayed, so
 * a loopback address is used only by a page served from loopback and everything
 * else falls back to the same-origin path the Vite proxy already serves.
 */

/** The value the setup guide tells people to put in web/.env. */
const GUIDE_VALUE = 'http://127.0.0.1:8000/api/v1'

const page = (href) => {
  const u = new URL(href)
  return { hostname: u.hostname, protocol: u.protocol, origin: u.origin, href }
}

const LAPTOP = page('http://localhost:5173/login')
const LAPTOP_IP = page('http://127.0.0.1:5173/login')
const TUNNEL = page('https://prominent-frequency-mud-philip.trycloudflare.com/login')
const LAN = page('http://192.168.1.14:5173/login')

describe('the reported failure', () => {
  it('a remote phone no longer aims the login at its own loopback', () => {
    const base = resolveApiBase({ VITE_API_BASE_URL: GUIDE_VALUE }, TUNNEL)

    expect(base).toBe('/api/v1')
    expect(base).not.toContain('127.0.0.1')
    expect(base).not.toContain('localhost')
  })

  it('the resolved base is same-origin, so the request has no CORS preflight', () => {
    const base = resolveApiBase({ VITE_API_BASE_URL: GUIDE_VALUE }, TUNNEL)

    expect(base.startsWith('/')).toBe(true)
    expect(new URL(base, TUNNEL.origin).origin).toBe(TUNNEL.origin)
  })

  it('and it is not http, so it cannot be blocked as mixed content', () => {
    const resolved = new URL(resolveApiBase({ VITE_API_BASE_URL: GUIDE_VALUE }, TUNNEL), TUNNEL.origin)

    expect(resolved.protocol).toBe('https:')
  })

  it('goes through the path the Vite proxy forwards', () => {
    // vite.config.js proxies the '/api' prefix to Laravel on 127.0.0.1:8000.
    expect(resolveApiBase({ VITE_API_BASE_URL: GUIDE_VALUE }, TUNNEL)).toMatch(/^\/api\//)
  })
})

describe('local development is unchanged', () => {
  it('honours an explicit loopback address when the page is on localhost', () => {
    expect(resolveApiBase({ VITE_API_BASE_URL: GUIDE_VALUE }, LAPTOP)).toBe(GUIDE_VALUE)
  })

  it('honours it when the page is on 127.0.0.1 too', () => {
    expect(resolveApiBase({ VITE_API_BASE_URL: GUIDE_VALUE }, LAPTOP_IP)).toBe(GUIDE_VALUE)
  })

  it('an http page on the LAN may still use an http API', () => {
    expect(resolveApiBase({ VITE_API_BASE_URL: 'http://192.168.1.14:8000/api/v1' }, LAN))
      .toBe('http://192.168.1.14:8000/api/v1')
  })

  it('falls back to same-origin when nothing is configured', () => {
    expect(resolveApiBase({}, LAPTOP)).toBe('/api/v1')
    expect(resolveApiBase({ VITE_API_BASE_URL: '' }, TUNNEL)).toBe('/api/v1')
    expect(resolveApiBase({ VITE_API_BASE_URL: '   ' }, TUNNEL)).toBe('/api/v1')
  })

  it('leaves an explicitly relative value alone', () => {
    expect(resolveApiBase({ VITE_API_BASE_URL: '/api/v1' }, TUNNEL)).toBe('/api/v1')
    expect(resolveApiBase({ VITE_API_BASE_URL: '/backend/api/v1' }, TUNNEL)).toBe('/backend/api/v1')
  })
})

describe('a real remote API is still allowed', () => {
  it('an https address on another host is honoured from a tunnel', () => {
    expect(resolveApiBase({ VITE_API_BASE_URL: 'https://api.eunify.example/api/v1' }, TUNNEL))
      .toBe('https://api.eunify.example/api/v1')
  })

  it('every loopback spelling is caught, not just 127.0.0.1', () => {
    for (const host of ['localhost', '127.0.0.1', '0.0.0.0', '[::1]', 'api.localhost']) {
      expect(resolveApiBase({ VITE_API_BASE_URL: `http://${host}:8000/api/v1` }, TUNNEL))
        .toBe('/api/v1')
    }
  })

  it('an http address is refused from any https page, loopback or not', () => {
    expect(resolveApiBase({ VITE_API_BASE_URL: 'http://api.eunify.example/api/v1' }, TUNNEL))
      .toBe('/api/v1')
  })

  it('a malformed value falls back rather than throwing', () => {
    expect(resolveApiBase({ VITE_API_BASE_URL: 'http://' }, TUNNEL)).toBe('/api/v1')
    expect(resolveApiBase({ VITE_API_BASE_URL: 'not a url' }, TUNNEL)).toBe('/api/v1')
  })

  it('without a location (SSR, tests) the configured value is taken as given', () => {
    expect(resolveApiBase({ VITE_API_BASE_URL: GUIDE_VALUE }, undefined)).toBe(GUIDE_VALUE)
  })
})

describe('every API-dependent request shares this one base', () => {
  const src = (f) => readFileSync(
    join(dirname(fileURLToPath(import.meta.url)), '..', f), 'utf8')

  /**
   * Avatars, poster/attachment downloads, report PDFs and certificates are all
   * fetched as blobs through the same axios instance - there is no separately
   * built image URL anywhere - so they failed on the phone for the same reason
   * and are fixed by the same change.
   */
  it('no screen builds an absolute API or image URL of its own', () => {
    const files = [
      'api/endpoints.js', 'components/Avatar.jsx', 'pages/Profile.jsx',
      'pages/organizer/EventForm.jsx', 'pages/admin/UserAccounts.jsx',
    ]
    for (const f of files) {
      const text = src(f)
      expect(text, f).not.toMatch(/['"`]https?:\/\/(localhost|127\.0\.0\.1|0\.0\.0\.0)/)
      expect(text, f).not.toMatch(/:8000|:8080/)
    }
  })

  it('images go through the authenticated blob route, not an <img src> to a host', () => {
    expect(src('api/endpoints.js')).toMatch(/avatar:\s*\(id\)\s*=>\s*api\.get\(/)
    expect(src('components/Avatar.jsx')).toMatch(/users\.avatar\(/)
  })

  it('the broadcasting auth URL follows the resolved base, not the raw variable', () => {
    expect(authUrl('/api/v1')).toBe('/api/broadcasting/auth')
    expect(authUrl('https://api.eunify.example/api/v1'))
      .toBe('https://api.eunify.example/api/broadcasting/auth')
    // The regression: it used to read import.meta.env directly, so it kept
    // pointing at loopback after the client had fallen back.
    expect(readFileSync(join(dirname(fileURLToPath(import.meta.url)), '..', 'lib', 'realtime.js'), 'utf8'))
      .not.toMatch(/authUrl[\s\S]{0,200}import\.meta\.env\.VITE_API_BASE_URL/)
  })
})

describe('the committed configuration', () => {
  const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..')

  it('.env.example no longer ships an absolute loopback API address', () => {
    const env = readFileSync(join(root, '.env.example'), 'utf8')
    const setting = env.split('\n').find((l) => /^VITE_API_BASE_URL=/.test(l))

    expect(setting).toBe('VITE_API_BASE_URL=')
  })

  it('no tunnel hostname is hardcoded in the config or the source', () => {
    const config = readFileSync(join(root, 'vite.config.js'), 'utf8')

    expect(config).not.toMatch(/trycloudflare\.com['"]/)
    expect(config).not.toMatch(/allowedHosts:\s*true/)
    expect(config).toMatch(/VITE_DEV_ALLOWED_HOSTS/)
  })

  it('keeps the same-origin /api proxy to Laravel', () => {
    const config = readFileSync(join(root, 'vite.config.js'), 'utf8')

    expect(config).toMatch(/'\/api':\s*\{\s*target:\s*'http:\/\/127\.0\.0\.1:8000'/)
  })
})
