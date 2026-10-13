import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, fireEvent, act } from '@testing-library/react'
import { createScanGate } from '../lib/scanGate'

/**
 * ONE SCAN, ONE SUBMISSION - the browser scanner.
 *
 * The camera loop decodes the same QR on every frame. A refusal used to resume
 * scanning immediately with that code still in view, so the same failing
 * request was sent again on the next frame, over and over.
 */

let decoded = 'TOKEN-1'
vi.mock('jsqr', () => ({ default: () => (decoded ? { data: decoded } : null) }))
vi.mock('../api/endpoints', () => ({ attendance: { checkIn: vi.fn() } }))
vi.mock('../api/client', () => ({
  errorMessage: (e) => e?.message ?? String(e),
  errorCode: (e) => e?.code ?? null,
  default: {},
}))

const { default: BrowserQrScanner } = await import('./BrowserQrScanner')

const SESSION = { session_id: 3, session_name: 'Day 1', require_geofence: false }
const wait = (ms) => act(() => new Promise((r) => setTimeout(r, ms)))

beforeEach(() => {
  decoded = 'TOKEN-1'
  // A camera that always has a frame, decoded by the (mocked) jsQR.
  globalThis.requestAnimationFrame = (cb) => setTimeout(cb, 1)
  globalThis.cancelAnimationFrame = (id) => clearTimeout(id)
  Object.defineProperty(navigator, 'mediaDevices', { configurable: true,
    value: { getUserMedia: vi.fn(async () => ({ getTracks: () => [{ stop: vi.fn() }] })) } })
  Object.defineProperty(HTMLMediaElement.prototype, 'readyState', { configurable: true, get: () => 4 })
  HTMLMediaElement.prototype.play = vi.fn(async () => {})
  HTMLCanvasElement.prototype.getContext = () => ({
    drawImage: () => {}, getImageData: () => ({ data: new Uint8ClampedArray(4), width: 1, height: 1 }),
  })
})
afterEach(() => { vi.restoreAllMocks() })

const start = async (checkIn) => {
  render(<BrowserQrScanner session={SESSION} checkIn={checkIn} onClose={() => {}} onSuccess={() => {}} />)
  await act(async () => { fireEvent.click(screen.getByText('Scan QR')) })
}

describe('camera: repeated detections of one code', () => {
  it('a successful scan submits once and shows one result', async () => {
    const checkIn = vi.fn(async () => ({ data: { data: {
      attendance_status: 'Present', session_name: 'Day 1', already_checked_in: false } } }))
    await start(checkIn)
    await wait(150)                        // dozens of frames with the code in view
    expect(checkIn).toHaveBeenCalledTimes(1)
    expect(screen.getAllByText(/You are marked/)).toHaveLength(1)
  })

  it('a refused scan is not re-sent every frame while the same code stays in view', async () => {
    const checkIn = vi.fn(async () => { throw Object.assign(new Error('x'), { code: 'NOT_ELIGIBLE' }) })
    await start(checkIn)
    await wait(200)
    expect(checkIn).toHaveBeenCalledTimes(1)
    expect(screen.getByText('You are not registered for this event.')).toBeTruthy()
  })

  it('after a failure a new code (the QR rotated) is tried - retry is not locked out', async () => {
    let calls = 0
    const checkIn = vi.fn(async () => {
      calls++
      if (calls === 1) throw Object.assign(new Error('x'), { code: 'QR_EXPIRED' })
      return { data: { data: { attendance_status: 'Late', session_name: 'Day 1' } } }
    })
    await start(checkIn)
    await wait(60)
    expect(checkIn).toHaveBeenCalledTimes(1)
    decoded = 'TOKEN-2'
    await wait(100)
    expect(checkIn).toHaveBeenCalledTimes(2)
    expect(checkIn.mock.calls[1][0].token_value).toBe('TOKEN-2')
    expect(screen.getByText(/You are marked/)).toBeTruthy()
  })

  it('an already-checked-in answer is reported once', async () => {
    const checkIn = vi.fn(async () => ({ data: { data: {
      attendance_status: 'Present', session_name: 'Day 1', already_checked_in: true } } }))
    await start(checkIn)
    await wait(150)
    expect(checkIn).toHaveBeenCalledTimes(1)
    expect(screen.getAllByText(/already checked in/i)).toHaveLength(1)
  })
})

describe('typed code: concurrent clicks and retry', () => {
  it('two quick clicks while a request is in flight send one request; a failure can be retried', async () => {
    let resolveFirst
    const checkIn = vi.fn()
      .mockImplementationOnce(() => new Promise((_, rej) => { resolveFirst = () => rej(Object.assign(new Error('x'), { code: 'QR_EXPIRED' })) }))
      .mockImplementationOnce(async () => ({ data: { data: { attendance_status: 'Present', session_name: 'Day 1' } } }))
    render(<BrowserQrScanner session={SESSION} checkIn={checkIn} onClose={() => {}} />)
    fireEvent.click(screen.getByText('No camera? Enter code'))
    fireEvent.change(screen.getByPlaceholderText('ABC123'), { target: { value: 'ABCD12' } })
    // Two clicks inside one act: the second lands before React re-renders,
    // exactly like a double click, so only the synchronous gate can stop it.
    const button = screen.getByText('Check in')
    await act(async () => { button.click(); button.click() })
    expect(checkIn).toHaveBeenCalledTimes(1)
    await act(async () => { resolveFirst() })
    expect(screen.getByText('The code on screen has changed. Scan the new one.')).toBeTruthy()
    await act(async () => { fireEvent.click(screen.getByText('Check in')) })
    expect(checkIn).toHaveBeenCalledTimes(2)
  })
})

describe('the gate itself', () => {
  it('is synchronous and cools down only the failed code', () => {
    let t = 0
    const g = createScanGate({ cooldownMs: 1000, now: () => t })
    expect([g.tryAcquire('A'), g.tryAcquire('A'), g.tryAcquire('B')]).toEqual([true, false, false])
    g.fail('A')
    expect(g.canAcquire('A')).toBe(false)
    expect(g.canAcquire('B')).toBe(true)
    t = 1500
    expect(g.tryAcquire('A')).toBe(true)
    g.succeed()
    expect(g.canAcquire('C')).toBe(false)
  })
})
