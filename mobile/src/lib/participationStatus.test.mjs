import { test, describe } from 'node:test'
import assert from 'node:assert/strict'

import {
  BADGE, resolveParticipationBadges, isEventPast,
  participantState, guestState, eventStatusDisplay,
} from './participationStatus.js'

/**
 * THE STATUS RULES, PINNED.
 *
 * Every case here is a combination that was previously decided by the tab a
 * card happened to be on, or by an assumption ("past means attended"). These
 * assert the conditions instead, and the last group asserts the thing the whole
 * module exists for: a guest and an internal participant in the SAME underlying
 * state reach the SAME badges.
 *
 * Run with:  node --test src/lib/
 */

const keys = (state) => resolveParticipationBadges(state).map((b) => b.key)

describe('ongoing and upcoming events', () => {
  test('registered shows REGISTERED', () => {
    assert.deepEqual(keys({ isPast: false, registered: true }), [BADGE.REGISTERED])
  })

  test('not registered, registration open, shows REGISTER', () => {
    assert.deepEqual(
      keys({ isPast: false, registered: false, requiresRegistration: true, registrationOpen: true }),
      [BADGE.REGISTER])
  })

  test('registration disabled shows no Register action', () => {
    assert.deepEqual(
      keys({ isPast: false, registered: false, requiresRegistration: false, registrationOpen: true }),
      [])
  })

  test('registration closed shows no Register action', () => {
    assert.deepEqual(
      keys({ isPast: false, registered: false, requiresRegistration: true, registrationOpen: false }),
      [])
  })
})

describe('the registration window — the server\'s condition, not a stand-in', () => {
  // These four are the cases the previous version got wrong: it inferred the
  // window from can_cancel_registration (internal) and can_participate (guest),
  // neither of which is the registration window.

  test('registration not yet open offers no Register', () => {
    const e = { event_status: 'Published', enable_registration: true,
                registration_open: false }
    assert.deepEqual(keys(participantState(e, null)), [])
  })

  test('registration currently open offers Register', () => {
    const e = { event_status: 'Published', enable_registration: true,
                registration_open: true }
    assert.deepEqual(keys(participantState(e, null)), ['REGISTER'])
  })

  test('registration closed offers no Register', () => {
    const e = { event_status: 'Published', enable_registration: true,
                registration_open: false }
    assert.deepEqual(keys(participantState(e, null)), [])
  })

  test('registration disabled offers no Register even when the window is open', () => {
    const e = { event_status: 'Published', enable_registration: false,
                registration_open: true }
    assert.deepEqual(keys(participantState(e, null)), [])
  })

  test('already registered shows REGISTERED, not Register', () => {
    const e = { event_status: 'Published', enable_registration: true,
                registration_open: true, is_registered: true }
    assert.deepEqual(keys(participantState(e, null)), ['REGISTERED'])
  })

  test('guest and internal read the SAME registration condition', () => {
    // Same underlying event: registration enabled, window closed.
    const internal = participantState(
      { event_status: 'Published', enable_registration: true, registration_open: false }, null)
    const guest = guestState(
      { event_status: 'Published', requires_registration: true,
        registration_open: false, can_participate: true })

    assert.equal(internal.registrationOpen, false)
    assert.equal(guest.registrationOpen, false)
    assert.deepEqual(keys(guest), keys(internal))
  })

  test('guest and internal agree when the window IS open', () => {
    const internal = participantState(
      { event_status: 'Published', enable_registration: true, registration_open: true }, null)
    const guest = guestState(
      { event_status: 'Published', requires_registration: true,
        registration_open: true, can_participate: true })

    assert.deepEqual(keys(guest), keys(internal))
    assert.deepEqual(keys(guest), ['REGISTER'])
  })

  test('a guest who may not participate gets no Register, open window or not', () => {
    // can_participate carries the guest-only gates: visibility, external
    // participation, invitation. Both must hold, exactly as the endpoint requires.
    const guest = guestState(
      { event_status: 'Published', requires_registration: true,
        registration_open: true, can_participate: false })
    assert.deepEqual(keys(guest), [])
  })

  test('UPCOMING with an open window offers Register', () => {
    const e = { event_status: 'Published', enable_registration: true,
                registration_open: true }
    assert.deepEqual(keys(participantState(e, null)), ['REGISTER'])
  })

  test('ONGOING with an open window offers Register — lifecycle is not the rule', () => {
    // The organizer's registration PERIOD governs, not whether the event has
    // started. This is the case the removed $allowOngoing flag used to answer
    // differently for a guest and an internal participant.
    const internal = participantState(
      { event_status: 'Ongoing', enable_registration: true, registration_open: true }, null)
    const guest = guestState(
      { event_status: 'Ongoing', requires_registration: true,
        registration_open: true, can_participate: true })

    assert.deepEqual(keys(internal), ['REGISTER'])
    assert.deepEqual(keys(guest), keys(internal),
      'An ongoing event must read the same for both audiences.')
  })

  test('ONGOING with a closed window offers no Register', () => {
    const internal = participantState(
      { event_status: 'Ongoing', enable_registration: true, registration_open: false }, null)
    const guest = guestState(
      { event_status: 'Ongoing', requires_registration: true,
        registration_open: false, can_participate: true })

    assert.deepEqual(keys(internal), [])
    assert.deepEqual(keys(guest), keys(internal))
  })

  test('a past event never offers Register, whatever the window says', () => {
    const e = { event_status: 'Completed', enable_registration: true,
                registration_open: true, my_attended: null }
    assert.deepEqual(keys(participantState(e, null)), [])
  })

  test('cancellation state does NOT decide whether Register is offered', () => {
    // The precise bug: can_cancel_registration was standing in for the
    // registration window, and it ignores registration_start.
    const e = { event_status: 'Published', enable_registration: true,
                registration_open: false, can_cancel_registration: true }
    assert.deepEqual(keys(participantState(e, null)), [])
  })
})

