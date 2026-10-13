import { useEffect, useRef, useState } from 'react'
import { createScanGate } from '../lib/scanGate'
import jsQR from 'jsqr'
import { X, Camera, Keyboard } from 'lucide-react'
import { attendance } from '../api/endpoints'
import { errorMessage, errorCode } from '../api/client'

/**
 * BROWSER QR SCANNER — participant Web fallback.
 *
 * Scope: this is only another CLIENT of the existing attendance flow. The
 * organizer still displays the rotating QR, the participant still scans it, and
 * the token still goes to POST /attendance/check-in for the server to validate.
 * No new token system, no new endpoint, no change to the mobile scanner.
 *
 * Camera permission is requested only when the participant chooses "Scan QR" —
 * opening the event never prompts.
 *
 * Geofence: when the chosen session requires it, browser geolocation is read at
 * the moment of check-in and sent as raw coordinates. The server computes the
 * distance, exactly as it does for mobile. Browser GPS is usually less precise
 * than a native app, so the participant is warned before scanning.
 */
/**
 * `checkIn` lets a caller supply the endpoint this scanner posts to. It
 * defaults to the university participant route, so nothing changes for them;
 * the guest event view passes the guest route instead. The SCANNING, the
 * location handling and the error vocabulary stay in one place — only the
 * address of the same AttendanceService differs.
 */
