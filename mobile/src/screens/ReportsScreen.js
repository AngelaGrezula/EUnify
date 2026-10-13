import React, { useCallback, useMemo, useState } from 'react'
import { View, Text, ScrollView, StyleSheet, TouchableOpacity, RefreshControl } from 'react-native'
import { useFocusEffect } from '@react-navigation/native'
import { reports } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { Card, Pill } from '../components/Ui'
import { useTheme } from '../lib/ThemeContext'
import { reportStatusLabel, versionSourceLabel } from '../lib/reportDisplay'

/**
 * REPORT LIBRARY (mobile, read-only).
 *
 * The same list the web Reports tab shows, from the same endpoint, which only
 * returns reports for events this user may access. Writing, AI drafting and
 * approval stay on the web, where the full editor is; here an organizer can
 * check a report's status and read it.
 */
const FILTERS = ['All', 'Draft', 'Finalized', 'Archived']

export default function ReportsScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])
  const [filter, setFilter] = useState('All')
  const [rows, setRows] = useState([])
  const [error, setError] = useState(null)
  const [loading, setLoading] = useState(true)

  const load = async () => {
    setLoading(true)
    try {
      const { data } = await reports.library(filter === 'All' ? {} : { status: filter })
      setRows(data.data ?? []); setError(null)
    } catch (e) { setError(errorMessage(e)) }
    finally { setLoading(false) }
  }
  useFocusEffect(useCallback(() => { load() }, [filter]))

  const tone = (st) => st === 'Finalized' ? { bg: '#DCFCE7', color: theme.green }
    : st === 'Archived' ? { bg: '#E5E7EB', color: theme.muted } : { bg: '#FEF3C7', color: '#92400E' }

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }}
                  refreshControl={<RefreshControl refreshing={loading} onRefresh={load} />}>
        <TouchableOpacity onPress={() => navigation.goBack()} hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}>
          <Text style={s.back}>‹ Back</Text>
        </TouchableOpacity>
        <Text style={s.title}>Event Reports</Text>
        <Text style={s.note}>Reports are written and approved on the EUnify web portal.</Text>

        <View style={s.filters}>
          {FILTERS.map((f) => (
            <TouchableOpacity key={f} onPress={() => setFilter(f)}
                              style={[s.chip, filter === f && { backgroundColor: theme.maroon, borderColor: theme.maroon }]}>
              <Text style={[s.chipText, filter === f && { color: '#fff' }]}>{f}</Text>
            </TouchableOpacity>
          ))}
        </View>

        {error && <Text style={s.error}>{error}</Text>}
        {!loading && !error && rows.length === 0 && <Text style={s.note}>No reports to show.</Text>}

        {rows.map((r) => (
          <TouchableOpacity key={r.report_id} onPress={() => navigation.navigate('ReportView', { reportId: r.report_id })}>
            <Card>
              <View style={s.rowHead}>
                <Text style={s.eventTitle}>{r.event.title}</Text>
                <Pill text={reportStatusLabel(r.report_status).toUpperCase()} {...tone(r.report_status)} />
              </View>
              <Text style={s.note}>{r.event.date_label}{r.event.category ? ` · ${r.event.category}` : ''}</Text>
              <Text style={s.meta}>
                {r.current_version
                  ? `Report v${r.current_version.version_number} · ${versionSourceLabel(r.current_version.source)}`
                  : 'No narrative yet'}
              </Text>
              {r.updated_at && <Text style={s.note}>Updated {new Date(r.updated_at).toLocaleString()}</Text>}
            </Card>
          </TouchableOpacity>
        ))}
      </ScrollView>
    </View>
  )
}

const makeStyles = (theme) => StyleSheet.create({
  back:      { color: theme.maroon, fontSize: 15, fontWeight: '700', marginBottom: 6 },
  title:     { fontSize: 22, fontWeight: '800', color: theme.maroon, marginBottom: 4 },
  note:      { fontSize: 11, color: theme.muted, marginTop: 4, lineHeight: 16 },
  meta:      { fontSize: 12, color: theme.text, marginTop: 6 },
  error:     { fontSize: 12, color: '#B91C1C', marginVertical: 8 },
  filters:   { flexDirection: 'row', gap: 6, marginVertical: 12, flexWrap: 'wrap' },
  chip:      { borderWidth: 1, borderColor: theme.border, borderRadius: 999, paddingHorizontal: 12, paddingVertical: 6 },
  chipText:  { fontSize: 12, fontWeight: '700', color: theme.muted },
  rowHead:   { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 8 },
  eventTitle:{ fontSize: 15, fontWeight: '700', color: theme.text, flexShrink: 1 },
})
