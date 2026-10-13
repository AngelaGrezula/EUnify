import React, { useCallback, useMemo, useRef, useState, useEffect } from 'react'
import { Platform, View, Text, StyleSheet, TouchableOpacity, TextInput, Alert, ActivityIndicator, BackHandler } from 'react-native'
import { CameraView, useCameraPermissions } from 'expo-camera'
import * as Location from 'expo-location'
import { attendance, guest } from '../api/endpoints'
import { errorMessage, errorCode } from '../api/client'
import { useTheme } from '../lib/ThemeContext'
import { useGuest } from '../lib/GuestContext'
import { Button } from '../components/Ui'
import { useFocusEffect, useIsFocused } from '@react-navigation/native'
import { createScanGate } from '../lib/scanGate'

/**
 * PARTICIPANT QR SCANNER — used by internal participants AND guests.
 *
 * The flow, exactly as approved:
 *   the ORGANIZER displays a rotating QR  ->  the PARTICIPANT scans it here
 *   ->  the SERVER validates the token    ->  optional location check
 *   ->  attendance recorded               ->  confirmation screen
 *
 * This app never generates a QR code, and no organizer ever scans a
 * participant's screen. That direction is not implemented anywhere.
 *
 * The app also never decides whether attendance counts. It transmits what it
 * scanned plus raw coordinates; every decision is made server-side.
 *
 * GUESTS USE THIS SAME SCREEN, and that is safe for a structural reason rather
 * than a careful one: THE REQUEST CARRIES NO PARTICIPANT IDENTIFIER. It sends
 * the session, the scanned token and the coordinates, and nothing else. Whose
 * attendance is recorded is resolved entirely server-side - from the university
 * user for a participant, and from the guest's own participation row for a
 * guest, both derived from the bearer token. There is no field a client could
 * set to record somebody else, so nothing here needs to be trusted with one.
 *
 * `guest` on the route selects WHICH ENDPOINT the same scan is posted to, and
 * which screen to return to afterwards. It is not an identity: the guest's
 * identity comes from the guest session held by GuestProvider, exactly as every
 * other guest screen reads it. This mirrors the web, where BrowserQrScanner has
 * taken an injectable `checkIn` since the guest attendance pass - one scanner,
 * one AttendanceService, two addresses.
 */
