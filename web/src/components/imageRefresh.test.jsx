import { describe, it, expect, vi, beforeEach, beforeAll } from 'vitest'
import { render, screen, waitFor, act } from '@testing-library/react'

/**
 * THE IMAGE-REFRESH BUG, SECOND PASS.
 *
 * The first pass fixed four causes (a stale has_avatar prop, a localStorage
 * version read during render, an HTTP-cacheable avatar URL, and a poster list
 * opened at its oldest entry). The symptom was still reported afterwards, so
 * two further defects were found by re-reading the two components that hold an
 * object URL. Both are about WHEN a blob URL is released and WHICH image is
 * selected - neither was covered before.
 *
 *   1. RELEASE BEFORE REPLACE. Both components revoked their object URL in the
 *      effect's cleanup. That cleanup does not run when the component unmounts
 *      only - it runs every time the effect re-runs, i.e. the moment a REFRESH
 *      STARTS. So the URL still sitting in `src` was revoked while its
 *      replacement was being fetched, and if that fetch failed the <img> kept
 *      pointing at a dead blob for good: a broken image where a perfectly good
 *      previous one had been. Now a URL is released only after its successor is
 *      on screen, and on unmount.
 *
 *   2. A STALE POSITION IN THE POSTER PAGER. Sorting newest-first put a new
 *      poster at index 0, but `index` is state. Someone who had pressed
 *      Previous was at index 1, and after an upload index 1 is the poster they
 *      were already looking at - so the panel still showed the old image. The
 *      pager now returns to the newest whenever a new poster arrives.
 *
 * WHAT THESE TESTS ARE: state and URL behaviour, in jsdom. They do NOT prove
 * the browser repaints, and they say nothing about the HTTP cache. See the test
 * plan for the real-browser steps.
 */

const avatar = vi.fn()
const downloadAttachment = vi.fn()

vi.mock('../api/endpoints', () => ({ users: { avatar: (...a) => avatar(...a) } }))

const { default: Avatar, avatarChanged } = await import('./Avatar')

/** Records every createObjectURL / revokeObjectURL, in order. */
const urls = { made: [], revoked: [] }

beforeAll(() => {
  let n = 0
  URL.createObjectURL = vi.fn(() => { const u = `blob:img-${++n}`; urls.made.push(u); return u })
  URL.revokeObjectURL = vi.fn((u) => { urls.revoked.push(u) })
})

let nextId = 7000
const freshId = () => ++nextId
const image = () => document.querySelector('img')

beforeEach(() => {
  avatar.mockReset(); downloadAttachment.mockReset()
  urls.made.length = 0; urls.revoked.length = 0
  avatar.mockResolvedValue({ data: new Blob(['a'], { type: 'image/png' }) })
  downloadAttachment.mockResolvedValue({ data: new Blob(['p'], { type: 'image/png' }) })
})

describe('an avatar refresh releases the old URL only after the new one is showing', () => {
  it('never revokes the URL that is currently displayed', async () => {
    const id = freshId()
    render(<Avatar userId={id} name="Maria" hasAvatar />)
    await waitFor(() => expect(image()).toBeTruthy())

    const first = image().getAttribute('src')
    expect(urls.revoked).not.toContain(first)

    // A replacement is uploaded somewhere in the app.
    act(() => avatarChanged(id, true))

    await waitFor(() => expect(image().getAttribute('src')).not.toBe(first))
    const second = image().getAttribute('src')

    // The old one is released, and only now.
    expect(urls.revoked).toEqual([first])
    expect(urls.revoked).not.toContain(second)
  })

  it('a failed refresh leaves the previous picture on screen, not a dead blob', async () => {
    const id = freshId()
    render(<Avatar userId={id} name="Maria" hasAvatar />)
    await waitFor(() => expect(image()).toBeTruthy())
    const good = image().getAttribute('src')

    // The refresh is refused - an expired token, a dropped connection.
    avatar.mockRejectedValue(new Error('request failed'))
    act(() => avatarChanged(id, true))
    await new Promise((r) => setTimeout(r, 20))

    // Still showing, and still a live URL.
    expect(image()).toBeTruthy()
    expect(image().getAttribute('src')).toBe(good)
    expect(urls.revoked).not.toContain(good)
  })

  it('holds one URL at a time across several refreshes', async () => {
    const id = freshId()
    render(<Avatar userId={id} name="Maria" hasAvatar />)
    await waitFor(() => expect(image()).toBeTruthy())

    for (let i = 0; i < 3; i++) {
      const before = image().getAttribute('src')
      act(() => avatarChanged(id, true))
      await waitFor(() => expect(image().getAttribute('src')).not.toBe(before))
    }

    // Every URL but the one on screen has been released.
    const onScreen = image().getAttribute('src')
    const outstanding = urls.made.filter((u) => !urls.revoked.includes(u))
    expect(outstanding).toEqual([onScreen])
  })

  it('releases its URL when it unmounts', async () => {
    const id = freshId()
    const { unmount } = render(<Avatar userId={id} name="Maria" hasAvatar />)
    await waitFor(() => expect(image()).toBeTruthy())
    const shown = image().getAttribute('src')

    unmount()

    expect(urls.revoked).toContain(shown)
  })

  it('a delete releases the URL and falls back to the initial', async () => {
    const id = freshId()
    render(<Avatar userId={id} name="Maria" hasAvatar />)
    await waitFor(() => expect(image()).toBeTruthy())
    const shown = image().getAttribute('src')

    act(() => avatarChanged(id, false))

    await waitFor(() => expect(image()).toBeNull())
    expect(urls.revoked).toContain(shown)
    expect(screen.getByText('M')).toBeTruthy()
  })
})

