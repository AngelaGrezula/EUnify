import React from 'react'
import { View, ActivityIndicator, Platform } from 'react-native'
import { useSafeAreaInsets } from 'react-native-safe-area-context'
import { createNativeStackNavigator } from '@react-navigation/native-stack'
import { createBottomTabNavigator } from '@react-navigation/bottom-tabs'
import { Text } from 'react-native'
import { useAuth } from '../lib/AuthContext'
import { useGuest } from '../lib/GuestContext'
import { useTheme } from '../lib/ThemeContext'

import WelcomeScreen from '../screens/WelcomeScreen'
import LoginScreen from '../screens/LoginScreen'
import ActivateScreen from '../screens/ActivateScreen'
import ForgotPasswordScreen from '../screens/ForgotPasswordScreen'
import GuestAccessScreen from '../screens/GuestAccessScreen'
import GuestHomeScreen from '../screens/GuestHomeScreen'
import GuestCalendarScreen from '../screens/GuestCalendarScreen'
import GuestNotificationsScreen from '../screens/GuestNotificationsScreen'
import GuestAccountScreen from '../screens/GuestAccountScreen'
import GuestEventDetailsScreen from '../screens/GuestEventDetailsScreen'
import HomeScreen from '../screens/HomeScreen'
import CalendarScreen from '../screens/CalendarScreen'
import NotificationsScreen from '../screens/NotificationsScreen'
import EventDetailsScreen from '../screens/EventDetailsScreen'
import ScannerScreen from '../screens/ScannerScreen'
import CheckInResultScreen from '../screens/CheckInResultScreen'
import SurveyScreen from '../screens/SurveyScreen'
import ProfileScreen from '../screens/ProfileScreen'
import ReportsScreen from '../screens/ReportsScreen'
import ReportViewScreen from '../screens/ReportViewScreen'

const Stack = createNativeStackNavigator()
const Tab   = createBottomTabNavigator()

/**
 * THE TAB BAR'S BOTTOM INSET, ANDROID ONLY.
 *
 * Expo SDK 54 makes Android edge-to-edge unconditionally: the app now draws
 * underneath the system navigation bar. The tab bars below set a fixed height
 * and paddingBottom, and a fixed value REPLACES the inset React Navigation
 * would otherwise add, so the bottom of the bar - labels and tap targets - sat
 * under the system buttons. On SDK 51 the window ended above that bar and the
 * inset was 0, so adding it back reproduces the layout exactly as it was.
 * iOS has always laid out this way and is left unchanged.
 */
function useAndroidBottomInset() {
  const insets = useSafeAreaInsets()
  return Platform.OS === 'android' ? insets.bottom : 0
}

/** Bottom tabs: Home · Calendar · Notifications, matching the approved design. */
function Tabs() {
  const { theme } = useTheme()
  const bottomInset = useAndroidBottomInset()
  return (
    <Tab.Navigator
      screenOptions={{
        headerShown: false,
        tabBarActiveTintColor: '#FFFFFF',
        tabBarInactiveTintColor: 'rgba(255,255,255,0.55)',
        // #17 - clearer bottom navigation: labels always visible, taller bar,
        // and the inset respected so Android gesture bars do not overlap it.
        tabBarStyle: { backgroundColor: theme.maroon, borderTopWidth: 0, height: 70 + bottomInset, paddingBottom: 10 + bottomInset, paddingTop: 6 },
        tabBarLabelStyle: { fontSize: 11, fontWeight: '700' },
      }}>
      <Tab.Screen name="Home" component={HomeScreen}
        options={{ tabBarIcon: ({ color }) => <Text style={{ color, fontSize: 18 }}>⌂</Text> }} />
      <Tab.Screen name="Calendar" component={CalendarScreen}
        options={{ tabBarIcon: ({ color }) => <Text style={{ color, fontSize: 18 }}>▦</Text> }} />
      <Tab.Screen name="Notifications" component={NotificationsScreen}
        options={{ tabBarIcon: ({ color }) => <Text style={{ color, fontSize: 18 }}>◔</Text> }} />
    </Tab.Navigator>
  )
}

/**
 * Guest bottom tabs.
 *
 * THE SAME THREE TABS AS THE PARTICIPANT: Home · Calendar · Notifications, with
 * the same maroon bar, the same 70pt height, the same always-visible labels and
 * the same tints - because a guest is using EUnify, not a cut-down version of it.
 *
 * ACCOUNT IS NOT A TAB. It used to be a fourth one, on the reasoning that a
 * guest had no other route to their profile. That reasoning was wrong: the
 * participant reaches their profile from the TOP-RIGHT AVATAR in the header,
 * and the guest header already carries the same avatar in the same place. So
 * the fourth tab was not filling a gap, it was a second way in that the
 * participant does not have - and it made the two bottom bars different shapes.
 * GuestAccount is now a STACK screen, exactly as Profile is for the participant,
 * and the header avatar pushes it.
 */