export default function ScannerScreen({ route, navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { sessionId, requireGeofence, sessionName, eventId, guest: isGuest } = route.params
  // Read unconditionally - hooks cannot be called behind a branch - and used
  // only on the guest path.
  const { token: guestToken } = useGuest()

  /** Where this scan goes, and where it comes back to. */
  const detailsRoute = isGuest ? 'GuestEventDetails' : 'EventDetails'

  /**
   * Leaving the scanner returns to the event's ATTENDANCE view.
   *
   * A plain goBack() pops to EventDetails with its ORIGINAL params, so the
   * screen reopens at the top of Details. Navigating explicitly with
   * tab:'attendance' re-supplies the params that make it scroll to the
   * attendance section, and carries the session that was being scanned.
   *
   * Used by the Cancel control AND by Android's hardware Back, so both behave
   * the same way.
   */
  const exitToAttendance = useCallback(() => {
    if (eventId) {
      // React Navigation 7: `pop: true` keeps the v6 behaviour of returning to the existing screen instead of pushing a copy.
      navigation.navigate(detailsRoute, { eventId, tab: 'attendance', sessionId }, { pop: true })
    } else {
      navigation.goBack()          // opened without event context
    }
    return true                    // tells BackHandler we handled it
  }, [navigation, eventId, sessionId, detailsRoute])

  // Android hardware Back must follow the same route as the on-screen control -
  // but only while this screen is the one in front. Registered on FOCUS and
  // removed on blur, so a scanner left mounted behind another screen or tab
  // can never take that screen's Back press.
  useFocusEffect(useCallback(() => {
    const sub = BackHandler.addEventListener('hardwareBackPress', exitToAttendance)
    return () => sub.remove()
  }, [exitToAttendance]))

  // THE CAMERA RUNS ONLY WHILE THE SCANNER IS IN FRONT. A stack or tab screen
  // stays mounted when another is shown over it; unmounting the preview on
  // blur releases the camera and stops detections from reaching this screen.
  const focused = useIsFocused()
  const [permission, requestPermission] = useCameraPermissions()
  const [busy, setBusy]           = useState(false)
  const [scanned, setScanned]     = useState(false)
  const [manualMode, setManual]   = useState(false)
  const [shortCode, setShortCode] = useState('')

  useEffect(() => { if (!permission?.granted) requestPermission() }, [])

  // ONE SCAN, ONE SUBMISSION - see lib/scanGate. A ref, not state: the camera
  // reports the same code many times before React re-renders, and only a
  // synchronous lock stops the second detection from starting a second request.
  const gate = useRef(null)
  if (gate.current === null) gate.current = createScanGate()

  // A fresh scanning session whenever this screen gains focus (reopened from
  // the event screen), so a previous attempt never leaves it locked.
  useFocusEffect(useCallback(() => {
    gate.current.reset()
    setScanned(false)
  }, []))

  /**
   * Location is requested ONLY here, at the moment of check-in, and only when
   * the session requires it. There is no background or continuous location
   * collection anywhere in this app.
   */
  const getLocationIfNeeded = async () => {
    if (!requireGeofence) return {}

    const { status } = await Location.requestForegroundPermissionsAsync()
    if (status !== 'granted') {
      throw new Error('This session requires a venue location check. Please allow location access.')
    }

    const pos = await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.High })

    // LOCATION INTEGRITY SIGNAL — advisory, and platform-dependent.
    //
    // Android reports `mocked` per fix: the OS telling us the coordinate came
    // from a mock provider. iOS exposes no equivalent through expo-location, so
    // the field is simply absent there. We send undefined rather than `false`,
    // because "we could not check" and "we checked and it was fine" are
    // different facts and the server records them differently.
    //
    // The server decides what this means. The app never grants or denies
    // attendance on the strength of it, and a flagged check-in is still
    // recorded — it is surfaced for the organizer to review.
    const mocked = typeof pos.mocked === 'boolean' ? pos.mocked : undefined

    return {
      latitude: pos.coords.latitude,
      longitude: pos.coords.longitude,
      gps_accuracy_meters: pos.coords.accuracy,
      ...(mocked === undefined ? {} : { location_mocked: mocked }),
      platform: Platform.OS,
    }
  }

  const submit = async ({ token_value, short_code }) => {
    const scannedValue = token_value ?? short_code ?? null
    setBusy(true)
    try {
      const location = await getLocationIfNeeded()
      const payload = { session_id: sessionId, token_value, short_code, ...location }

      // THE SAME PAYLOAD EITHER WAY. Only the address differs, and neither
      // form carries a participant identifier - the server resolves that from
      // the caller's own session.
      const { data } = isGuest
        ? await guest.checkIn(guestToken, payload)
        : await attendance.checkIn(payload)

      // Recorded (or already recorded): stay locked and show ONE result.
      gate.current.succeed()
      navigation.replace('CheckInResult',
        { result: data.data, eventId, sessionId, guest: isGuest })
    } catch (e) {
      const code = errorCode(e)
      // Each failure gets a message the participant can actually act on.
      const friendly = {
        QR_EXPIRED:            'The code on screen has changed. Scan the new one.',
        OUTSIDE_GEOFENCE:      errorMessage(e),
        LOCATION_TOO_IMPRECISE:'Your location is not precise enough. Move to an open area, or ask the organizer to record you manually.',
        LOCATION_REQUIRED:     'This session requires location. Please enable it and try again.',
        SESSION_NOT_OPEN:      'This attendance session is not open yet.',
        NOT_ELIGIBLE:          'You are not registered for this event.',
        // Guest-side refusals from the same AttendanceService, worded for the
        // person reading them.
        PARTICIPATION_NOT_ALLOWED:      'This event is not open to guest participants.',
        EXTERNAL_PARTICIPATION_DISABLED:'This event is not open to guest participants.',
      }[code]

      // ONE ALERT PER ATTEMPT. Scanning stays paused until the alert is
      // dismissed, and the same code is then ignored for a moment (it may
      // still be in front of the camera), so a refusal cannot repeat in a
      // loop. A new code - or the same one after the cooldown - is a retry.
      const release = () => { gate.current.fail(scannedValue); setScanned(false) }
      Alert.alert('Check-in failed', friendly || errorMessage(e),
        [{ text: 'OK', onPress: release }], { cancelable: true, onDismiss: release })
    } finally { setBusy(false) }
  }

  if (busy) return (
    <View style={s.center}>
      <ActivityIndicator size="large" color={theme.maroon} />
      <Text style={s.busyText}>
        {requireGeofence ? 'Checking your location…' : 'Validating code…'}
      </Text>
    </View>
  )

  if (manualMode) return (
    <View style={s.manualWrap}>
      <Text style={s.title}>Enter the code</Text>
      <Text style={s.sub}>
        Type the six-character code shown beneath the organizer's QR. It changes
        every minute, so enter the one currently on screen.
      </Text>
      <TextInput style={s.codeInput} value={shortCode} onChangeText={(t) => setShortCode(t.toUpperCase())}
                 autoCapitalize="characters" maxLength={8} placeholder="ABC123" placeholderTextColor="#C9C2BC" />
      <Button title="Check in" disabled={shortCode.length < 4}
              onPress={() => { if (gate.current.tryAcquire(null)) submit({ short_code: shortCode }) }} />
      <Button title="Use camera instead" variant="outline" onPress={() => setManual(false)} />
      <Button title="Back" variant="outline" onPress={exitToAttendance} />
    </View>
  )

  if (!permission?.granted) return (
    <View style={s.center}>
      <Text style={s.sub}>EUnify needs camera access to scan the organizer's code.</Text>
      <Button title="Allow camera" onPress={requestPermission} />
      <Button title="No camera? Enter the code" variant="outline" onPress={() => setManual(true)} />
      <Button title="Back" variant="outline" onPress={exitToAttendance} />
    </View>
  )

  return (
    <View style={{ flex: 1, backgroundColor: '#000' }}>
      {focused && <CameraView
        style={StyleSheet.absoluteFill}
        barcodeScannerSettings={{ barcodeTypes: ['qr'] }}
        onBarcodeScanned={scanned ? undefined : ({ data }) => {
          // Synchronous: every detection after the first is dropped here,
          // before it can start a request or an alert.
          if (!gate.current.tryAcquire(data)) return
          setScanned(true)
          submit({ token_value: data })
        }}
      />}

      <View style={s.overlay}>
        <Text style={s.overlayTitle}>{sessionName}</Text>
        <Text style={s.overlayHint}>Point your camera at the code displayed by the organizer</Text>
        <View style={s.frame} />
        {requireGeofence && (
          <View style={s.geoBadge}>
            <Text style={s.geoText}>📍 This session also checks that you are at the venue</Text>
          </View>
        )}
        <TouchableOpacity onPress={() => setManual(true)} style={s.manualLink}>
          <Text style={s.manualLinkText}>No camera? Enter the code</Text>
        </TouchableOpacity>
        <TouchableOpacity onPress={exitToAttendance} style={s.cancelLink}>
          <Text style={s.cancelText}>Cancel</Text>
        </TouchableOpacity>
      </View>
    </View>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  center:      { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 28, backgroundColor: theme.surface },
  busyText:    { marginTop: 14, color: theme.muted },
  overlay:     { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 24 },
  overlayTitle:{ color: '#fff', fontSize: 18, fontWeight: '700', marginBottom: 4 },
  overlayHint: { color: 'rgba(255,255,255,0.75)', fontSize: 13, textAlign: 'center', marginBottom: 24 },
  frame:       { width: 240, height: 240, borderWidth: 3, borderColor: theme.gold, borderRadius: 18 },
  geoBadge:    { marginTop: 24, backgroundColor: 'rgba(0,0,0,0.6)', paddingHorizontal: 14,
                 paddingVertical: 8, borderRadius: 20 },
  geoText:     { color: '#fff', fontSize: 12 },
  manualLink:  { marginTop: 28 },
  cancelLink:  { marginTop: 14, paddingVertical: 10, paddingHorizontal: 24 },
  cancelText:  { color: '#fff', fontSize: 15, fontWeight: '700' },
  manualLinkText: { color: theme.goldLight, fontSize: 14, textDecorationLine: 'underline' },
  manualWrap:  { flex: 1, backgroundColor: theme.surface, padding: 28, justifyContent: 'center' },
  title:       { fontSize: 24, fontWeight: '800', color: theme.maroon, marginBottom: 8 },
  sub:         { fontSize: 13, color: theme.muted, marginBottom: 22, lineHeight: 19, textAlign: 'center' },
  codeInput:   { borderWidth: 2, borderColor: theme.maroon, borderRadius: 12, fontSize: 30,
                 letterSpacing: 8, textAlign: 'center', paddingVertical: 16, marginBottom: 20,
                 fontWeight: '700', color: theme.maroon },
})