export default function BrowserQrScanner({ session, onClose, onSuccess,
                                           checkIn = attendance.checkIn }) {
  const videoRef  = useRef(null)
  const canvasRef = useRef(null)
  const streamRef = useRef(null)
  const rafRef    = useRef(null)
  // ONE SCAN, ONE SUBMISSION (lib/scanGate). The old boolean lock stopped a
  // second submit while one was in flight, but after a failure scanning
  // resumed at once with the same code still in front of the camera, so a
  // refusal (not eligible, session closed) was re-submitted on the next frame,
  // again and again. The gate ignores that same code for a short cooldown.
  const gateRef   = useRef(null)
  if (gateRef.current === null) gateRef.current = createScanGate()

  const [mode, setMode]       = useState('idle')   // idle | scanning | manual | submitting | done
  const [error, setError]     = useState(null)
  const [result, setResult]   = useState(null)
  const [shortCode, setShort] = useState('')

  const requireGeofence = !!session?.require_geofence

  const stopCamera = () => {
    if (rafRef.current) cancelAnimationFrame(rafRef.current)
    rafRef.current = null
    streamRef.current?.getTracks().forEach((t) => t.stop())
    streamRef.current = null
  }

  useEffect(() => stopCamera, [])

  /** Read coordinates only when the session actually requires them. */
  const getLocation = () => new Promise((resolve, reject) => {
    if (!requireGeofence) return resolve({})
    if (!navigator.geolocation) {
      return reject(new Error('This session requires a venue location check, but this browser cannot provide your location. Use the mobile app.'))
    }
    navigator.geolocation.getCurrentPosition(
      (pos) => resolve({
        latitude: pos.coords.latitude,
        longitude: pos.coords.longitude,
        gps_accuracy_meters: pos.coords.accuracy,
      }),
      () => reject(new Error('Location permission was refused. This session requires you to be at the venue.')),
      { enableHighAccuracy: true, timeout: 10000 }
    )
  })

  const submit = async ({ token_value, short_code }) => {
    const scanned = token_value ?? null
    if (!gateRef.current.tryAcquire(scanned)) return
    let recorded = false
    setMode('submitting'); setError(null)
    try {
      const location = await getLocation()
      const { data } = await checkIn({
        session_id: session.session_id, token_value, short_code, ...location,
      })
      recorded = true
      gateRef.current.succeed()
      stopCamera()
      setResult(data.data)
      setMode('done')
      onSuccess?.()
    } catch (e) {
      const friendly = {
        QR_EXPIRED:             'The code on screen has changed. Scan the new one.',
        LOCATION_TOO_IMPRECISE: 'Your location is not precise enough in the browser. Try the mobile app, or ask the organizer to record you manually.',
        LOCATION_REQUIRED:      'This session requires location. Allow it and try again.',
        SESSION_NOT_OPEN:       'This attendance session is not open.',
        NOT_ELIGIBLE:           'You are not registered for this event.',
        EXTERNAL_PARTICIPATION_DISABLED:
                                'External participation is not enabled for this event.',
        PARTICIPATION_NOT_ALLOWED:
                                'Guest participation is not available for this event.',
      }[errorCode(e)]
      setError(friendly || errorMessage(e))
      gateRef.current.fail(scanned)
      setMode(shortCode ? 'manual' : 'scanning')
      // Resume scanning after a recoverable failure; the gate keeps the same
      // code from being re-submitted while it is still on screen.
      if (!shortCode && streamRef.current) rafRef.current = requestAnimationFrame(tick)
    } finally {
      // Never leave the scanner locked by an unexpected throw.
      if (!recorded && gateRef.current.state === 'busy') gateRef.current.fail(scanned)
    }
  }

  const tick = () => {
    const video = videoRef.current
    const canvas = canvasRef.current
    if (!video || !canvas || video.readyState !== video.HAVE_ENOUGH_DATA) {
      rafRef.current = requestAnimationFrame(tick); return
    }
    canvas.width = video.videoWidth
    canvas.height = video.videoHeight
    const ctx = canvas.getContext('2d', { willReadFrequently: true })
    ctx.drawImage(video, 0, 0, canvas.width, canvas.height)
    const img = ctx.getImageData(0, 0, canvas.width, canvas.height)
    const code = jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' })

    if (code?.data && gateRef.current.canAcquire(code.data)) {
      cancelAnimationFrame(rafRef.current)
      submit({ token_value: code.data })
      return
    }
    // No code, or the same code that just failed and is still in view: keep
    // scanning quietly rather than re-submitting it every frame.
    rafRef.current = requestAnimationFrame(tick)
  }

  const startCamera = async () => {
    setError(null); setMode('scanning')
    try {
      // Permission is requested HERE, not on page load.
      const stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: 'environment' }, audio: false,
      })
      streamRef.current = stream
      if (videoRef.current) {
        videoRef.current.srcObject = stream
        await videoRef.current.play()
      }
      rafRef.current = requestAnimationFrame(tick)
    } catch {
      setError('Camera permission was refused, or no camera is available. Use "No camera? Enter code" instead.')
      setMode('idle')
    }
  }

  const scanAgain = () => { gateRef.current.reset(); setResult(null); setError(null); setShort(''); startCamera() }

  const close = () => { stopCamera(); onClose?.() }

  return (
    <div className="fixed inset-0 bg-black/70 z-40 flex items-center justify-center p-4">
      <div className="eu-card w-full max-w-md overflow-hidden">
        <div className="flex items-center justify-between px-5 py-3 border-b">
          <div className="min-w-0">
            <div className="text-sm font-semibold truncate">{session.session_name}</div>
            <div className="text-[11px] text-gray-500">
              {requireGeofence ? 'QR + venue location check' : 'QR only'}
            </div>
          </div>
          <button onClick={close} className="p-1 text-gray-500 hover:text-maroon" aria-label="Close">
            <X size={18}/>
          </button>
        </div>

        <div className="p-5">
          {requireGeofence && mode !== 'done' && (
            <div className="mb-4 p-3 rounded-lg bg-amber-50 border border-amber-300 text-xs text-amber-900">
              <b>This session checks that you are at the venue.</b> Browser location is
              usually less precise than the mobile app&rsquo;s GPS, so it may place you
              outside the allowed radius even when you are present. If it fails, use the
              EUnify mobile app or ask the organizer to record you manually.
            </div>
          )}

          {error && (
            <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>
          )}

          {mode === 'done' && result && (
            <div className="text-center py-4">
              <div className={`w-16 h-16 rounded-full border-4 mx-auto mb-3 flex items-center justify-center text-3xl font-bold ${
                result.attendance_status === 'Late'
                  ? 'border-amber-500 text-amber-600' : 'border-green-600 text-green-600'}`}>
                &#10003;
              </div>
              <h4 className="font-semibold">Checked in</h4>
              <p className="text-sm text-gray-600 mt-1">
                You are marked <b>{result.attendance_status}</b> for {result.session_name}.
              </p>
              {result.geofence?.required && result.geofence.distance_meters != null && (
                <p className="text-[11px] text-gray-500 mt-1">
                  Location verified — {Math.round(result.geofence.distance_meters)} m from the venue.
                </p>
              )}
              {result.already_checked_in && (
                <p className="text-[11px] text-gold mt-1">You were already checked in.</p>
              )}
              <div className="flex gap-2 justify-center mt-5">
                <button className="eu-btn-ghost text-sm" onClick={scanAgain}>Scan again</button>
                <button className="eu-btn-primary text-sm" onClick={close}>Back</button>
              </div>
            </div>
          )}

          {mode === 'idle' && (
            <div className="text-center py-2">
              <p className="text-sm text-gray-600 mb-4">
                Point your camera at the code the organizer is displaying.
              </p>
              <button className="eu-btn-primary w-full flex items-center justify-center gap-2"
                      onClick={startCamera}>
                <Camera size={16}/> Scan QR
              </button>
              <button className="eu-btn-ghost w-full mt-2 flex items-center justify-center gap-2"
                      onClick={() => { setError(null); setMode('manual') }}>
                <Keyboard size={16}/> No camera? Enter code
              </button>
              <button className="w-full text-sm text-gray-500 hover:text-maroon mt-3" onClick={close}>
                Back
              </button>
            </div>
          )}

          {mode === 'scanning' && (
            <div>
              <div className="relative rounded-xl overflow-hidden bg-black">
                <video ref={videoRef} playsInline muted className="w-full h-64 object-cover" />
                <div className="absolute inset-0 flex items-center justify-center pointer-events-none">
                  <div className="w-44 h-44 border-4 border-gold rounded-xl" />
                </div>
              </div>
              <canvas ref={canvasRef} className="hidden" />
              <p className="text-xs text-gray-500 text-center mt-3">Looking for a code…</p>
              <div className="flex gap-2 mt-3">
                <button className="eu-btn-ghost text-sm flex-1"
                        onClick={() => { stopCamera(); setMode('manual') }}>
                  Enter code instead
                </button>
                <button className="eu-btn-ghost text-sm flex-1" onClick={close}>Back</button>
              </div>
            </div>
          )}

          {mode === 'manual' && (
            <div>
              <label className="eu-label">Enter the code shown under the QR</label>
              <input className="eu-input font-mono tracking-[0.3em] text-center text-xl uppercase"
                     value={shortCode} maxLength={8} placeholder="ABC123"
                     onChange={(e) => setShort(e.target.value.toUpperCase().trim())} />
              <p className="text-[11px] text-gray-500 mt-1 mb-4">
                It changes every minute — enter the one currently on screen.
              </p>
              <button className="eu-btn-primary w-full" disabled={shortCode.length < 4}
                      onClick={() => submit({ short_code: shortCode })}>
                Check in
              </button>
              <button className="eu-btn-ghost w-full mt-2" onClick={() => { setError(null); startCamera() }}>
                Use camera instead
              </button>
              <button className="w-full text-sm text-gray-500 hover:text-maroon mt-3" onClick={close}>
                Back
              </button>
            </div>
          )}

          {mode === 'submitting' && (
            <p className="text-center text-sm text-gray-500 py-8">
              {requireGeofence ? 'Checking your location…' : 'Validating code…'}
            </p>
          )}
        </div>
      </div>
    </div>
  )
}
