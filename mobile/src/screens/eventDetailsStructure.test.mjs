import { test, describe } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

/**
 * EVENT DETAILS — WHAT RENDERS WHERE.
 *
 * The mobile project has no React Native renderer to test against, so these
 * pin the structure in the source itself. Each assertion is about PLACEMENT or
 * DATA SOURCE, which is exactly what the defects were:
 *
 *   A  the guest ATTENDANCE section reported `event.attendance`, the guest's
 *      LATEST record, instead of each session's own record;
 *   B  `attendance_note` rendered inside YOUR PARTICIPATION;
 *   C  both Details headers painted status from `event_status` alone.
 *
 * Run with:  node --test src/lib/participationStatus.test.mjs src/screens/eventDetailsStructure.test.mjs
 */

const read = (f) => readFileSync(fileURLToPath(new URL(f, import.meta.url)), 'utf8')
const guestSrc = read('./GuestEventDetailsScreen.js')
const partSrc  = read('./EventDetailsScreen.js')

/** Source between two markers - the marker text must exist. */
const between = (src, from, to) => {
  const a = src.indexOf(from)
  const b = to ? src.indexOf(to, a + from.length) : src.length
  assert.ok(a >= 0, `marker not found: ${from}`)
  assert.ok(b > a, `marker not found after ${from}: ${to}`)
  return src.slice(a, b)
}

const attendanceSection = between(guestSrc, 'function GuestAttendanceSection',
                                            'export default function GuestEventDetailsScreen')
const screenBody        = between(guestSrc, 'export default function GuestEventDetailsScreen', 'const makeStyles')
const participationCard = between(screenBody, 'YOUR PARTICIPATION', '<GuestAttendanceSection')