describe('past events — attendance is the outcome, never assumed', () => {
  test('attended shows ATTENDED', () => {
    assert.deepEqual(keys({ isPast: true, attended: true }), [BADGE.ATTENDED])
  })

  test('not attended shows NOT ATTENDED', () => {
    assert.deepEqual(keys({ isPast: true, attended: false }), [BADGE.NOT_ATTENDED])
  })

  test('a registrant who did not attend is NOT reported as attended', () => {
    // The precise bug: the participant card labelled the whole past tab
    // "ATTENDED", so registering was enough to be told you had been there.
    assert.deepEqual(keys({ isPast: true, registered: true, attended: false }),
                     [BADGE.NOT_ATTENDED])
  })

  test('REGISTERED is not repeated once the event is over', () => {
    assert.ok(!keys({ isPast: true, registered: true, attended: true }).includes(BADGE.REGISTERED))
  })

  test('an event that took no attendance claims neither label', () => {
    // null is "attendance does not apply", which is not the same as absent.
    assert.deepEqual(keys({ isPast: true, registered: true, attended: null }), [])
  })
})

describe('survey — independent of lifecycle and of everything else', () => {
  test('available and unsubmitted offers the survey', () => {
    assert.deepEqual(keys({ survey: { available: true, submitted: false } }),
                     [BADGE.ANSWER_SURVEY])
  })

  test('submitted shows SURVEY DONE', () => {
    assert.deepEqual(keys({ survey: { available: false, submitted: true } }),
                     [BADGE.SURVEY_DONE])
  })

  test('an existing survey does NOT imply completion', () => {
    const k = keys({ isPast: true, attended: true, survey: { available: true, submitted: false } })
    assert.ok(k.includes(BADGE.ANSWER_SURVEY))
    assert.ok(!k.includes(BADGE.SURVEY_DONE))
  })

  test('a past event does not imply a completed survey', () => {
    assert.deepEqual(keys({ isPast: true, attended: true, survey: null }), [BADGE.ATTENDED])
  })
})

