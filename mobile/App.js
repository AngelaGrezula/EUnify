import React from 'react'
import { StatusBar } from 'expo-status-bar'
import { NavigationContainer } from '@react-navigation/native'
import { SafeAreaProvider } from 'react-native-safe-area-context'
import { AuthProvider } from './src/lib/AuthContext'
import { GuestProvider } from './src/lib/GuestContext'
import { ThemeProvider } from './src/lib/ThemeContext'
import RootNavigator from './src/navigation/RootNavigator'

export default function App() {
  return (
    <SafeAreaProvider>
      <ThemeProvider>
        <AuthProvider>
        {/* The guest session lives alongside the university one, never inside
            it: different token, different storage key, different identity. */}
        <GuestProvider>
        <NavigationContainer>
          <StatusBar style="dark" />
          <RootNavigator />
        </NavigationContainer>
        </GuestProvider>
        </AuthProvider>
      </ThemeProvider>
    </SafeAreaProvider>
  )
}
