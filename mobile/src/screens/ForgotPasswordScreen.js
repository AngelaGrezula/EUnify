import React, { useMemo, useState } from 'react'
import { View, Text, TextInput, StyleSheet, Alert, KeyboardAvoidingView, Platform } from 'react-native'
import { auth } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { Button } from '../components/Ui'
import { useTheme } from '../lib/ThemeContext'

/**
 * #15 - password recovery on mobile, mirroring the web flow.
 *
 * STEP 1  POST /auth/forgot-password  - the response is IDENTICAL whether or
 *         not the account exists (anti-enumeration), and the code is EMAILED to
 *         the account's own address. It used to come back as dev_reset_code
 *         whenever the backend ran locally, and this screen typed it into the
 *         form below - so anyone who could submit an address could reset that
 *         account's password. The field is gone from the API.
 * STEP 2  POST /auth/reset-password   - redeem the one-time code, set the new
 *         password. All existing sessions are revoked by the backend.
 */
export default function ForgotPasswordScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const [step, setStep] = useState('request')
  const [email, setEmail] = useState('')
  const [notice, setNotice] = useState(null)
  const [form, setForm] = useState({ token: '', password: '', password_confirmation: '' })
  const [busy, setBusy] = useState(false)

  const request = async () => {
    setBusy(true)
    try {
      const { data } = await auth.forgot(email.trim())
      // Identical for known and unknown addresses; never prefill the code.
      setNotice(data.data.message)
      setStep('reset')
    } catch (e) { Alert.alert('Error', errorMessage(e)) }
    finally { setBusy(false) }
  }

  const reset = async () => {
    if (form.password !== form.password_confirmation) {
      Alert.alert('Check your password', 'The two passwords do not match.'); return
    }
    setBusy(true)
    try {
      await auth.reset(form)
      Alert.alert('Password updated', 'Please sign in with your new password.',
        [{ text: 'Sign in', onPress: () => navigation.replace('Login') }])
    } catch (e) { Alert.alert('Could not reset', errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <KeyboardAvoidingView style={s.wrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      {step === 'request' ? (
        <>
          <Text style={s.title}>Reset your password</Text>
          <Text style={s.sub}>We will issue a one-time recovery code.</Text>
          <Text style={s.label}>Institutional email</Text>
          <TextInput style={s.input} value={email} onChangeText={setEmail}
                     autoCapitalize="none" keyboardType="email-address"
                     placeholder="name@institution.edu" placeholderTextColor="#B9B2AC" />
          <Button title={busy ? 'Sending…' : 'Send recovery code'} onPress={request} disabled={busy} />
        </>
      ) : (
        <>
          <Text style={s.title}>Enter your code</Text>
          {notice && <Text style={s.notice}>{notice}</Text>}
          <Text style={s.hint}>
            Enter the code from your email. Check your spam folder if it has not arrived.
          </Text>

          <Text style={s.label}>Recovery code</Text>
          <TextInput style={[s.input, s.code]} value={form.token} autoCapitalize="characters"
                     maxLength={12}
                     onChangeText={(v) => setForm({ ...form, token: v.toUpperCase().trim() })} />

          <Text style={s.label}>New password</Text>
          <TextInput style={s.input} secureTextEntry value={form.password}
                     onChangeText={(v) => setForm({ ...form, password: v })} />

          <Text style={s.label}>Confirm password</Text>
          <TextInput style={s.input} secureTextEntry value={form.password_confirmation}
                     onChangeText={(v) => setForm({ ...form, password_confirmation: v })} />

          <Button title={busy ? 'Updating…' : 'Reset password'} onPress={reset} disabled={busy} />
        </>
      )}
      <Button title="Back to sign in" variant="outline" onPress={() => navigation.goBack()} />
    </KeyboardAvoidingView>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  wrap:   { flex: 1, backgroundColor: theme.surface, padding: 28, justifyContent: 'center' },
  title:  { fontSize: 26, fontWeight: '800', color: theme.maroon },
  sub:    { fontSize: 14, color: theme.muted, marginBottom: 24 },
  label:  { fontSize: 13, fontWeight: '600', color: theme.text, marginBottom: 6 },
  input:  { borderWidth: 1, borderColor: theme.border, borderRadius: 10,
            paddingHorizontal: 14, paddingVertical: 12, marginBottom: 14, fontSize: 15 },
  code:   { fontSize: 20, letterSpacing: 4, textAlign: 'center', fontWeight: '700', color: theme.maroon },
  hint:     { fontSize: 12, color: '#6B625C', marginBottom: 10 },
  notice: { fontSize: 12, color: theme.green, marginBottom: 12 },
})
