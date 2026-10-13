import React, { useMemo, useEffect, useState } from 'react'
import { View, Text, ScrollView, TextInput, TouchableOpacity, StyleSheet, Alert } from 'react-native'
import * as SecureStore from 'expo-secure-store'
import { surveys, guest } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { Header, Button, Card } from '../components/Ui'
import { useTheme } from '../lib/ThemeContext'

/**
 * Survey response.
 *
 * When the survey is anonymous, the banner says so plainly. That is not just
 * reassurance: the server stores the answers with NO link to the respondent,
 * so the promise on this screen matches what the database actually does. That
 * holds for a guest respondent exactly as it does for a university one.
 *
 * ONE SCREEN, TWO AUDIENCES. route.params.guest switches which endpoints carry
 * the request and where "done" returns to; everything else - the question
 * ordering, the rating scales, the anonymity banner - is identical because both
 * routes describe the same survey through the same service. A second guest-only
 * copy of this screen is how the two would drift apart.
 */
export default function SurveyScreen({ route, navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { surveyId, guest: isGuest = false } = route.params
  const [survey, setSurvey]   = useState(null)
  const [answers, setAnswers] = useState({})
  const [busy, setBusy]       = useState(false)

  // The guest token is read at call time rather than held in state, so a
  // session revoked mid-screen fails on the next request instead of replaying.
  const guestToken = () => SecureStore.getItemAsync('eunify_guest_token')

  useEffect(() => {
    const load = isGuest
      ? guestToken().then((t) => guest.survey(t, surveyId))
      : surveys.get(surveyId)

    load.then(({ data }) => setSurvey(data.data))
        .catch((e) => Alert.alert('Survey', errorMessage(e)))
  }, [surveyId, isGuest])

  const setAnswer = (qid, patch) =>
    setAnswers((a) => ({ ...a, [qid]: { question_id: qid, ...a[qid], ...patch } }))

  // React Navigation 7: `pop: true` keeps the v6 behaviour of returning to the existing screen instead of pushing a copy.
  const finish = () =>
    navigation.navigate(isGuest ? 'GuestTabs' : 'Tabs', undefined, { pop: true })

  const submit = async () => {
    const missing = survey.questions.filter((q) => q.is_required && !answers[q.question_id])
    if (missing.length) { Alert.alert('Incomplete', 'Please answer all required questions.'); return }

    setBusy(true)
    try {
      if (isGuest) {
        await guest.submitSurvey(await guestToken(), surveyId, Object.values(answers))
      } else {
        await surveys.submit(surveyId, Object.values(answers))
      }
      Alert.alert('Thank you', 'Your response has been submitted.', [
        { text: 'OK', onPress: finish },
      ])
    } catch (e) { Alert.alert('Could not submit', errorMessage(e)) }
    finally { setBusy(false) }
  }

  if (!survey) return <View style={s.center}><Text style={s.muted}>Loading…</Text></View>

  if (survey.already_submitted) return (
    <View style={s.center}>
      <Text style={s.done}>✓</Text>
      <Text style={s.title}>Survey done</Text>
      <Text style={s.muted}>You have already responded to this survey.</Text>
      <Button title="Back" variant="outline"
              onPress={() => (isGuest ? finish() : navigation.goBack())} />
    </View>
  )

  // ELIGIBILITY IS THE SERVER'S ANSWER. Showing the form to someone it will
  // refuse wastes their time filling it in.
  //
  // Applied to the GUEST route only. A university participant who is not
  // eligible has the existing survey access request to fall back on, so their
  // screen is left exactly as it was rather than being locked here.
  if (isGuest && (survey.eligible === false || survey.accepting === false)) return (
    <View style={s.center}>
      <Text style={s.title}>{survey.title}</Text>
      <Text style={s.muted}>
        {survey.accepting === false
          ? 'This survey is not currently accepting responses.'
          : 'This evaluation is for people whose participation in the event was recorded.'}
      </Text>
      <Button title="Back" variant="outline"
              onPress={() => (isGuest ? finish() : navigation.goBack())} />
    </View>
  )

  return (
    <View style={{ flex: 1, backgroundColor: theme.surface }}>
      {/* The university header carries the signed-in user's avatar and a route
          to their profile, neither of which a guest has. */}
      {!isGuest && <Header onProfile={() => navigation.navigate('Profile')} />}
      <ScrollView contentContainerStyle={{ padding: 16 }}>
        <Text style={s.title}>{survey.title}</Text>
        <Text style={s.muted}>{survey.event?.title}</Text>

        {survey.anonymous_mode && (
          <View style={s.anonBanner}>
            <Text style={s.anonTitle}>This survey is anonymous</Text>
            <Text style={s.anonText}>
              Your answers are stored without any link to your identity. The organizer
              sees combined results only and cannot tell who wrote what. We do record
              that you responded, so you are not asked twice.
            </Text>
          </View>
        )}

        {survey.questions.map((q, i) => (
          <Card key={q.question_id}>
            <Text style={s.question}>
              {i + 1}. {q.question_text}{q.is_required && <Text style={{ color: theme.red }}> *</Text>}
            </Text>

            {/* RATING FOLLOWS THE QUESTION'S OWN SCALE.
                1-5 reads naturally as stars; ten stars do not, because nobody
                counts past about five. A 1-10 question therefore uses numbered
                buttons. The stored value is numeric either way. */}
            {q.question_type === 'Rating' && (
              <View style={s2.ratingRow}>
                {Array.from({ length: q.rating_scale ?? 5 }, (_, idx) => idx + 1).map((n) => {
                  const scale    = q.rating_scale ?? 5
                  const picked   = answers[q.question_id]?.rating_value
                  const selected = scale <= 5 ? picked >= n : picked === n
                  return (
                    <TouchableOpacity key={n}
                      onPress={() => setAnswer(q.question_id, { rating_value: n })}
                      style={[s.star, selected && s.starOn]}
                      accessibilityLabel={`${n} of ${scale}`}>
                      <Text style={{ fontSize: scale <= 5 ? 20 : 14 }}>
                        {scale <= 5 ? (selected ? '\u2605' : '\u2606') : String(n)}
                      </Text>
                    </TouchableOpacity>
                  )
                })}
              </View>
            )}

            {q.question_type === 'ShortText' && (
              <TextInput style={s.input} multiline numberOfLines={4}
                placeholder="Type your answer…" placeholderTextColor="#B9B2AC"
                value={answers[q.question_id]?.answer_text || ''}
                onChangeText={(t) => setAnswer(q.question_id, { answer_text: t })} />
            )}

            {q.question_type === 'MultipleChoice' && q.options.map((o) => {
              const selected = answers[q.question_id]?.selected_option_id === o.option_id
              return (
                <TouchableOpacity key={o.option_id}
                  onPress={() => setAnswer(q.question_id, { selected_option_id: o.option_id })}
                  style={[s.option, selected && s.optionOn]}>
                  <Text style={{ color: selected ? '#fff' : theme.text }}>{o.option_text}</Text>
                </TouchableOpacity>
              )
            })}
          </Card>
        ))}

        <Button title={busy ? 'Submitting…' : 'Submit response'} onPress={submit} disabled={busy} />
      </ScrollView>
    </View>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  center:   { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 30, backgroundColor: theme.surface },
  done:     { fontSize: 56, color: theme.green, marginBottom: 10 },
  title:    { fontSize: 22, fontWeight: '800', color: theme.maroon, marginBottom: 4 },
  muted:    { fontSize: 13, color: theme.muted, marginBottom: 14 },
  anonBanner:{ backgroundColor: '#EAF6EC', borderColor: '#BBE0C4', borderWidth: 1,
               borderRadius: 10, padding: 14, marginBottom: 16 },
  anonTitle:{ fontWeight: '800', color: theme.green, marginBottom: 4, fontSize: 13 },
  anonText: { fontSize: 12, color: '#2A5C39', lineHeight: 18 },
  question: { fontSize: 14, fontWeight: '700', color: theme.text },
  input:    { borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 12,
              marginTop: 10, textAlignVertical: 'top', minHeight: 90 },
  star:     { padding: 4 },
  starOn:   {},
  option:   { borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 12, marginTop: 8 },
  optionOn: { backgroundColor: theme.maroon, borderColor: theme.maroon },
})

/** Rating rows must wrap: a 1-10 question shows ten buttons. */
const s2 = StyleSheet.create({
  ratingRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
})
