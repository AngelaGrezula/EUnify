import React, { useMemo } from 'react'
import { View, Text, StyleSheet, TouchableOpacity } from 'react-native'
import { Card } from './Ui'
import { useTheme } from '../lib/ThemeContext'

/**
 * THE month grid and category legend, shared by the participant Calendar and
 * the guest Calendar.
 *
 * Lifted out of CalendarScreen unchanged, including the multi-day rule: a day
 * is marked when an event RUNS on it, not only when one starts on it, compared
 * as local calendar-day keys so an evening event does not shift into the next
 * day through UTC.
 *
 * The same Event Categories preset drives the legend and the colours in both
 * calendars, with the same position-based palette the web legend uses, so a
 * category is the same colour everywhere.
 */
export const PALETTE = ['#6B1414', '#C99A2E', '#2F7D46', '#2C5C8A', '#8B2020', '#A67D1F', '#4A0E0E', '#5B7C99']

const pad    = (n) => String(n).padStart(2, '0')
const dayKey = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`

export const runsOn = (e, cellDate) => {
  const key   = dayKey(cellDate)
  const start = dayKey(new Date(e.start_datetime))
  const end   = dayKey(new Date(e.end_datetime ?? e.start_datetime))
  return key >= start && key <= end
}

export const colourOfCategory = (categories, name) => {
  const i = categories.findIndex((c) => c.category_name === name)
  return i === -1 ? '#B9B2AC' : PALETTE[i % PALETTE.length]
}

export default function MonthCalendar({
  cursor, onCursorChange, events = [], categories = [], filter, onFilterChange,
}) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const first = new Date(cursor.getFullYear(), cursor.getMonth(), 1).getDay()
  const days  = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0).getDate()
  const cells = [...Array(first).fill(null), ...Array.from({ length: days }, (_, i) => i + 1)]

  const hasEvent = (d) =>
    events.some((e) => runsOn(e, new Date(cursor.getFullYear(), cursor.getMonth(), d)))

  return (
    <>
      <Card>
        <View style={s.monthRow}>
          <Text style={s.month}>
            {cursor.toLocaleString('en-US', { month: 'long' }).toUpperCase()} {cursor.getFullYear()}
          </Text>
          <View style={{ flexDirection: 'row', gap: 8 }}>
            <TouchableOpacity style={s.navBtn}
              onPress={() => onCursorChange(new Date(cursor.getFullYear(), cursor.getMonth() - 1, 1))}>
              <Text style={s.navText}>‹</Text></TouchableOpacity>
            <TouchableOpacity style={s.navBtn} onPress={() => onCursorChange(new Date())}>
              <Text style={s.navText}>Today</Text></TouchableOpacity>
            <TouchableOpacity style={s.navBtn}
              onPress={() => onCursorChange(new Date(cursor.getFullYear(), cursor.getMonth() + 1, 1))}>
              <Text style={s.navText}>›</Text></TouchableOpacity>
          </View>
        </View>

        <View style={s.grid}>
          {['SUN','MON','TUE','WED','THU','FRI','SAT'].map((d) => (
            <Text key={d} style={s.dow}>{d}</Text>
          ))}
          {cells.map((d, i) => (
            <View key={i} style={s.cell}>
              {d && (
                <View style={[s.dayBox, hasEvent(d) && s.dayActive]}>
                  <Text style={[s.dayText, hasEvent(d) && { color: '#fff', fontWeight: '700' }]}>{d}</Text>
                </View>
              )}
            </View>
          ))}
        </View>
      </Card>

      {categories.length > 0 && (
        <View style={s.legendWrap}>
          {categories.map((c, i) => {
            const active = filter === c.category_name
            return (
              <TouchableOpacity key={c.category_id}
                onPress={() => onFilterChange(active ? null : c.category_name)}
                style={[s.legendItem, active && s.legendItemActive]}>
                <View style={[s.legendDot, { backgroundColor: PALETTE[i % PALETTE.length] }]} />
                <Text style={[s.legendText, active && s.legendTextActive]}>{c.category_name}</Text>
              </TouchableOpacity>
            )
          })}
          {filter && (
            <TouchableOpacity onPress={() => onFilterChange(null)} style={s.legendItem}>
              <Text style={[s.legendText, { color: theme.maroon, fontWeight: '700' }]}>Clear</Text>
            </TouchableOpacity>
          )}
        </View>
      )}
    </>
  )
}

const makeStyles = (theme) => StyleSheet.create({
  monthRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 14 },
  month:    { fontSize: 14, fontWeight: '800', color: theme.maroon },
  navBtn:   { borderWidth: 1, borderColor: theme.border, borderRadius: 6, paddingHorizontal: 10, paddingVertical: 4 },
  navText:  { fontSize: 12, color: theme.maroon },
  grid:     { flexDirection: 'row', flexWrap: 'wrap' },
  dow:      { width: `${100 / 7}%`, textAlign: 'center', fontSize: 10, fontWeight: '700',
              color: theme.muted, marginBottom: 8 },
  cell:     { width: `${100 / 7}%`, alignItems: 'center', marginBottom: 6 },
  dayBox:   { width: 32, height: 32, borderRadius: 6, alignItems: 'center', justifyContent: 'center' },
  dayActive:{ backgroundColor: theme.maroon },
  dayText:  { fontSize: 13, color: theme.text },
  legendWrap: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 10 },
  legendItem: { flexDirection: 'row', alignItems: 'center', gap: 5,
                paddingHorizontal: 8, paddingVertical: 5, borderRadius: 999 },
  legendItemActive: { backgroundColor: '#F0EBE8' },
  legendTextActive:  { fontWeight: '700', color: theme.text },
  legendDot:  { width: 10, height: 10, borderRadius: 3 },
  legendText: { fontSize: 11, color: theme.muted },
})
