import React, { useMemo } from 'react'
import { View, Text, StyleSheet } from 'react-native'
import { Button } from '../components/Ui'
import { useTheme } from '../lib/ThemeContext'

/**
 * Check-in confirmation.
 *
 * IMPORTANT: this screen is a RESULT DISPLAY only. It reports what the server
 * already decided. It contains no control that could establish attendance by
 * itself - attendance is created solely by a successful QR validation (plus
 * the optional location check).
 */
export default function CheckInResultScreen({ route, navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  // `guest` selects which event screen to return to. It carries no identity -
  // the check-in it is reporting was already resolved server-side from the
  // caller's own session.
  const { result, eventId, sessionId, guest: isGuest } = route.params
  const late = result.attendance_status === 'Late'

  return (
    <View style={s.wrap}>
      <View style={[s.tick, { borderColor: late ? theme.gold : theme.green }]}>
        <Text style={[s.tickMark, { color: late ? theme.gold : theme.green }]}>✓</Text>
      </View>

      <Text style={s.title}>Checked in</Text>
      <Text style={s.sub}>
        Checked in. You are marked <Text style={{ fontWeight: '800' }}>{result.attendance_status}</Text> for {result.session_name}.
      </Text>

      <View style={s.detail}>
        <Text style={s.event}>{result.event_title}</Text>
        <Text style={s.session}>{result.session_name}</Text>
        <Text style={[s.status, { color: late ? theme.gold : theme.green }]}>
          {result.attendance_status}
        </Text>

        {result.geofence?.required && (
          <Text style={s.geo}>
            Location verified — {Math.round(result.geofence.distance_meters)} m from the venue
          </Text>
        )}
        {!result.geofence?.required && (
          <Text style={s.geo}>Verified by QR code</Text>
        )}
        {result.already_checked_in && (
          <Text style={s.already}>You were already checked in to this session.</Text>
        )}
      </View>

      <Button title="Scan again" onPress={() => navigation.goBack()} />
      {/* 12 - return to the EVENT's Attendance view, keeping the event and the
          session that was being scanned. Falls back to the tab root only when
          the scanner was opened without an event context. */}
      {/* React Navigation 7: `pop: true` keeps the v6 behaviour of returning to the existing screen instead of pushing a copy. */}
      <Button title="Back" variant="outline"
              onPress={() => eventId
                ? navigation.navigate(isGuest ? 'GuestEventDetails' : 'EventDetails',
                                      { eventId, tab: 'attendance', sessionId }, { pop: true })
                : navigation.navigate(isGuest ? 'GuestTabs' : 'Tabs', undefined, { pop: true })} />
    </View>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  wrap:    { flex: 1, backgroundColor: theme.surface, alignItems: 'center', justifyContent: 'center', padding: 30 },
  tick:    { width: 108, height: 108, borderRadius: 54, borderWidth: 5,
             alignItems: 'center', justifyContent: 'center', marginBottom: 22 },
  tickMark:{ fontSize: 52, fontWeight: '800' },
  title:   { fontSize: 28, fontWeight: '800', color: theme.text, marginBottom: 8 },
  sub:     { fontSize: 14, color: theme.muted, textAlign: 'center', lineHeight: 21, marginBottom: 26 },
  detail:  { alignItems: 'center', marginBottom: 34 },
  event:   { fontSize: 16, fontWeight: '600', color: theme.text },
  session: { fontSize: 15, color: theme.text, marginTop: 2 },
  status:  { fontSize: 16, fontWeight: '800', marginTop: 6 },
  geo:     { fontSize: 12, color: theme.muted, marginTop: 8 },
  already: { fontSize: 12, color: theme.gold, marginTop: 8 },
})
