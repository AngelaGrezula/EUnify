import React, { useMemo } from 'react'
import { View, Text, ScrollView, StyleSheet, TouchableOpacity } from 'react-native'
import { useSafeAreaInsets } from 'react-native-safe-area-context'
import { Button, Card, InitialAvatar } from '../components/Ui'
import { useGuest } from '../lib/GuestContext'
import { useTheme } from '../lib/ThemeContext'

/**
 * GUEST ACCOUNT — the participant Profile screen with guest fields.
 *
 * Same maroon rounded header with the avatar and name, same "Information List"
 * heading, same Card sections, same dark-mode toggle, same Sign out button in
 * the same place.
 *
 * THE UNIVERSITY FIELDS ARE NOT HIDDEN, THEY DO NOT EXIST. A guest has no
 * employee or student number, no department and no role, because a guest is
 * deliberately not a User. Rendering those rows empty would imply an
 * institutional identity that was never created, so the card shows what a guest
 * actually is instead.
 *
 * READ-ONLY, deliberately: the guest backend exposes no self-edit endpoint, and
 * inventing one to make this screen look more like the participant profile
 * would be adding an API to satisfy a layout.
 *
 * BACK IS PRESENT AGAIN, because the screen's place in navigation changed.
 * While this was a bottom tab there was nowhere to go back TO and the control
 * was removed as meaningless. It is now a STACK screen pushed from the header
 * avatar - exactly like the participant's ProfileScreen - so "back" once more
 * means "return to what I was looking at", and its absence would strand the
 * guest. The control matches ProfileScreen's: a top-left row on the maroon
 * block, carrying the safe-area inset the header previously supplied.
 */
export default function GuestAccountScreen({ navigation }) {
  const { theme, dark, toggle } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])
  const insets = useSafeAreaInsets()

  const { profile, signOut } = useGuest()

  const Row = ({ icon, label, value }) => (
    <View style={s.row}>
      <Text style={s.icon}>{icon}</Text>
      <Text style={s.rowText}>{label}: {value || '—'}</Text>
    </View>
  )

  return (
    <ScrollView style={{ flex: 1, backgroundColor: theme.surface }}>
      {/* The back CONTAINER sits top-left in its own row above the centred
          profile block, matching ProfileScreen rather than being a left-aligned
          child of a centred box. */}
      <View style={[s.backRow, { paddingTop: insets.top + 8 }]}>
        <TouchableOpacity onPress={() => navigation.goBack()} style={s.backBtn}
                          hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}>
          <Text style={s.back}>‹ Back</Text>
        </TouchableOpacity>
      </View>

      <View style={[s.header, { paddingTop: 4 }]}>
        <Text style={s.title}>My Account</Text>
        <View style={s.avatar}><InitialAvatar name={profile?.full_name} size={72} /></View>
        <Text style={s.name}>{profile?.full_name}</Text>
        {/* Where a university participant's roles appear. A guest has none, so
            this states what they are instead of showing an empty line. */}
        <Text style={s.role}>{profile?.participant_type ?? 'Guest Participant'}</Text>
      </View>

      <View style={{ padding: 16 }}>
        <Text style={s.section}>Information List</Text>

        <Card>
          <Text style={s.cardTitle}>Guest Details</Text>
          <Row icon="👤" label="Full name"    value={profile?.full_name} />
          <Row icon="✉️" label="Email"        value={profile?.email} />
          <Row icon="📞" label="Contact"      value={profile?.contact_number} />
          <Row icon="🏢" label="Organization" value={profile?.organization} />
          <Row icon="🎟️" label="Type"         value={profile?.participant_type} />
          <Text style={s.note}>
            These details were provided when you registered as a guest. To have them
            corrected, contact the event organizer.
          </Text>
        </Card>

        <Card>
          <Text style={s.cardTitle}>Appearance</Text>
          <TouchableOpacity onPress={toggle}
            style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between',
                     paddingVertical: 8 }}>
            <Text style={{ fontSize: 13, color: theme.text }}>Dark mode</Text>
            <View style={{ width: 46, height: 26, borderRadius: 13, padding: 3,
                           backgroundColor: dark ? theme.green : '#CFC7C1' }}>
              <View style={{ width: 20, height: 20, borderRadius: 10, backgroundColor: theme.surface,
                             marginLeft: dark ? 20 : 0 }} />
            </View>
          </TouchableOpacity>
          <Text style={s.note}>Your choice is remembered on this device.</Text>
        </Card>

        <Card>
          <Text style={s.cardTitle}>How you sign in</Text>
          <Text style={s.note}>
            Guest access uses a one-time verification code sent to your email address.
            There is no password on a guest profile, so there is nothing to change or reset.
          </Text>
        </Card>

        <Button title="Sign out" variant="outline" onPress={signOut} />
      </View>
    </ScrollView>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  // The back row carries the safe-area inset and the maroon runs straight into
  // the header below it, so the two read as one block.
  backRow:  { width: '100%', alignItems: 'flex-start', backgroundColor: theme.maroon,
              paddingHorizontal: 6 },
  backBtn:  { paddingVertical: 10, paddingHorizontal: 12, minHeight: 44, justifyContent: 'center' },
  back:     { color: '#fff', fontSize: 15, fontWeight: '700' },
  // paddingTop comes from the call site.
  header:   { backgroundColor: theme.maroon, paddingBottom: 30,
              borderBottomLeftRadius: 28, borderBottomRightRadius: 28, alignItems: 'center' },
  title:    { color: '#fff', fontSize: 20, fontWeight: '800', marginBottom: 14 },
  avatar:   { width: 88, height: 88, borderRadius: 44, borderWidth: 3, borderColor: '#fff',
              alignItems: 'center', justifyContent: 'center', overflow: 'hidden',
              backgroundColor: theme.maroonDark },
  name:     { color: '#fff', fontSize: 20, fontWeight: '800', marginTop: 12 },
  role:     { color: 'rgba(255,255,255,0.8)', fontSize: 13, marginTop: 2 },
  section:  { fontSize: 18, fontWeight: '800', color: theme.text, marginBottom: 12 },
  cardTitle:{ fontSize: 14, fontWeight: '800', color: theme.maroon, marginBottom: 10 },
  row:      { flexDirection: 'row', alignItems: 'center', paddingVertical: 8,
              borderBottomWidth: 1, borderBottomColor: theme.border },
  icon:     { fontSize: 15, marginRight: 10 },
  rowText:  { flex: 1, fontSize: 13, color: theme.text },
  note:     { fontSize: 11, color: theme.muted, marginTop: 8, lineHeight: 17 },
})
