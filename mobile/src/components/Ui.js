import React, { useEffect, useMemo, useState } from 'react'
import { View, Text, TouchableOpacity, StyleSheet, Image } from 'react-native'
import { useAuth } from '../lib/AuthContext'
import { useTheme } from '../lib/ThemeContext'
import api from '../api/client'
import { useSafeAreaInsets } from 'react-native-safe-area-context'


/**
 * #17 - the header sat under the Android status bar. Padding the safe-area
 * inset pushes it clear on both platforms. react-native-safe-area-context is
 * already a dependency and SafeAreaProvider already wraps the app.
 */
/**
 * Profile picture, fetched through the authenticated avatar route.
 * Private storage stays private; there is no public image URL.
 */
export const UserAvatar = ({ size = 38 }) => {
  const { user } = useAuth()
  const { theme } = useTheme()
  const maroonLight = theme.maroonLight
  const [uri, setUri] = useState(null)

  useEffect(() => {
    let cancelled = false
    if (!user?.user_id || !user?.has_avatar) { setUri(null); return }
    api.get(`/users/${user.user_id}/avatar`, { responseType: 'blob' })
      .then(async ({ data }) => {
        const reader = new FileReader()
        reader.onloadend = () => { if (!cancelled) setUri(reader.result) }
        reader.readAsDataURL(data)
      })
      .catch(() => {})
    return () => { cancelled = true }
  }, [user?.user_id, user?.has_avatar])

  if (uri) {
    return <Image source={{ uri }}
                  style={{ width: size, height: size, borderRadius: size / 2 }} />
  }
  return (
    <View style={{ width: size, height: size, borderRadius: size / 2,
                   backgroundColor: maroonLight, alignItems: 'center', justifyContent: 'center' }}>
      <Text style={{ color: '#fff', fontWeight: '700', fontSize: size * 0.42 }}>
        {(user?.first_name?.[0] ?? '?').toUpperCase()}
      </Text>
    </View>
  )
}

/**
 * PERSON / PROFILE ICON.
 *
 * A head-and-shoulders silhouette drawn from two plain Views, so it is a real
 * icon rather than a text glyph: it scales cleanly, takes the theme colour and
 * carries no font or emoji dependency. The project ships no icon library - the
 * mobile app's other icons are typographic marks - so adding one for a single
 * profile affordance would be a new dependency, not a reuse of an existing one.
 *
 * It replaces the smiling-face emoji that used to mark the guest's account.
 */
export const PersonIcon = ({ size = 20, color = '#fff' }) => (
  <View style={{ width: size, height: size, alignItems: 'center', justifyContent: 'flex-end' }}>
    {/* head */}
    <View style={{ width: size * 0.42, height: size * 0.42, borderRadius: size * 0.21,
                   backgroundColor: color, marginBottom: size * 0.08 }} />
    {/* shoulders */}
    <View style={{ width: size * 0.78, height: size * 0.36,
                   borderTopLeftRadius: size * 0.39, borderTopRightRadius: size * 0.39,
                   backgroundColor: color }} />
  </View>
)

/**
 * A plain initial disc, for an identity that has no avatar route.
 *
 * A guest is not a User, so there is no /users/{id}/avatar to fetch and
 * UserAvatar's request would 404. This keeps the same size and shape in the
 * same place, so the header reads identically.
 *
 * With no name to take an initial from it shows the PERSON ICON rather than a
 * question mark, because the control's job is to say "your account", and a "?"
 * says the opposite.
 */
export const InitialAvatar = ({ name, size = 38 }) => {
  const { theme } = useTheme()
  const initial = name?.trim()?.[0]
  return (
    <View style={{ width: size, height: size, borderRadius: size / 2,
                   backgroundColor: theme.maroonLight, alignItems: 'center',
                   justifyContent: 'center' }}>
      {initial
        ? <Text style={{ color: '#fff', fontWeight: '700', fontSize: size * 0.42 }}>
            {initial.toUpperCase()}
          </Text>
        : <PersonIcon size={size * 0.55} color="#fff" />}
    </View>
  )
}