/**
 * The poster panel. Imported separately because EventForm.jsx pulls in most of
 * the organizer screen, so its endpoint module is only partially replaced.
 */
describe('the event poster pager', () => {
  const poster = (id) => ({
    attachment_id: id, purpose: 'poster', original_filename: `poster-${id}.png`,
    file_size_bytes: 2048, mime_type: 'image/png',
  })

  let ParticipantPoster
  beforeAll(async () => {
    vi.doMock('../api/endpoints', async (importOriginal) => {
      const actual = await importOriginal()
      return {
        ...actual,
        users: { ...actual.users, avatar: (...a) => avatar(...a) },
        events: { ...actual.events, downloadAttachment: (...a) => downloadAttachment(...a) },
      }
    })
    ;({ ParticipantPoster } = await import('../pages/organizer/EventForm'))
  })

  it('shows a newly uploaded poster even when the organizer had paged back', async () => {
    const { rerender } = render(<ParticipantPoster saved={{ attachments: [poster(11), poster(12)] }} />)
    await waitFor(() => expect(downloadAttachment).toHaveBeenCalled())
    // Newest first: 12 is shown.
    expect(downloadAttachment.mock.calls[0]).toEqual([12])

    // The organizer pages back to the older poster.
    await act(async () => { screen.getByRole('button', { name: 'Next' }).click() })
    await waitFor(() => expect(downloadAttachment).toHaveBeenCalledWith(11))
    expect(screen.getByText('2 / 2')).toBeTruthy()

    // Now a new poster is uploaded - EventForm appends it to `saved`.
    await act(async () => {
      rerender(<ParticipantPoster saved={{ attachments: [poster(11), poster(12), poster(13)] }} />)
    })

    // THE REGRESSION: index 1 of the new list is poster 12, which is NOT the
    // upload. The panel must come back to the newest.
    await waitFor(() => expect(downloadAttachment).toHaveBeenCalledWith(13))
    expect(screen.getByText('1 / 3')).toBeTruthy()
  })

  it('still shows the newest when the organizer had not paged at all', async () => {
    const { rerender } = render(<ParticipantPoster saved={{ attachments: [poster(20)] }} />)
    await waitFor(() => expect(downloadAttachment).toHaveBeenCalledWith(20))

    await act(async () => {
      rerender(<ParticipantPoster saved={{ attachments: [poster(20), poster(21)] }} />)
    })

    await waitFor(() => expect(downloadAttachment).toHaveBeenCalledWith(21))
  })

  it('a failed poster download keeps the poster already on screen', async () => {
    const { rerender } = render(<ParticipantPoster saved={{ attachments: [poster(30)] }} />)
    await waitFor(() => expect(document.querySelector('img')).toBeTruthy())
    const good = document.querySelector('img').getAttribute('src')

    downloadAttachment.mockRejectedValue(new Error('403'))
    await act(async () => {
      rerender(<ParticipantPoster saved={{ attachments: [poster(30), poster(31)] }} />)
    })
    await new Promise((r) => setTimeout(r, 20))

    const img = document.querySelector('img')
    expect(img).toBeTruthy()
    expect(img.getAttribute('src')).toBe(good)
    expect(urls.revoked).not.toContain(good)
  })

  it('does not reorder or mutate the attachments it was handed', async () => {
    const attachments = [poster(40), poster(42), poster(41)]
    render(<ParticipantPoster saved={{ attachments }} />)
    await waitFor(() => expect(downloadAttachment).toHaveBeenCalledWith(42))

    expect(attachments.map((a) => a.attachment_id)).toEqual([40, 42, 41])
  })

  it('shows the empty state, and asks for nothing, with no poster', () => {
    render(<ParticipantPoster saved={{ attachments: [] }} />)

    expect(screen.getByText('No poster available')).toBeTruthy()
    expect(downloadAttachment).not.toHaveBeenCalled()
  })
})

describe('no workaround crept in', () => {
  it('neither component reloads the page, polls, or busts the cache per render', async () => {
    const { readFileSync } = await import('node:fs')
    const { join, dirname } = await import('node:path')
    const { fileURLToPath } = await import('node:url')
    const here = dirname(fileURLToPath(import.meta.url))

    for (const f of ['Avatar.jsx', '../pages/organizer/EventForm.jsx']) {
      const source = readFileSync(join(here, f), 'utf8')
      expect(source, f).not.toMatch(/location\.reload/)
      expect(source, f).not.toMatch(/Date\.now\(\)\s*\}?\s*`/)     // ?t=${Date.now()} on a request
      expect(source, f).not.toMatch(/Math\.random\(\)/)
    }
    // Avatar.jsx has no timers at all.
    expect(readFileSync(join(here, 'Avatar.jsx'), 'utf8')).not.toMatch(/setTimeout|setInterval/)
  })
})