describe('certificate — CertificateService only', () => {
  test('eligible shows CERTIFICATE', () => {
    assert.deepEqual(keys({ certificate: { enabled: true, eligible: true } }), [BADGE.CERTIFICATE])
  })

  test('enabled but not eligible shows no certificate action', () => {
    assert.deepEqual(keys({ certificate: { enabled: true, eligible: false } }), [])
  })

  test('disabled shows no certificate action', () => {
    assert.deepEqual(keys({ certificate: { enabled: false, eligible: true } }), [])
  })

  test('a completed survey does NOT imply certificate eligibility', () => {
    const k = keys({ survey: { submitted: true }, certificate: { enabled: true, eligible: false } })
    assert.deepEqual(k, [BADGE.SURVEY_DONE])
  })

  test('attendance alone does NOT imply certificate eligibility', () => {
    const k = keys({ isPast: true, attended: true, certificate: { enabled: true, eligible: false } })
    assert.deepEqual(k, [BADGE.ATTENDED])
  })
})

describe('the combinations the spec calls out', () => {
  test('ongoing: REGISTERED + ANSWER SURVEY', () => {
    assert.deepEqual(
      keys({ isPast: false, registered: true, survey: { available: true } }),
      [BADGE.REGISTERED, BADGE.ANSWER_SURVEY])
  })

  test('ongoing: REGISTERED + SURVEY DONE + CERTIFICATE', () => {
    assert.deepEqual(
      keys({ isPast: false, registered: true, survey: { submitted: true },
             certificate: { enabled: true, eligible: true } }),
      [BADGE.REGISTERED, BADGE.SURVEY_DONE, BADGE.CERTIFICATE])
  })

  test('past: ATTENDED + SURVEY DONE + CERTIFICATE', () => {
    assert.deepEqual(
      keys({ isPast: true, attended: true, survey: { submitted: true },
             certificate: { enabled: true, eligible: true } }),
      [BADGE.ATTENDED, BADGE.SURVEY_DONE, BADGE.CERTIFICATE])
  })

  test('past: NOT ATTENDED + ANSWER SURVEY', () => {
    assert.deepEqual(
      keys({ isPast: true, attended: false, survey: { available: true } }),
      [BADGE.NOT_ATTENDED, BADGE.ANSWER_SURVEY])
  })
})

describe('isEventPast — status OR end time, never status alone', () => {
  const PASSED = '2000-01-01T00:00:00+08:00'
  const FUTURE = '2999-01-01T00:00:00+08:00'

  test('a finished status is past whatever the clock says', () => {
    for (const st of ['Completed', 'Cancelled', 'Archived']) {
      assert.equal(isEventPast({ event_status: st }), true, `${st} must be past`)
    }
  })

  test('PUBLISHED with an end time already passed is PAST', () => {
    // The bug this replaces: Published returned false before the end time was
    // ever consulted, so an event that finished hours ago was reported active
    // and its card said REGISTERED instead of the attendance outcome.
    assert.equal(isEventPast({ event_status: 'Published', end_datetime: PASSED }), true)
  })

  test('ONGOING with an end time already passed is PAST', () => {
    // Same bug. A status lags reality; the end time is the fact.
    assert.equal(isEventPast({ event_status: 'Ongoing', end_datetime: PASSED }), true)
  })

  test('ONGOING with a future end time is NOT past', () => {
    assert.equal(isEventPast({ event_status: 'Ongoing', end_datetime: FUTURE }), false)
  })

  test('PUBLISHED with a future end time is NOT past', () => {
    assert.equal(isEventPast({ event_status: 'Published', end_datetime: FUTURE }), false)
  })

  test('no end time and no finished status is not past', () => {
    assert.equal(isEventPast({ event_status: 'Published' }), false)
  })

  test('an unknown status falls back to the end time', () => {
    assert.equal(isEventPast({ event_status: 'Something', end_datetime: PASSED }), true)
    assert.equal(isEventPast({ event_status: 'Something', end_datetime: FUTURE }), false)
  })
})

