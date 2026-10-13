import React, { useMemo, useState, useEffect } from 'react'
import { View, Text, ScrollView, StyleSheet, Alert, TouchableOpacity, Image, Linking } from 'react-native'
// SDK 54: the classic API moved to expo-file-system/legacy. Imported from the
// main entry, writeAsStringAsync throws and cacheDirectory/EncodingType are
// undefined, so the certificate could never be written.
import * as FileSystem from 'expo-file-system/legacy'
import * as Sharing from 'expo-sharing'
import { useFocusEffect } from '@react-navigation/native'
import { guest } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { Header, Button, Card, Pill } from '../components/Ui'
import { useGuest } from '../lib/GuestContext'
import { useTheme } from '../lib/ThemeContext'
import { eventStatusDisplay } from '../lib/participationStatus'

/** Requirement keys as the server names them, in the words a guest reads. */
const REQUIREMENT_LABELS = {
  registration: 'Registration',
  attendance:   'Attendance',
  survey:       'Survey',
}

/**
 * The survey as an action beside the participation state - the same treatment,
 * and the same wording, the participant screen uses. Module scope, so it keeps
 * a stable component identity across renders.
 */
function GuestSurveyAction({ event, navigation, styles }) {
  if (!event.survey) return null

  if (event.survey.already_submitted) {
    return (
      <View style={styles.doneChip}>
        <Text style={styles.doneText}>{'\u2713'}  Survey done</Text>
      </View>
    )
  }

  if (event.survey.eligible && event.survey.accepting) {
    return (
      <Button title="Answer survey" variant="outline"
              onPress={() => navigation.navigate('GuestSurvey',
                               { surveyId: event.survey.survey_id, guest: true })} />
    )
  }

  return (
    <Text style={styles.note}>
      {event.survey.accepting
        ? 'The evaluation is for people whose participation was recorded.'
        : 'The evaluation for this event has closed.'}
    </Text>
  )
}

/**
 * ONE ATTENDANCE SESSION, AS THIS GUEST STANDS IN IT.
 *
 * Module scope, and shared by both attendance modes, so an on-ground session
 * and an online one are reported in exactly the same words. `controls` is the
 * switch for the scan and check-out controls; every mode now has them (an
 * Online session the organizer opens is checked into by QR like any other).
 *
 * NOTHING HERE DECIDES A STATUS. `my_attendance` is this guest's own record,
 * from the existing guest sessions route, and it is stated rather than derived.
 */
function GuestSessionRow({ sn, controls, eventId, busyId, onCheckOut,
                           navigation, styles, theme }) {
  const rec  = sn.my_attendance
  // The server's effective status: session_status with the configured end
  // time applied. Same field, same meaning as on the participant screen.
  const shown = sn.effective_status ?? sn.session_status
  const open  = shown === 'Open'

  return (
    <View style={styles.sessionBox}>
      <View style={styles.sessionHead}>
        <Text style={styles.sessionName}>{sn.session_name}</Text>
        <Pill
          /* WITH NO CONTROLS, "OPEN" WOULD BE AN INVITATION THAT DOES NOT
             EXIST. An online session a guest cannot check into is reported as
             awaiting the organizer's report, not as open for check-in. */
          text={rec ? rec.status
              : controls ? (open ? 'OPEN' : (shown ?? '').toUpperCase())
              : 'NOT RECORDED'}
          bg={rec?.status === 'Present' ? theme.green
            : rec?.status === 'Late'    ? theme.goldLight
            : controls && open ? theme.green : '#EFEAE6'}
          color={rec?.status === 'Late' ? theme.maroonDark
            : (rec || (controls && open)) ? '#fff' : theme.muted} />
      </View>

      <Text style={styles.note}>
        {new Date(sn.session_start).toLocaleTimeString()} – {new Date(sn.session_end).toLocaleTimeString()}
        {controls ? (sn.require_geofence ? '  ·  venue check' : '  ·  QR only') : ''}
      </Text>

      {/* CHECK IN — the SAME participant-side scanner the internal
          participant uses, now registered in the guest stack too.
          `guest: true` selects which endpoint the scan is posted to and
          which screen to return to; it is not an identity. The guest's
          identity comes from their own session, server-side, and the
          request carries no participant identifier for a client to
          tamper with. */}
      {controls && open && !rec && (
        <Button title="Check In"
          onPress={() => navigation.navigate('Scanner', {
            sessionId: sn.session_id,
            requireGeofence: !!sn.require_geofence,
            sessionName: sn.session_name,
            eventId, guest: true,
          })} />
      )}

      {/* ONE-TIME CHECK-OUT: once it is recorded the action becomes the
          fact, and the server refuses a second attempt regardless. */}
      {controls && rec && sn.require_checkout && (
        rec.check_out_time
          ? <Text style={styles.note}>You have checked out of this session.</Text>
          : <Button title={busyId === sn.session_id ? 'Checking out…' : 'Check out'}
                    variant="outline" disabled={busyId === sn.session_id}
                    onPress={() => onCheckOut(sn)} />
      )}
    </View>
  )
}

