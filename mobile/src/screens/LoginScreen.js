import React, { useMemo, useState } from 'react'
import { View, Text, TextInput, StyleSheet, KeyboardAvoidingView, Platform, Alert, Image,
         TouchableOpacity, ScrollView } from 'react-native'
import { useAuth } from '../lib/AuthContext'
import { errorMessage } from '../api/client'
import { Button } from '../components/Ui'
import { useTheme } from '../lib/ThemeContext'
import { EMBLEM_FILL } from '../lib/brandMark'

export default function LoginScreen({ navigation }) {
  const { theme } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { login } = useAuth()
  const [email, setEmail]       = useState('')
  const [password, setPassword] = useState('')
  const [busy, setBusy]         = useState(false)

  const submit = async () => {
    setBusy(true)
    try { await login(email.trim(), password) }
    catch (e) { Alert.alert('Sign in failed', errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <KeyboardAvoidingView style={s.wrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView contentContainerStyle={s.scroll} keyboardShouldPersistTaps="handled">
      {/* Brand mark in a circular frame: the same icon-only emblem and the same
          share of the circle as the welcome screen (EMBLEM_FILL). */}
      <View style={s.brandRing}>
        <Image source={require('../../assets/branding/eunify_emblem.png')}
               style={s.brand} resizeMode="contain" />
      </View>

      <Text style={s.title}>Sign in</Text>
      <Text style={s.sub}>Use your institutional account.</Text>

      <Text style={s.label}>Institutional email</Text>
      <TextInput style={s.input} value={email} onChangeText={setEmail}
                 autoCapitalize="none" keyboardType="email-address"
                 placeholder="name@institution.edu" placeholderTextColor="#B9B2AC" />

      <Text style={s.label}>Password</Text>
      <TextInput style={s.input} value={password} onChangeText={setPassword} secureTextEntry />

      <Button title={busy ? 'Signing in…' : 'Sign in'} onPress={submit} disabled={busy} />

      {/* TEXT LINKS, not outlined buttons. Three stacked buttons made every
          action look equally primary and pushed Sign in down the screen; these
          are secondary actions and now read as such. */}
      <View style={s.linkRow}>
        <TouchableOpacity onPress={() => navigation.navigate('Activate')}>
          <Text style={s.link}>Activate account</Text>
        </TouchableOpacity>
        <TouchableOpacity onPress={() => navigation.navigate('ForgotPassword')}>
          <Text style={s.link}>Forgot password?</Text>
        </TouchableOpacity>
      </View>

      <Text style={s.hint}>
        Accounts are created by your administrator, who gives you a one-time
        activation code.
      </Text>

      {/* GUEST ENTRY. Routes to the guest flow; university sign-in above is
          untouched. */}
      <View style={s.guestBlock}>
        <Text style={s.guestPrompt}>Don't have a University Account?</Text>
        <TouchableOpacity onPress={() => navigation.navigate('GuestAccess')}>
          <Text style={s.guestLink}>Continue as Guest</Text>
        </TouchableOpacity>
      </View>
      </ScrollView>

      {/* Decorative footer wave. pointerEvents none so it can never intercept
          a tap meant for the form above it. */}
      <Image source={require('../../assets/branding/bottom.png')}
             style={s.bottomWave} resizeMode="stretch" pointerEvents="none" />
    </KeyboardAvoidingView>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  wrap:  { flex: 1, backgroundColor: theme.surface },
  // Bottom padding clears the decorative wave so the last control is reachable.
  scroll: { padding: 28, paddingBottom: 190, flexGrow: 1, justifyContent: 'center' },
  brandRing: { width: 132, height: 132, borderRadius: 66, backgroundColor: '#FFFFFF',
               alignSelf: 'center', alignItems: 'center', justifyContent: 'center',
               marginBottom: 18, overflow: 'hidden',
               shadowColor: '#000', shadowOpacity: 0.15, shadowRadius: 8,
               shadowOffset: { width: 0, height: 3 }, elevation: 4 },
  brand:  { width: EMBLEM_FILL, height: EMBLEM_FILL },
  linkRow: { flexDirection: 'row', justifyContent: 'space-between', marginTop: 16 },
  link:   { fontSize: 13, fontWeight: '600', color: theme.maroon },
  guestBlock:  { marginTop: 26, paddingTop: 18, borderTopWidth: 1,
                 borderTopColor: theme.border, alignItems: 'center' },
  guestPrompt: { fontSize: 13, color: theme.muted, marginBottom: 6 },
  guestLink:   { fontSize: 14, fontWeight: '700', color: theme.maroon },
  bottomWave:  { position: 'absolute', left: 0, right: 0, bottom: 0, height: 160 },
  title: { fontSize: 28, fontWeight: '800', color: theme.maroon },
  sub:   { fontSize: 14, color: theme.muted, marginBottom: 28 },
  label: { fontSize: 13, fontWeight: '600', color: theme.text, marginBottom: 6 },
  input: { borderWidth: 1, borderColor: theme.border, borderRadius: 10,
           paddingHorizontal: 14, paddingVertical: 12, marginBottom: 18, fontSize: 15 },
  hint:  { fontSize: 11, color: theme.muted, marginTop: 18, lineHeight: 17, textAlign: 'center' },
})