describe('the finished-event card — the bug the screenshots showed', () => {
  const ENDED = '2000-01-01T00:00:00+08:00'

  test('an ONGOING event that has ended reports attendance, not REGISTERED', () => {
    // Exactly the reported case: status still Ongoing, end time passed, the
    // participant registered AND attended. The card said REGISTERED while the
    // details screen said Present - the two disagreeing about one event.
    const internal = participantState({
      event_status: 'Ongoing', end_datetime: ENDED,
      enable_registration: true, is_registered: true,
      enable_attendance: true, my_attended: true,
      enable_surveys: true,
    }, { state: 'SURVEY_DONE' })

    const k = keys(internal)
    assert.ok(!k.includes(BADGE.REGISTERED), 'REGISTERED must not survive the event')
    assert.deepEqual(k, [BADGE.ATTENDED, BADGE.SURVEY_DONE])
  })

  test('the guest reads the same finished event the same way', () => {
    const guest = guestState({
      event_status: 'Ongoing', end_datetime: ENDED,
      requires_registration: true, registered: true, can_participate: true,
      my_attended: true,
      survey: { eligible: true, accepting: true, already_submitted: true },
    })

    assert.deepEqual(keys(guest), [BADGE.ATTENDED, BADGE.SURVEY_DONE])
  })

  test('registered but absent at a finished event reads NOT ATTENDED', () => {
    const internal = participantState({
      event_status: 'Published', end_datetime: ENDED,
      enable_registration: true, is_registered: true,
      enable_attendance: true, my_attended: false,
    }, null)
    assert.deepEqual(keys(internal), [BADGE.NOT_ATTENDED])
  })
})

describe('guest attendance comes from my_attended, like the participant', () => {
  const ENDED = '2000-01-01T00:00:00+08:00'

  test('guest my_attended true -> ATTENDED', () => {
    assert.deepEqual(keys(guestState({ event_status: 'Completed', my_attended: true })),
                     [BADGE.ATTENDED])
  })

  test('guest my_attended false -> NOT ATTENDED', () => {
    assert.deepEqual(keys(guestState({ event_status: 'Completed', my_attended: false })),
                     [BADGE.NOT_ATTENDED])
  })

  test('guest my_attended null -> no invented attendance result', () => {
    assert.deepEqual(keys(guestState({ event_status: 'Completed', my_attended: null })), [])
  })

  test('the LATEST record no longer decides it', () => {
    // A guest present at one session and absent at a later one has a latest
    // record saying Absent. my_attended asks whether ANY qualifying record
    // exists, which is the question the badge means and the one the
    // certificate asks.
    const guest = guestState({
      event_status: 'Completed', end_datetime: ENDED,
      my_attended: true, attendance: { status: 'Absent', method: 'QR' },
    })
    assert.deepEqual(keys(guest), [BADGE.ATTENDED])
  })

  test('guest and internal agree on every attendance value', () => {
    for (const v of [true, false, null]) {
      const internal = participantState(
        { event_status: 'Completed', enable_attendance: true, my_attended: v }, null)
      const guest = guestState({ event_status: 'Completed', my_attended: v })
      assert.deepEqual(keys(guest), keys(internal), `my_attended=${v} must read alike`)
    }
  })
})

describe('guest and internal reach the same badges from the same state', () => {
  test('present, survey outstanding, certificate not eligible', () => {
    const participantEvent = {
      event_status: 'Completed', is_registered: true, enable_registration: true,
      enable_surveys: true, my_attended: true,
      certificate: { enabled: true, eligible: false },
    }
    const guestEvent = {
      event_status: 'Completed', registered: true, requires_registration: true,
      // The server's own field, same name and meaning as the participant's.
      // This fixture used to carry `attendance: { status: 'Present' }` and the
      // client mapped Present/Late itself; that mapping now lives on the
      // server, where it shares CertificateService's constant.
      my_attended: true,
      survey: { eligible: true, accepting: true, already_submitted: false },
      certificate: { enabled: true, eligible: false },
    }

    const fromParticipant = keys(participantState(participantEvent, { state: 'ANSWER_SURVEY' }))
    const fromGuest       = keys(guestState(guestEvent))

    assert.deepEqual(fromParticipant, [BADGE.ATTENDED, BADGE.ANSWER_SURVEY])
    assert.deepEqual(fromGuest, fromParticipant,
      'A guest and an internal participant in the same state must read the same.')
  })

  // The Present/Late/Absent MAPPING is no longer the client's to make - the
  // server resolves it into `my_attended` using CertificateService's own
  // constant, and GuestParticipantTest asserts that mapping directly. What the
  // client still owns, and what these assert, is that it renders the server's
  // answer faithfully for every value.
  test('the server saying attended reads as ATTENDED', () => {
    assert.deepEqual(
      keys(guestState({ event_status: 'Completed', my_attended: true })),
      [BADGE.ATTENDED])
  })

  test('the server saying not attended reads as NOT ATTENDED', () => {
    assert.deepEqual(
      keys(guestState({ event_status: 'Completed', my_attended: false })),
      [BADGE.NOT_ATTENDED])
  })
})

