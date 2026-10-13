import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, act } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

/**
 * PUBLISH / DELETE / CANCEL ASK IN A CENTRED MODAL, ONE AT A TIME.
 *
 * These confirmations used to be full-width inline panels rendered from
 * independent booleans - EventForm had one each for Publish, Cancel and Put on
 * hold, and EventLifecycleActions had its own for Delete / Cancel / Hold /
 * Resume / Complete. Pressing two actions left two panels stacked down the page
 * with the form still live underneath.
 *
 * Pinned here:
 *   - each action opens the shared modal, with a backdrop
 *   - no inline confirmation panel is left anywhere
 *   - only ONE dialog can exist, and the newest replaces the previous one
 *   - dismissing sends nothing; confirming runs the existing request
 */

const api = { status: vi.fn(async () => ({ data: { data: { event_id: 12, event_status: 'Cancelled' } } })),
              remove: vi.fn(async () => ({})) }
vi.mock('../api/endpoints', () => ({ events: new Proxy({}, { get: (_, k) => (...a) => api[k](...a) }) }))
vi.mock('../api/client', () => ({ errorMessage: (e) => String(e?.message ?? e), default: {} }))
const toast = { success: vi.fn(), error: vi.fn() }
vi.mock('./Toast', () => ({ useToast: () => toast }))

const { ConfirmProvider, useConfirm } = await import('./ConfirmDialog')
const { default: EventLifecycleActions } = await import('./EventLifecycleActions')

const show = (status) => render(
  <ConfirmProvider>
    <EventLifecycleActions saved={{ event_id: 12, event_status: status }}
                           onChanged={vi.fn()} onError={vi.fn()} navigate={vi.fn()} />
  </ConfirmProvider>)

const dialog = () => screen.queryByTestId('confirm-dialog')

beforeEach(() => { api.status.mockClear(); api.remove.mockClear(); toast.success.mockClear() })

describe('lifecycle confirmations are modals', () => {
  it('Delete opens ONE centred modal with a backdrop, and no inline panel', async () => {
    show('Draft')
    await userEvent.setup().click(screen.getByRole('button', { name: /delete draft/i }))

    const d = dialog()
    expect(d).toBeTruthy()
    expect(d.className).toMatch(/fixed/)            // overlay, not in the page flow
    expect(d.className).toMatch(/bg-black/)         // with a backdrop
    expect(screen.getByRole('dialog')).toBeTruthy()
    expect(screen.getByText('Delete this draft event?')).toBeTruthy()
    expect(screen.getAllByTestId('confirm-dialog')).toHaveLength(1)
    expect(api.remove).not.toHaveBeenCalled()       // asking is not doing
  })

  it('Cancel Event opens a modal whose dismiss button says Keep event', async () => {
    show('Published')
    await userEvent.setup().click(screen.getByRole('button', { name: /cancel event/i }))

    expect(screen.getByText('Cancel this event?')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Keep event' })).toBeTruthy()
    expect(api.status).not.toHaveBeenCalled()
  })

  it('dismissing performs NO action', async () => {
    const user = userEvent.setup()
    show('Draft')
    await user.click(screen.getByRole('button', { name: /delete draft/i }))
    await user.click(screen.getByRole('button', { name: 'Keep event' }))

    await waitFor(() => expect(dialog()).toBeNull())
    expect(api.remove).not.toHaveBeenCalled()
    expect(api.status).not.toHaveBeenCalled()
  })

  it('confirming runs the EXISTING delete request, once', async () => {
    const user = userEvent.setup()
    show('Draft')
    await user.click(screen.getByRole('button', { name: /delete draft/i }))
    await user.click(screen.getByRole('button', { name: 'Delete event' }))

    await waitFor(() => expect(api.remove).toHaveBeenCalledWith(12))
    expect(api.remove).toHaveBeenCalledTimes(1)
    expect(dialog()).toBeNull()
  })

  it('confirming a cancellation uses the EXISTING status endpoint', async () => {
    const user = userEvent.setup()
    show('Published')
    await user.click(screen.getByRole('button', { name: /cancel event/i }))
    await user.click(screen.getByRole('button', { name: 'Cancel event' }))

    await waitFor(() => expect(api.status).toHaveBeenCalledWith(12, 'Cancelled'))
    expect(api.status).toHaveBeenCalledTimes(1)
  })

  it('Put On Hold is confirmed too, and uses the existing status endpoint', async () => {
    const user = userEvent.setup()
    show('Published')
    await user.click(screen.getByRole('button', { name: /put on hold/i }))
    expect(screen.getByText('Put this event on hold?')).toBeTruthy()
    await user.click(screen.getByRole('button', { name: 'Put on hold' }))

    await waitFor(() => expect(api.status).toHaveBeenCalledWith(12, 'On-Hold'))
  })
})

/**
 * ONE ACTIVE CONFIRMATION, LATEST WINS.
 *
 * Tested on the provider itself, because that is where the guarantee lives: the
 * open dialog is a single piece of state, so no caller can add a second one.
 */
describe('only one confirmation can be active', () => {
  let ask
  const Harness = () => { ask = useConfirm(); return null }
  const mount = () => render(<ConfirmProvider><Harness /></ConfirmProvider>)

  it('a second request REPLACES the first, and the first resolves false', async () => {
    mount()

    let firstAnswer
    await act(async () => {
      ask({ title: 'Delete this draft event?', confirmLabel: 'Delete event' })
        .then((a) => { firstAnswer = a })
    })
    expect(screen.getByText('Delete this draft event?')).toBeTruthy()

    await act(async () => { ask({ title: 'Publish this event?', confirmLabel: 'Publish event' }) })

    // Exactly one dialog, and it is the newest.
    expect(screen.getAllByTestId('confirm-dialog')).toHaveLength(1)
    expect(screen.getByText('Publish this event?')).toBeTruthy()
    expect(screen.queryByText('Delete this draft event?')).toBeNull()
    // The superseded caller is told "no", so it does nothing. Before this it
    // was never resolved at all and its await hung for the life of the page.
    expect(firstAnswer).toBe(false)
  })

  it('never stacks, through a chain of three different actions', async () => {
    mount()
    for (const title of ['Delete this draft event?', 'Publish this event?', 'Cancel this event?']) {
      await act(async () => { ask({ title }) })
      expect(screen.getAllByTestId('confirm-dialog')).toHaveLength(1)
      expect(screen.getByText(title)).toBeTruthy()
    }
    expect(screen.queryByText('Delete this draft event?')).toBeNull()
    expect(screen.queryByText('Publish this event?')).toBeNull()
  })

  it('the dismiss label defaults to Cancel when none is given', async () => {
    mount()
    await act(async () => { ask({ title: 'Save this draft?' }) })
    expect(screen.getByRole('button', { name: 'Cancel' })).toBeTruthy()
  })

  it('Escape dismisses and answers false', async () => {
    mount()
    let answer
    await act(async () => { ask({ title: 'Delete this draft event?' }).then((a) => { answer = a }) })
    await act(async () => { await userEvent.setup().keyboard('{Escape}') })

    await waitFor(() => expect(dialog()).toBeNull())
    expect(answer).toBe(false)
  })
})
