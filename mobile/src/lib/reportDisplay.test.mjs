import { test, describe } from 'node:test'
import assert from 'node:assert/strict'
import {
  summaryCards, barRows, attendanceBars, registrationBars, reportStatusLabel, versionSourceLabel, paragraphs,
} from './reportDisplay.js'

/** Run with: node --test src/lib/reportDisplay.test.mjs */

const A = {
  registration: { applicable: true, registered: 5 },
  attendance: { applicable: true, attended: 4, registered_attended: 3, attendance_rate: 60,
    records_by_status: { Present: 4, Late: 1, Absent: 2, Excused: 1 } },
  survey: { applicable: true, response_count: 3 },
}
const NONE = {
  registration: { applicable: false, registered: null, reason: 'Registration was not required for this event.' },
  attendance: { applicable: false, reason: 'Attendance was not taken for this event.' },
  survey: { applicable: false, reason: 'Surveys were not enabled for this event.' },
}

describe('report summary on mobile', () => {
  test('shows the server figures', () => {
    assert.deepEqual(summaryCards(A).map((c) => c.value), ['5', '4', '60%', '3'])
  })
  test('not applicable is N/A with its reason - never 0', () => {
    const cards = summaryCards(NONE)
    assert.deepEqual(cards.map((c) => c.value), ['N/A', 'N/A', 'N/A', 'N/A'])
    assert.match(cards[0].hint, /not required/)
    assert.ok(!cards.some((c) => c.value === '0'))
  })
  test('no rate without a registered total', () => {
    const c = summaryCards({ ...A, attendance: { ...A.attendance, attendance_rate: null,
      attendance_rate_reason: 'Registration was not required.' } })
    assert.equal(c[2].value, 'N/A'); assert.match(c[2].hint, /not required/)
  })
})

describe('bars', () => {
  test('attendance bars use the recorded counts', () => {
    const rows = attendanceBars(A.attendance)
    assert.deepEqual(rows.map((r) => [r.label, r.value]), [['Present', 4], ['Late', 1], ['Absent', 2], ['Excused', 1]])
    assert.equal(rows[0].fraction, 1); assert.equal(rows[1].fraction, 0.25)
  })
  test('no chart when attendance does not apply', () => {
    assert.equal(attendanceBars(NONE.attendance), null)
    assert.equal(registrationBars(A.registration, NONE.attendance), null)
    assert.equal(registrationBars(NONE.registration, A.attendance), null)
  })
  test('registration vs attendance', () => {
    assert.deepEqual(registrationBars(A.registration, A.attendance).map((r) => r.value), [5, 3])
  })
  test('a rating is measured against its own scale', () => {
    assert.deepEqual(barRows([{ label: 'a', value: 3, full: 5 }, { label: 'b', value: 9, full: 10 }]).map((r) => r.fraction), [0.6, 0.9])
  })
  test('all zeros draw empty bars, not full ones', () => {
    assert.deepEqual(barRows([{ label: 'x', value: 0 }]).map((r) => r.fraction), [0])
  })
})

describe('labels', () => {
  test('finalized is the approval', () => assert.equal(reportStatusLabel('Finalized'), 'Finalized · Approved'))
  test('archived and draft are shown as stored', () => {
    assert.equal(reportStatusLabel('Archived'), 'Archived'); assert.equal(reportStatusLabel('Draft'), 'Draft')
  })
  test('an AI version is never shown as the organizer\'s', () => {
    assert.match(versionSourceLabel('AIGenerated'), /Google Gemini draft/)
    assert.equal(versionSourceLabel('HumanEdited'), 'Organizer-saved')
  })
  test('narrative paragraphs', () => assert.deepEqual(paragraphs('a\n\n  b \n\n\n'), ['a', 'b']))
})
