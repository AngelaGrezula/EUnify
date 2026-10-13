import React, { useMemo, useEffect, useState } from 'react'
import { View, Text, ScrollView, StyleSheet, TouchableOpacity , Image } from 'react-native'
import { useAuth } from '../lib/AuthContext'
import { useTheme } from '../lib/ThemeContext'
import { UserAvatar } from '../components/Ui'
import { attendance } from '../api/endpoints'
import { Button, Card } from '../components/Ui'

/**
 * My Profile.
 * Institutional fields are LOCKED - they are administrator-managed, matching
 * the approved design where each row carries a padlock.
 */
export default function ProfileScreen({ navigation }) {
  const { theme, dark, toggle } = useTheme()
  const s = useMemo(() => makeStyles(theme), [theme])

  const { user, logout } = useAuth()
  /**
   * ATTENDANCE HISTORY, A PAGE AT A TIME.
   *
   * It used to fetch the newest 100 records and draw ten of them, with no way
   * to see the rest. It now asks the server for ten at a time (newest first)
   * and "Show more" fetches the next page, so a long history is neither
   * downloaded whole nor cut off.
   */
  const [history, setHistory] = useState([])
  const [histMeta, setHistMeta] = useState(null)
  const [histState, setHistState] = useState('loading')   // loading | ready | error | more
  const loadHistory = async (page) => {
    setHistState(page === 1 ? 'loading' : 'more')
    try {
      const { data } = await attendance.history(page, 10)
      setHistory((prev) => page === 1 ? data.data : [...prev, ...data.data])
      setHistMeta(data.meta ?? null)
      setHistState('ready')
    } catch { setHistState('error') }
  }

  useEffect(() => { loadHistory(1) }, [])
  const canLoadMore = histMeta && histMeta.current_page < histMeta.last_page
  const fmtDate = (iso) => iso ? new Date(iso).toLocaleDateString(undefined,
    { month: 'short', day: 'numeric', year: 'numeric' }) : null

  const Locked = ({ icon, label, value }) => (
    <View style={s.row}>
      <Text style={s.icon}>{icon}</Text>
      <Text style={s.rowText}>{label}: {value || '—'}</Text>
      <Text style={s.lock}>🔒</Text>
    </View>
  )

  return (
    <ScrollView style={{ flex: 1, backgroundColor: theme.surface }}>
      {/* 5 - the Back CONTAINER itself sits top-left, in its own row above the
          centred profile block. It is not a left-aligned child of a centred box. */}
      <View style={s.backRow}>
        <TouchableOpacity onPress={() => navigation.goBack()} style={s.backBtn}
                          hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}>
          <Text style={s.back}>‹ Back</Text>
        </TouchableOpacity>
      </View>

      <View style={s.header}>
        <Text style={s.title}>My Profile</Text>
        {/* The real uploaded picture, falling back to the initial. */}
        <View style={s.avatar}><UserAvatar size={72} /></View>
        <Text style={s.name}>{user?.full_name}</Text>
        {/* 4 - ROLE information only; job_title is not a role, and every
            assigned role is shown. */}
        <Text style={s.role}>{(user?.roles ?? []).join(', ') || 'No role assigned'}</Text>
      </View>

      <View style={{ padding: 16 }}>
        <Text style={s.section}>Information List</Text>
        <Card>
          <Text style={s.cardTitle}>Personal Details</Text>
          <Locked icon="🪪" label="ID" value={user?.employee_number || user?.student_number} />
          <Locked icon="✉️" label="Email" value={user?.email} />
          <Locked icon="📞" label="Contact" value={user?.contact_number} />
          <Text style={s.note}>Locked fields are managed by your administrator.</Text>
        </Card>

        <Card>
          <Text style={s.cardTitle}>Attendance History</Text>
          {histState === 'loading' && <Text style={s.note}>Loading your attendance…</Text>}
          {histState === 'error' && history.length === 0 && (
            <>
              <Text style={s.note}>Your attendance history could not be loaded.</Text>
              <Button title="Try again" variant="outline" onPress={() => loadHistory(1)} />
            </>
          )}
          {histState !== 'loading' && histState !== 'error' && history.length === 0 && (
            <Text style={s.note}>No attendance records yet.</Text>
          )}
          {history.map((h) => (
            <View key={h.attendance_id} style={s.histRow}>
              <View style={{ flex: 1 }}>
                <Text style={s.histTitle}>{h.event_title}</Text>
                <Text style={s.note}>
                  {h.session_name}
                  {fmtDate(h.check_in_time ?? h.session_start) ? `  ·  ${fmtDate(h.check_in_time ?? h.session_start)}` : ''}
                </Text>
              </View>
              <Text style={[s.status,
                { color: h.attendance_status === 'Present' ? theme.green : theme.gold }]}>
                {h.attendance_status}
              </Text>
            </View>
          ))}
          {histMeta && history.length > 0 && (
            <Text style={s.note}>Showing {history.length} of {histMeta.total}</Text>
          )}
          {histState === 'error' && history.length > 0 && (
            <Text style={s.note}>More records could not be loaded. Tap to try again.</Text>
          )}
          {canLoadMore && (
            <Button title={histState === 'more' ? 'Loading…' : 'Show more'} variant="outline"
                    disabled={histState === 'more'}
                    onPress={() => loadHistory(histMeta.current_page + 1)} />
          )}
        </Card>

        {/* #16 - theme toggle, persisted locally. */}
        <Card>
          <Text style={s.cardTitle}>Appearance</Text>
          <TouchableOpacity onPress={toggle}
            style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between',
                     paddingVertical: 8 }}>
            <Text style={{ fontSize: 13, color: theme.text }}>Dark mode</Text>
            <View style={{ width: 46, height: 26, borderRadius: 13, padding: 3,
                           backgroundColor: dark ? theme.green : '#CFC7C1' }}>
              <View style={{ width: 20, height: 20, borderRadius: 10, backgroundColor: theme.surface,
                             marginLeft: dark ? 20 : 0 }} />
            </View>
          </TouchableOpacity>
          <Text style={s.note}>Your choice is remembered on this device.</Text>
        </Card>

        {/* EVENT REPORTS - organizers and administrators only, read-only here.
            The server decides which reports each user may see. */}
        {(user?.roles ?? []).some((r) => r === 'Organizer' || r === 'Administrator') && (
          <Card>
            <Text style={s.cardTitle}>Event Reports</Text>
            <Text style={s.note}>
              View the reports for events you run. Writing and approving reports is done on the web portal.
            </Text>
            <Button title="Open report library" variant="outline" onPress={() => navigation.navigate('Reports')} />
          </Card>
        )}

        <Card>
          <Text style={s.cardTitle}>Security</Text>
          <Text style={s.note}>
            Change your password on the EUnify web portal. Signing out here ends this
            device's session only.
          </Text>
        </Card>

        <Button title="Sign out" variant="outline" onPress={logout} />
      </View>
    </ScrollView>
  )
}

