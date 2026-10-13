import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { vi } from 'vitest'

/**
 * Brand mark sizing. The header circle and the sign-in brand panel both show
 * the icon-only emblem (no wordmark inside the circle), sized as a share of
 * the circle rather than with fixed padding around a padded image.
 */
vi.mock('../hooks/useAuth', () => ({
  useAuth: () => ({
    user: { name: 'Org User', job_title: 'Organizer', roles: ['Organizer'] },
    logout: vi.fn(), login: vi.fn(), hasRole: (r) => r === 'Organizer',
  }),
}))
vi.mock('../api/endpoints', () => ({
  notifications: {
    list: vi.fn(async () => ({ data: { data: [] } })),
    unreadCount: vi.fn(async () => ({ data: { data: { unread: 0 } } })),
  },
  guest: {
    me: vi.fn(async () => ({ data: { data: { name: 'Guest' } } })),
    logout: vi.fn(),
  },
}))

import AppShell from './AppShell'
import GuestShell from './GuestShell'
import Login from '../pages/auth/Login'

const wrap = (ui) => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <MemoryRouter>{ui}</MemoryRouter>
  </QueryClientProvider>,
)

const headerMark = (container) => {
  const circle = container.querySelector('aside span.rounded-full.bg-white')
  expect(circle).not.toBeNull()
  return circle
}

describe.each([['AppShell', AppShell], ['GuestShell', GuestShell]])('%s header', (_, Shell) => {
  test('the circle holds only the icon-only emblem, enlarged', () => {
    const { container } = wrap(<Shell />)
    const circle = headerMark(container)
    // circle size unchanged
    expect(circle.className).toMatch(/\bw-9\b/)
    expect(circle.className).toMatch(/\bh-9\b/)
    const imgs = circle.querySelectorAll('img')
    expect(imgs).toHaveLength(1)
    expect(imgs[0].getAttribute('src')).toMatch(/eunify_emblem/)
    expect(imgs[0].getAttribute('src')).not.toMatch(/eunify_logo/)
    expect(imgs[0].className).toMatch(/w-\[72%\] h-\[72%\] object-contain/)
    // the name stays as text beside the circle
    expect(circle.nextElementSibling.textContent).toBe('EUnify')
  })
})

test('sign-in brand panel uses the emblem at the same share of its circle', () => {
  const { container } = wrap(<Login />)
  const circle = container.querySelector('div.rounded-full.bg-white')
  expect(circle.className).toMatch(/\bw-40 h-40\b/)
  const img = circle.querySelector('img')
  expect(img.getAttribute('src')).toMatch(/eunify_emblem/)
  expect(img.className).toMatch(/w-\[72%\] h-\[72%\] object-contain/)
  expect(img.className).not.toMatch(/\bp-3\b/)
  // wordmark and form are untouched
  expect(screen.getByAltText('EUnify').getAttribute('src')).toMatch(/text/)
  expect(screen.getByRole('heading', { name: 'Sign in' })).toBeTruthy()
})
