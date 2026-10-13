/** Design tokens taken from the approved mobile screenshots. */
export const lightTheme = {
  maroon:      '#6B1414',
  maroonDark:  '#4A0E0E',
  maroonLight: '#8B2020',
  gold:        '#C99A2E',
  goldLight:   '#E8C97A',
  bg:          '#FFFFFF',
  surface:     '#F7F5F3',
  text:        '#241B18',
  muted:       '#6E625C',
  green:       '#2F7D46',
  red:         '#A32020',
  border:      '#E5E0DC',
  radius:      12,
}

/**
 * #16 - dark palette. Same token NAMES as the light theme, so every existing
 * `theme.x` reference keeps working; only the values change. No second theme
 * architecture.
 */
export const darkTheme = {
  ...lightTheme,
  maroon:      '#8B2020',
  maroonDark:  '#6B1414',
  maroonLight: '#A33131',
  bg:          '#17120F',
  surface:     '#1C1613',
  text:        '#EDE7E3',
  muted:       '#A2938B',
  border:      '#3A2E28',
}

// Backwards-compatible default export: screens that import { theme } directly
// keep the light palette until they are switched to useTheme().
export const theme = lightTheme
