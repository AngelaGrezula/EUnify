/**
 * PARTICIPATION STATUS — ONE RESOLVER, BOTH AUDIENCES.
 *
 * Guest and internal participant were each deciding, in their own screen, what
 * an event card should say. That is how the two drifted: the participant card
 * hard-coded "ATTENDED" onto every event in the past tab, and the guest card
 * went on showing "REGISTERED" for an event that had already finished. Neither
 * was reading a condition — both were reading the TAB.
 *
 * This module holds the decisions and nothing else. It renders nothing, fetches
 * nothing, and knows about no screen. Each caller normalises its own payload
 * into the shape below and renders the badges it gets back, so the two
 * audiences cannot disagree about the same underlying state.
 *
 * THE SIX CONDITIONS ARE RESOLVED INDEPENDENTLY, and none of them is inferred
 * from another:
 *
 *   1. event lifecycle        — is this event over?
 *   2. registration           — is this person registered?
 *   3. registration window    — may they still register, or still cancel?
 *   4. attendance             — did the server record them as present?
 *   5. survey                 — is one available, and have they submitted it?
 *   6. certificate            — does CertificateService say they are eligible?
 *
 * In particular, none of these hold:
 *   past          => attended          (a registrant who never came is NOT
 *                                       attended; only a qualifying record is)
 *   past          => survey done       (the survey may be open, or unanswered)
 *   past          => certificate       (requirements are configurable)
 *   registered    => attended          (signing up is not turning up)
 *   survey done   => certificate       (only one of three possible requirements)
 *
 * A badge carries a `tone`, not a colour: the two apps draw the same tone with
 * their own palettes, and neither invents a new one.
 */

/** Badge identities, so callers match on a constant rather than a label. */
export const BADGE = {
  REGISTERED:    'REGISTERED',
  REGISTER:      'REGISTER',
  ATTENDED:      'ATTENDED',
  NOT_ATTENDED:  'NOT_ATTENDED',
  ANSWER_SURVEY: 'ANSWER_SURVEY',
  SURVEY_DONE:   'SURVEY_DONE',
  CERTIFICATE:   'CERTIFICATE',
}

/**
 * Resolve the badges for one event, for one person.
 *
 * @param {object}  state
 * @param {boolean} state.isPast          The event has finished.
 * @param {boolean} state.registered      This person holds a registration.
 * @param {boolean} state.requiresRegistration  The organizer takes registrations.
 * @param {boolean} state.registrationOpen      Registration is currently open.
 * @param {boolean|null} state.attended   Server's answer: true / false, or null
 *                                        when attendance does not apply to this
 *                                        event. null is NOT "did not attend".
 * @param {object|null} state.survey      { available, submitted } or null.
 * @param {object|null} state.certificate { enabled, eligible } or null.
 * @returns {{key: string, label: string, tone: string, actionable: boolean}[]}
 */
export function resolveParticipationBadges({
  isPast = false,
  registered = false,
  requiresRegistration = false,
  registrationOpen = false,
  attended = null,
  survey = null,
  certificate = null,
} = {}) {
  const badges = []

  // 1 + 2 + 3 + 4 — the headline state.
  //
  // ONCE AN EVENT IS OVER, ATTENDANCE IS THE OUTCOME and registration is only
  // how the person got there, so REGISTERED is not repeated. Before it is over,
  // attendance has not happened yet and registration is the whole story.
  if (isPast) {
    // null means the event took no attendance, so neither label is true and
    // neither is shown. Inventing NOT ATTENDED here would accuse someone of
    // missing an event that never checked anyone in.
    if (attended === true)  badges.push(badge(BADGE.ATTENDED, 'ATTENDED', 'neutral'))
    if (attended === false) badges.push(badge(BADGE.NOT_ATTENDED, 'NOT ATTENDED', 'muted'))
  } else if (registered) {
    badges.push(badge(BADGE.REGISTERED, 'REGISTERED', 'positive'))
  } else if (requiresRegistration && registrationOpen) {
    // Offered only where the organizer actually takes registrations AND the
    // window is open, so the action is never one the server would refuse.
    badges.push(badge(BADGE.REGISTER, 'REGISTER', 'primary', true))
  }

  // 5 — the survey is independent of every other condition, including whether
  // the event is over: an open survey on a finished event is still answerable,
  // and a submitted survey on an ongoing one is still done.
  if (survey?.submitted) {
    badges.push(badge(BADGE.SURVEY_DONE, 'SURVEY DONE', 'positive'))
  } else if (survey?.available) {
    badges.push(badge(BADGE.ANSWER_SURVEY, 'ANSWER SURVEY', 'primary', true))
  }

  // 6 — the certificate is CertificateService's verdict and nothing else. It is
  // shown only when that verdict is "eligible"; being past, having attended, or
  // having answered the survey each mean nothing on their own, because which
  // requirements apply is configured per event.
  if (certificate?.enabled && certificate?.eligible) {
    badges.push(badge(BADGE.CERTIFICATE, 'CERTIFICATE', 'gold', true))
  }

  return badges
}

function badge(key, label, tone, actionable = false) {
  return { key, label, tone, actionable }
}

/** Statuses that mean the event is over whatever the clock says. */
const FINISHED_STATUSES = ['Completed', 'Cancelled', 'Archived']

