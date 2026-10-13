import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

/**
 * EXPOSING THE DEV SERVER THROUGH A TUNNEL, WITHOUT PUTTING THE TUNNEL IN THE
 * SOURCE.
 *
 * Vite refuses a request whose Host header it does not recognise, so a public
 * tunnel hostname has to be listed. The hostname is temporary - a Cloudflare
 * quick tunnel gets a new one every run - so it is read from the environment
 * instead of being written here:
 *
 *     Windows   set VITE_DEV_ALLOWED_HOSTS=something.trycloudflare.com && npm run dev
 *     macOS     VITE_DEV_ALLOWED_HOSTS=something.trycloudflare.com npm run dev
 *
 * Several may be given, separated by commas. With the variable unset the dev
 * server behaves exactly as it always has (localhost only), so this is
 * reversible by simply not setting it.
 *
 * Allowing ALL hosts is deliberately not done: that accepts any Host header,
 * including one an attacker chooses. Only the names given below are accepted.
 */
const allowedHosts = (process.env.VITE_DEV_ALLOWED_HOSTS ?? '')
  .split(',')
  .map((h) => h.trim())
  .filter(Boolean)

export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
    ...(allowedHosts.length ? { allowedHosts } : {}),
    /**
     * THE SAME-ORIGIN API PATH. Every API call the app makes is relative
     * ('/api/v1/...'), so it arrives here and is forwarded to Laravel. That is
     * what makes the app work unchanged through a tunnel: the browser only ever
     * talks to the origin it loaded the page from, which means no cross-origin
     * request, no CORS preflight, and no address that only exists on the
     * developer's machine.
     */
    proxy: {
      '/api': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },

          '/app': {
      target: 'ws://127.0.0.1:8080',
      changeOrigin: true,
      ws: true,
    },
  },
  }, // closes server
  // Test-only. The dev server and production build are unaffected.
  test: { environment: 'jsdom', globals: true, include: ['src/**/*.test.{js,jsx}'] },
})