describe('A: guest attendance is reported per session', () => {
  test('the attendance section never reads the latest-record field', () => {
    assert.doesNotMatch(attendanceSection, /event\.attendance\b(?!_)/)
    assert.doesNotMatch(guestSrc, /event\.attendance\.(status|method)/)
  })

  test('online and on-ground render the same session rows', () => {
    assert.match(attendanceSection, /sessions\.map\(/)
    assert.match(attendanceSection, /<GuestSessionRow\b/)
    // Only one rendering path exists - no separate online branch that returns early.
    assert.doesNotMatch(attendanceSection, /event_mode === 'Online'\)\s*\{\s*return/)
  })

  // CHANGED EXPECTATION: online sessions used to get no controls. The agreed
  // rule is now that Online events support QR check-in when the organizer
  // opens a session, so the controls no longer depend on the event mode.
  test('online sessions get the same controls as on-ground', () => {
    assert.doesNotMatch(attendanceSection, /const controls = !online/)
    assert.match(attendanceSection, /const controls = true/)
    const row = between(guestSrc, 'function GuestSessionRow', 'function GuestAttendanceSection')
    assert.match(row, /\{controls && open && !rec && \(/, 'Check In must be gated on controls')
    assert.match(row, /\{controls && rec && sn\.require_checkout && \(/, 'Check out must be gated on controls')
    assert.match(row, /sn\.my_attendance/)
  })
})

describe('B: attendance_note lives in ATTENDANCE only', () => {
  test('it renders inside the attendance section', () => {
    assert.match(attendanceSection, /event\.attendance_note/)
  })

  test('it does not render inside YOUR PARTICIPATION', () => {
    assert.doesNotMatch(participationCard, /attendance_note/)
  })

  test('the screen body renders it nowhere else', () => {
    // Comments may mention it; no expression may read it.
    assert.doesNotMatch(screenBody, /event\.attendance_note/)
  })
})

describe('C: details headers use the shared lifecycle', () => {
  for (const [name, src] of [['guest', guestSrc], ['participant', partSrc]]) {
    test(`${name} details header uses eventStatusDisplay, not event_status alone`, () => {
      assert.match(src, /import \{ eventStatusDisplay \} from '\.\.\/lib\/participationStatus'/)
      assert.match(src, /eventStatusDisplay\(event\)/)
      assert.doesNotMatch(src, /event\.event_status === 'Ongoing'/)
      assert.doesNotMatch(src, /\(event\.event_status \?\? ''\)\.toUpperCase\(\)/)
    })
  }

  test('participant live banner follows the shared lifecycle', () => {
    assert.match(partSrc, /const live\s+= status\.live/)
  })
})

describe('A: participant online attendance uses the same QR workflow, per session', () => {
  const section = between(partSrc, '<Text style={s.section}>ATTENDANCE</Text>', 'CertificateCard eventId')

  test('the participant screen knows the event mode', () => {
    assert.match(partSrc, /const online\s+= event\.event_mode === 'Online'/)
  })

  // CHANGED EXPECTATION (see above): an Online session the server reports as
  // Open offers Check In exactly like an on-ground one.
  test('an open online session offers Check In, decided by the server status', () => {
    assert.match(section, /const open = shown === 'Open'/)
    assert.doesNotMatch(section, /!online && shown === 'Open'/)
    assert.doesNotMatch(section, /NOT RECORDED/)
    assert.match(section, /\{open && !rec && \(/)
  })

  /**
   * The screen must not decide for itself whether a session has ended. The
   * server reports effective_status - session_status with the configured end
   * time already applied - and the row reads that, so a session an organizer
   * opened manually stops showing OPEN once its window closes.
   */
  test('the status shown is the server\'s effective status, not the stored one', () => {
    assert.match(section, /const shown = sn\.effective_status \?\? sn\.session_status/)
    assert.doesNotMatch(section, /sn\.session_status === 'Open'/)
  })

  test('check-out is offered for every mode when the session requires it', () => {
    assert.match(section, /\{rec && sn\.require_checkout && \(/)
    assert.doesNotMatch(section, /!online && rec/)
  })

  test('every session is still listed with its own record', () => {
    assert.match(section, /sessions\.map\(/)
    assert.match(section, /const rec\s+= recordFor\(sn\)/)
  })
})

describe('C: calendar rows use the shared lifecycle too', () => {
  for (const f of ['./CalendarScreen.js', './GuestCalendarScreen.js']) {
    test(`${f} does not paint raw event_status`, () => {
      const src = read(f)
      assert.match(src, /import \{ eventStatusDisplay \} from '\.\.\/lib\/participationStatus'/)
      assert.match(src, /eventStatusDisplay\(e\)\.live/)
      assert.match(src, /eventStatusDisplay\(e\)\.label/)
      assert.doesNotMatch(src, /e\.event_status === 'Ongoing'/)
      assert.doesNotMatch(src, /\{e\.event_status\}/)
    })
  }
})

describe('D: a read-only preview offers no participant actions', () => {
  const body = between(partSrc, 'export default function EventDetailsScreen', 'const makeStyles')

  test('eligibility is the server\'s can_participate, not a local rule', () => {
    assert.match(body, /const notForMe = event\.can_participate === false/)
  })

  test('the viewer is told the event is not intended for them', () => {
    assert.match(body, /\{notForMe && \(/)
    assert.match(body, /This event is not intended for you/)
  })

  test('registration, survey, attendance and certificate are all gated', () => {
    assert.match(body, /\{!notForMe && event\.enable_registration && \(/)
    assert.match(body, /\{!notForMe && !event\.enable_registration && event\.enable_surveys && \(/)
    assert.match(body, /\{!notForMe && event\.enable_attendance && sessions\.length > 0 && \(/)
    assert.match(body, /\{!notForMe && event\?\.event_id && <CertificateCard/)
    // No ungated copy of any of them remains.
    assert.doesNotMatch(body, /\n\s*\{event\.enable_registration && \(/)
    assert.doesNotMatch(body, /\n\s*\{event\.enable_attendance && sessions\.length > 0 && \(/)
    assert.doesNotMatch(body, /\n\s*\{event\?\.event_id && <CertificateCard/)
  })
})

describe('D: a read-only preview requests no participant-only data', () => {
  const loadFn = between(partSrc, 'const load = async () => {', 'useFocusEffect(useCallback(() => { load() }')

  test('load() stops after the event when can_participate is false', () => {
    const guard = loadFn.indexOf("data.data?.can_participate === false")
    assert.ok(guard > 0, 'the guard exists')
    assert.ok(guard < loadFn.indexOf('events.sessions('), 'it runs before the sessions request')
    assert.ok(guard < loadFn.indexOf('attendance.mine('), 'and before the attendance request')
    assert.ok(guard < loadFn.indexOf('surveys.mine('), 'and before the survey request')
    assert.match(loadFn.slice(guard, loadFn.indexOf('events.sessions(')), /return/)
  })
})
