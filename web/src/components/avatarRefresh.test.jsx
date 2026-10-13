import { describe, it, expect, vi, beforeEach, beforeAll } from 'vitest'
import { render, screen, waitFor, act } from '@testing-library/react'

/**
 * A NEW PROFILE PICTURE APPEARS WITHOUT A PAGE RELOAD.
 *
 * Three separate causes, all of them client-side, and each one on its own was
 * enough to keep the old face on screen:
 *
 *   1. `hasAvatar` comes from the signed-in user record, which the FIRST upload
 *      does not change in memory. `!hasAvatar` short-circuited the fetch, so
 *      the initial kept showing until a reload let /auth/refresh report
 *      has_avatar: true.
 *   2. Only the uploading screen bumped its own refreshKey. The header avatar
 *      read a version out of localStorage AT RENDER TIME - a value that never
 *      causes a re-render - so the header kept the previous image.
 *   3. The URL never changes, so the browser could serve the previous image
 *      from its HTTP cache. (Fixed on the server: the route now sends
 *      Cache-Control: private, no-store. Not observable here.)
 *
 * NOTHING HERE WAITS, RELOADS THE PAGE, OR BYPASSES THE AUTHENTICATED ROUTE.
 * The picture is still fetched as a blob through GET /users/{id}/avatar; what
 * changed is when that fetch is allowed to happen and who hears about it.
 *
 * WHAT THESE TESTS DO NOT PROVE: that a real browser repaints the <img>, or
 * that its HTTP cache honours the new header. That needs a real browser.
 */

const avatar = vi.fn()
vi.mock('../api/endpoints', () => ({ users: { avatar: (...a) => avatar(...a) } }))

const { default: Avatar, avatarChanged } = await import('./Avatar')

beforeAll(() => {
  // jsdom implements neither of these.
  URL.createObjectURL = vi.fn(() => 'blob:picture-' + Math.random().toString(36).slice(2))
  URL.revokeObjectURL = vi.fn()
})

/** Each test uses its own id: the version map is module-level, as the app's is. */
let nextId = 9000
const freshId = () => ++nextId

beforeEach(() => {
  avatar.mockReset()
  avatar.mockResolvedValue({ data: new Blob(['x'], { type: 'image/png' }) })
})

const image = () => document.querySelector('img')
const initial = () => screen.queryByText('M')

describe('the first upload, with a user record that still says there is no picture', () => {
  it('fetches and shows the picture even though hasAvatar is still false', async () => {
    const id = freshId()
    render(<Avatar userId={id} name="Maria" hasAvatar={false} />)

    // The stale prop is respected until something says otherwise.
    expect(avatar).not.toHaveBeenCalled()
    expect(initial()).toBeTruthy()

    act(() => avatarChanged(id, true))

    await waitFor(() => expect(image()).toBeTruthy())
    expect(avatar).toHaveBeenCalledWith(id)
    expect(initial()).toBeNull()
  })

  it('refreshes every avatar for that user, not only the one that uploaded', async () => {
    const id = freshId()
    render(
      <div>
        <Avatar userId={id} name="Maria" hasAvatar={false} size={28} />
        <Avatar userId={id} name="Maria" hasAvatar={false} size={56} />
      </div>)

    act(() => avatarChanged(id, true))

    await waitFor(() => expect(document.querySelectorAll('img')).toHaveLength(2))
  })

  it('leaves other users alone', async () => {
    const mine = freshId()
    const theirs = freshId()
    render(
      <div>
        <Avatar userId={mine} name="Maria" hasAvatar={false} />
        <Avatar userId={theirs} name="Noel" hasAvatar={false} />
      </div>)

    act(() => avatarChanged(mine, true))

    await waitFor(() => expect(document.querySelectorAll('img')).toHaveLength(1))
    expect(avatar.mock.calls).toEqual([[mine]])
    expect(screen.getByText('N')).toBeTruthy()
  })
})

describe('replacing a picture', () => {
  it('fetches again, so a second upload is not served from the first response', async () => {
    const id = freshId()
    render(<Avatar userId={id} name="Maria" hasAvatar />)

    await waitFor(() => expect(avatar).toHaveBeenCalledTimes(1))

    act(() => avatarChanged(id, true))

    await waitFor(() => expect(avatar).toHaveBeenCalledTimes(2))
  })
})

describe('removing a picture', () => {
  it('falls back to the initial without a reload', async () => {
    const id = freshId()
    render(<Avatar userId={id} name="Maria" hasAvatar />)

    await waitFor(() => expect(image()).toBeTruthy())

    act(() => avatarChanged(id, false))

    await waitFor(() => expect(image()).toBeNull())
    expect(initial()).toBeTruthy()
  })
})

describe('a request that fails', () => {
  it('keeps the initial and never renders a broken image', async () => {
    const id = freshId()
    avatar.mockRejectedValue(new Error('403'))
    render(<Avatar userId={id} name="Maria" hasAvatar />)

    await waitFor(() => expect(avatar).toHaveBeenCalled())
    await new Promise((r) => setTimeout(r, 10))

    expect(image()).toBeNull()
    expect(initial()).toBeTruthy()
  })

  it('does not break the upload that signalled it', () => {
    const id = freshId()
    render(<Avatar userId={id} name="Maria" hasAvatar={false} />)

    // A listener that throws must not propagate back into the caller.
    expect(() => avatarChanged(id, true)).not.toThrow()
    expect(() => avatarChanged(null, true)).not.toThrow()
    expect(() => avatarChanged(undefined, false)).not.toThrow()
  })
})

describe('no workarounds', () => {
  it('does not reload the page, poll on a timer, or hardcode a host', async () => {
    const { readFileSync } = await import('node:fs')
    const { join, dirname } = await import('node:path')
    const { fileURLToPath } = await import('node:url')

    const source = readFileSync(
      join(dirname(fileURLToPath(import.meta.url)), 'Avatar.jsx'), 'utf8')

    expect(source).not.toMatch(/location\.reload/)
    expect(source).not.toMatch(/setTimeout|setInterval/)
    expect(source).not.toMatch(/localhost|127\.0\.0\.1|http:\/\//)
    // Still the authenticated endpoint, not a public URL.
    expect(source).toMatch(/users\.avatar\(/)
  })

  /**
   * The version used to live in localStorage and be read during render, which
   * is why the header never changed. No screen may go back to it.
   */
  it('no screen reads the avatar version out of localStorage', async () => {
    const { readdirSync, readFileSync, statSync } = await import('node:fs')
    const { join, dirname } = await import('node:path')
    const { fileURLToPath } = await import('node:url')

    const repo = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
    const roots = [join(repo, 'web', 'src'), join(repo, 'mobile', 'src')]

    const files = (dir, out = []) => {
      let entries
      try { entries = readdirSync(dir) } catch { return out }
      for (const entry of entries) {
        if (entry === 'node_modules' || entry.startsWith('.')) continue
        const full = join(dir, entry)
        if (statSync(full).isDirectory()) files(full, out)
        else if (/\.(js|jsx|ts|tsx)$/.test(entry) && !entry.includes('.test.')) out.push(full)
      }
      return out
    }

    // Called through an arrow: flatMap passes the index as the second argument,
    // which would land in `out`.
    const offenders = roots.flatMap((root) => files(root))
      .filter((f) => /eunify_avatar_v/.test(readFileSync(f, 'utf8')))
      .map((f) => f.replace(repo, ''))

    expect(offenders).toEqual([])
  })
})
