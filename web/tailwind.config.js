/**
 * EUnify design tokens, taken from the approved screenshot package:
 * deep maroon primary, gold/amber accent, white cards on a light neutral
 * background, generous rounding and soft shadows.
 */
export default {
  content: ['./index.html', './src/**/*.{js,jsx}'],
  darkMode: 'class',
  theme: {
    extend: {
      colors: {
        maroon:   { DEFAULT: '#6B1414', dark: '#4A0E0E', light: '#8B2020', 50: '#FBF3F3' },
        gold:     { DEFAULT: '#C99A2E', light: '#E8C97A', dark: '#A67D1F' },
        neutralbg: '#F4F1EE',
      },
      borderRadius: { card: '12px' },
      boxShadow: { card: '0 1px 3px rgba(0,0,0,0.08), 0 4px 12px rgba(0,0,0,0.05)' },
    },
  },
  plugins: [],
}
