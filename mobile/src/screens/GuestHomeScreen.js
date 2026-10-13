import React, { useMemo, useState } from 'react'
import { View, Text, ScrollView, TextInput, StyleSheet, TouchableOpacity,
         RefreshControl, Alert } from 'react-native'
import { useFocusEffect } from '@react-navigation/native'
import { guest } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { Header, Pill } from '../components/Ui'
import ParticipationBadges from '../components/ParticipationBadges'
import { guestState, BADGE } from '../lib/participationStatus'
import EventListCard from '../components/EventListCard'
import { useGuest } from '../lib/GuestContext'
import { useTheme } from '../lib/ThemeContext'

/**
 * GUEST HOME — the participant Home screen with guest data.
 *
 * Same greeting block, same three underlined tabs, same search field and the
 * same EventListCard the participant list renders, because a guest is using
 * EUnify rather than a cut-down version of it.
 *
 * WHAT THIS LIST CONTAINS is the one real difference. /guest/events returns
 * only events the guest may actually JOIN, so a Public event whose organizer
 * switched external participation off is absent here — it stays discoverable on
 * the Calendar tab, where it can still be opened and read. That filtering is
 * the server's; this screen renders the answer rather than re-deriving it.
 */
const TABS = [
  { key: 'upcoming', label: 'UPCOMING EVENTS' },
  { key: 'ongoing',  label: 'ON-GOING EVENTS' },
  { key: 'past',     label: 'PAST EVENTS' },
]

const GREETING = {
  upcoming: 'Here are the university events you can join as a guest participant.',
  ongoing:  'Here are the events you are taking part in right now.',
  past:     'Here is your participation history, with your evaluations and certificates.',
}

export default function GuestHomeScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { token, profile, endSession, isSessionRejection } = useGuest()
  const [tab, setTab]        = useState('upcoming')
  const [data, setData]      = useState({ ongoing: [], upcoming: [], past: [] })
  const [search, setSearch]  = useState('')
  const [refreshing, setRef] = useState(false)
  const [busyId, setBusyId]  = useState(null)

  const load = async () => {
    if (!token) return
    setRef(true)
    try {
      const { data: res } = await guest.events(token)
      setData(res.data)
    } catch (e) {
      // A REJECTED TOKEN ENDS THE SESSION; anything else is transient and
      // leaves the last list on screen. Without this the guest kept browsing an
      // area they were no longer signed in to, which is how the header came to
      // read "Guest" over an empty account.
      if (isSessionRejection?.(e)) await endSession?.()
    }
    finally { setRef(false) }
  }

  useFocusEffect(React.useCallback(() => { load() }, [token]))

  const register = async (eventId) => {
    setBusyId(eventId)
    try {
      await guest.registerForEvent(token, eventId)
      await load()
    } catch (e) { Alert.alert('Registration', errorMessage(e)) }
    finally { setBusyId(null) }
  }

  const list = (data?.[tab] ?? []).filter((e) =>
    e.title.toLowerCase().includes(search.toLowerCase()))

  /**
   * The badge row.
   *
   * THE SAME RESOLVER THE INTERNAL PARTICIPANT CARD USES. This block used to
   * make its own decisions - and made a different one: it showed REGISTERED on
   * an event that had already finished, where the participant card showed
   * attendance. Both now read one set of rules, so the same underlying state
   * reaches the same badges for either audience and the two cannot drift apart
   * again. Only the ACTIONS differ, which is the one difference that should.
   */
  const badgesFor = (e) => (
    <>
      {tab === 'ongoing' && <Pill text="ON GOING" bg={theme.green} color="#fff" />}

      <ParticipationBadges
        state={guestState(e)}
        busyKey={busyId === e.event_id ? BADGE.REGISTER : null}
        onPress={{
          [BADGE.REGISTER]: () => register(e.event_id),
          [BADGE.ANSWER_SURVEY]: () => navigation.navigate('GuestSurvey',
                                         { surveyId: e.survey?.survey_id, guest: true }),
          [BADGE.CERTIFICATE]: () => navigation.navigate('GuestEventDetails',
                                       { eventId: e.event_id }),
        }} />
    </>
  )

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header guestName={profile?.full_name}
              onProfile={() => navigation.navigate('GuestAccount')} />

      <ScrollView refreshControl={<RefreshControl refreshing={refreshing} onRefresh={load} />}>
        <View style={s.greeting}>
          <Text style={s.hello}>Hello, {profile?.full_name ?? 'Guest'}!</Text>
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
          <TextInput style={s.search} placeholder="Search" placeholderTextColor="#B9B2AC"
                     value={search} onChangeText={setSearch} />
        </View>

        <View style={{ paddingHorizontal: 16 }}>
          {list.length === 0 && (
            <>
              <Text style={s.empty}>No events in this view.</Text>
              <Text style={s.emptyNote}>
                Public events you can view but not join appear on the Calendar tab.
              </Text>
            </>
          )}

          {list.map((e) => (
            <EventListCard
              key={e.event_id}
              event={e}
              onPress={() => navigation.navigate('GuestEventDetails', { eventId: e.event_id })}
              badges={badgesFor(e)} />
          ))}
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
  empty:     { textAlign: 'center', color: theme.muted, marginTop: 40 },
  emptyNote: { textAlign: 'center', color: theme.muted, fontSize: 11, marginTop: 8,
               paddingHorizontal: 20, lineHeight: 16 },
})
