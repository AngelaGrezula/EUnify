import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

/**
 * THE EDIT PANEL HAS ONE PHONE FIELD, AND THE ADMINISTRATOR RESET SHOWS A
 * TEMPORARY PASSWORD ONCE.
 *
 * Two separate findings on this screen:
 *
 *   1. "Phone number" appeared twice while editing a user. It was not a
 *      duplicated label: the extra input was a copy of the CREATE form's field,
 *      still bound to `form.contact_number`/setForm. So it showed whatever was
 *      typed into the new-user form (usually blank) instead of the user's own
 *      number, and anything typed into it changed the create form's state and
 *      was never sent by the update request. The field bound to
 *      `editing.contact_number` is the one that saves, and is the one kept.
 *
 *   2. "Reset password" used to issue an emailed code - the same mechanism as
 *      the user's own Forgot Password, which is useless when the user has lost
 *      access to that address. It now issues a temporary password, returned to
 *      the administrator once and NOT emailed. The account can sign in with it
 *      and reach nothing but the change-password screen.
 */

const api = {
  list: vi.fn(),
  reference: vi.fn(),
  update: vi.fn(),
  roles: vi.fn(),
  resetPass: vi.fn(),
}

vi.mock('../../api/endpoints', () => ({
  users: {
    list: (...a) => api.list(...a),
    reference: (...a) => api.reference(...a),
    update: (...a) => api.update(...a),
    roles: (...a) => api.roles(...a),
    resetPass: (...a) => api.resetPass(...a),
    create: vi.fn(),
    remove: vi.fn(),
    status: vi.fn(),
    regenerateActivation: vi.fn(),
    uploadAvatar: vi.fn(),
    deleteAvatar: vi.fn(),
  },
}))

// The avatar fetches a blob through the authenticated route; not under test here.
vi.mock('../../components/Avatar', () => ({
  default: () => <span data-testid="avatar" />,
  avatarChanged: vi.fn(),
}))
vi.mock('../../components/CsvImportPanel', () => ({ default: () => null }))
vi.mock('../../components/Toast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn() }),
}))
vi.mock('../../components/ConfirmDialog', () => ({
  useConfirm: () => vi.fn().mockResolvedValue(true),
}))

const { default: UserAccounts } = await import('./UserAccounts')

const theUser = {
  user_id: 7,
  full_name: 'Maria Santos',
  first_name: 'Maria',
  last_name: 'Santos',
  email: 'maria.santos@mseuf.edu.ph',
  employee_number: 'E1234',
  student_number: null,
  contact_number: '09171234567',
  account_type: 'Faculty',
  account_status: 'Active',
  roles: ['Participant'],
  has_avatar: false,
  department: null,
}

const show = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <UserAccounts />
  </QueryClientProvider>)

/** The edit panel, found by its heading, so the create form is never matched. */
const editPanel = async () => {
  const heading = await screen.findByText('Edit user')
  return heading.closest('form')
}

const openEditor = async () => {
  const user = userEvent.setup()
  show()
  await user.click(await screen.findByRole('button', { name: 'Edit' }))
  return { user, panel: await editPanel() }
}

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
  api.list.mockResolvedValue({ data: { data: [theUser] } })
  api.reference.mockResolvedValue({ data: { data: {
    roles: [{ role_id: 1, role_name: 'Participant' }, { role_id: 2, role_name: 'Organizer' }],
    departments: [],
    classifications: [],
  } } })
  api.update.mockResolvedValue({ data: { data: {} } })
  api.roles.mockResolvedValue({ data: { data: {} } })
})