/**
 * Has this event finished?
 *
 * TWO INDEPENDENT WAYS AN EVENT IS PAST, and both are consulted:
 *
 *   1. its status says so - Completed, Cancelled or Archived;
 *   2. its end_datetime has passed.
 *
 * THE SECOND USED TO BE UNREACHABLE FOR THE STATUSES THAT NEEDED IT MOST. This
 * returned false outright for Published and Ongoing before ever looking at the
 * end time, on the assumption that those statuses mean "still active". They do
 * not: a status is the organizer's declaration and it lags reality, so an event
 * that finished at 15:24 sat at Ongoing all evening and was reported as not
 * past. The card then took the registration branch and said REGISTERED for an
 * event the participant had already attended, while the event's own details
 * screen correctly showed Present - the two disagreeing about the same event.
 *
 * Only the finished statuses short-circuit now; everything else falls through
 * to the end time, which is the fact. An event with no end time and no finished
 * status is not past.
 */
export function isEventPast(event) {
  if (!event) return false
  if (FINISHED_STATUSES.includes(event.event_status)) return true

  const end = event.end_datetime ? new Date(event.end_datetime) : null
  return !!end && !Number.isNaN(end.getTime()) && end < new Date()
}

/**
 * THE EVENT'S LIFECYCLE, AS A HEADER STATES IT.
 *
 * NOT A SECOND LIFECYCLE. This is `isEventPast` above, worded for a pill - it
 * decides nothing of its own and has no rule the card does not already use.
 *
 * WHY IT EXISTS. The two Event Details screens each painted the pill straight
 * from `event_status`, green when that string was 'Ongoing', and the internal
 * one raised a "Live Event in Progress" banner on the same test. Meanwhile the
 * card that got the participant there resolves its badges through
 * `isEventPast`, which reads the END TIME as well as the status. So an event
 * that finished at 15:24 and was still stored as Ongoing produced a card
 * saying ATTENDED and, one tap later, a green ONGOING pill above a live
 * banner - the same event, described two ways, in two screens, from one
 * payload.
 *
 * The stored status is the ORGANIZER'S DECLARATION and it lags reality; the
 * end time is the fact. So when the two disagree the fact wins and the pill
 * reads ENDED. Nothing is inferred beyond that: a status the organizer has
 * actually declared finished - Completed, Cancelled, Archived - is shown in
 * their own words, because those say more than "ended" does, and an event that
 * is genuinely still running is untouched.
 *
 * @returns {{past: boolean, live: boolean, label: string}}
 */
export function eventStatusDisplay(event) {
  const stored = String(event?.event_status ?? '')
  const past   = isEventPast(event)

  return {
    past,
    // Live is now "running", not merely "labelled Ongoing". An event past its
    // end time is never live, whatever its stored status still says.
    live: !past && stored === 'Ongoing',
    // ENDED only where the clock has overtaken a status that has not caught
    // up. A declared finish is reported as declared.
    label: (past && !FINISHED_STATUSES.includes(stored) ? 'Ended' : stored).toUpperCase(),
  }
}

/**
 * The internal participant's payload, in the shape above.
 *
 * `my_attended` and `certificate` are attached by the events listing;
 * `mySurvey` is one entry of the existing /my-surveys feed.
 */
export function participantState(event, mySurvey) {
  return {
    isPast: isEventPast(event),
    registered: !!event?.is_registered,
    requiresRegistration: !!event?.enable_registration,
    // THE SERVER'S OWN REGISTRATION WINDOW.
    //
    // This used to read `can_cancel_registration`, which answers a different
    // question: cancelling is about undoing a registration, and its window is
    // not the registration window - it ignores registration_start entirely. So
    // Register could be offered before the organizer had opened registration.
    // `registration_open` is EventService::registrationWindowBlockReason,
    // reported per event.
    registrationOpen: !!event?.registration_open,
    attended: event?.my_attended ?? null,
    survey: event?.enable_surveys
      ? { available: mySurvey?.state === 'ANSWER_SURVEY',
          submitted: mySurvey?.state === 'SURVEY_DONE' }
      : null,
    certificate: event?.certificate ?? null,
  }
}

/**
 * The guest's payload, in the same shape.
 *
 * Different field names, identical concepts - which is the point. A guest whose
 * attendance was recorded as Present reaches exactly the same badge as an
 * internal participant in the same position.
 */
export function guestState(event) {
  return {
    isPast: isEventPast(event),
    registered: !!event?.registered,
    requiresRegistration: !!event?.requires_registration,
    // BOTH SERVER FLAGS, because a guest needs both to be true.
    //
    // This used to read `can_participate` alone, which says only that the guest
    // is allowed to take part in this event at all - nothing about whether
    // registration is currently open. `registration_open` is the SAME
    // EventService predicate the university payload carries; `can_participate`
    // adds the guest-only gates (visibility, external participation,
    // invitation). Together they are exactly what the guest register endpoint
    // enforces, so the badge is never an action the server would refuse.
    registrationOpen: !!event?.registration_open && !!event?.can_participate,
    // THE SERVER'S ANSWER, under the same field name the university payload
    // uses. This used to derive from `attendance.status`, the guest's LATEST
    // record - which is the wrong question twice over: a guest present at one
    // session and absent at another has a latest record that may say either,
    // and a guest with no record at all came back null even where the event
    // took attendance and they simply never arrived. `my_attended` asks
    // whether ANY qualifying record exists, which is what the badge means and
    // what the certificate asks.
    attended: event?.my_attended ?? null,
    survey: event?.survey
      ? { available: !!(event.survey.eligible && event.survey.accepting
                        && !event.survey.already_submitted),
          submitted: !!event.survey.already_submitted }
      : null,
    certificate: event?.certificate ?? null,
  }
}