/**
 * THE GUEST'S ATTENDANCE — ITS OWN SECTION.
 *
 * It used to be one line inside YOUR PARTICIPATION ("Attendance recorded:
 * Present (QR)"), which put a record where a registration state belongs and
 * left the guest screen without the ATTENDANCE section the internal
 * participant has. The order is now the same for both audiences:
 * participation, then attendance, then certificate.
 *
 * SAME ARCHITECTURE, NOT A SECOND ONE. The rows come from the existing guest
 * sessions route and each carries `my_attendance` for this guest alone;
 * check-out goes through the existing guest check-out route, which is a thin
 * entrance to AttendanceService. Nothing here decides a status.
 *
 * EVERY SESSION IS LISTED, FOR BOTH MODES. The online branch used to report
 * `event.attendance` instead, which is the guest's LATEST record and only that
 * one. An event with two sessions - present at the first, absent at the second
 * - therefore contradicted its own card: the card asks the server whether ANY
 * qualifying record exists (`my_attended`) and said ATTENDED, while this
 * section showed the last row it found and said Absent. The two now read the
 * same data, and the per-session detail the guest actually needs is visible
 * instead of one row standing in for all of them.
 *
 * ONLINE EVENTS NOW HAVE QR CONTROLS TOO. An organizer can open a session and
 * show its code during the meeting; the imported meeting report still records
 * attendance into its own (closed) "Online Attendance" session.
 */
function GuestAttendanceSection({ event, eventId, token, sessions, onChanged,
                                  navigation, styles, theme }) {
  const [busyId, setBusyId] = useState(null)

  if (!event.enable_attendance) return null

  const online   = event.event_mode === 'Online'
  // QR ATTENDANCE WORKS FOR EVERY MODE. Online events used to get no controls
  // at all, on the assumption that only the organizer's imported meeting
  // report records them - so an organizer who opened a session and showed its
  // QR left the guest looking at "NOT RECORDED" with nothing to press. A
  // session offers Check In exactly when the server says it is Open; the
  // imported "Online Attendance" session is created Closed, so it never does.
  const controls = true

  const checkOut = (sn) => Alert.alert(
    `Check out of ${sn.session_name}?`,
    'This records that you have left this session. You may not be able to check in again.',
    [
      { text: 'Stay checked in', style: 'cancel' },
      { text: 'Check out', style: 'destructive', onPress: async () => {
          setBusyId(sn.session_id)
          try { await guest.checkOut(token, sn.session_id); await onChanged() }
          catch (e) { Alert.alert('Check out', errorMessage(e)); await onChanged() }
          finally { setBusyId(null) }
        } },
    ]
  )

  return (
    <Card>
      <Text style={styles.section}>ATTENDANCE</Text>

      {/* THE ATTENDANCE NOTE BELONGS HERE, not in YOUR PARTICIPATION. It
          explains how attendance is taken for this event - which email to join
          the meeting with, and that the record comes from the organizer's
          platform report - so it is guidance about attendance and nothing to
          do with registration or the survey. */}
      {!!event.attendance_note && (
        <Text style={styles.attendanceNote}>{event.attendance_note}</Text>
      )}

      {controls && sessions.length > 0 && (
        <Text style={styles.note}>
          {online
            ? 'When the organizer opens a session, check in by scanning the code shown in the meeting.'
            : 'Check in by scanning the code the organizer is displaying.'}
        </Text>
      )}

      {sessions.length === 0 ? (
        <Text style={styles.note}>
          {online
            ? 'The organizer has not opened an attendance session yet. Attendance may also '
              + 'be recorded from the meeting report.'
            : 'The organizer has not opened an attendance session for this event yet.'}
        </Text>
      ) : sessions.map((sn) => (
        <GuestSessionRow key={sn.session_id} sn={sn} controls={controls}
                         eventId={eventId} busyId={busyId} onCheckOut={checkOut}
                         navigation={navigation} styles={styles} theme={theme} />
      ))}
    </Card>
  )
}