describe('the duplicate phone field', () => {
  it('shows exactly one phone number input while editing', async () => {
    const { panel } = await openEditor()

    const labels = within(panel).getAllByText('Phone number')
    expect(labels).toHaveLength(1)

    const inputs = within(panel).getAllByPlaceholderText('09XX XXX XXXX')
    expect(inputs).toHaveLength(1)
  })

  it('the surviving field holds the edited user\'s own number', async () => {
    const { panel } = await openEditor()

    expect(within(panel).getByPlaceholderText('09XX XXX XXXX').value).toBe('09171234567')
  })

  it('typing in it is what the update request sends', async () => {
    const { user, panel } = await openEditor()

    const phone = within(panel).getByPlaceholderText('09XX XXX XXXX')
    await user.clear(phone)
    await user.type(phone, '09998887777')
    await user.click(within(panel).getByRole('button', { name: 'Save changes' }))

    await waitFor(() => expect(api.update).toHaveBeenCalled())
    const [id, payload] = api.update.mock.calls.at(-1)
    expect(id).toBe(7)
    expect(payload.contact_number).toBe('09998887777')
  })

  it('does not disturb the create form, whose own phone field is separate', async () => {
    const { user, panel } = await openEditor()

    const phone = within(panel).getByPlaceholderText('09XX XXX XXXX')
    await user.clear(phone)
    await user.type(phone, '09112223333')

    // The create form still has its own, independent field.
    const all = screen.getAllByPlaceholderText('09XX XXX XXXX')
    expect(all).toHaveLength(2)                 // one per panel, never two in one
    const createField = all.find((el) => el !== phone)
    expect(createField.value).toBe('')
  })
})

describe('administrator password reset', () => {
  it('shows the temporary password returned by the server, once', async () => {
    api.resetPass.mockResolvedValue({ data: { data: {
      temporary_password: 'Hq7k-Rm3x-Tp9w-Zb4n',
      must_change_password: true,
      message: 'Give this to Maria Santos in person.',
    } } })

    const user = userEvent.setup()
    show()
    await user.click(await screen.findByRole('button', { name: 'Reset password' }))

    const shown = await screen.findByTestId('temporary-password')
    expect(shown.textContent).toBe('Hq7k-Rm3x-Tp9w-Zb4n')
    const panel = screen.getByTestId('delivery-result')
    expect(panel.textContent).toContain('Give this to Maria Santos in person.')
    expect(panel.textContent).toMatch(/cannot be\s+retrieved again/)

    // Dismissing it is the end of it - nothing re-reads it from anywhere.
    await user.click(screen.getByRole('button', { name: 'Dismiss' }))
    expect(screen.queryByTestId('temporary-password')).toBeNull()
  })

  it('tells the administrator it is for in-person delivery, not email', async () => {
    api.resetPass.mockResolvedValue({ data: { data: {
      temporary_password: 'Hq7k-Rm3x-Tp9w-Zb4n', must_change_password: true, message: 'ok',
    } } })

    const user = userEvent.setup()
    show()
    await user.click(await screen.findByRole('button', { name: 'Reset password' }))
    await screen.findByTestId('temporary-password')

    expect(screen.getByTestId('delivery-result').textContent)
      .toMatch(/not by email or chat/i)
  })

  it('reports a refusal without inventing a password', async () => {
    api.resetPass.mockRejectedValue({
      response: { data: { error: { code: 'FORBIDDEN', message: 'Not permitted.' } } },
    })

    const user = userEvent.setup()
    show()
    await user.click(await screen.findByRole('button', { name: 'Reset password' }))

    expect(await screen.findByText('Reset failed')).toBeTruthy()
    expect(screen.queryByTestId('temporary-password')).toBeNull()
  })

  it('never asks the server for anyone\'s existing password', async () => {
    api.resetPass.mockResolvedValue({ data: { data: {
      temporary_password: 'Hq7k-Rm3x-Tp9w-Zb4n', must_change_password: true, message: 'ok',
    } } })

    const user = userEvent.setup()
    show()
    await user.click(await screen.findByRole('button', { name: 'Reset password' }))
    await screen.findByTestId('temporary-password')

    // One call, carrying nothing but the target id.
    expect(api.resetPass.mock.calls).toEqual([[7]])
  })
})
