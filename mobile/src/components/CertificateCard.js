import React, { useEffect, useMemo, useState } from 'react'
import { View, Text, TouchableOpacity, StyleSheet, ActivityIndicator, Alert } from 'react-native'
// SDK 54: the classic API moved to expo-file-system/legacy. Imported from the
// main entry, writeAsStringAsync throws and cacheDirectory/EncodingType are
// undefined, so the certificate could never be written.
import * as FileSystem from 'expo-file-system/legacy'
import * as Sharing from 'expo-sharing'
import { certificates } from '../api/endpoints'
import { Card } from './Ui'
import { useTheme } from '../lib/ThemeContext'

/**
 * Requirement keys as the server names them, in the words a participant reads.
 * The same map the guest event screen uses, so both audiences are told the same
 * thing about the same requirement.
 */
const REQUIREMENT_LABELS = {
  registration: 'Registration',
  attendance:   'Attendance',
  survey:       'Survey',
}

/**
 * Participant certificate access.
 *
 * ELIGIBILITY IS NOT DECIDED HERE. The server answers from the attendance
 * record (Present or Late qualify, Absent does not) and this screen simply
 * renders that answer, so the mobile app can never disagree with the web
 * portal or be edited into granting itself a certificate.
 *
 * The download carries no user id: the API builds the certificate for whoever
 * is authenticated. There is nothing in this request a participant could change
 * to obtain somebody else's copy.
 */
export default function CertificateCard({ eventId }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])
  const [state, setState] = useState({ loading: true, enabled: false, eligible: false })
  const [busy, setBusy]   = useState(false)

  useEffect(() => {
    let alive = true
    certificates.eligibility(eventId)
      .then(({ data }) => alive && setState({ loading: false, ...data.data }))
      .catch(() => alive && setState({ loading: false, enabled: false, eligible: false }))
    return () => { alive = false }
  }, [eventId])

  // Hidden entirely when the organizer has not enabled certificates.
  if (state.loading || !state.enabled) return null

  const download = async () => {
    setBusy(true)
    try {
      const res = await certificates.download(eventId)

      // arraybuffer -> base64 -> a file the OS share sheet can open.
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
    } catch (e) {
      const msg = e?.response?.status === 403
        ? 'A certificate is issued once your attendance is recorded as present or late.'
        : 'The certificate could not be prepared. Please try again.'
      Alert.alert('Certificate', msg)
    } finally { setBusy(false) }
  }

  return (
    <Card>
      {/* The same small uppercase maroon caption every other section on the
          event screen uses, so the certificate reads as part of the page
          rather than as a differently-styled slab. */}
      <Text style={s.section}>CERTIFICATE OF PARTICIPATION</Text>

      {state.eligible ? (
        <>
          {/* Neutral wording, because the requirement matrix is configurable.
              This used to say the attendance had been recorded, which is simply
              untrue for an event whose organizer requires only registration, or
              registration and the survey. */}
          <Text style={s.note}>Your participation in this event has been recorded.</Text>
          <TouchableOpacity style={[s.btn, busy && s.btnBusy]} onPress={download} disabled={busy}>
            {busy ? <ActivityIndicator color="#fff" />
                  : <Text style={s.btnText}>Download Certificate</Text>}
          </TouchableOpacity>
        </>
      ) : (
        /* WHAT IS ACTUALLY OUTSTANDING, from the server's own `missing` list.
           The card previously named attendance as the one requirement, so a
           participant whose event required the survey was told to do something
           else entirely. The guest screen and the web participant view have
           both always listed the real requirements; this now matches them. */
        <>
          <Text style={s.blockedTitle}>Certificate unavailable</Text>
          {(state.missing ?? []).length > 0 ? (
            <>
              <Text style={s.blocked}>Missing:</Text>
              {state.missing.map((m) => (
                <Text key={m} style={s.blocked}>{`\u2022 ${REQUIREMENT_LABELS[m] ?? m}`}</Text>
              ))}
            </>
          ) : (
            <Text style={s.note}>
              A certificate is issued once this event&rsquo;s requirements are met.
            </Text>
          )}
        </>
      )}
    </Card>
  )
}

// Built from the ACTIVE theme so dark mode reaches this card too; it previously
// hard-coded white and grey and stayed light while the rest of the screen went
// dark.
const makeStyles = (theme) => StyleSheet.create({
  section: { fontSize: 12, fontWeight: '800', color: theme.maroon, letterSpacing: 1, marginBottom: 10 },
  note:    { fontSize: 12, color: theme.muted, marginBottom: 10, lineHeight: 17 },
  btn:     { backgroundColor: theme.maroon, borderRadius: 8, paddingVertical: 12, alignItems: 'center' },
  btnBusy: { opacity: 0.7 },
  btnText: { color: '#fff', fontWeight: '600', fontSize: 14 },
  // Matching the guest event screen's outstanding-requirement styling.
  blockedTitle: { fontSize: 12, fontWeight: '800', color: '#92400E', marginBottom: 2 },
  blocked: { fontSize: 11, color: '#92400E', lineHeight: 17 },
})
