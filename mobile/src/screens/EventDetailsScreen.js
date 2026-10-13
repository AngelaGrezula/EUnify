import React, { useCallback, useMemo, useEffect, useRef, useState } from 'react'
import { View, Text, ScrollView, StyleSheet, Alert, TouchableOpacity, Image, Linking } from 'react-native'
import api from '../api/client'
import { events, attendance, surveys } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { useFocusEffect } from '@react-navigation/native'
import { Header, Button, Card, Pill } from '../components/Ui'
import CertificateCard from '../components/CertificateCard'
import { useTheme } from '../lib/ThemeContext'
import { eventStatusDisplay } from '../lib/participationStatus'

/**
 * Group programme items by their event_day.
 *
 * DATE-ONLY VALUES ARE COMPARED AS STRINGS, never parsed into a Date. The API
 * sends event_day as a plain 'YYYY-MM-DD' (cast 'date:Y-m-d'), and running that
 * through new Date() would reintroduce the UTC shift that made September 11
 * render as September 10. Only the human-readable LABEL parses a date, and it
 * appends T00:00:00 so the parse is local rather than UTC.
 *
 * Returns [{ key, label, items }] ordered by day, undated items first.
 */
export function groupProgramByDay(event) {
  const items = event?.program_items ?? []
  if (items.length === 0) return []

  const dayOf = (p) => (p.event_day || '').slice(0, 10)

  const days = [...new Set(items.map(dayOf))].sort()          // '' sorts first
  const multiDay = days.filter(Boolean).length > 1

  // The event's own start date, for items that carry no day of their own.
  const fallback = (event?.start_datetime || '').slice(0, 10)

  const pretty = (iso) => {
    if (!iso) return ''
    const d = new Date(`${iso}T00:00:00`)          // local, not UTC
    return Number.isNaN(d.getTime())
      ? iso
      : d.toLocaleDateString(undefined, { month: 'long', day: 'numeric' })
  }

  const numbered = days.filter(Boolean)

  return days.map((iso) => {
    const shown = iso || fallback
    const label = multiDay && iso
      ? `DAY ${numbered.indexOf(iso) + 1} — ${pretty(shown).toUpperCase()}`
      : pretty(shown).toUpperCase()

    return {
      key: iso || 'undated',
      label,
      items: items.filter((p) => dayOf(p) === iso),
    }
  })
}

/**
 * One label/value line in an information card.
 *
 * MODULE SCOPE, like every other component in this file. A component declared
 * inside the screen body is a new component type on every render, so React
 * unmounts and remounts the subtree instead of updating it.
 */
function Info({ label, value, styles }) {
  return (
    <View style={styles.infoRow}>
      <Text style={styles.infoLabel}>{label}</Text>
      <Text style={styles.infoValue}>{value || '—'}</Text>
    </View>
  )
}

/**
 * THE SURVEY, AS AN ACTION BESIDE THE REGISTRATION STATE.
 *
 * It used to be a large "EVALUATION" card of its own, which gave a single
 * button the same weight as the whole attendance section. It now sits with the
 * rest of the participation state, where a participant is already looking.
 *
 * THE STATE IS THE SERVER'S. It comes from the existing /my-surveys feed -
 * ANSWER_SURVEY / SURVEY_DONE / MISSED_SURVEY - and the form is the existing
 * Survey screen. Nothing here decides whether a survey may be answered, and in
 * particular an AVAILABLE survey is never rendered as a completed one: only
 * SURVEY_DONE produces the completed state.
 */
function SurveyAction({ event, survey, navigation, styles }) {
  if (!event.enable_surveys) return null

  if (survey?.state === 'SURVEY_DONE') {
    return (
      <View style={styles.doneChip}>
        <Text style={styles.doneText}>{'\u2713'}  Survey done</Text>
      </View>
    )
  }

  if (survey?.state === 'ANSWER_SURVEY') {
    return (
      <Button title="Answer survey" variant="outline"
              onPress={() => navigation.navigate('Survey', { surveyId: survey.survey_id })} />
    )
  }

  return (
    <Text style={styles.note}>
      {survey?.state === 'MISSED_SURVEY'
        ? 'The evaluation for this event has closed.'
        : 'The evaluation opens after the event has finished.'}
    </Text>
  )
}

