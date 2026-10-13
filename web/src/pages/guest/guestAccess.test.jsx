import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'

/**
 * GUEST ACCESS — email, then a one-time code, then a session.
 *
 * The property under test is the one the QA pass asked for: knowing an email
 * address must not be enough to get in. The screen must never navigate to the
 * dashboard on the strength of the lookup alone, and the token must only be
 * stored after a code has been verified.
 */

const accessFn   = vi.fn()
const verifyFn   = vi.fn()
const registerFn = vi.fn()
const navigateFn = vi.fn()

vi.mock('../../api/endpoints', () => ({
  guest: {
    access:   (...a) => accessFn(...a),
    verify:   (...a) => verifyFn(...a),
    register: (...a) => registerFn(...a),
  },
}))
vi.mock('../../api/client', () => ({ errorMessage: (e) => e?.message ?? String(e) }))
vi.mock('../../assets/logo.jpg', () => ({ default: 'logo.jpg' }))

vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual('react-router-dom')
  return { ...actual, useNavigate: () => navigateFn }
})

const { default: GuestAccess } = await import('./GuestAccess')

const renderPage = () =>
  render(<MemoryRouter><GuestAccess /></MemoryRouter>)

beforeEach(() => {
  accessFn.mockReset(); verifyFn.mockReset(); registerFn.mockReset(); navigateFn.mockReset()
  localStorage.clear()
})

describe('guest access', () => {
  it('does NOT open a session on the email step alone', async () => {
    accessFn.mockResolvedValue({
      data: { data: { registered: true, verification_required: true, email: 'a@x.com' } },
    })

    renderPage()
    await userEvent.type(screen.getByLabelText(/email address/i), 'a@x.com')
    await userEvent.click(screen.getByRole('button', { name: /continue/i }))

    await screen.findByText(/enter your code/i)

    // The decisive assertions: no navigation, no stored token.
    expect(navigateFn).not.toHaveBeenCalled()
    expect(localStorage.getItem('eunify_guest_token')).toBeNull()
  })

  it('stores the token and enters the dashboard only after the code verifies', async () => {
    accessFn.mockResolvedValue({
      data: { data: { registered: true, verification_required: true, email: 'a@x.com' } },
    })
    verifyFn.mockResolvedValue({ data: { data: { token: 'tok-123' } } })

    renderPage()
    await userEvent.type(screen.getByLabelText(/email address/i), 'a@x.com')
    await userEvent.click(screen.getByRole('button', { name: /continue/i }))
    await screen.findByText(/enter your code/i)

    await userEvent.type(screen.getByLabelText(/verification code/i), 'ABC123')
    await userEvent.click(screen.getByRole('button', { name: /verify and continue/i }))

    await waitFor(() => {
      expect(localStorage.getItem('eunify_guest_token')).toBe('tok-123')
      expect(navigateFn).toHaveBeenCalledWith('/guest/dashboard', { replace: true })
    })
    expect(verifyFn).toHaveBeenCalledWith('a@x.com', 'ABC123')
  })

  it('sends an unknown address to registration, then still requires a code', async () => {
    accessFn.mockResolvedValue({
      data: { data: { registered: false, email: 'new@x.com' } },
    })
    registerFn.mockResolvedValue({
      data: { data: { verification_required: true, email: 'new@x.com' } },
    })

    renderPage()
    await userEvent.type(screen.getByLabelText(/email address/i), 'new@x.com')
    await userEvent.click(screen.getByRole('button', { name: /continue/i }))

    await screen.findByText(/guest registration/i)
    await userEvent.type(screen.getByLabelText(/full name/i), 'New Guest')
    await userEvent.click(screen.getByRole('button', { name: /continue/i }))

    // Registration must not hand out a session either.
    await screen.findByText(/enter your code/i)
    expect(localStorage.getItem('eunify_guest_token')).toBeNull()
    expect(navigateFn).not.toHaveBeenCalled()
  })

  /**
   * THE CODE IS NEVER ON THE SCREEN.
   *
   * These two used to assert the opposite: that a `dev_verification_code` in
   * the response was rendered in a "DEVELOPMENT ONLY" panel. That field is gone
   * from the API - it meant anyone who could post an email address held that
   * address's code - and the code is emailed instead. The assertions are
   * reversed deliberately, and strengthened: even if a response somehow carried
   * a code again, nothing here would display it.
   */
  it('does NOT render a code, even if the API were to return one', async () => {
    accessFn.mockResolvedValue({
      data: { data: { registered: true, email: 'a@x.com', verification_sent: true,
                      dev_verification_code: 'H7K2P9' } },
    })

    renderPage()
    await userEvent.type(screen.getByLabelText(/email address/i), 'a@x.com')
    await userEvent.click(screen.getByRole('button', { name: /continue/i }))

    await screen.findByText(/enter your code/i)
    expect(screen.queryByText('H7K2P9')).toBeNull()
    expect(screen.queryByText(/development only/i)).toBeNull()
    expect(document.body.textContent).not.toContain('H7K2P9')
  })

  it('tells the guest the code was emailed', async () => {
    accessFn.mockResolvedValue({
      data: { data: { registered: true, email: 'a@x.com', verification_sent: true } },
    })

    renderPage()
    await userEvent.type(screen.getByLabelText(/email address/i), 'a@x.com')
    await userEvent.click(screen.getByRole('button', { name: /continue/i }))

    const sent = await screen.findByTestId('code-sent')
    expect(sent.textContent).toMatch(/sent to your email/i)
    expect(sent.textContent).toMatch(/a@x\.com/)
  })

  /** A failed send is reported as a failure, not as a delivered email. */
  it('offers a retry when the email could not be sent', async () => {
    accessFn.mockResolvedValue({
      data: { data: { registered: true, email: 'a@x.com', verification_sent: false,
                      message: 'We could not send the verification code right now.' } },
    })

    renderPage()
    await userEvent.type(screen.getByLabelText(/email address/i), 'a@x.com')
    await userEvent.click(screen.getByRole('button', { name: /continue/i }))

    const failed = await screen.findByTestId('code-not-sent')
    expect(failed.textContent).toMatch(/could not send/i)
    expect(screen.queryByTestId('code-sent')).toBeNull()
    // The verification form is still there, so a resend is possible.
    expect(screen.getByRole('button', { name: /send a new code/i })).toBeTruthy()
    // And no session was handed out.
    expect(localStorage.getItem('eunify_guest_token')).toBeNull()
  })

  it('surfaces a rejected code instead of proceeding', async () => {
    accessFn.mockResolvedValue({ data: { data: { registered: true, email: 'a@x.com' } } })
    verifyFn.mockRejectedValue(new Error('That code is not correct. 4 attempt(s) remaining.'))

    renderPage()
    await userEvent.type(screen.getByLabelText(/email address/i), 'a@x.com')
    await userEvent.click(screen.getByRole('button', { name: /continue/i }))
    await screen.findByText(/enter your code/i)

    await userEvent.type(screen.getByLabelText(/verification code/i), 'WRONGX')
    await userEvent.click(screen.getByRole('button', { name: /verify and continue/i }))

    expect(await screen.findByText(/not correct/i)).toBeTruthy()
    expect(localStorage.getItem('eunify_guest_token')).toBeNull()
  })
})