// Styles are built from the ACTIVE theme so dark mode reaches this screen.
const makeStyles = (theme) => StyleSheet.create({
  header:   { backgroundColor: theme.maroon, paddingTop: 4, paddingBottom: 30,
              borderBottomLeftRadius: 28, borderBottomRightRadius: 28, alignItems: 'center' },
  back:     { color: '#fff', fontSize: 15, fontWeight: '700' },
  title:    { color: '#fff', fontSize: 20, fontWeight: '800', marginBottom: 14 },
  avatar:   { width: 88, height: 88, borderRadius: 44, borderWidth: 3, borderColor: '#fff',
              alignItems: 'center', justifyContent: 'center', overflow: 'hidden',
              alignItems: 'center', justifyContent: 'center', backgroundColor: theme.maroonDark },
  avatarText:{ color: '#fff', fontSize: 28, fontWeight: '800' },
  name:     { color: '#fff', fontSize: 20, fontWeight: '800', marginTop: 12 },
  role:     { color: 'rgba(255,255,255,0.8)', fontSize: 13, marginTop: 2 },
  section:  { fontSize: 18, fontWeight: '800', color: theme.text, marginBottom: 12 },
  backRow:  { width: '100%', alignItems: 'flex-start', backgroundColor: theme.maroon,
              paddingHorizontal: 6, paddingTop: 44 },
  backBtn:  { paddingVertical: 10, paddingHorizontal: 12, minHeight: 44, justifyContent: 'center' },
  backText: { fontSize: 15, fontWeight: '700', color: theme.maroon },
  cardTitle:{ fontSize: 14, fontWeight: '800', color: theme.maroon, marginBottom: 10 },
  row:      { flexDirection: 'row', alignItems: 'center', paddingVertical: 8,
              borderBottomWidth: 1, borderBottomColor: theme.border },
  icon:     { fontSize: 15, marginRight: 10 },
  rowText:  { flex: 1, fontSize: 13, color: theme.text },
  lock:     { fontSize: 12, opacity: 0.4 },
  note:     { fontSize: 11, color: theme.muted, marginTop: 8, lineHeight: 17 },
  histRow:  { flexDirection: 'row', alignItems: 'center', paddingVertical: 8,
              borderBottomWidth: 1, borderBottomColor: theme.border },
  histTitle:{ fontSize: 13, fontWeight: '600', color: theme.text },
  status:   { fontSize: 12, fontWeight: '800' },
})
