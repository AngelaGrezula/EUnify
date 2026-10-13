import React, { useState } from 'react'
import { View, Text, ScrollView, StyleSheet, RefreshControl } from 'react-native'
import { useFocusEffect } from '@react-navigation/native'
import { guest } from '../api/endpoints'
import { Header } from '../components/Ui'
import NotificationList from '../components/NotificationList'
import { useGuest } from '../lib/GuestContext'
import { useTheme } from '../lib/ThemeContext'

/**
 * GUEST NOTIFICATIONS — the participant Notifications screen, guest feed.
 *
 * It renders the SAME NotificationList the participant screen uses, so the
 * type caption, title, message and timestamp are the same code.
 *
 * NO "MARK ALL READ", and that is deliberate rather than an omission. A guest's
 * feed is DERIVED server-side from their own registrations, survey and
 * certificate state, because notifications.user_id is foreign-keyed to `users`
 * and a guest is not a User. Nothing is stored, so there is no read state to
 * record — offering the control would tick a box that goes nowhere.
 */
export default function GuestNotificationsScreen({ navigation }) {
  const { theme } = useTheme()
  const { token, profile, endSession, isSessionRejection } = useGuest()

  const [list, setList] = useState([])
  const [refreshing, setRef] = useState(false)

  const load = async () => {
    if (!token) return
    setRef(true)
    try {
      const { data } = await guest.notifications(token)
      setList(data.data)
    } catch (e) {
      // A rejected token ends the session; anything else leaves the last feed
      // on screen.
      if (isSessionRejection?.(e)) await endSession?.()
    }
    finally { setRef(false) }
  }

  useFocusEffect(React.useCallback(() => { load() }, [token]))

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header guestName={profile?.full_name}
              onProfile={() => navigation.navigate('GuestAccount')} />

      <ScrollView contentContainerStyle={{ padding: 16 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={load} />}>

        <NotificationList
          items={list}
          onOpenEvent={(eventId) => navigation.navigate('GuestEventDetails', { eventId })} />

        {list.length > 0 && (
          <Text style={[s.note, { color: theme.muted }]}>
            Updates about the events you have joined.
          </Text>
        )}
      </ScrollView>
    </View>
  )
}

const s = StyleSheet.create({
  note: { fontSize: 11, textAlign: 'center', marginTop: 16, lineHeight: 16 },
})
