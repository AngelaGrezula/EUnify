import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { readFileSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * AFTER AN ADMINISTRATOR'S TEMPORARY PASSWORD, ONE SCREEN AND NOTHING ELSE.
 *
 * The server is the control: EnsurePasswordChanged refuses every route except
 * change-password (and me/logout/refresh) while must_change_password is set, so
 * a client that ignored the flag would simply collect 403s. This screen exists
 * so the user sees the form instead of an error, and these tests pin:
 *
 *   - the gate is checked BEFORE the role check in App.jsx, so a user with no
 *     role for the page they landed on still gets the form rather than "You do
 *     not have access";
 *   - the screen posts to the SAME /auth/change-password the profile screen
 *     uses - no second endpoint and no second password rule;
 *   - it never offers a way past itself, and it says the session ends, because
 *     changing the password revokes every refresh token including this one.
 */

const changePassword = vi.fn()
const logout = vi.fn()

vi.mock('../../api/endpoints', () => ({
  auth: { changePassword: (...a) => changePassword(...a) },
}))
vi.mock('../../hooks/useAuth', () => ({
  useAuth: () => ({ user: { first_name: 'Maria', must_change_password: true }, logout }),
}))

const { default: ForcedPasswordChange } = await import('./ForcedPasswordChange')

const fill = async (user, values) => {
  await user.type(screen.getByLabelText('Temporary password'), values.current)
  await user.type(screen.getByLabelText('New password'), values.next)
  await user.type(screen.getByLabelText('Confirm new password'), values.next)
}

beforeEach(() => { changePassword.mockReset(); logout.mockReset() })

describe('the forced change screen', () => {
  it('posts to the same change-password endpoint the profile screen uses', async () => {
    changePassword.mockResolvedValue({ data: { data: {} } })
    const user = userEvent.setup()
    render(<ForcedPasswordChange />)

    await fill(user, { current: 'Hq7k-Rm3x-Tp9w-Zb4n', next: 'MyOwnPass1' })
    await user.click(screen.getByRole('button', { name: 'Set my password' }))

    await waitFor(() => expect(changePassword).toHaveBeenCalledTimes(1))
    expect(changePassword.mock.calls[0][0]).toEqual({
      current_password: 'Hq7k-Rm3x-Tp9w-Zb4n',
      password: 'MyOwnPass1',
      password_confirmation: 'MyOwnPass1',
    })
  })

  it('says plainly that the user must sign in again, and ends the session', async () => {
    changePassword.mockResolvedValue({ data: { data: {} } })
    const user = userEvent.setup()
    render(<ForcedPasswordChange />)

    await fill(user, { current: 'Temp-Pass-1234', next: 'MyOwnPass1' })
    await user.click(screen.getByRole('button', { name: 'Set my password' }))

    expect(await screen.findByText('Password changed')).toBeTruthy()
    expect(document.body.textContent).toMatch(/sign in again/i)

    await user.click(screen.getByRole('button', { name: 'Go to sign in' }))
    expect(logout).toHaveBeenCalled()
  })

  it('keeps the form up and shows the server\'s reason when the current password is wrong', async () => {
    changePassword.mockRejectedValue({
      response: { data: { error: { code: 'INVALID_CREDENTIALS',
                                   message: 'Your current password is incorrect.' } } },
    })
    const user = userEvent.setup()
    render(<ForcedPasswordChange />)

    await fill(user, { current: 'Wrong-Pass-0000', next: 'MyOwnPass1' })
    await user.click(screen.getByRole('button', { name: 'Set my password' }))

    expect(await screen.findByRole('alert')).toBeTruthy()
    expect(screen.getByRole('alert').textContent).toContain('Your current password is incorrect.')
    // Still the form, not a success screen.
    expect(screen.getByTestId('forced-password-change')).toBeTruthy()
    expect(screen.queryByText('Password changed')).toBeNull()
  })

  it('offers no way onward except changing the password or signing out', async () => {
    render(<ForcedPasswordChange />)

    const buttons = screen.getAllByRole('button').map((b) => b.textContent.trim())
    expect(buttons).toEqual(['Set my password', 'Sign out instead'])
    // No links out of the screen at all.
    expect(screen.queryAllByRole('link')).toHaveLength(0)
  })

  it('does not display the temporary password it was given', async () => {
    const user = userEvent.setup()
    render(<ForcedPasswordChange />)
    await user.type(screen.getByLabelText('Temporary password'), 'Hq7k-Rm3x-Tp9w-Zb4n')

    expect(document.body.textContent).not.toContain('Hq7k-Rm3x-Tp9w-Zb4n')
    expect(screen.getByLabelText('Temporary password').type).toBe('password')
  })
})

/**
 * The ordering in App.jsx matters and is not observable from this component, so
 * it is asserted over the source - the same approach as noClientCodes.test.js.
 */
describe('the gate in App.jsx', () => {
  const source = readFileSync(
    join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'App.jsx'), 'utf8')

  it('checks must_change_password before the role check', () => {
    const flag = source.indexOf('must_change_password')
    const roleCheck = source.indexOf('do not have access')

    expect(flag).toBeGreaterThan(-1)
    expect(roleCheck).toBeGreaterThan(-1)
    expect(flag).toBeLessThan(roleCheck)
  })

  it('renders the form in place of the page rather than redirecting', () => {
    expect(source).toMatch(/must_change_password\)\s*return\s*<ForcedPasswordChange\s*\/>/)
  })
})
