import { useEffect, useRef, useState } from 'react'
import { users } from '../api/endpoints'

/**
 * User avatar.
 *
 * Fetches the picture through the authenticated GET /users/{id}/avatar route as
 * a blob, so private storage stays private — there is no public image URL.
 * Falls back to the person's initial when they have no picture, so the UI never
 * shows a broken image.
 *
 * WHY A NEW PICTURE USED TO NEED A PAGE RELOAD. Three separate reasons, all of
 * them here or in the screens that render this:
 *
 *   1. `hasAvatar` comes from the signed-in user record, and the FIRST upload
 *      does not change that record in memory. So `!hasAvatar` short-circuited
 *      the fetch and the initial kept showing — until a reload, when
 *      /auth/refresh finally returned has_avatar: true. avatarChanged() below
 *      now records that this user has one, so the fetch happens regardless.
 *
 *   2. Only the screen doing the uploading bumped its own `refreshKey`. The
 *      header avatar in AppShell read a version out of localStorage AT RENDER
 *      TIME, which never re-renders when the value changes, so the header kept
 *      the old face. Every instance now subscribes to one module-level version,
 *      so one upload refreshes all of them.
 *
 *   3. The URL never changes, so the browser was free to serve the previous
 *      image from its HTTP cache. The route now sends Cache-Control: no-store.
 *
 * A FAILED FETCH NEVER REPLACES A GOOD IMAGE. `src` is only ever set from a
 * resolved request, so a failed or refused upload leaves the existing picture
 * or the initial in place, never a broken <img>.
 */

/** version per user id, and the components waiting to hear about a change */
const versions = new Map()
const listeners = new Set()

/**
 * Tell every avatar for this user to fetch again.
 *
 * Call it after an upload or a delete. `hasPicture` records whether there is
 * one now, so a first upload no longer depends on the stale user record.
 */
export function avatarChanged(userId, hasPicture = true) {
  if (!userId) return
  versions.set(String(userId), { v: Date.now(), hasPicture })
  listeners.forEach((fn) => { try { fn() } catch { /* a listener never breaks an upload */ } })
}

export default function Avatar({ userId, name, hasAvatar = true, size = 32, refreshKey = 0 }) {
  const [src, setSrc] = useState(null)
  // Re-reads the module version on every notification.
  const [, setTick] = useState(0)
  /**
   * THE OBJECT URL CURRENTLY ON SCREEN.
   *
   * Held in a ref rather than revoked by the effect's cleanup, because the
   * cleanup runs when a REFRESH STARTS, not when the picture is replaced. The
   * old code revoked the URL that `src` was still pointing at, so for as long
   * as the replacement was in flight the <img> referred to a dead blob - and if
   * that replacement failed (a refused request, a dropped connection) it stayed
   * dead, which is the "broken image instead of the old one" case.
   *
   * Now a URL is revoked only AFTER its successor is on screen, and on unmount.
   * One URL is alive at a time, nothing leaks, and a failed refresh leaves the
   * previous picture exactly where it was.
   */
  const live = useRef(null)

  useEffect(() => {
    const fn = () => setTick((t) => t + 1)
    listeners.add(fn)
    return () => listeners.delete(fn)
  }, [])

  // Only on unmount. Never between refreshes.
  useEffect(() => () => {
    if (live.current) { URL.revokeObjectURL(live.current); live.current = null }
  }, [])

  const local = versions.get(String(userId))
  // Once an upload has been signalled, that is more current than the prop.
  const hasPicture = local ? local.hasPicture : hasAvatar
  const version = local?.v ?? 0

  useEffect(() => {
    if (!userId || !hasPicture) {
      if (live.current) { URL.revokeObjectURL(live.current); live.current = null }
      setSrc(null)
      return undefined
    }

    let cancelled = false
    users.avatar(userId)
      .then(({ data }) => {
        if (cancelled) return
        const next = URL.createObjectURL(data)
        const previous = live.current
        live.current = next
        setSrc(next)
        // Swapped first, released second.
        if (previous) URL.revokeObjectURL(previous)
      })
      .catch(() => {})     // no picture, or refused: keep whatever is on screen
    return () => { cancelled = true }
    // `version` changes after an upload or delete anywhere in the app;
    // `refreshKey` is kept for callers that still pass it.
  }, [userId, hasPicture, version, refreshKey])

  const style = { width: size, height: size }

  if (src) return (
    <img src={src} alt="" style={style}
         className="rounded-full object-cover border shrink-0" />
  )

  return (
    <span style={{ ...style, fontSize: size * 0.42 }}
          className="rounded-full bg-maroon text-white font-semibold flex items-center justify-center shrink-0">
      {(name?.[0] ?? '?').toUpperCase()}
    </span>
  )
}
