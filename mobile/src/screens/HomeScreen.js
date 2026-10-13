import React, { useEffect, useMemo, useState } from 'react'
import { View, Text, ScrollView, TextInput, StyleSheet, TouchableOpacity, RefreshControl } from 'react-native'
import { useFocusEffect } from '@react-navigation/native'
import { events, surveys } from '../api/endpoints'
import { useAuth } from '../lib/AuthContext'
import { Header, Pill, Button } from '../components/Ui'
import ParticipationBadges from '../components/ParticipationBadges'
import { participantState, BADGE } from '../lib/participationStatus'
import EventListCard from '../components/EventListCard'
import { useTheme } from '../lib/ThemeContext'

const TABS = [
  { key: 'upcoming', label: 'UPCOMING EVENTS' },
  { key: 'ongoing',  label: 'ON-GOING EVENTS' },
  { key: 'past',     label: 'PAST EVENTS' },
]

const GREETING = {
  upcoming: 'Here are your upcoming events.',
  ongoing:  'Here are your ongoing events.',
  past:     'Here are your past events.',
}

export default function HomeScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { user } = useAuth()
  const [tab, setTab]         = useState('upcoming')
  const [list, setList]       = useState([])
  const [mySurveys, setMy]    = useState([])
  const [search, setSearch]   = useState('')
  const [refreshing, setRef]  = useState(false)

  /**
   * SERVER-SIDE SEARCH AND PAGING.
   *
   * The list used to show the server's FIRST page only (20 events) and the
   * search box filtered just those by title, so anything beyond them could
   * not be found. The search (title, speaker or date) and the paging now run
   * on the server, inside the same participant listing rules; "Show more"
   * appends the next page. A new tab or search starts again at page 1.
   */
  const [meta, setMeta] = useState(null)
  const [query, setQuery] = useState('')
  const [loadingMore, setLoadingMore] = useState(false)
  const [loadError, setLoadError] = useState(false)
  useEffect(() => { const t = setTimeout(() => setQuery(search.trim()), 400); return () => clearTimeout(t) }, [search])

  const params = (page) => ({ tab, page, per_page: 15, ...(query ? { search: query } : {}) })

  const load = async () => {
    setRef(true); setLoadError(false)
    try {
      const [{ data: ev }, { data: sv }] = await Promise.all([
        events.list(params(1)), surveys.mine(),
      ])
      setList(ev.data); setMeta(ev.meta ?? null); setMy(sv.data)
    } catch { setLoadError(true) } finally { setRef(false) }
  }

  const loadMore = async () => {
    if (!meta || meta.current_page >= meta.last_page) return
    setLoadingMore(true)
    try {
      const { data: ev } = await events.list(params(meta.current_page + 1))
      setList((prev) => [...prev, ...ev.data]); setMeta(ev.meta ?? null)
    } catch { setLoadError(true) } finally { setLoadingMore(false) }
  }

  useFocusEffect(React.useCallback(() => { load() }, [tab, query]))

  const surveyStateFor = (eventId) => mySurveys.find((s) => s.event_id === eventId)

  const filtered = list

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header onProfile={() => navigation.navigate('Profile')} />

      <ScrollView refreshControl={<RefreshControl refreshing={refreshing} onRefresh={load} />}>
        <View style={s.greeting}>
          <Text style={s.hello}>Hello, {user?.first_name} {user?.last_name}!</Text>
          <Text style={s.sub}>{GREETING[tab]}</Text>
        </View>

        <View style={s.tabs}>
          {TABS.map((t) => (
            <TouchableOpacity key={t.key} onPress={() => setTab(t.key)} style={s.tabBtn}>
              <Text style={[s.tabText, tab === t.key && s.tabActive]}>{t.label}</Text>
              {tab === t.key && <View style={s.tabUnderline} />}
            </TouchableOpacity>
          ))}
        </View>

        <View style={s.searchWrap}>
          <TextInput style={s.search} placeholder="Search by title, speaker or date" placeholderTextColor="#B9B2AC"
                     value={search} onChangeText={setSearch} />
        </View>

        <View style={{ paddingHorizontal: 16 }}>
          {loadError && (
            <Text style={s.empty}>Events could not be loaded. Pull down to try again.</Text>
          )}
          {!loadError && !refreshing && filtered.length === 0 && (
            <Text style={s.empty}>{query ? `No events match "${query}".` : 'No events in this view.'}</Text>
          )}

          {filtered.map((e) => {
            const sv = surveyStateFor(e.event_id)
            return (
              <EventListCard
                key={e.event_id}
                event={e}
                onPress={() => navigation.navigate('EventDetails', { eventId: e.event_id })}
                badges={<>
                  {tab === 'ongoing' && <Pill text="ON GOING" bg={theme.green} color="#fff" />}

                  {/* EVERY OTHER BADGE IS RESOLVED FROM CONDITIONS, in one
                      place shared with the guest card. This block used to
                      decide for itself, and decided from the TAB: the past tab
                      labelled every event "ATTENDED", so someone who registered
                      and never turned up was told they had been there. The
                      resolver reads registration, the registration window,
                      attendance, survey state and certificate eligibility
                      independently, and none is inferred from another. */}
                  <ParticipationBadges
                    state={participantState(e, sv)}
                    onPress={{
                      [BADGE.ANSWER_SURVEY]: () =>
                        navigation.navigate('Survey', { surveyId: sv?.survey_id }),
                      [BADGE.CERTIFICATE]: () =>
                        navigation.navigate('EventDetails', { eventId: e.event_id }),
                    }} />
                </>}
              />
            )
          })}
          {meta && filtered.length > 0 && (
            <Text style={s.count}>Showing {filtered.length} of {meta.total}</Text>
          )}
          {meta && meta.current_page < meta.last_page && (
            <Button title={loadingMore ? 'Loading…' : 'Show more'} variant="outline"
                    disabled={loadingMore} onPress={loadMore} />
          )}
        </View>
      </ScrollView>
    </View>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  greeting:  { paddingHorizontal: 18, paddingTop: 18, paddingBottom: 10, backgroundColor: theme.surface },
  hello:     { fontSize: 24, fontWeight: '800', color: theme.maroon },
  sub:       { fontSize: 13, color: theme.text, marginTop: 4, lineHeight: 19 },
  tabs:      { flexDirection: 'row', backgroundColor: theme.surface, paddingHorizontal: 12 },
  tabBtn:    { paddingHorizontal: 8, paddingVertical: 10 },
  tabText:   { fontSize: 11, fontWeight: '700', color: theme.maroon, opacity: 0.55 },
  tabActive: { opacity: 1 },
  tabUnderline: { height: 3, backgroundColor: theme.maroon, marginTop: 6, borderRadius: 2 },
  searchWrap:{ padding: 16 },
  search:    { backgroundColor: theme.surface, borderRadius: 22, paddingHorizontal: 18, paddingVertical: 10,
               borderWidth: 1, borderColor: theme.border },
  eventTitle:{ fontSize: 15, fontWeight: '700', color: theme.text, marginBottom: 4 },
  empty:     { textAlign: 'center', color: theme.muted, marginTop: 40 },
  count:     { textAlign: 'center', color: theme.muted, fontSize: 11, marginVertical: 10 },
})
