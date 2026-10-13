import { test, describe } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { createScanGate } from './scanGate.js'

/**
 * ONE SCAN, ONE SUBMISSION. The gate the scanner consults before every
 * detection, plus the wiring in ScannerScreen.
 * Run with: node --test src/lib/scanGate.test.mjs
 */
const clock = () => { let t = 1000; return { now: () => t, advance: (ms) => { t += ms } } }

describe('repeated camera callbacks', () => {
  test('a burst of detections of the same code starts exactly one submission', () => {
    const g = createScanGate()
    const accepted = Array.from({ length: 30 }, () => g.tryAcquire('TOKEN-A')).filter(Boolean)
    assert.equal(accepted.length, 1)
  })

  test('different codes arriving together still start only one submission', () => {
    const g = createScanGate()
    assert.equal(g.tryAcquire('A'), true)
    assert.equal(g.tryAcquire('B'), false)
  })
})

describe('success', () => {
  test('after a recorded check-in nothing else is submitted on this screen', () => {
    const g = createScanGate()
    g.tryAcquire('A'); g.succeed()
    assert.equal(g.tryAcquire('A'), false)
    assert.equal(g.tryAcquire('B'), false)
    assert.equal(g.state, 'done')
  })

  test('reopening the scanner starts a fresh session', () => {
    const g = createScanGate()
    g.tryAcquire('A'); g.succeed(); g.reset()
    assert.equal(g.tryAcquire('B'), true)
  })
})

describe('failure then retry', () => {
  test('the same code still on screen does not immediately re-trigger the error', () => {
    const c = clock(); const g = createScanGate({ cooldownMs: 2500, now: c.now })
    g.tryAcquire('A'); g.fail('A')
    assert.equal(g.tryAcquire('A'), false, 'same code, inside the cooldown')
    c.advance(2600)
    assert.equal(g.tryAcquire('A'), true, 'same code is retryable after the cooldown')
  })

  test('a new code (the QR rotated) is accepted at once', () => {
    const c = clock(); const g = createScanGate({ now: c.now })
    g.tryAcquire('A'); g.fail('A')
    assert.equal(g.tryAcquire('B'), true)
  })

  test('a typed code is retryable immediately after a failure', () => {
    const g = createScanGate()
    assert.equal(g.tryAcquire(null), true); g.fail(null)
    assert.equal(g.tryAcquire(null), true)
  })

  test('nothing is accepted while a request is still in flight', () => {
    const g = createScanGate()
    g.tryAcquire('A')
    assert.equal(g.tryAcquire(null), false, 'manual submit is blocked too')
    assert.equal(g.state, 'busy')
  })
})

describe('ScannerScreen uses the gate', () => {
  const src = readFileSync(fileURLToPath(new URL('../screens/ScannerScreen.js', import.meta.url)), 'utf8')
  const camera = src.slice(src.indexOf('onBarcodeScanned'), src.indexOf('<View style={s.overlay}>'))

  test('every detection goes through the synchronous gate before submitting', () => {
    assert.match(camera, /if \(!gate\.current\.tryAcquire\(data\)\) return/)
    assert.ok(camera.indexOf('tryAcquire') < camera.indexOf('submit('), 'gate is checked before submit')
  })
  test('success locks, failure releases only when the alert is dismissed', () => {
    assert.match(src, /gate\.current\.succeed\(\)\s*\n\s*navigation\.replace\('CheckInResult'/)
    assert.match(src, /\[\{ text: 'OK', onPress: release \}\], \{ cancelable: true, onDismiss: release \}/)
    assert.doesNotMatch(src, /Alert\.alert\('Check-in failed', friendly \|\| errorMessage\(e\)\)\s*\n\s*setScanned\(false\)/)
  })
  test('the manual code path uses the same gate, and focus resets it', () => {
    assert.match(src, /if \(gate\.current\.tryAcquire\(null\)\) submit\(\{ short_code: shortCode \}\)/)
    assert.match(src, /useFocusEffect\(useCallback\(\(\) => \{\s*gate\.current\.reset\(\)/)
  })
  test('the camera and the Back listener exist only while the scanner is in front', () => {
    assert.match(src, /useIsFocused\(\)/, 'focus is read')
    assert.match(src, /\{focused && <CameraView/, 'the preview is unmounted on blur, releasing the camera')
    const back = src.slice(src.indexOf("addEventListener('hardwareBackPress'") - 200, src.indexOf("addEventListener('hardwareBackPress'"))
    assert.match(back, /useFocusEffect\(useCallback\(/, 'Back is registered on focus')
    assert.match(src, /return \(\) => sub\.remove\(\)/, 'and removed on blur')
    assert.doesNotMatch(src, /useEffect\(\(\) => \{\s*const sub = BackHandler/, 'not on mount for the screen\'s lifetime')
  })
})
