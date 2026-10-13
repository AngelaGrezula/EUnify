import { describe, it, expect } from 'vitest'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * THE GOOGLE GEMINI API IS CALLED BY THE SERVER ONLY.
 *
 * No client source - web or mobile - may reference the Gemini key, the Gemini
 * endpoint or its auth header. If one ever did, the key would ship to every
 * browser and phone. This scans the real source trees.
 */
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
const FORBIDDEN = [/GEMINI_API_KEY/, /generativelanguage\.googleapis\.com/, /x-goog-api-key/i, /AIza[0-9A-Za-z_-]{20,}/]

const walk = (dir) => readdirSync(dir).flatMap((f) => {
  const p = join(dir, f)
  if (f === 'node_modules' || f.startsWith('.')) return []
  return statSync(p).isDirectory() ? walk(p) : (/\.(jsx?|mjs|json|env)$/.test(f) && !/\.test\./.test(f) ? [p] : [])
})

describe('no AI credential in client code', () => {
  for (const tree of ['web/src', 'mobile/src']) {
    it(`${tree} never references the Gemini key or endpoint`, () => {
      const files = walk(join(root, tree))
      expect(files.length).toBeGreaterThan(10)
      const hits = files.filter((f) => FORBIDDEN.some((re) => re.test(readFileSync(f, 'utf8'))))
      expect(hits).toEqual([])
    })
  }
})
