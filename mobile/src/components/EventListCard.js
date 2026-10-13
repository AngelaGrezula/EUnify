import React, { useMemo } from 'react'
import { View, Text, StyleSheet, TouchableOpacity } from 'react-native'
import { Card } from './Ui'
import { useTheme } from '../lib/ThemeContext'

/**
 * THE event list card, shared by the participant Home screen and the guest
 * Home screen.
 *
 * Lifted out of HomeScreen unchanged - same maroon date chip, same title /
 * Time / Venue block, same mode label on the right, same badge row along the
 * bottom - so a guest browses events in the institution's own card rather than
 * a guest-flavoured lookalike.
 *
 * Callers vary only `badges`, because that is the one region whose contents
 * genuinely differ by audience: a participant sees survey state from
 * /my-surveys, a guest sees registration, survey and certificate state the
 * guest endpoints already decided.
 */
export default function EventListCard({ event, onPress, badges = null }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const e = event
  const d = new Date(e.start_datetime)

  // Both shapes appear in the API: the participant list nests venue as an
  // object, the guest list flattens it to a string.
  const venue = typeof e.venue === 'string'
    ? e.venue
    : (e.venue?.venue_name || e.venue_text || 'Online')

  return (
    <TouchableOpacity onPress={onPress} disabled={!onPress}>
      <Card>
        <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
          <View style={s.dateChip}>
            <Text style={s.dateMonth}>
              {d.toLocaleString('en-US', { month: 'short' }).toUpperCase()}
            </Text>
            <Text style={s.dateDay}>{d.getDate()}</Text>
          </View>

          <View style={{ flex: 1, marginLeft: 14 }}>
            <Text style={s.eventTitle}>{e.title}</Text>
            <Text style={s.meta}>
              Time: <Text style={s.metaBold}>
                {d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}
              </Text>
            </Text>
            <Text style={s.meta}>
              Venue: <Text style={s.metaBold}>{venue}</Text>
            </Text>
          </View>

          <Text style={s.mode}>{e.event_mode}</Text>
        </View>

        {badges && (
          <View style={s.badgeRow}>{badges}</View>
        )}
      </Card>
    </TouchableOpacity>
  )
}

const makeStyles = (theme) => StyleSheet.create({
  dateChip:  { backgroundColor: theme.maroon, borderRadius: 8, paddingHorizontal: 10,
               paddingVertical: 6, alignItems: 'center' },
  dateMonth: { color: '#fff', fontSize: 10, fontWeight: '700' },
  dateDay:   { color: '#fff', fontSize: 18, fontWeight: '800' },
  eventTitle:{ fontSize: 15, fontWeight: '700', color: theme.text, marginBottom: 4 },
  meta:      { fontSize: 12, color: theme.muted },
  metaBold:  { color: theme.text, fontWeight: '600' },
  mode:      { fontSize: 11, color: theme.muted },
  badgeRow:  { flexDirection: 'row', justifyContent: 'flex-end', alignItems: 'center',
               flexWrap: 'wrap', marginTop: 12, gap: 8 },
})
