/**
 * EVENT LIFECYCLE, AS A PARTICIPANT SEES IT — the web copy of the mobile rule.
 *
 * THE SAME RULE, NOT A SECOND ONE. This mirrors mobile/src/lib/
 * participationStatus.js (`isEventPast`, `eventStatusDisplay`) line for line.
 * The web and mobile apps are separate bundles with no shared package, so the
 * rule is written once per client; eventLifecycle.test.js pins the same cases
 * the mobile suite pins, so the two cannot drift apart unnoticed.
 *
 * WHY THE WEB NEEDS IT. Every web card and header painted `event_status`
 * straight through. The stored status is the organizer's declaration and lags
 * reality: an event that finished at 15:24 stays "Ongoing" until someone
 * completes it. The guest listing already files that event under PAST - the
 * server buckets by end time - so a card on the PAST tab said ONGOING, and the
 * details page under it showed a green ONGOING pill and a "live" banner.
 *
 * Staff views do NOT use this. An organizer is managing the stored status and
 * needs to see what it actually is.
 */

/** Statuses that mean the event is over whatever the clock says. */
export const FINISHED_STATUSES = ['Completed', 'Cancelled', 'Archived']

/** Has this event finished? Its status says so, or its end time has passed. */
export function isEventPast(event) {
  if (!event) return false
  if (FINISHED_STATUSES.includes(event.event_status)) return true

  const end = event.end_datetime ? new Date(event.end_datetime) : null
  return !!end && !Number.isNaN(end.getTime()) && end < new Date()
}

/**
 * The status as a pill or banner states it.
 *
 * ENDED only where the clock has overtaken a status that has not caught up; a
 * declared finish (Completed / Cancelled / Archived) is shown as declared, and
 * a genuinely running Ongoing event is untouched and live.
 *
 * @returns {{past: boolean, live: boolean, label: string}}
 */
export function eventStatusDisplay(event) {
  const stored = String(event?.event_status ?? '')
  const past   = isEventPast(event)

  return {
    past,
    live: !past && stored === 'Ongoing',
    label: (past && !FINISHED_STATUSES.includes(stored) ? 'Ended' : stored).toUpperCase(),
  }
}

/**
 * The attendance OUTCOME of a finished event, from the server's `my_attended`.
 *
 * Nothing is inferred: before the event ends there is no outcome; afterwards
 * true is ATTENDED, false is NOT ATTENDED, and null - the event took no
 * attendance - is neither, so nobody is accused of missing an event that never
 * checked anyone in. Same branch as the mobile resolver's headline.
 *
 * @returns {'ATTENDED'|'NOT_ATTENDED'|null}
 */
export function attendanceOutcome(event) {
  if (!isEventPast(event)) return null
  if (event?.my_attended === true)  return 'ATTENDED'
  if (event?.my_attended === false) return 'NOT_ATTENDED'
  return null
}
