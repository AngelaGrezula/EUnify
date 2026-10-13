import React, { useMemo, useState } from 'react'
import { View, Text, TextInput, StyleSheet, Alert, KeyboardAvoidingView, Platform } from 'react-native'
import { auth } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { Button } from '../components/Ui'
import { useTheme } from '../lib/ThemeContext'

/**
 * #15 - account activation on mobile.
 *
 * Uses the EXISTING POST /auth/activate. The administrator issues a one-time
 * code; the USER sets their own permanent password here. The administrator
 * never learns it. Same contract as the web portal - no second auth system.
 */
export default function ActivateScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const [form, setForm] = useState({ token: '', password: '', password_confirmation: '' })
  const [busy, setBusy] = useState(false)

  const submit = async () => {
    if (form.password !== form.password_confirmation) {
      Alert.alert('Check your password', 'The two passwords do not match.'); return
    }
    setBusy(true)
    try {
      await auth.activate(form)
      Alert.alert('Account activated', 'You can now sign in with your new password.',
        [{ text: 'Sign in', onPress: () => navigation.replace('Login') }])
    } catch (e) { Alert.alert('Could not activate', errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <KeyboardAvoidingView style={s.wrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <Text style={s.title}>Activate your account</Text>
      <Text style={s.sub}>Enter the one-time code from your administrator.</Text>

      <Text style={s.label}>Activation code</Text>
      <TextInput style={[s.input, s.code]} value={form.token} autoCapitalize="characters"
                 maxLength={12} placeholder="ABC123XYZ789" placeholderTextColor="#B9B2AC"
                 onChangeText={(v) => setForm({ ...form, token: v.toUpperCase().trim() })} />

      <Text style={s.label}>New password</Text>
      <TextInput style={s.input} secureTextEntry value={form.password}
                 onChangeText={(v) => setForm({ ...form, password: v })} />
      <Text style={s.hint}>At least 8 characters, with upper case, lower case, and a digit.</Text>

      <Text style={s.label}>Confirm password</Text>
      <TextInput style={s.input} secureTextEntry value={form.password_confirmation}
                 onChangeText={(v) => setForm({ ...form, password_confirmation: v })} />

      <Button title={busy ? 'Activating…' : 'Activate account'} onPress={submit} disabled={busy} />
      <Button title="Back to sign in" variant="outline" onPress={() => navigation.goBack()} />
    </KeyboardAvoidingView>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  wrap:  { flex: 1, backgroundColor: theme.surface, padding: 28, justifyContent: 'center' },
  title: { fontSize: 26, fontWeight: '800', color: theme.maroon },
  sub:   { fontSize: 14, color: theme.muted, marginBottom: 24 },
  label: { fontSize: 13, fontWeight: '600', color: theme.text, marginBottom: 6 },
  input: { borderWidth: 1, borderColor: theme.border, borderRadius: 10,
           paddingHorizontal: 14, paddingVertical: 12, marginBottom: 14, fontSize: 15 },
  code:  { fontSize: 20, letterSpacing: 4, textAlign: 'center', fontWeight: '700', color: theme.maroon },
  hint:  { fontSize: 11, color: theme.muted, marginTop: -8, marginBottom: 14 },
})
