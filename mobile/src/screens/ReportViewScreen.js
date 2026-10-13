import React, { useCallback, useMemo, useState } from 'react'
import { View, Text, ScrollView, StyleSheet, TouchableOpacity } from 'react-native'
import { useFocusEffect } from '@react-navigation/native'
import { reports } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { Card, Pill } from '../components/Ui'
import { useTheme } from '../lib/ThemeContext'
import {
  summaryCards, attendanceBars, registrationBars, barRows, paragraphs,
  reportStatusLabel, versionSourceLabel,
} from '../lib/reportDisplay'

/**
 * ONE EVENT REPORT (mobile, read-only): summary, simple bars, survey summary
 * and the narrative, exactly as the server holds them. Everything shown comes
 * from the API; the display rules live in lib/reportDisplay.
 */

/** Module scope, so it keeps a stable identity across renders. */
function Bars({ rows, color, styles }) {
  if (!rows) return null
  return rows.map((r) => (
    <View key={r.label} style={styles.barRow} accessibilityLabel={`${r.label}: ${r.value}`}>
      <Text style={styles.barLabel} numberOfLines={1}>{r.label}</Text>
      <View style={styles.barTrack}>
        {r.fraction > 0 && <View style={[styles.barFill, { width: `${r.fraction * 100}%`, backgroundColor: color }]} />}
      </View>
      <Text style={styles.barValue}>{r.value}</Text>
    </View>
  ))
}

export default function ReportViewScreen({ route, navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])
  const { reportId } = route.params
  const [r, setR] = useState(null)
  const [error, setError] = useState(null)

  useFocusEffect(useCallback(() => {
    reports.get(reportId).then(({ data }) => { setR(data.data); setError(null) })
      .catch((e) => setError(errorMessage(e)))
  }, [reportId]))

  const header = (
    <TouchableOpacity onPress={() => navigation.goBack()} hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}>
      <Text style={s.back}>‹ Back</Text>
    </TouchableOpacity>
  )

  if (error) return <View style={s.page}>{header}<Text style={s.error}>{error}</Text></View>
  if (!r) return <View style={s.page}>{header}<Text style={s.note}>Loading…</Text></View>

  const a = r.analytics ?? {}
  const att = attendanceBars(a.attendance)
  const reg = registrationBars(a.registration, a.attendance)
  const srv = a.survey ?? {}
  const ratings = srv.applicable
    ? barRows((srv.questions ?? []).filter((q) => q.type === 'Rating' && q.average != null)
        .map((q) => ({ label: `${q.question} (/${q.scale})`, value: q.average, full: q.scale })))
    : null
  const na = (block) => <Text style={s.note}>Not applicable{block?.reason ? ` — ${block.reason}` : ''}</Text>

  return (
    <ScrollView style={{ flex: 1, backgroundColor: theme.surface }} contentContainerStyle={{ padding: 16, paddingBottom: 40 }}>
      {header}
      <Text style={s.title}>{r.event.title}</Text>
      <View style={s.pillRow}>
        <Pill text={reportStatusLabel(r.report_status).toUpperCase()} bg="#EFEAE6" color={theme.maroon} />
        {r.current && <Pill text={`V${r.current.version_number}`} bg="#EFEAE6" color={theme.muted} />}
      </View>
      <Text style={s.note}>
        {r.analytics_basis === 'live' ? 'Draft — live figures.' : `Figures as approved with version ${r.current?.version_number}.`}
      </Text>

      <Card>
        <Text style={s.section}>SUMMARY</Text>
        <View style={s.cards}>
          {summaryCards(a).map((c) => (
            <View key={c.label} style={s.card}>
              <Text style={s.cardValue}>{c.value}</Text>
              <Text style={s.cardLabel}>{c.label}</Text>
              {c.hint && <Text style={s.cardHint}>{c.hint}</Text>}
            </View>
          ))}
        </View>
      </Card>

      <Card>
        <Text style={s.section}>ATTENDANCE</Text>
        {att ? <Bars rows={att} color={theme.maroon} styles={s} /> : na(a.attendance)}
        <Text style={[s.section, { marginTop: 14 }]}>REGISTRATION VS ATTENDANCE</Text>
        {reg ? <Bars rows={reg} color={theme.gold} styles={s} /> : na(!a.registration?.applicable ? a.registration : a.attendance)}
      </Card>

      <Card>
        <Text style={s.section}>SURVEY SUMMARY</Text>
        {srv.applicable ? (
          <>
            <Text style={s.body}>
              {srv.response_count} response(s).{srv.overall_rating ? ` Overall rating ${srv.overall_rating.label}.` : ''}
              {srv.note ? ` ${srv.note}` : ''}
            </Text>
            <Bars rows={ratings} color={theme.green} styles={s} />
          </>
        ) : na(srv)}
      </Card>

      <Card>
        <Text style={s.section}>NARRATIVE</Text>
        {r.current ? (
          <>
            <Text style={s.note}>Version {r.current.version_number} — {versionSourceLabel(r.current.source)}</Text>
            {paragraphs(r.current.narrative).map((p, i) => <Text key={i} style={s.body}>{p}</Text>)}
          </>
        ) : <Text style={s.note}>No narrative has been saved yet.</Text>}
      </Card>
    </ScrollView>
  )
}

const makeStyles = (theme) => StyleSheet.create({
  page:      { flex: 1, backgroundColor: theme.surface, padding: 16 },
  back:      { color: theme.maroon, fontSize: 15, fontWeight: '700', marginBottom: 6 },
  title:     { fontSize: 22, fontWeight: '800', color: theme.maroon, marginBottom: 6 },
  pillRow:   { flexDirection: 'row', gap: 6, marginBottom: 4 },
  note:      { fontSize: 11, color: theme.muted, marginTop: 4, marginBottom: 8, lineHeight: 16 },
  error:     { fontSize: 13, color: '#B91C1C', marginTop: 12 },
  section:   { fontSize: 12, fontWeight: '800', color: theme.maroon, letterSpacing: 1, marginBottom: 10 },
  cards:     { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  card:      { width: '48%', borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 10, alignItems: 'center' },
  cardValue: { fontSize: 20, fontWeight: '800', color: theme.maroon },
  cardLabel: { fontSize: 11, color: theme.text, marginTop: 2 },
  cardHint:  { fontSize: 9, color: theme.muted, textAlign: 'center', marginTop: 2 },
  barRow:    { flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 6 },
  barLabel:  { width: 120, fontSize: 12, color: theme.text },
  barTrack:  { flex: 1, height: 10, backgroundColor: theme.border, borderRadius: 3, overflow: 'hidden' },
  barFill:   { height: '100%', borderRadius: 3 },
  barValue:  { width: 36, textAlign: 'right', fontSize: 12, fontWeight: '700', color: theme.text },
  body:      { fontSize: 13, color: theme.text, lineHeight: 20, marginBottom: 8 },
})