/**
 * The app header. `guestName` switches the account chip from the university
 * avatar to a plain initial disc; everything else - the logo, the wordmark,
 * the safe-area inset, the tap target - is identical for both audiences.
 */
export const Header = ({ onProfile, guestName }) => {
  const insets = useSafeAreaInsets()
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])
  return (
  <View style={[s.header, { paddingTop: insets.top + 12,
                            backgroundColor: theme.surface, borderBottomColor: theme.border }]}>
    {/* Primary navigation brand: the real asset plus the wordmark. */}
    <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
      <Image source={require('../../assets/eunify_logo.jpg')}
             style={{ width: 30, height: 30 }} resizeMode="contain" />
      <Text style={s.logo}>
        <Text style={{ color: theme.maroon }}>EU</Text>
        <Text style={{ color: theme.gold }}>nify</Text>
      </Text>
    </View>
    {/* 3A - the header shows the USER, not a menu glyph, so the tap target
        reads as "my account". Falls back to the initial when no picture. */}
    <TouchableOpacity onPress={onProfile} accessibilityLabel="Account and profile">
      {guestName ? <InitialAvatar name={guestName} size={38} /> : <UserAvatar size={38} />}
    </TouchableOpacity>
  </View>
  )
}

export const Pill = ({ text, bg, color }) => {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])
  return (
  <View style={[s.pill, { backgroundColor: bg || theme.surface }]}>
    <Text style={[s.pillText, { color: color || theme.muted }]}>{text}</Text>
  </View>
  )
}

export const Button = ({ title, onPress, variant = 'primary', disabled }) => {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])
  return (
  <TouchableOpacity onPress={onPress} disabled={disabled}
    style={[
      s.btn,
      variant === 'primary' && { backgroundColor: theme.maroon },
      // outline follows the surface so it is not a white slab in dark mode
      variant === 'outline' && { backgroundColor: theme.surface, borderWidth: 1.5, borderColor: theme.maroon },
      variant === 'success' && { backgroundColor: theme.green },
      disabled && { opacity: 0.5 },
    ]}>
    <Text style={{ color: variant === 'outline' ? theme.maroon : '#fff', fontWeight: '700', fontSize: 15 }}>
      {title}
    </Text>
  </TouchableOpacity>
  )
}

/**
 * 3F - Card and Header read the ACTIVE theme, so switching to dark repaints
 * every screen built from these primitives without editing each screen.
 */
export const Card = ({ children, style }) => {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])
  return (
    <View style={[s.card, { backgroundColor: theme.surface, borderColor: theme.border }, style]}>
      {children}
    </View>
  )
}

/** Themed page background. Screens wrap their content in this. */
export const Screen = ({ children, style }) => {
  const { theme } = useTheme()
  return <View style={[{ flex: 1, backgroundColor: theme.bg }, style]}>{children}</View>
}

// 6 - shared primitives build their styles from the ACTIVE theme, so the
// dark-mode toggle reaches Button, Card, Header, Pill and Avatar too.
const makeStyles = (theme) => StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between',
            paddingHorizontal: 18, paddingBottom: 14, backgroundColor: theme.surface,
            borderBottomWidth: 1, borderBottomColor: theme.border },
  logo:   { fontSize: 24, fontWeight: '800', letterSpacing: 0.3 },
  avatar: { width: 36, height: 36, borderRadius: 18, backgroundColor: theme.maroon,
            alignItems: 'center', justifyContent: 'center' },
  pill:   { paddingHorizontal: 10, paddingVertical: 4, borderRadius: 999, alignSelf: 'flex-start' },
  pillText: { fontSize: 11, fontWeight: '700' },
  // C - roomier tap targets: taller, real horizontal padding, and a minimum
  // height so labels like "Scan Again" and "Check out" never clip.
  btn:    { paddingVertical: 15, paddingHorizontal: 20, minHeight: 50, borderRadius: 12,
            alignItems: 'center', justifyContent: 'center', marginVertical: 7 },
  card:   { backgroundColor: theme.surface, borderRadius: theme.radius, padding: 16, marginBottom: 12,
            shadowColor: '#000', shadowOpacity: 0.06, shadowRadius: 8, shadowOffset: { width: 0, height: 2 },
            elevation: 2 },
})
