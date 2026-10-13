import React, { useMemo } from 'react'
import { TouchableOpacity } from 'react-native'
import { Pill } from './Ui'
import { useTheme } from '../lib/ThemeContext'
import { resolveParticipationBadges } from '../lib/participationStatus'

/**
 * THE EVENT CARD'S STATUS ROW — ONE RENDERER, BOTH AUDIENCES.
 *
 * The decisions live in lib/participationStatus; this only paints them. Between
 * the two, a guest card and an internal participant card showing the same
 * underlying state are now the same code end to end, rather than two screens
 * that happened to agree until one of them was edited.
 *
 * `tone` is resolved to the EXISTING palette here. The resolver never names a
 * colour, so neither app can introduce one.
 */
const TONES = (theme) => ({
  positive: { bg: theme.green,     color: '#fff' },
  primary:  { bg: theme.maroon,    color: '#fff' },
  gold:     { bg: theme.gold,      color: '#fff' },
  neutral:  { bg: '#fff',          color: theme.maroon },
  muted:    { bg: theme.goldLight, color: theme.maroonDark },
})

/**
 * @param {object} state   The shape lib/participationStatus resolves.
 * @param {object} onPress Handlers by badge key; a badge with no handler
 *                         renders as a plain status rather than a dead button.
 */
export default function ParticipationBadges({ state, onPress = {}, busyKey = null }) {
  const { theme } = useTheme()
  const tones = useMemo(() => TONES(theme), [theme])

  return resolveParticipationBadges(state).map((b) => {
    const tone = tones[b.tone] ?? tones.neutral
    const handler = b.actionable ? onPress[b.key] : null
    const label = busyKey === b.key ? 'WORKING…' : b.label

    const pill = <Pill key={b.key} text={label} bg={tone.bg} color={tone.color} />

    return handler
      ? <TouchableOpacity key={b.key} onPress={handler} disabled={busyKey === b.key}>
          {pill}
        </TouchableOpacity>
      : pill
  })
}
