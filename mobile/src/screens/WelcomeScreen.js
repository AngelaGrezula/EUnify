import React, { useMemo } from 'react'
import { View, Text, StyleSheet, TouchableOpacity, Image } from 'react-native'
import { useTheme } from '../lib/ThemeContext'
import { EMBLEM_FILL } from '../lib/brandMark'

/**
 * Splash / Get Started, matching the approved first screen.
 *
 * BRANDING IS THE SUPPLIED ASSETS, not a drawing of them. The standalone "EU"
 * ring that used to sit above the logo was a text stand-in from before the real
 * artwork existed; showing both meant the brand appeared twice, once wrongly.
 * The logo now renders inside a circular frame, and the bottom graphic is the
 * supplied image rather than a CSS-shaped block.
 */
export default function WelcomeScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  return (
    <View style={s.wrap}>
      {/* Icon-only emblem, cropped tight to the artwork, so EMBLEM_FILL of the
          circle is the emblem itself. resizeMode="contain" keeps it centred and
          undistorted; its corner nodes stay inside the circle at this size. */}
      <View style={s.ring}>
        <Image source={require('../../assets/branding/eunify_emblem.png')}
               style={s.logo} resizeMode="contain" />
      </View>

      <Text style={s.title}>Welcome to EUnify</Text>
      <Text style={s.sub}>
        Say goodbye to the hassle of coordinating appointments and events —
        managing your schedule has never been easier.
      </Text>
      <TouchableOpacity style={s.btn} onPress={() => navigation.navigate('Login')}>
        <Text style={s.btnText}>Get Started</Text>
      </TouchableOpacity>

      {/* DECORATION ONLY. It is absolutely positioned and therefore sits above
          the button in the view hierarchy, so pointerEvents="none" is what keeps
          it from swallowing the tap that reaches Get Started. */}
      <Image source={require('../../assets/branding/bottom.png')}
             style={s.bottom} resizeMode="stretch" pointerEvents="none" />
    </View>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  wrap:  { flex: 1, alignItems: 'center', justifyContent: 'center',
           backgroundColor: theme.surface, padding: 32 },
  ring:  { width: 150, height: 150, borderRadius: 75, backgroundColor: '#FFFFFF',
           alignItems: 'center', justifyContent: 'center', overflow: 'hidden',
           marginBottom: 28,
           shadowColor: '#000', shadowOpacity: 0.15, shadowRadius: 10,
           shadowOffset: { width: 0, height: 4 }, elevation: 5 },
  logo:  { width: EMBLEM_FILL, height: EMBLEM_FILL },
  title: { fontSize: 28, fontWeight: '800', color: theme.maroon, marginBottom: 12 },
  sub:   { fontSize: 14, color: theme.muted, textAlign: 'center', lineHeight: 21, marginBottom: 40 },
  btn:   { backgroundColor: theme.gold, paddingHorizontal: 48, paddingVertical: 15,
           borderRadius: 26,
           // Keeps the button clear of the decorative graphic on short screens.
           marginBottom: 80 },
  btnText: { color: '#fff', fontWeight: '800', fontSize: 16 },
  bottom:{ position: 'absolute', left: 0, right: 0, bottom: 0, height: 160 },
})
