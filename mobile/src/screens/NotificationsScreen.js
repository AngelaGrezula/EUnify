import React, { useState } from 'react'
import { View, ScrollView, RefreshControl } from 'react-native'
import { useFocusEffect } from '@react-navigation/native'
import { notifications } from '../api/endpoints'
import { Header } from '../components/Ui'
import NotificationList from '../components/NotificationList'
import { useTheme } from '../lib/ThemeContext'

export default function NotificationsScreen({ navigation }) {
  const { theme } = useTheme()

  const [list, setList] = useState([])
  const [refreshing, setRef] = useState(false)

  const load = async () => {
    setRef(true)
    try { const { data } = await notifications.list(); setList(data.data) }
    catch {} finally { setRef(false) }
  }
  useFocusEffect(React.useCallback(() => { load() }, []))

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header onProfile={() => navigation.navigate('Profile')} />
      <ScrollView contentContainerStyle={{ padding: 16 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={load} />}>
        <NotificationList
          items={list}
          onMarkAllRead={() => notifications.markAllRead().then(load)}
          onOpenEvent={(eventId) => navigation.navigate('EventDetails', { eventId })} />

      </ScrollView>
    </View>
  )
}

