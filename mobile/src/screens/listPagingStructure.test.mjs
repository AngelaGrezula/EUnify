import { test, describe } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

/**
 * Events list wording and paging, and the paged attendance history.
 * Run with: node --test src/screens/listPagingStructure.test.mjs
 */
const read = (f) => readFileSync(fileURLToPath(new URL(f, import.meta.url)), 'utf8')
const home = read('./HomeScreen.js')
const profile = read('./ProfileScreen.js')
const endpoints = read('../api/endpoints.js')

describe('events wording is general', () => {
  test('no "professional development" copy remains', () => {
    assert.doesNotMatch(home, /professional development/i)
    assert.match(home, /upcoming: 'Here are your upcoming events\.'/)
    assert.match(home, /ongoing:  'Here are your ongoing events\.'/)
    assert.match(home, /past:     'Here are your past events\.'/)
  })
})

describe('events list searches and pages on the server', () => {
  test('search and page are sent to the API, not applied to one page locally', () => {
    assert.match(home, /per_page: 15/)
    assert.match(home, /search: query/)
    assert.doesNotMatch(home, /e\.title\.toLowerCase\(\)\.includes/)
  })
  test('"Show more" appends the next page', () => {
    assert.match(home, /params\(meta\.current_page \+ 1\)/)
    assert.match(home, /\[\.\.\.prev, \.\.\.ev\.data\]/)
  })
})

describe('attendance history is paged', () => {
  test('the endpoint asks for one page at a time', () => {
    assert.match(endpoints, /history:\s+\(page = 1, perPage = 10\) => api\.get\('\/my-attendance', \{ params: \{ page, per_page: perPage \} \}\)/)
  })
  test('the profile loads page 1, appends on Show more, and has loading, empty and error states', () => {
    assert.match(profile, /loadHistory\(1\)/)
    assert.match(profile, /loadHistory\(histMeta\.current_page \+ 1\)/)
    assert.match(profile, /Loading your attendance/)
    assert.match(profile, /No attendance records yet\./)
    assert.match(profile, /could not be loaded/)
    assert.doesNotMatch(profile, /history\.slice\(0, 10\)/)
  })
})