/**
 * GUEST EVENT DETAILS — the participant Event Details layout, guest content.
 *
 * Same maroon "Event Details" title bar, same stacked Cards with the small
 * uppercase section captions, same poster card, same Register button placement,
 * same certificate block at the bottom.
 *
 * ORGANIZER CONTROLS ARE NOT HIDDEN HERE, THEY ARE ABSENT: /guest/events/{id}
 * assembles no edit, publish, hold, cancel, collaborator or targeting data at
 * all, so there is nothing for this screen to accidentally reveal. Registration,
 * survey eligibility and certificate requirements are all server judgements that
 * this screen states rather than computes.
 */
export default function GuestEventDetailsScreen({ route, navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { eventId } = route.params
  const { token, profile } = useGuest()

  const [event, setEvent] = useState(null)
  const [sessions, setSessions] = useState([])
  const [poster, setPoster] = useState(null)
  const [busy, setBusy]   = useState(false)
  const [failed, setFailed] = useState(null)

  const load = async () => {
    if (!token) return
    try {
      const { data } = await guest.event(token, eventId)
      setEvent(data.data)
      setFailed(null)
    } catch (e) { setFailed(errorMessage(e)) }
  }

  /**
   * The guest's own attendance sessions, from the EXISTING guest sessions
   * route. Each row already carries `my_attendance` for this guest and nobody
   * else, so the section reports a record rather than deriving one.
   */
  const loadSessions = async () => {
    if (!token) return
    try {
      const { data } = await guest.sessions(token, eventId)
      setSessions(data.data ?? [])
    } catch { /* the section simply reports nothing rather than guessing */ }
  }

  useFocusEffect(React.useCallback(() => { load(); loadSessions() }, [eventId, token]))

  /**
   * The poster needs the guest token, so it is fetched as bytes and turned into
   * a data URI rather than pointed at by a plain <Image source={{uri}}>, which
   * would send no Authorization header.
   */
  useEffect(() => {
    if (!event?.has_poster || !token) return
    let cancelled = false
    guest.poster(token, eventId)
      .then((res) => {
        if (cancelled) return
        const bytes = new Uint8Array(res.data)
        let binary = ''
        for (let i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i])
        const base64 = global.btoa ? global.btoa(binary) : Buffer.from(binary, 'binary').toString('base64')
        setPoster(`data:image/jpeg;base64,${base64}`)
      })
      .catch(() => { /* a missing poster simply does not render */ })
    return () => { cancelled = true }
  }, [event?.has_poster, eventId, token])

  const register = async () => {
    setBusy(true)
    try {
      await guest.registerForEvent(token, eventId)
      await load()
      Alert.alert('Registered', 'You are registered for this event.')
    } catch (e) { Alert.alert('Could not register', errorMessage(e)) }
    finally { setBusy(false) }
  }

  const downloadCertificate = async () => {
    setBusy(true)
    try {
      const res = await guest.downloadCertificate(token, eventId)
      const bytes = new Uint8Array(res.data)
      let binary = ''
      for (let i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i])
      const base64 = global.btoa ? global.btoa(binary) : Buffer.from(binary, 'binary').toString('base64')

      const uri = `${FileSystem.cacheDirectory}certificate-${eventId}.pdf`
      await FileSystem.writeAsStringAsync(uri, base64, { encoding: FileSystem.EncodingType.Base64 })

      if (await Sharing.isAvailableAsync()) {
        await Sharing.shareAsync(uri, { mimeType: 'application/pdf', UTI: 'com.adobe.pdf' })
      } else {
        Alert.alert('Certificate saved', `Saved to ${uri}`)
      }
    } catch {
      Alert.alert('Certificate', 'The certificate could not be prepared. Please try again.')
    } finally { setBusy(false) }
  }

  if (failed) return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header guestName={profile?.full_name}
              onProfile={() => navigation.navigate('GuestAccount')} />
      <View style={s.center}>
        <Text style={s.title}>Event unavailable</Text>
        <Text style={s.note}>{failed}</Text>
        <Button title="Back" variant="outline" onPress={() => navigation.goBack()} />
      </View>
    </View>
  )

  if (!event) return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header guestName={profile?.full_name}
              onProfile={() => navigation.navigate('GuestAccount')} />
      <View style={s.center}><Text style={s.note}>Loading…</Text></View>
    </View>
  )

  /**
   * THE HEADER READS THE SAME LIFECYCLE THE EVENT CARD READS.
   *
   * This pill was painted straight from `event_status`, green whenever that
   * string was 'Ongoing'. The card the guest tapped to get here resolves its
   * badges through `isEventPast`, which also consults the END TIME - so an
   * event that had finished but was still stored as Ongoing showed ATTENDED on
   * the card and a green ONGOING pill on this screen. One payload, two answers.
   * `eventStatusDisplay` is that same predicate, worded for a pill.
   */
  const status = eventStatusDisplay(event)

  const start = new Date(event.start_datetime)
  const end   = new Date(event.end_datetime)
  const fmt = (d) => d.toLocaleString(undefined,
    { month: 'long', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })

  const Info = ({ label, value }) => (
    <View style={s.infoRow}>
      <Text style={s.infoLabel}>{label}</Text>
      <Text style={s.infoValue}>{value || '—'}</Text>
    </View>
  )

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      <Header guestName={profile?.full_name}
              onProfile={() => navigation.navigate('GuestAccount')} />

      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }}>
        <TouchableOpacity onPress={() => navigation.goBack()} hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}>
          <Text style={s.back}>‹ Back</Text>
        </TouchableOpacity>

        <Text style={s.title}>Event Details</Text>

        <Card>
          <Text style={s.eventTitle}>{event.title}</Text>
          <View style={s.pillRow}>
            <Pill text={status.label}
                  bg={status.live ? theme.green : '#EFEAE6'}
                  color={status.live ? '#fff' : theme.muted} />
            <Pill text={(event.event_mode ?? '').toUpperCase()} bg="#EFEAE6" color={theme.muted} />
            {event.category && <Pill text={event.category.toUpperCase()} bg={theme.goldLight} color={theme.maroonDark} />}
          </View>
          <Text style={s.desc}>{event.description || 'No description provided.'}</Text>
        </Card>

        {poster && (
          <Card>
            <Text style={s.section}>EVENT POSTER</Text>
            <Image source={{ uri: poster }} style={s.poster} resizeMode="contain" />
          </Card>
        )}

        <Card>
          <Text style={s.section}>EVENT INFORMATION</Text>
          <Info label="Starts" value={fmt(start)} />
          <Info label="Ends"   value={fmt(end)} />
          {event.venue    && <Info label="Venue" value={event.venue} />}
          {event.speakers && <Info label="Speaker" value={event.speakers} />}
          {event.organizer && <Info label="Organized by" value={event.organizer} />}
          {event.meeting_link && (
            <View style={s.infoRow}>
              <Text style={s.infoLabel}>Meeting link</Text>
              {/* The link IS the event, so it appears once registered. */}
              {event.registered ? (
                <TouchableOpacity onPress={() => Linking.openURL(event.meeting_link)}>
                  <Text style={[s.infoValue, { color: theme.maroon }]}>{event.meeting_link}</Text>
                </TouchableOpacity>
              ) : (
                <Text style={s.infoValue}>Available once registered.</Text>
              )}
            </View>
          )}
        </Card>

        {(event.program_items ?? []).length > 0 && (
          <Card>
            <Text style={s.section}>PROGRAM FLOW</Text>
            {event.program_items.map((p, i) => (
              <View key={i} style={s.progRow}>
                <Text style={s.progTime}>{p.start_time}{p.end_time ? ` – ${p.end_time}` : ''}</Text>
                <View style={{ flex: 1 }}>
                  <Text style={s.progTitle}>{p.activity}</Text>
                  {p.speaker && <Text style={s.note}>{p.speaker}</Text>}
                </View>
              </View>
            ))}
          </Card>
        )}

        <Card>
          <Text style={s.section}>YOUR PARTICIPATION</Text>

          {/* THE ATTENDANCE NOTE USED TO OPEN THIS CARD, above the registration
              control, which made an explanation of how attendance is taken read
              as part of this person's registration state. It now sits in
              ATTENDANCE, where it is about the section it describes. This card
              carries REGISTRATION AND SURVEY ONLY. */}

          {/* REGISTRATION ENABLED IS THE CONDITION, not merely being allowed to
              take part. `can_participate` says the guest MAY join this event;
              `requires_registration` is the organizer's own setting saying that
              joining is done by registering. An event open to external
              participants that takes no registration shows no Register button,
              and says so, so the absence reads as an answer. */}
          {event.registered ? (
            <View style={s.registeredChip}>
              <Text style={s.registeredText}>✓  You are registered</Text>
            </View>
          ) : !event.can_participate ? (
            /* Visible but not joinable — the server states why. */
            <Text style={s.blocked}>{event.participation_blocked_reason}</Text>
          ) : event.requires_registration ? (
            <Button title={busy ? 'Registering…' : 'Register'} onPress={register} disabled={busy} />
          ) : (
            <Text style={s.note}>No registration is required for this event.</Text>
          )}

          {/* ATTENDANCE USED TO BE A SINGLE LINE HERE - "Attendance recorded:
              Present (QR)" - buried under registration. It is its own section
              below now, matching the internal participant, so this card holds
              only what it claims to: this person's registration and survey. */}

          {/* THE SURVEY SITS WITH THE REST OF THE PARTICIPATION STATE, not in a
              large card of its own. The state is the server's - eligible,
              accepting, already_submitted - and an available survey is never
              rendered as a completed one. */}
          <GuestSurveyAction event={event} navigation={navigation} styles={s} />
        </Card>

        {/* ATTENDANCE — its own section, between participation and the
            certificate, exactly as the internal participant screen orders it. */}
        <GuestAttendanceSection event={event} eventId={eventId} token={token}
                                sessions={sessions} onChanged={loadSessions}
                                navigation={navigation} styles={s} theme={theme} />

        {event.certificate?.enabled && (
          <Card>
            <Text style={s.section}>CERTIFICATE OF PARTICIPATION</Text>
            {event.certificate.eligible ? (
              <>
                <Text style={s.note}>Your participation in this event has been recorded.</Text>
                <Button title={busy ? 'Preparing…' : 'Download Certificate'}
                        onPress={downloadCertificate} disabled={busy} />
              </>
            ) : (
              /* The outstanding list comes from CertificateService; nothing is
                 recomputed here. */
              <>
                <Text style={s.blockedTitle}>Certificate unavailable</Text>
                <Text style={s.blocked}>Missing:</Text>
                {(event.certificate.missing ?? []).map((m) => (
                  <Text key={m} style={s.blocked}>{`• ${REQUIREMENT_LABELS[m] ?? m}`}</Text>
                ))}
              </>
            )}
          </Card>
        )}
      </ScrollView>
    </View>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  center:   { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 30 },
  back:     { color: theme.maroon, fontSize: 15, fontWeight: '700', marginBottom: 6 },
  title:    { fontSize: 22, fontWeight: '800', color: theme.maroon, marginBottom: 12 },
  eventTitle:{ fontSize: 18, fontWeight: '800', color: theme.text, marginBottom: 8 },
  pillRow:  { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 10 },
  desc:     { fontSize: 13, color: theme.muted, lineHeight: 19 },
  section:  { fontSize: 12, fontWeight: '800', color: theme.maroon, letterSpacing: 1, marginBottom: 10 },
  infoRow:  { flexDirection: 'row', paddingVertical: 7, borderBottomWidth: 1,
              borderBottomColor: theme.border },
  infoLabel:{ width: 110, fontSize: 12, color: theme.muted },
  infoValue:{ flex: 1, fontSize: 13, color: theme.text },
  poster:   { width: '100%', height: 320, borderRadius: 10, backgroundColor: '#EFEAE6' },
  progRow:  { flexDirection: 'row', gap: 10, paddingVertical: 7,
              borderBottomWidth: 1, borderBottomColor: theme.border },
  progTime: { width: 110, fontSize: 11, color: theme.muted },
  progTitle:{ fontSize: 13, color: theme.text, fontWeight: '600' },
  note:     { fontSize: 11, color: theme.muted, marginTop: 8, lineHeight: 17 },
  attendanceNote: { fontSize: 11, color: '#1E3A8A', backgroundColor: '#EFF6FF',
                    padding: 8, borderRadius: 8, marginBottom: 10, lineHeight: 16 },
  registeredChip: { backgroundColor: '#EAF6EC', borderColor: '#BBE0C4', borderWidth: 1,
                    borderRadius: 10, paddingVertical: 10, alignItems: 'center' },
  registeredText: { color: theme.green, fontWeight: '700', fontSize: 13 },
  // The survey's completed state: same family as registeredChip, one step
  // lighter, matching the participant screen exactly.
  sessionBox:{ borderWidth: 1, borderColor: theme.border, borderRadius: 12, padding: 12, marginBottom: 10 },
  sessionHead:{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8 },
  sessionName:{ fontSize: 14, fontWeight: '700', color: theme.text, flexShrink: 1 },
  doneChip:  { backgroundColor: '#EAF6EC', borderColor: '#BBE0C4', borderWidth: 1,
               borderRadius: 10, paddingVertical: 8, alignItems: 'center', marginTop: 8 },
  doneText:  { color: theme.green, fontWeight: '700', fontSize: 12 },
  blockedTitle: { fontSize: 12, fontWeight: '800', color: '#92400E', marginBottom: 2 },
  blocked:  { fontSize: 11, color: '#92400E', lineHeight: 17 },
})