/**
 * PARTICIPANT EVENT DETAILS.
 *
 * PRESENTATION FOLLOWS THE GUEST EVENT DETAILS SCREEN, which is the agreed
 * mobile design: a left-aligned "Event Details" title, a summary card carrying
 * the event title and its status / mode / category pills, then a stack of cards
 * each opened by a small uppercase maroon caption —
 *
 *   EVENT POSTER · EVENT INFORMATION · PROGRAM FLOW · YOUR PARTICIPATION ·
 *   ATTENDANCE · CERTIFICATE OF PARTICIPATION
 *
 * — in that order. The emoji meta lines (🔊 🕘 📍) that used to sit under the
 * title are gone, because the same facts are stated properly in EVENT
 * INFORMATION rather than twice in two styles.
 *
 * THE CHANGE IS VISUAL ONLY. Every participant capability is still here and
 * still goes through the same endpoints as before: registration and
 * cancellation (events.register / events.cancel), check-in by scanning the
 * organizer's rotating QR (the Scanner screen), per-session check-out
 * (attendance.checkOut), the evaluation survey (the existing Survey screen,
 * with its state read from the existing /my-surveys feed) and the certificate
 * (CertificateCard, whose eligibility is the server's answer).
 *
 * TWO THINGS ARE NOW SHOWN THAT WERE NOT BEFORE, both from existing endpoints:
 * the participant's own attendance status per session, and the evaluation
 * state. The old screen listed only sessions that were open, so a participant
 * who had already checked in saw the section empty and had no way to check out.
 */
