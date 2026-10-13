import React, { useMemo, useEffect, useState } from 'react'
import { View, Text, ScrollView, StyleSheet, TouchableOpacity } from 'react-native'
import { events } from '../api/endpoints'
import { Header, Card } from '../components/Ui'
import MonthCalendar, { colourOfCategory } from '../components/MonthCalendar'
import { useTheme } from '../lib/ThemeContext'
import { eventStatusDisplay } from '../lib/participationStatus'

/**
 * #21 - the same Event Categories the Web legend uses, coloured identically.
 * The grid, the legend and the palette now live in components/MonthCalendar so
 * the guest calendar renders the SAME calendar rather than a copy.
 */
export default function CalendarScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const [cursor, setCursor] = useState(new Date())
  const [list, setList]     = useState([])
  const [categories, setCategories] = useState([])
  const [filter, setFilter] = useState(null)   // 3G - active category filter

  useEffect(() => {
    events.reference()
      .then(({ data }) => setCategories(data.data.categories ?? []))
      .catch(() => {})
  }, [])

  const colourOf = (name) => colourOfCategory(categories, name)

  useEffect(() => {
    const from = new Date(cursor.getFullYear(), cursor.getMonth(), 1)
    const to   = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0, 23, 59)
    events.calendar({ from: from.toISOString(), to: to.toISOString() })
      .then(({ data }) => setList(data.data)).catch(() => {})
  }, [cursor])

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header onProfile={() => navigation.navigate('Profile')} />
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
              onPress={() => navigation.navigate('EventDetails', { eventId: e.event_id })}>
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
                    <Text style={s.meta}>{e.venue || 'Online'}</Text>
                    {e.category && (
                      <View style={[s.catTag, { backgroundColor: colourOf(e.category) }]}>
                        <Text style={s.catTagText}>{e.category}</Text>
                      </View>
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
  dow:      { width: `${100 / 7}%`, textAlign: 'center', fontSize: 10, fontWeight: '700',
              color: theme.muted, marginBottom: 8 },
  cell:     { width: `${100 / 7}%`, alignItems: 'center', marginBottom: 6 },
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
})
