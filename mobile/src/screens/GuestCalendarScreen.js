import React, { useMemo, useEffect, useState } from 'react'
import { View, Text, ScrollView, StyleSheet, TouchableOpacity } from 'react-native'
import { guest } from '../api/endpoints'
import { Header, Card } from '../components/Ui'
import MonthCalendar, { colourOfCategory } from '../components/MonthCalendar'
import { useGuest } from '../lib/GuestContext'
import { useTheme } from '../lib/ThemeContext'
import { eventStatusDisplay } from '../lib/participationStatus'

/**
 * GUEST CALENDAR — the participant Calendar with guest discovery rules.
 *
 * It renders the SAME MonthCalendar component the participant calendar uses,
 * so the grid, the multi-day rule, the category legend and the colours are
 * literally the same code.
 *
 * THIS IS THE DISCOVERY SURFACE, and it is deliberately wider than the Home
 * tab. /guest/calendar returns every event the guest may SEE — including a
 * Public event with external participation switched off, which is openable and
 * readable here but carries no join action. Internal events never appear, and
 * an Invitation-Only event appears only once the organizer has admitted this
 * guest. All of that is decided server-side.
 */
export default function GuestCalendarScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { token, profile, endSession, isSessionRejection } = useGuest()
  const [cursor, setCursor] = useState(new Date())
  const [list, setList]     = useState([])
  const [categories, setCategories] = useState([])
  const [filter, setFilter] = useState(null)

  useEffect(() => {
    if (!token) return
    const from = new Date(cursor.getFullYear(), cursor.getMonth(), 1)
    const to   = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0, 23, 59)
    guest.calendar(token, { from: from.toISOString(), to: to.toISOString() })
      .then(({ data }) => {
        setList(data.data.events ?? [])
        setCategories(data.data.categories ?? [])
      })
      // A rejected token ends the session; anything else leaves the month as it
      // is, because a dropped request says nothing about whether we are signed
      // in.
      .catch((e) => { if (isSessionRejection?.(e)) endSession?.() })
  }, [cursor, token])

  const colourOf = (name) => colourOfCategory(categories, name)

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header guestName={profile?.full_name}
              onProfile={() => navigation.navigate('GuestAccount')} />

      <ScrollView contentContainerStyle={{ padding: 16 }}>
        <Text style={s.title}>Event Calendar</Text>

        <MonthCalendar
          cursor={cursor}
          onCursorChange={setCursor}
          events={list}
          categories={categories}
          filter={filter}
          onFilterChange={setFilter} />

        <Text style={s.section}>EVENTS</Text>

        {list.filter((e) => !filter || e.category === filter).map((e) => {
          const d = new Date(e.start_datetime)
          return (
            <TouchableOpacity key={e.event_id}
              onPress={() => navigation.navigate('GuestEventDetails', { eventId: e.event_id })}>
              <Card>
                <View style={{ flexDirection: 'row', alignItems: 'center' }}>
                  <View style={[s.dateChip, { backgroundColor: colourOf(e.category) }]}>
                    <Text style={s.dateDay}>{d.getDate()}</Text>
                  </View>
                  <View style={{ flex: 1, marginLeft: 12 }}>
                    <Text style={s.eventTitle}>{e.title}</Text>
                    <Text style={s.meta}>
                      {d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}
                    </Text>
                    {e.category && (
                      <View style={[s.catTag, { backgroundColor: colourOf(e.category) }]}>
                        <Text style={s.catTagText}>{e.category}</Text>
                      </View>
                    )}
                    {/* Discoverable but not joinable. Stated plainly rather
                        than hidden, because the event is genuinely public. */}
                    {e.can_participate === false && (
                      <Text style={s.viewOnly}>View only — guest registration is closed</Text>
                    )}
                  </View>
                  {/* The shared lifecycle, as the event card and details use it: an
                      event past its end time is not shown green and "Ongoing". */}
                  <Text style={[s.status, eventStatusDisplay(e).live && { color: theme.green }]}>
                    {eventStatusDisplay(e).label}
                  </Text>
                </View>
              </Card>
            </TouchableOpacity>
          )
        })}

        {list.length === 0 && <Text style={s.meta}>No events this month.</Text>}
      </ScrollView>
    </View>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  title:    { fontSize: 24, fontWeight: '800', color: theme.maroon, textAlign: 'center', marginBottom: 14 },
  section:  { fontSize: 12, fontWeight: '800', color: theme.maroon, letterSpacing: 1, marginVertical: 12 },
  dateChip: { width: 44, height: 44, borderRadius: 8, backgroundColor: theme.maroon,
              alignItems: 'center', justifyContent: 'center' },
  dateDay:  { color: '#fff', fontSize: 18, fontWeight: '800' },
  eventTitle:{ fontSize: 14, fontWeight: '700', color: theme.text },
  meta:     { fontSize: 12, color: theme.muted },
  status:   { fontSize: 11, color: theme.muted },
  catTag:   { alignSelf: 'flex-start', borderRadius: 999, paddingHorizontal: 8,
              paddingVertical: 2, marginTop: 4 },
  catTagText: { color: '#fff', fontSize: 10, fontWeight: '700' },
  viewOnly: { fontSize: 10, color: '#92400E', marginTop: 4 },
})