/**
 * C — THE CARD AND THE DETAILS HEADER AGREE ABOUT A FINISHED EVENT.
 *
 * The details pill used to be painted from `event_status` alone, green for
 * 'Ongoing', while the card resolved through isEventPast (status OR end time).
 * An event past its end time but still stored as Ongoing was therefore ATTENDED
 * on the card and a live ONGOING pill on Details.
 */
describe('C: event details header follows the same lifecycle as the card', () => {
  const hourAgo = () => new Date(Date.now() - 3600_000).toISOString()
  const inHours = () => new Date(Date.now() + 3 * 3600_000).toISOString()

  test('end time passed, still stored Ongoing: header is ENDED and not live', () => {
    const e = { event_status: 'Ongoing', end_datetime: hourAgo() }
    assert.deepEqual(eventStatusDisplay(e), { past: true, live: false, label: 'ENDED' })
  })

  test('end time passed, still stored Published: header is ENDED', () => {
    const e = { event_status: 'Published', end_datetime: hourAgo() }
    assert.equal(eventStatusDisplay(e).label, 'ENDED')
    assert.equal(eventStatusDisplay(e).live, false)
  })

  test('genuinely running: header is ONGOING and live', () => {
    const e = { event_status: 'Ongoing', end_datetime: inHours() }
    assert.deepEqual(eventStatusDisplay(e), { past: false, live: true, label: 'ONGOING' })
  })

  test('a declared finish is shown in the organizer\'s own words', () => {
    for (const st of ['Completed', 'Cancelled', 'Archived']) {
      const d = eventStatusDisplay({ event_status: st, end_datetime: inHours() })
      assert.equal(d.label, st.toUpperCase())
      assert.equal(d.live, false)
      assert.equal(d.past, true)
    }
  })

  test('upcoming Published is untouched', () => {
    assert.deepEqual(eventStatusDisplay({ event_status: 'Published', end_datetime: inHours() }),
      { past: false, live: false, label: 'PUBLISHED' })
  })

  test('header past-ness is exactly the card\'s past-ness, for both audiences', () => {
    const cases = [
      { event_status: 'Ongoing',   end_datetime: hourAgo() },
      { event_status: 'Published', end_datetime: hourAgo() },
      { event_status: 'Ongoing',   end_datetime: inHours() },
      { event_status: 'Completed', end_datetime: inHours() },
      { event_status: 'Published', end_datetime: null },
    ]
    for (const e of cases) {
      assert.equal(eventStatusDisplay(e).past, guestState(e).isPast)
      assert.equal(eventStatusDisplay(e).past, participantState(e, null).isPast)
      // A live header is never shown for an event the card treats as past.
      if (guestState(e).isPast) assert.equal(eventStatusDisplay(e).live, false)
    }
  })

  test('the screenshot case: card ATTENDED / NOT ATTENDED, header not active', () => {
    const attended = { event_status: 'Ongoing', end_datetime: hourAgo(), registered: true, my_attended: true }
    const missed   = { ...attended, my_attended: false }

    assert.deepEqual(keys(guestState(attended)), [BADGE.ATTENDED])
    assert.deepEqual(keys(guestState(missed)),   [BADGE.NOT_ATTENDED])
    assert.equal(eventStatusDisplay(attended).live, false)
    assert.notEqual(eventStatusDisplay(attended).label, 'ONGOING')
  })
})

/**
 * A — MULTI-SESSION: the overall card state is the server's my_attended.
 * Present at one session and Absent at a later one must still read ATTENDED;
 * the details screen shows the sessions themselves (see the structure test).
 */
describe('A: multi-session guest attendance on the card', () => {
  test('my_attended true with a newer Absent record still reads ATTENDED', () => {
    const e = { event_status: 'Completed', registered: true, my_attended: true,
                // The legacy latest-record field says Absent; it must be ignored.
                attendance: { status: 'Absent', method: 'Online Report' } }
    assert.deepEqual(keys(guestState(e)), [BADGE.ATTENDED])
  })
})
