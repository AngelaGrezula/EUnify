import { describe, it, expect } from 'vitest'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * NO SCREEN READS A ONE-TIME CODE OUT OF AN API RESPONSE.
 *
 * Six flows used to put a code on screen: the admin panel rendered
 * `activation_code` and `reset_code` under "Give this to the user now", and the
 * password-reset and guest screens read `dev_reset_code` /
 * `dev_verification_code` - the guest and reset screens even typed it into the
 * form for the caller, so anyone who could post an email address held that
 * address's code.
 *
 * All four fields are gone from the API. This scans the real web and mobile
 * source for any client that reads one again, in the same spirit as
 * noClientSecrets.test.js, which does this for the Gemini key: a grep a human
 * would forget to run.
 */

/** Reading a code field off a response is the thing being prevented. */
const FORBIDDEN = [
  { pattern: /\bdev_verification_code\b/, why: 'the guest verification code was returned to the client' },
  { pattern: /\bdev_reset_code\b/,        why: 'the password reset code was returned to the client' },
  { pattern: /\.data\.activation_code\b/, why: 'the activation code was read from an API response' },
  { pattern: /\.data\.reset_code\b/,      why: 'the reset code was read from an API response' },
  { pattern: /DEVELOPMENT ONLY/,          why: 'a development-only code panel' },
  { pattern: /Development only/,          why: 'a development-only code panel' },
]

// Resolved the same way noClientSecrets.test.js resolves them.
const repo  = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
const ROOTS = [join(repo, 'web', 'src'), join(repo, 'mobile', 'src')]

const sources = (dir, out = []) => {
  for (const entry of readdirSync(dir)) {
    if (entry === 'node_modules' || entry.startsWith('.')) continue
    const full = join(dir, entry)
    if (statSync(full).isDirectory()) sources(full, out)
    else if (/\.(js|jsx)$/.test(entry)) out.push(full)
  }
  return out
}

/** Comment lines are allowed to NAME the removed field and explain it. */
const codeLines = (text) => text.split('\n').filter((line) => {
  const t = line.trim()
  return t !== '' && !t.startsWith('//') && !t.startsWith('*') && !t.startsWith('/*')
})

describe('no client renders a one-time code', () => {
  for (const root of ROOTS) {
    it(`${root.includes('mobile') ? 'mobile' : 'web'} source reads no code field`, () => {
      const offences = []

      for (const file of sources(root)) {
        // The test files themselves assert on these strings on purpose.
        if (/\.test\.(js|jsx|mjs)$/.test(file)) continue
        const lines = codeLines(readFileSync(file, 'utf8'))

        for (const { pattern, why } of FORBIDDEN) {
          const hit = lines.find((l) => pattern.test(l))
          if (hit) offences.push(`${file.split('/src/').pop()}: ${why} -> ${hit.trim()}`)
        }
      }

      expect(offences, offences.join('\n')).toEqual([])
    })
  }

  it('scanned a realistic number of files, so an empty pass means something', () => {
    const counted = ROOTS.reduce((n, root) => n + sources(root).length, 0)
    expect(counted).toBeGreaterThan(60)
  })
})
