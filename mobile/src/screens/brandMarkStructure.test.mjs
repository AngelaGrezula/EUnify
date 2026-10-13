import { test, describe } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync, existsSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

/**
 * Brand emblem on the welcome and sign-in screens: the same icon-only, tightly
 * cropped emblem at the same share of an unchanged white circle.
 * Run with: node --test src/screens/brandMarkStructure.test.mjs
 */
const path = (f) => fileURLToPath(new URL(f, import.meta.url))
const read = (f) => readFileSync(path(f), 'utf8')
const welcome = read('./WelcomeScreen.js')
const login = read('./LoginScreen.js')
const brand = read('../lib/brandMark.js')

describe('brand emblem', () => {
  test('a dedicated emblem asset exists; the shared logo is left in place', () => {
    assert.ok(existsSync(path('../../assets/branding/eunify_emblem.png')))
    assert.ok(existsSync(path('../../assets/branding/logo.jpg')))
  })

  test('the fill is within the 65-75% range', () => {
    const m = brand.match(/EMBLEM_FILL = '(\d+)%'/)
    assert.ok(m)
    const pct = Number(m[1])
    assert.ok(pct >= 65 && pct <= 75, `fill ${pct}%`)
  })

  for (const [name, src, imgStyle] of [['welcome', welcome, 'logo'], ['sign-in', login, 'brand']]) {
    test(`${name} uses the emblem at EMBLEM_FILL with contain fit`, () => {
      assert.match(src, /import \{ EMBLEM_FILL \} from '\.\.\/lib\/brandMark'/)
      assert.match(src, /require\('\.\.\/\.\.\/assets\/branding\/eunify_emblem\.png'\)/)
      assert.doesNotMatch(src, /branding\/logo\.jpg/)
      assert.match(src, /resizeMode="contain"/)
      assert.match(src, new RegExp(`${imgStyle}:\\s+\\{ width: EMBLEM_FILL, height: EMBLEM_FILL \\}`))
    })
  }

  test('circle sizes are unchanged', () => {
    assert.match(welcome, /ring:\s+\{ width: 150, height: 150, borderRadius: 75/)
    assert.match(login, /brandRing: \{ width: 132, height: 132, borderRadius: 66/)
  })
})