function GuestTabs() {
  const { theme } = useTheme()
  const bottomInset = useAndroidBottomInset()
  return (
    <Tab.Navigator
      screenOptions={{
        headerShown: false,
        tabBarActiveTintColor: '#FFFFFF',
        tabBarInactiveTintColor: 'rgba(255,255,255,0.55)',
        tabBarStyle: { backgroundColor: theme.maroon, borderTopWidth: 0, height: 70 + bottomInset, paddingBottom: 10 + bottomInset, paddingTop: 6 },
        tabBarLabelStyle: { fontSize: 11, fontWeight: '700' },
      }}>
      <Tab.Screen name="Home" component={GuestHomeScreen}
        options={{ tabBarIcon: ({ color }) => <Text style={{ color, fontSize: 18 }}>⌂</Text> }} />
      <Tab.Screen name="Calendar" component={GuestCalendarScreen}
        options={{ tabBarIcon: ({ color }) => <Text style={{ color, fontSize: 18 }}>▦</Text> }} />
      <Tab.Screen name="Notifications" component={GuestNotificationsScreen}
        options={{ tabBarIcon: ({ color }) => <Text style={{ color, fontSize: 18 }}>◔</Text> }} />
    </Tab.Navigator>
  )
}

export default function RootNavigator() {
  const { user, loading } = useAuth()
  /**
   * THE GUEST AREA IS SELECTED BY THE GUEST TOKEN, not merely by the absence of
   * a university user.
   *
   * It used to sit unconditionally inside the unauthenticated stack, which
   * meant navigation had no idea whether a guest session existed. When a
   * session ended - the token expired, the server revoked it, or the guest
   * pressed Sign out - GuestContext cleared its state and the app carried on
   * showing the guest screens with nothing in them: the header fell back to
   * "Guest" and the account screen showed a column of dashes. Sign out looked
   * broken for the same reason; it did revoke the token, but nothing moved the
   * guest off the screen.
   *
   * Keying the stack on the token makes "no session" mean "signed out", once,
   * for every way a session can end.
   */
  const { token: guestToken, loading: guestLoading } = useGuest()
  // The static `theme` import was removed when navigation moved to
  // ThemeContext; this component still referenced it, which crashed the app
  // with "Property 'theme' doesn't exist".
  const { theme } = useTheme()

  // Wait for BOTH sessions to be read back before choosing a stack, so a guest
  // returning to the app does not see the Welcome screen flash by before their
  // restored session is recognised.
  if (loading || guestLoading) return (
    <View style={{ flex: 1, justifyContent: 'center', alignItems: 'center' }}>
      <ActivityIndicator size="large" color={theme.maroon} />
    </View>
  )

  return (
    <Stack.Navigator screenOptions={{ headerShown: false }}>
      {!user && guestToken ? (
        /* A VERIFIED GUEST SESSION. Its own area, with the same four-area shape
           as the participant one rather than a single flat screen. The entry
           screens are absent here: a signed-in guest has nothing to do on
           Welcome, and their way out is Sign out, which ends the session and
           returns this navigator to the branch below. */
        <>
          <Stack.Screen name="GuestTabs" component={GuestTabs} />
          {/* The guest's profile, reached from the header avatar - the same
              shape as the participant's Profile stack screen below, so both
              audiences get to their account the same way. */}
          <Stack.Screen name="GuestAccount" component={GuestAccountScreen} />
          <Stack.Screen name="GuestEventDetails" component={GuestEventDetailsScreen} />
          {/* THE SAME PARTICIPANT-SIDE SCANNER, registered here so a guest can
              reach it. It is the participant scanner in both stacks: the
              organizer displays a rotating QR and the person scans it for
              THEIR OWN attendance. The request carries no participant
              identifier at all, so the screen cannot record anyone else - the
              server resolves the guest from their own session. No organizer
              scanning capability exists anywhere in this app. */}
          <Stack.Screen name="Scanner" component={ScannerScreen}
                        initialParams={{ guest: true }} />
          <Stack.Screen name="CheckInResult" component={CheckInResultScreen}
                        initialParams={{ guest: true }} />
          {/* The SAME survey screen the participant stack uses, told it is
              serving a guest. One form, one set of rules. */}
          <Stack.Screen name="GuestSurvey" component={SurveyScreen}
                        initialParams={{ guest: true }} />
        </>
      ) : !user ? (
        <>
          <Stack.Screen name="Welcome" component={WelcomeScreen} />
          <Stack.Screen name="Login" component={LoginScreen} />
          <Stack.Screen name="Activate" component={ActivateScreen} />
          <Stack.Screen name="ForgotPassword" component={ForgotPasswordScreen} />
          <Stack.Screen name="GuestAccess" component={GuestAccessScreen} />
        </>
      ) : (
        <>
          <Stack.Screen name="Tabs" component={Tabs} />
          <Stack.Screen name="EventDetails" component={EventDetailsScreen} />
          {/* The scanner reads the code the ORGANIZER is displaying. */}
          <Stack.Screen name="Scanner" component={ScannerScreen} />
          <Stack.Screen name="CheckInResult" component={CheckInResultScreen} />
          <Stack.Screen name="Survey" component={SurveyScreen} />
          <Stack.Screen name="Profile" component={ProfileScreen} />
          {/* Read-only event reports for organizers (Sprint 4), reached from
              Profile. Authoring and approval are on the web. */}
          <Stack.Screen name="Reports" component={ReportsScreen} />
          <Stack.Screen name="ReportView" component={ReportViewScreen} />
        </>
      )}
    </Stack.Navigator>
  )
}
