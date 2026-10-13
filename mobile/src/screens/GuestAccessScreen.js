import React, { useState } from 'react'
import { View, Text, TextInput, StyleSheet, KeyboardAvoidingView, Platform,
         ScrollView, Image, TouchableOpacity, Alert } from 'react-native'
import { useGuest } from '../lib/GuestContext'
import { Button } from '../components/Ui'
import { useTheme } from '../lib/ThemeContext'
import { guest } from '../api/endpoints'
import { errorMessage } from '../api/client'

const TYPES = ['External Participant', 'Guest Speaker', 'Industry Partner', 'Other']

/**
 * GUEST PARTICIPANT ACCESS (mobile).
 *
 * EMAIL FIRST, and registration only if the email turns out to be new. A guest
 * who has been here before should not retype their name and organization just
 * to reach their own dashboard - especially on a phone keyboard.
 *
 * The email LOCATES an identity, it is NOT a credential. The server decides
 * whether one exists and returns a Sanctum token when it does, stored in
 * SecureStore under its own key so a guest session is never confused with a
 * university one. No password is collected.
 */
export default function GuestAccessScreen({ navigation }) {
  const { theme } = useTheme()
  const s = makeStyles(theme)
  const { signIn } = useGuest()

  // 'email' -> lookup. 'register' -> the address has no identity yet.
  // 'email' -> lookup. 'register' -> new address. 'verify' -> redeem the code.
  const [step, setStep]   = useState('email')
  const [email, setEmail] = useState('')
  const [code, setCode]       = useState('')
  // Did the server manage to EMAIL the code? This screen never sees the code
  // itself; `dev_verification_code` used to be in that response.
  const [sent, setSent] = useState(true)
  const [notice, setNotice]   = useState('')
  const [form, setForm]   = useState({
    full_name: '', contact_number: '', organization: '',
    participant_type: 'External Participant',
  })
  const [busy, setBusy] = useState(false)

  const set = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  /**
   * Begin the guest session.
   *
   * THE PROFILE COMES FROM THE VERIFY RESPONSE, which already carries it, so
   * the session is never held without the identity that came with it.
   *
   * NO MANUAL navigation.reset HERE. RootNavigator selects the guest area on
   * the guest token, so setting the session IS the navigation: the guest stack
   * replaces the entry stack and React Navigation lands on its first screen.
   * Resetting to 'GuestTabs' by name additionally assumed that route exists in
   * the current navigator, which it no longer does until the token is set.
   */
  const enter = async (token, profile) => {
    await signIn(token, profile)
  }

  /** A challenge response moves us to the code step. */
  const challenge = (data, message) => {
    setEmail(data.email ?? email)
    // Nothing is verified when sending fails - the code is still required - so
    // the screen asks for a retry rather than implying an email arrived.
    setSent(data.verification_sent !== false)
    setNotice(data.verification_sent === false ? data.message : message)
    setCode('')
    setStep('verify')
  }

  const lookUp = async () => {
    if (!email.trim()) {
      Alert.alert('Guest Access', 'Your email address is required.')
      return
    }
    setBusy(true)
    try {
      const { data } = await guest.access(email.trim())

      if (data.data.registered) {
        challenge(data.data, 'We sent a verification code to your email address.')
        return
      }

      // New address. Carry the server's normalised form forward so a
      // differently-cased retype cannot create a second identity.
      setEmail(data.data.email)
      setStep('register')
    } catch (e) {
      Alert.alert('Guest Access', errorMessage(e))
    } finally { setBusy(false) }
  }

  const register = async () => {
    if (!form.full_name.trim()) {
      Alert.alert('Guest Registration', 'Your full name is required.')
      return
    }
    setBusy(true)
    try {
      const { data } = await guest.register({ ...form, email })
      challenge(data.data, 'Profile created. Enter the verification code to continue.')
    } catch (e) {
      Alert.alert('Guest Registration', errorMessage(e))
    } finally { setBusy(false) }
  }

  const verify = async () => {
    if (!code.trim()) {
      Alert.alert('Verification', 'Enter the code we sent to your email address.')
      return
    }
    setBusy(true)
    try {
      const { data } = await guest.verify(email, code.trim())
      await enter(data.data.token, data.data.guest)
    } catch (e) {
      Alert.alert('Verification', errorMessage(e))
    } finally { setBusy(false) }
  }

  const resend = async () => {
    setBusy(true)
    try {
      const { data } = await guest.access(email)
      challenge(data.data, 'A new code has been issued. The previous one no longer works.')
    } catch (e) {
      Alert.alert('Guest Access', errorMessage(e))
    } finally { setBusy(false) }
  }

  return (
    <KeyboardAvoidingView style={s.wrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView contentContainerStyle={s.scroll} keyboardShouldPersistTaps="handled">
        <View style={s.brandRing}>
          <Image source={require('../../assets/branding/logo.jpg')}
                 style={s.brand} resizeMode="contain" />
        </View>

        {step === 'email' && (
          <>
            <Text style={s.title}>Guest Participant</Text>
            <Text style={s.sub}>No university account needed. No password required.</Text>

            <Text style={s.label}>Email address *</Text>
            <TextInput style={s.input} value={email} autoCapitalize="none" autoCorrect={false}
                       keyboardType="email-address" onChangeText={setEmail} />
            <Text style={s.hint}>
              For online events, join the meeting with this same address so your attendance
              can be matched.
            </Text>

            <Button title={busy ? 'Checking…' : 'Continue'} onPress={lookUp} disabled={busy} />

            {/* React Navigation 7: `pop: true` keeps the v6 behaviour of returning to the existing screen instead of pushing a copy. */}
            <TouchableOpacity onPress={() => navigation.navigate('Login', undefined, { pop: true })} style={{ marginTop: 18 }}>
              <Text style={s.link}>Have a university account? Sign in</Text>
            </TouchableOpacity>
          </>
        )}

        {step === 'register' && (
          <>
            <Text style={s.title}>Guest Registration</Text>
            <Text style={s.sub}>
              We have not seen this email before. Tell us who you are and we will send your
              verification code.
            </Text>

            <Text style={s.label}>Full name *</Text>
            <TextInput style={s.input} value={form.full_name}
                       onChangeText={(v) => set('full_name', v)} />

            <Text style={s.label}>Email address *</Text>
            {/* Not editable here: this is the address the lookup just answered
                for, and changing it would register somebody else. */}
            <View style={s.readonlyRow}>
              <Text style={s.readonly}>{email}</Text>
              <TouchableOpacity onPress={() => setStep('email')}>
                <Text style={s.link}>Change</Text>
              </TouchableOpacity>
            </View>

            <Text style={s.label}>Contact number</Text>
            <TextInput style={s.input} value={form.contact_number} keyboardType="phone-pad"
                       onChangeText={(v) => set('contact_number', v)} />

            <Text style={s.label}>Organization / affiliation</Text>
            <TextInput style={s.input} value={form.organization}
                       onChangeText={(v) => set('organization', v)} />

            <Text style={s.label}>Participant type *</Text>
            <View style={s.typeRow}>
              {TYPES.map((t) => (
                <TouchableOpacity key={t} onPress={() => set('participant_type', t)}
                                  style={[s.chip, form.participant_type === t && s.chipOn]}>
                  <Text style={[s.chipText, form.participant_type === t && s.chipTextOn]}>{t}</Text>
                </TouchableOpacity>
              ))}
            </View>

            <Button title={busy ? 'Creating your profile…' : 'Continue'}
                    onPress={register} disabled={busy} />
          </>
        )}

        {step === 'verify' && (
          <>
            <Text style={s.title}>Enter your code</Text>
            {sent ? (
              <Text style={s.sub}>
                Verification code sent to your email.{'\n'}
                Please check your inbox at {email}, including your spam folder.
              </Text>
            ) : (
              <View style={s.sendFailed}>
                <Text style={s.sendFailedText}>
                  {notice || 'We could not send the verification code right now.'}
                  {' '}Tap "Send a new code" to try again.
                </Text>
              </View>
            )}

            <Text style={s.label}>Verification code *</Text>
            <TextInput style={[s.input, s.codeInput]} value={code} autoCapitalize="characters"
                       autoCorrect={false} maxLength={6}
                       onChangeText={(v) => setCode(v.toUpperCase())} />
            <Text style={s.hint}>
              The code can be used once and expires shortly after it is issued.
            </Text>

            <Button title={busy ? 'Verifying…' : 'Verify and continue'}
                    onPress={verify} disabled={busy} />

            <View style={s.verifyLinks}>
              <TouchableOpacity onPress={() => { setStep('email'); setSent(true) }}>
                <Text style={s.link}>Use a different email</Text>
              </TouchableOpacity>
              <TouchableOpacity onPress={resend} disabled={busy}>
                <Text style={s.link}>Send a new code</Text>
              </TouchableOpacity>
            </View>
          </>
        )}
      </ScrollView>

      {/* Decoration only - it must never intercept a tap meant for the form. */}
      <Image source={require('../../assets/branding/bottom.png')}
             style={s.bottomWave} resizeMode="stretch" pointerEvents="none" />
    </KeyboardAvoidingView>
  )
}

const makeStyles = (theme) => StyleSheet.create({
  wrap:   { flex: 1, backgroundColor: theme.surface },
  scroll: { padding: 28, paddingBottom: 190 },
  brandRing: { width: 110, height: 110, borderRadius: 55, backgroundColor: '#FFFFFF',
               alignSelf: 'center', alignItems: 'center', justifyContent: 'center',
               marginBottom: 16, overflow: 'hidden',
               shadowColor: '#000', shadowOpacity: 0.15, shadowRadius: 8,
               shadowOffset: { width: 0, height: 3 }, elevation: 4 },
  brand:  { width: '86%', height: '86%' },
  title:  { fontSize: 26, fontWeight: '800', color: theme.maroon, textAlign: 'center' },
  sub:    { fontSize: 13, color: theme.muted, marginBottom: 22, textAlign: 'center' },
  label:  { fontSize: 13, fontWeight: '600', color: theme.text, marginBottom: 6 },
  input:  { borderWidth: 1, borderColor: theme.border, borderRadius: 10,
            paddingHorizontal: 14, paddingVertical: 12, marginBottom: 14, fontSize: 15,
            color: theme.text },
  readonlyRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between',
                 borderWidth: 1, borderColor: theme.border, borderRadius: 10,
                 paddingHorizontal: 14, paddingVertical: 12, marginBottom: 14 },
  readonly: { fontSize: 15, color: theme.muted, flex: 1 },
  hint:   { fontSize: 11, color: theme.muted, marginTop: -8, marginBottom: 14, lineHeight: 16 },
  typeRow:{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 20 },
  chip:   { borderWidth: 1, borderColor: theme.border, borderRadius: 999,
            paddingHorizontal: 12, paddingVertical: 7 },
  chipOn: { backgroundColor: theme.maroon, borderColor: theme.maroon },
  chipText:   { fontSize: 12, color: theme.text },
  chipTextOn: { color: '#FFFFFF', fontWeight: '700' },
  link:   { fontSize: 13, fontWeight: '600', color: theme.maroon, textAlign: 'center' },
  codeInput: { textAlign: 'center', fontSize: 22, letterSpacing: 8, fontWeight: '700' },
  sendFailed: { backgroundColor: '#FFF8E6', borderColor: '#F0B429', borderWidth: 1,
                borderRadius: 10, padding: 12, marginBottom: 16 },
  sendFailedText: { fontSize: 12, color: '#8A5A00', lineHeight: 17 },
  verifyLinks: { flexDirection: 'row', justifyContent: 'space-between', marginTop: 18 },
  bottomWave: { position: 'absolute', left: 0, right: 0, bottom: 0, height: 160 },
})
