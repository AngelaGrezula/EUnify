import React, { useMemo } from 'react'
import { View, Text, StyleSheet, TouchableOpacity } from 'react-native'
import { Card } from './Ui'
import { useTheme } from '../lib/ThemeContext'

/**
 * THE notification list, shared by the participant and guest Notifications
 * screens.
 *
 * Lifted out of NotificationsScreen unchanged: the same type caption, title,
 * message, timestamp, and the same maroon left border marking an unread item.
 *
 * A guest's feed is DERIVED rather than stored (notifications.user_id is
 * FK-bound to users), so those items carry no read state and the caller simply
 * does not pass onMarkAllRead. The rows render identically either way, which is
 * the point of sharing this component.
 */
export default function NotificationList({ items = [], onMarkAllRead, onOpenEvent, title = 'Notifications' }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  return (
    <>
      <View style={s.headerRow}>
        <Text style={s.title}>{title}</Text>
        {onMarkAllRead && (
          <TouchableOpacity onPress={onMarkAllRead}>
            <Text style={s.markAll}>Mark all read</Text>
          </TouchableOpacity>
        )}
      </View>

      {items.length === 0 && <Text style={s.muted}>No notifications yet.</Text>}

      {items.map((n) => (
        <TouchableOpacity key={n.notification_id}
          disabled={!onOpenEvent || !n.related_event_id}
          onPress={() => onOpenEvent && n.related_event_id && onOpenEvent(n.related_event_id)}>
          <Card style={!n.read_at && onMarkAllRead
            ? { borderLeftWidth: 4, borderLeftColor: theme.maroon } : undefined}>
            <Text style={s.type}>{(n.notification_type ?? '').toUpperCase()}</Text>
            <Text style={s.nTitle}>{n.title}</Text>
            <Text style={s.msg}>{n.message}</Text>
            <Text style={s.time}>{new Date(n.created_at).toLocaleString()}</Text>
          </Card>
        </TouchableOpacity>
      ))}
    </>
  )
}

const makeStyles = (theme) => StyleSheet.create({
  headerRow: { flexDirection: 'row', justifyContent: 'space-between',
               alignItems: 'center', marginBottom: 12 },
  title:  { fontSize: 22, fontWeight: '800', color: theme.maroon },
  markAll:{ fontSize: 12, color: theme.maroon, textDecorationLine: 'underline' },
  muted:  { color: theme.muted, textAlign: 'center', marginTop: 30 },
  type:   { fontSize: 10, fontWeight: '800', color: theme.gold, letterSpacing: 1 },
  nTitle: { fontSize: 14, fontWeight: '700', color: theme.text, marginTop: 3 },
  msg:    { fontSize: 13, color: theme.muted, marginTop: 3, lineHeight: 19 },
  time:   { fontSize: 10, color: theme.muted, marginTop: 6 },
})
