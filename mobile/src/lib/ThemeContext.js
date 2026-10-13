import React, { createContext, useContext, useEffect, useState } from 'react'
import AsyncStorage from '@react-native-async-storage/async-storage'
import { lightTheme, darkTheme } from './theme'

/**
 * #16 - mobile light/dark mode.
 *
 * Reuses the existing theme tokens: darkTheme has the same keys as lightTheme,
 * so a screen only has to read the palette from here instead of importing the
 * constant. The choice is persisted with AsyncStorage, which is already a
 * dependency - nothing new was added.
 */
const ThemeContext = createContext({ theme: lightTheme, dark: false, toggle: () => {} })

export function ThemeProvider({ children }) {
  const [dark, setDark] = useState(false)

  useEffect(() => {
    AsyncStorage.getItem('eunify_dark')
      .then((v) => { if (v === '1') setDark(true) })
      .catch(() => {})
  }, [])

  const toggle = () => {
    setDark((d) => {
      const next = !d
      AsyncStorage.setItem('eunify_dark', next ? '1' : '0').catch(() => {})
      return next
    })
  }

  return (
    <ThemeContext.Provider value={{ theme: dark ? darkTheme : lightTheme, dark, toggle }}>
      {children}
    </ThemeContext.Provider>
  )
}

export const useTheme = () => useContext(ThemeContext)