export default function EventDetailsScreen({ route, navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { eventId } = route.params

  const attendanceRef = useRef(null)
  const scrollRef = useRef(null)
  const [event, setEvent]       = useState(null)
  const [sessions, setSessions] = useState([])
  const [records, setRecords]   = useState([])
  const [survey, setSurvey]     = useState(null)
  const [busy, setBusy]         = useState(false)

  /**
   * Returning from the scanner lands on ATTENDANCE, not the top of Details.
   *
   * useFocusEffect (not useEffect) because navigating back to a screen that is
   * already mounted refocuses it without remounting - a plain effect keyed on
   * params would not run again. The small delay lets the attendance card
   * finish laying out before we measure it.
   */
  useFocusEffect(
    useCallback(() => {
      if (route.params?.tab !== 'attendance') return
      const t = setTimeout(() => {
        if (!attendanceRef.current || !scrollRef.current) return
        attendanceRef.current.measureLayout?.(
          scrollRef.current,
          (_x, y) => scrollRef.current?.scrollTo({ y: Math.max(y - 12, 0), animated: true }),
          () => {},
        )
      }, 400)
      return () => clearTimeout(t)
    }, [route.params?.tab, route.params?.sessionId, event])
  )

  const load = async () => {
    try {
      const { data } = await events.get(eventId)
      setEvent(data.data)
      // A READ-ONLY PREVIEW LOADS NOTHING PARTICIPANT-ONLY. The sessions,
      // own-attendance and survey feeds serve the participation sections,
      // which are not rendered when can_participate is false - and the
      // server refuses the sessions list to a viewer who may not take part.
      if (data.data?.can_participate === false) {
        setSessions([]); setRecords([]); setSurvey(null)
        return
      }
      try {
        const { data: sn } = await events.sessions(eventId)
        setSessions(sn.data)
      } catch { /* participants may not list sessions on some events */ }
      // The participant's OWN attendance records, so each session can report
      // what was recorded rather than only whether it is open.
      try {
        const { data: mine } = await attendance.mine()
        setRecords(mine.data)
      } catch { /* status simply goes unreported */ }
      // Evaluation state for this event, from the EXISTING /my-surveys feed.
      // No new endpoint, and no eligibility decided here.
      try {
        const { data: sv } = await surveys.mine()
        setSurvey((sv.data ?? []).find((x) => x.event_id === eventId) ?? null)
      } catch { /* the evaluation section is simply not rendered */ }
    } catch (e) { Alert.alert('Error', errorMessage(e)) }
  }
  // useFocusEffect, not useEffect: it runs on mount AND whenever the screen is
  // focused again, so returning from the scanner or the survey shows the new
  // state without the participant having to pull to refresh. A plain effect
  // would not re-run, because navigating back refocuses this screen rather than
  // remounting it.
  useFocusEffect(useCallback(() => { load() }, [eventId]))

  const register = async () => {
    setBusy(true)
    try { await events.register(eventId); await load(); Alert.alert('Registered', 'You are registered for this event.') }
    catch (e) { Alert.alert('Could not register', errorMessage(e)) }
    finally { setBusy(false) }
  }

  // B4 - confirm before cancelling. Cancel = no request; Confirm = exactly one.
  const confirmCancel = () => {
    Alert.alert(
      'Cancel registration?',
      'You will lose your slot for this event. You can register again later if places remain.',
      [
        { text: 'Keep my registration', style: 'cancel' },
        { text: 'Cancel registration', style: 'destructive', onPress: cancel },
      ]
    )
  }

  const cancel = async () => {
    setBusy(true)
    try { await events.cancel(eventId); Alert.alert('Cancelled', 'Your registration was cancelled.'); await load() }
    catch (e) { Alert.alert('Error', errorMessage(e)) }
    finally { setBusy(false) }
  }

  const checkOut = (sn) => Alert.alert(
    `Check out of ${sn.session_name}?`,
    'This records that you have left this session. You may not be able to check in again.',
    [
      { text: 'Stay checked in', style: 'cancel' },
      { text: 'Check out', style: 'destructive', onPress: async () => {
          try { await attendance.checkOut(sn.session_id); Alert.alert('Checked out'); load() }
          catch (e) { Alert.alert('Error', errorMessage(e)) }
        } },
    ]
  )

  if (!event) return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header onProfile={() => navigation.navigate('Profile')} />
      <View style={s.center}><Text style={s.note}>Loading…</Text></View>
    </View>
  )

  const posters = (event.attachments ?? []).filter((a) => a.purpose === 'poster')

  /**
   * THE HEADER READS THE SAME LIFECYCLE THE EVENT CARD READS.
   *
   * `live` was `event_status === 'Ongoing'` and drove both the status pill and
   * the "Live Event in Progress" banner. The Home card that leads here resolves
   * its badges through `isEventPast`, which also consults the END TIME, so an
   * event that finished while still stored as Ongoing showed ATTENDED on the
   * card and, one tap later, a green ONGOING pill under a live banner - the
   * same event described two ways from one payload. `eventStatusDisplay` is
   * that same predicate, worded for a header; no second rule is introduced.
   */
  const status  = eventStatusDisplay(event)
  const live    = status.live
  const online  = event.event_mode === 'Online'
  const fmt = (v) => v ? new Date(v).toLocaleString(undefined,
    { month: 'long', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : null

  /**
   * The participant's record for a session.
   *
   * Matched on session_id, which /my-attendance now reports. Two sessions of
   * different events can share a name, so matching on the name alone was never
   * safe; the id cannot be ambiguous.
   */
  const recordFor = (sn) => records.find((r) => r.session_id === sn.session_id)

  /**
   * READ-ONLY PREVIEW. The server decides eligibility (`can_participate`,
   * EventPolicy::participate). An Internal event aimed at another department
   * or account type - or a targeted Public event - can be discovered on the
   * calendar and opened, but is not this person's to take part in: the
   * participation, attendance and certificate sections are not offered, so
   * nothing here leads to a request the API would refuse.
   */
  const notForMe = event.can_participate === false

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header onProfile={() => navigation.navigate('Profile')} />

      <ScrollView ref={scrollRef} contentContainerStyle={{ padding: 16, paddingBottom: 40 }}>
        <TouchableOpacity onPress={() => navigation.goBack()}
                          hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}>
          <Text style={s.back}>‹ Back</Text>
        </TouchableOpacity>

        <Text style={s.title}>Event Details</Text>

        {live && (
          <View style={s.liveBanner}>
            <Text style={s.liveText}>● Live Event in Progress</Text>
          </View>
        )}

        {/* SUMMARY. Title, then the event's status / mode / category as pills,
            then the description - the guest card exactly. */}
        <Card>
          <Text style={s.eventTitle}>{event.title}</Text>
          <View style={s.pillRow}>
            <Pill text={status.label}
                  bg={status.live ? theme.green : '#EFEAE6'}
                  color={status.live ? '#fff' : theme.muted} />
            {!!event.event_mode && (
              <Pill text={event.event_mode.toUpperCase()} bg="#EFEAE6" color={theme.muted} />
            )}
            {!!event.category && (
              <Pill text={String(event.category).toUpperCase()}
                    bg={theme.goldLight} color={theme.maroonDark} />
            )}
          </View>
          <Text style={s.desc}>{event.description || 'No description provided.'}</Text>
        </Card>

        {notForMe && (
          <View style={s.notForMe}>
            <Text style={s.notForMeTitle}>This event is not intended for you</Text>
            <Text style={s.notForMeText}>
              It is shown for awareness, but it is meant for a different group.
              You can read its details; you cannot register, check in or answer its survey.
            </Text>
          </View>
        )}

        {/* B5 - participants may see the POSTER only. Budget and other internal
            documents are never listed. The file itself is fetched through the
            existing policy-checked download route, not a public URL. */}
        {posters.length > 0 && <PosterCarousel posters={posters} styles={s} />}

        <Card>
          <Text style={s.section}>EVENT INFORMATION</Text>
          <Info styles={s} label="Category" value={event.category} />
          {/* EventResource returns venue as an OBJECT ({venue_id, venue_name});
              rendering it directly crashed React Native. Read the name. */}
          <Info styles={s} label="Venue"
                value={event.venue?.venue_name || event.venue_text
                       || (event.event_mode === 'Online' ? 'Online' : null)} />
          <Info styles={s} label="Starts" value={fmt(event.start_datetime)} />
          <Info styles={s} label="Ends"   value={fmt(event.end_datetime)} />
          {!!event.speakers && <Info styles={s} label="Speaker" value={event.speakers} />}
          {!!event.organizer && <Info styles={s} label="Organized by" value={event.organizer} />}
          {(event.target_classifications || []).length > 0 && (
            <Info styles={s} label="For" value={(event.target_classifications).join(', ')} />
          )}
          {(event.departments || []).length > 0 && (
            <Info styles={s} label="Departments" value={(event.departments).join(', ')} />
          )}
          {!!event.meeting_link && (
            <View style={s.infoRow}>
              <Text style={s.infoLabel}>Meeting link</Text>
              {/* The link IS the event, so it appears once registered. */}
              {event.is_registered ? (
                <TouchableOpacity onPress={() => Linking.openURL(event.meeting_link)}>
                  <Text style={[s.infoValue, { color: theme.maroon }]}>{event.meeting_link}</Text>
                </TouchableOpacity>
              ) : (
                <Text style={s.infoValue}>Available once registered.</Text>
              )}
            </View>
          )}
        </Card>

        {/* PROGRAM FLOW, GROUPED BY DAY.
            Reuses event_day straight from the API - the grouping is presentation
            only, so no scheduling rule is duplicated here. Items with no day
            (every single-day event, and anything created before day support)
            fall under the event's own date, which is where they belong. */}
        {event.program_items?.length > 0 && (
          <Card>
            <Text style={s.section}>PROGRAM FLOW</Text>
            {groupProgramByDay(event).map(({ key, label, items }) => (
              <View key={key}>
                {/* A single-day event still gets its date, but no "Day N". */}
                <Text style={s.flowDay}>{label}</Text>
                {items.map((p) => (
                  <View key={p.program_item_id} style={s.progRow}>
                    <Text style={s.progTime}>
                      {p.start_time}{p.end_time ? ` – ${p.end_time}` : ''}
                    </Text>
                    <View style={{ flex: 1 }}>
                      <Text style={s.progTitle}>{p.activity_name}</Text>
                      {!!p.speaker_name && <Text style={s.note}>{p.speaker_name}</Text>}
                    </View>
                  </View>
                ))}
              </View>
            ))}
          </Card>
        )}

        {/* YOUR PARTICIPATION — registration, exactly as before. The section
            renders only where the organizer takes registration, so an event
            that does not ask for it shows no Register control. */}
        {!notForMe && event.enable_registration && (
          <Card>
            <Text style={s.section}>YOUR PARTICIPATION</Text>

            {/* NO TOTAL REGISTRATION COUNT. "2 registered" is the organizer's
                figure, not this participant's business, and it sat above their
                own state as though it were part of it. This section is about
                THIS person: their registration, and their survey. */}

            {/* B3 - the control follows the viewer's actual registration state
                (is_registered), so Register no longer stays available as if
                nothing happened. */}
            {event.is_registered ? (
              <>
                <View style={s.registeredChip}>
                  <Text style={s.registeredText}>{'✓'}  You are registered</Text>
                </View>
                {/* CANCELLATION IS THE SERVER'S RULE, NOT A GUESS.
                    The button was always shown once registered, so a
                    participant could press it on an event that had already
                    started and be refused. `can_cancel_registration` is
                    EventService's own answer - the same predicate the cancel
                    endpoint enforces - so the action is offered only while it
                    would actually succeed. Nothing is recomputed here. */}
                {event.can_cancel_registration && (
                  <Button title="Cancel Registration" variant="outline"
                          onPress={confirmCancel} disabled={busy} />
                )}
              </>
            ) : (
              <Button title={busy ? 'Registering…' : 'Register'}
                      onPress={register} disabled={busy} />
            )}

            <SurveyAction event={event} survey={survey} navigation={navigation} styles={s} />
          </Card>
        )}

        {/* An event that takes no registration still has an evaluation to
            offer, so the survey gets a participation card of its own rather
            than disappearing along with the registration block. */}
        {!notForMe && !event.enable_registration && event.enable_surveys && (
          <Card>
            <Text style={s.section}>YOUR PARTICIPATION</Text>
            <Text style={s.muted}>No registration is required for this event.</Text>
            <SurveyAction event={event} survey={survey} navigation={navigation} styles={s} />
          </Card>
        )}

        {/*
          ATTENDANCE.
          Check In opens the SCANNER. It does not mark attendance itself -
          attendance is created only by a successful scan of the organizer's
          rotating code (plus the optional location check).

          EVERY SESSION IS LISTED, not only the open ones. The old screen showed
          open sessions alone, so a participant who had already checked in saw
          nothing here - no record of their attendance and no way to check out
          of a session that required it.
        */}
        {!notForMe && event.enable_attendance && sessions.length > 0 && (
          <View ref={attendanceRef} collapsable={false}>
          <Card>
            <Text style={s.section}>ATTENDANCE</Text>
            <Text style={s.muted}>
              {online
                ? 'When the organizer opens a session, check in by scanning the code shown in the meeting. Attendance may also come from the meeting report.'
                : 'Check in by scanning the code the organizer is displaying.'}
            </Text>

            {sessions.map((sn) => {
              const rec  = recordFor(sn)
              // EFFECTIVE, NOT STORED. session_status is the organizer's last
              // instruction; effective_status is that instruction with the
              // session's configured end time applied, which is what the
              // check-in endpoint itself enforces. A session someone opened
              // manually stops being open at its end time.
              const shown = sn.effective_status ?? sn.session_status
              // ONLINE SESSIONS ARE CHECKED IN THE SAME WAY. They used to be
              // forced read-only (always "not recorded"), so a session the organizer
              // had opened - and whose QR they were showing - could not be used.
              // The server's effective status decides, for every mode; the
              // check-in endpoint enforces the same rule.
              const open = shown === 'Open'
              return (
                <View key={sn.session_id} style={s.sessionBox}>
                  <View style={s.sessionHead}>
                    <Text style={s.sessionName}>{sn.session_name}</Text>
                    <Pill
                      text={rec ? rec.attendance_status
                          : (open ? 'OPEN' : (shown ?? '').toUpperCase())}
                      bg={rec?.attendance_status === 'Present' ? theme.green
                        : rec?.attendance_status === 'Late'    ? theme.goldLight
                        : open ? theme.green : '#EFEAE6'}
                      color={rec?.attendance_status === 'Late' ? theme.maroonDark
                        : (rec || open) ? '#fff' : theme.muted} />
                  </View>

                  <Text style={s.note}>
                    {new Date(sn.session_start).toLocaleTimeString()} – {new Date(sn.session_end).toLocaleTimeString()}
                    {sn.require_geofence ? '  ·  venue check' : '  ·  QR only'}
                  </Text>

                  {open && !rec && (
                    <Button title="Check In"
                      onPress={() => navigation.navigate('Scanner', {
                        sessionId: sn.session_id,
                        requireGeofence: !!sn.require_geofence,
                        sessionName: sn.session_name,
                        // 12 - carried through so leaving the scanner returns to
                        // this event's Attendance view, not Details or the tab root.
                        eventId,
                      })} />
                  )}

                  {/* 3D - each session gets its OWN checkout, named, so there is
                      no doubt which session is being closed out. Once the
                      check-out is recorded the action becomes the fact. */}
                  {rec && sn.require_checkout && (
                    rec.check_out_time
                      ? <Text style={s.note}>You have checked out of this session.</Text>
                      : <Button title="Check out" variant="outline" onPress={() => checkOut(sn)} />
                  )}
                </View>
              )
            })}
          </Card>
          </View>
        )}

        {/* Certificate access. Renders nothing unless the organizer enabled
            certificates for this event; eligibility comes from the server. */}
        {!notForMe && event?.event_id && <CertificateCard eventId={event.event_id} />}
      </ScrollView>
    </View>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
// They deliberately mirror the guest Event Details styles, which is the agreed
// mobile design for this screen.
const makeStyles = (theme) => StyleSheet.create({
  center:    { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 30 },
  back:      { color: theme.maroon, fontSize: 15, fontWeight: '700', marginBottom: 6 },
  title:     { fontSize: 22, fontWeight: '800', color: theme.maroon, marginBottom: 12 },
  liveBanner:{ backgroundColor: '#EAF6EC', borderColor: '#BBE0C4', borderWidth: 1,
               borderRadius: 10, padding: 10, marginBottom: 12 },
  liveText:  { color: theme.green, fontWeight: '700', fontSize: 13 },
  eventTitle:{ fontSize: 18, fontWeight: '800', color: theme.text, marginBottom: 8 },
  pillRow:   { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 10 },
  desc:      { fontSize: 13, color: theme.muted, lineHeight: 19 },
  section:   { fontSize: 12, fontWeight: '800', color: theme.maroon, letterSpacing: 1, marginBottom: 10 },
  muted:     { fontSize: 13, color: theme.muted, marginBottom: 8 },
  note:      { fontSize: 11, color: theme.muted, marginTop: 8, lineHeight: 17 },
  infoRow:   { flexDirection: 'row', paddingVertical: 7, borderBottomWidth: 1,
               borderBottomColor: theme.border },
  infoLabel: { width: 110, fontSize: 12, color: theme.muted },
  infoValue: { flex: 1, fontSize: 13, color: theme.text },
  flowDay:   { fontSize: 11, fontWeight: '800', color: theme.maroonDark,
               marginTop: 10, marginBottom: 4, letterSpacing: 0.5 },
  progRow:   { flexDirection: 'row', gap: 10, paddingVertical: 7,
               borderBottomWidth: 1, borderBottomColor: theme.border },
  progTime:  { width: 110, fontSize: 11, color: theme.muted },
  progTitle: { fontSize: 13, color: theme.text, fontWeight: '600' },
  sessionBox:{ borderWidth: 1, borderColor: theme.border, borderRadius: 12, padding: 12, marginBottom: 10 },
  sessionHead:{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8 },
  sessionName:{ fontSize: 14, fontWeight: '700', color: theme.text, flexShrink: 1 },
  posterNav:     { flexDirection: 'row', justifyContent: 'center', gap: 8, marginTop: 4 },
  // 9 - compact chips: smaller footprint, still a 34px comfortable target.
  posterNavBtn:  { paddingVertical: 6, paddingHorizontal: 12, borderRadius: 999,
                   borderWidth: 1, borderColor: theme.border, minHeight: 34,
                   justifyContent: 'center' },
  posterNavOff:  { borderColor: theme.border },
  posterNavText: { color: theme.maroon, fontWeight: '600', fontSize: 12 },
  posterNavTextOff: { color: theme.muted },
  poster:    { width: '100%', height: 320, borderRadius: 10, backgroundColor: '#EFEAE6', marginBottom: 8 },
  registeredChip: { backgroundColor: '#EAF6EC', borderColor: '#BBE0C4', borderWidth: 1,
                    borderRadius: 10, paddingVertical: 10, alignItems: 'center', marginVertical: 6 },
  registeredText: { color: theme.green, fontWeight: '700', fontSize: 13 },
  // The survey's completed state. Same family as registeredChip, one step
  // lighter, so it reads as a secondary fact rather than a second headline.
  doneChip:  { backgroundColor: '#EAF6EC', borderColor: '#BBE0C4', borderWidth: 1,
               borderRadius: 10, paddingVertical: 8, alignItems: 'center', marginTop: 8 },
  doneText:  { color: theme.green, fontWeight: '700', fontSize: 12 },
  // Read-only preview notice - same neutral grey family as the web banner.
  notForMe:      { backgroundColor: '#EFEAE6', borderColor: theme.border, borderWidth: 1,
                   borderRadius: 10, padding: 12, marginBottom: 12 },
  notForMeTitle: { color: theme.text, fontWeight: '800', fontSize: 13, marginBottom: 4 },
  notForMeText:  { color: theme.muted, fontSize: 12, lineHeight: 17 },
})


/**
 * 3E - the actual poster image.
 *
 * Fetched through the authenticated, policy-checked attachment download route
 * and turned into a data URI. Private documents stay private: there is no
 * public URL, and only the poster is ever shown to a participant.
 *
 * K - several posters, paged with Previous / Next and a clear "1 / 3".
 * Aspect ratio is preserved (resizeMode="contain") so nothing important is cropped.
 *
 * `s` belongs to EventDetailsScreen's scope. These helpers live outside it, so
 * the styles are passed in as a prop - referencing `s` here crashed with
 * "Property 's' doesn't exist".
 */
function PosterCarousel({ posters, styles }) {
  const [i, setI] = useState(0)
  const current = posters[Math.min(i, posters.length - 1)]

  return (
    <Card>
      <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
        <Text style={styles.section}>EVENT POSTER</Text>
        {posters.length > 1 && (
          <Text style={styles.muted}>{i + 1} / {posters.length}</Text>
        )}
      </View>

      <PosterImage attachmentId={current.attachment_id} styles={styles} />

      {/* 19 - compact pagination: the full-width Buttons were oversized for
          what is a small navigation step. Still a comfortable tap target. */}
      {posters.length > 1 && (
        <View style={styles.posterNav}>
          <TouchableOpacity disabled={i === 0} onPress={() => setI((n) => n - 1)}
                            style={[styles.posterNavBtn, i === 0 && styles.posterNavOff]}>
            <Text style={[styles.posterNavText, i === 0 && styles.posterNavTextOff]}>‹ Prev</Text>
          </TouchableOpacity>
          <TouchableOpacity disabled={i >= posters.length - 1} onPress={() => setI((n) => n + 1)}
                            style={[styles.posterNavBtn, i >= posters.length - 1 && styles.posterNavOff]}>
            <Text style={[styles.posterNavText, i >= posters.length - 1 && styles.posterNavTextOff]}>Next ›</Text>
          </TouchableOpacity>
        </View>
      )}
    </Card>
  )
}

function PosterImage({ attachmentId, styles }) {
  const [uri, setUri] = useState(null)

  useEffect(() => {
    let cancelled = false
    api.get(`/attachments/${attachmentId}/download`, { responseType: 'blob' })
      .then(({ data }) => {
        const reader = new FileReader()
        reader.onloadend = () => { if (!cancelled) setUri(reader.result) }
        reader.readAsDataURL(data)
      })
      .catch(() => {})
    return () => { cancelled = true }
  }, [attachmentId])

  if (!uri) return null
  // contain, not cover: the whole poster stays visible and undistorted.
  return <Image source={{ uri }} style={styles.poster} resizeMode="contain" />
}
