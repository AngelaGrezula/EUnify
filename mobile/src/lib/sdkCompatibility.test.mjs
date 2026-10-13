import { test, describe } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * EXPO SDK 54 COMPATIBILITY - SOURCE RULES THAT A RUNNING APP DEPENDS ON.
 *
 * None of these fail at bundle time. Each one breaks only on a device, which
 * is exactly why they are pinned here:
 *
 *   A  expo-file-system: from SDK 54 the main entry is the NEW API. The classic
 *      writeAsStringAsync imported from 'expo-file-system' throws, and
 *      cacheDirectory / EncodingType are not exported there at all, so the
 *      certificate download would fail every time with a generic alert.
 *      The classic API lives at 'expo-file-system/legacy'.
 *
 *   B  expo-barcode-scanner was removed in SDK 52. QR scanning is CameraView's
 *      onBarcodeScanned (expo-camera); the old package must not come back.
 *
 *   C  React Navigation 7: navigate() to a screen already in the stack PUSHES
 *      A COPY instead of returning to it. Going back to the tab root must say
 *      { pop: true }, or every "Back"/"Done" stacks another Tabs on top.
 *
 *   D  Android edge-to-edge (always on from SDK 54): a fixed tab-bar height and
 *      paddingBottom replace React Navigation's safe-area inset, so the bar
 *      must add the Android bottom inset itself.
 *
 * Run with:  node --test src/lib/sdkCompatibility.test.mjs
 */

const root = fileURLToPath(new URL('../..', import.meta.url))

const sources = (dir) => readdirSync(dir).flatMap((name) => {
  const p = join(dir, name)
  if (statSync(p).isDirectory()) return sources(p)
  return /\.(js|jsx|ts|tsx)$/.test(name) ? [p] : []
})

const files = [...sources(join(root, 'src')), join(root, 'App.js')]
  .map((p) => ({ path: relative(root, p), src: readFileSync(p, 'utf8') }))

const LEGACY_FS = ['writeAsStringAsync', 'readAsStringAsync', 'getInfoAsync',
  'makeDirectoryAsync', 'deleteAsync', 'moveAsync', 'copyAsync', 'downloadAsync',
  'uploadAsync', 'readDirectoryAsync', 'createDownloadResumable',
  'cacheDirectory', 'documentDirectory', 'EncodingType', 'StorageAccessFramework']

describe('A - expo-file-system classic API comes from the legacy entry', () => {
  test('no file imports the classic API from the main entry', () => {
    for (const { path, src } of files) {
      const fromMain = /from\s+['"]expo-file-system['"]/.test(src)
      if (!fromMain) continue
      const used = LEGACY_FS.filter((n) => new RegExp(`\\b${n}\\b`).test(src))
      assert.deepEqual(used, [],
        `${path} imports 'expo-file-system' but uses ${used.join(', ')} - import from 'expo-file-system/legacy'`)
    }
  })

  test('both certificate download paths use the legacy entry', () => {
    for (const f of ['src/components/CertificateCard.js', 'src/screens/GuestEventDetailsScreen.js']) {
      const src = files.find((x) => x.path === f)?.src ?? ''
      assert.match(src, /from\s+['"]expo-file-system\/legacy['"]/, `${f} must import expo-file-system/legacy`)
      assert.match(src, /FileSystem\.writeAsStringAsync\(/, `${f} still writes the certificate`)
    }
  })
})

describe('B - QR scanning stays on expo-camera', () => {
  test('expo-barcode-scanner is neither imported nor declared', () => {
    for (const { path, src } of files) {
      assert.doesNotMatch(src, /expo-barcode-scanner/, `${path} references the removed package`)
    }
    const pkg = JSON.parse(readFileSync(join(root, 'package.json'), 'utf8'))
    assert.equal(pkg.dependencies['expo-barcode-scanner'], undefined)
  })

  test('the scanner uses CameraView with QR barcode settings', () => {
    const src = files.find((x) => x.path === 'src/screens/ScannerScreen.js').src
    assert.match(src, /import\s*\{[^}]*CameraView[^}]*\}\s*from\s*['"]expo-camera['"]/)
    assert.match(src, /barcodeTypes:\s*\[\s*['"]qr['"]\s*\]/)
    assert.match(src, /onBarcodeScanned=/)
  })
})

describe('C - returning to an existing screen does not push a copy', () => {
  test('every navigate() back to the tab root passes { pop: true }', () => {
    const offenders = []
    for (const { path, src } of files) {
      const re = /navigate\(\s*(isGuest\s*\?\s*'GuestTabs'\s*:\s*'Tabs'|'Tabs'|'GuestTabs')([^)]*)\)/g
      for (const m of src.matchAll(re)) {
        if (!/pop:\s*true/.test(m[2])) offenders.push(`${path}: ${m[0]}`)
      }
    }
    assert.deepEqual(offenders, [], 'these would stack a second tab root')
  })

  test('leaving the scanner returns to the existing event screen', () => {
    for (const f of ['src/screens/ScannerScreen.js', 'src/screens/CheckInResultScreen.js']) {
      const src = files.find((x) => x.path === f).src
      assert.match(src, /tab:\s*'attendance',\s*sessionId\s*\},\s*\{\s*pop:\s*true\s*\}/,
        `${f} must return to the existing EventDetails, not push a new one`)
    }
  })
})

describe('D - Android edge-to-edge does not put the tab bars under the system buttons', () => {
  test('both tab bars add the Android bottom inset to their fixed height and padding', () => {
    const src = files.find((x) => x.path === 'src/navigation/RootNavigator.js').src
    const styles = [...src.matchAll(/tabBarStyle:\s*\{[^}]*\}/g)].map((m) => m[0])
    assert.equal(styles.length, 2, 'expected the member and the guest tab bar')
    for (const s of styles) {
      assert.match(s, /height:\s*70\s*\+\s*bottomInset/, s)
      assert.match(s, /paddingBottom:\s*10\s*\+\s*bottomInset/, s)
    }
    assert.match(src, /Platform\.OS\s*===\s*'android'\s*\?\s*insets\.bottom\s*:\s*0/,
      'the inset is Android-only, so the iOS layout is unchanged')
  })
})
