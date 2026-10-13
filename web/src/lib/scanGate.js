/**
 * ONE SCAN, ONE SUBMISSION.
 *
 * The camera reports a visible QR many times a second. The scanner used to
 * guard itself with React STATE (`scanned`), which only takes effect after the
 * next render - so every detection that arrived before that render started its
 * own check-in. The first request was recorded (201); the rest came back from
 * the server as "already checked in", and each one opened its own result
 * screen or alert. After a failure the guard was reset at once, while the same
 * code was still in front of the camera, so the refusal repeated in a loop.
 *
 * This gate is SYNCHRONOUS (a plain object held in a ref), so a second
 * detection is refused the moment the first is accepted, before any render.
 *
 *   canAcquire(data)  the same test, without taking the lock.
 *   tryAcquire(data)  true for exactly one caller while nothing is in flight;
 *                     false while a request is running, after a success, and
 *                     for `cooldownMs` after a failure FOR THE SAME CODE.
 *   fail(data)        the request failed: unlock, but ignore this same code
 *                     for a short cooldown so a code still on screen does not
 *                     immediately re-trigger the same error. A different code
 *                     (the organizer's QR rotates) is accepted at once, and
 *                     the same one again after the cooldown - retry is never
 *                     blocked for good.
 *   succeed()         the check-in was recorded: stay locked; the screen
 *                     moves on to the result.
 *   reset()           a fresh scanning session (screen refocused or reopened).
 *
 * The server's duplicate protection is unchanged and remains the authority;
 * this only stops the client from asking twice.
 */
export function createScanGate({ cooldownMs = 2500, now = () => Date.now() } = {}) {
  let state = 'idle'            // idle | busy | done
  let lastFailed = null
  let lastFailedAt = 0

  const canAcquire = (data) => state === 'idle'
    && !(data != null && data === lastFailed && now() - lastFailedAt < cooldownMs)

  return {
    /** Would tryAcquire(data) succeed right now? Changes nothing. */
    canAcquire,
    tryAcquire(data) {
      if (!canAcquire(data)) return false
      state = 'busy'
      return true
    },
    fail(data) {
      state = 'idle'
      lastFailed = data ?? null
      lastFailedAt = now()
    },
    succeed() { state = 'done' },
    reset() { state = 'idle'; lastFailed = null; lastFailedAt = 0 },
    get state() { return state },
  }
}
