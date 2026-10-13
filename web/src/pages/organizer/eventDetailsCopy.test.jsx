import { describe, it, expect, vi, beforeEach, beforeAll } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { readFileSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * EVENT DETAILS: THE OUTDATED COPY, AND THE POSTER THAT LOOKED STALE.
 *
 * Two of this pass's findings live in EventForm.jsx.
 *
 * THE COPY. Two explanatory lines on the Details tab no longer described the
 * system:
 *   - "Narrative Report: available in its own tab ..." - removed. The tab, the
 *     workspace and the whole reporting workflow are untouched; only the
 *     sentence is gone.
 *   - "Guests are added by name only ..." - replaced. External participants
 *     have required an email address since the email-only verification pass,
 *     and they are managed from the Attendance tab.
 *
 * THE POSTER. Uploading a poster APPENDS - FileStorageService allows a series
 * of them on purpose, and the guest poster route already serves
 * latest('attachment_id'). The participant panel, though, opened at index 0 of
 * the append-ordered list: the OLDEST poster. A freshly uploaded poster was
 * already on the page, several positions along, and it read as an upload that
 * had not taken effect. No cache, no delay, no storage configuration involved.
 */

const downloadAttachment = vi.fn()
// Partial: EventForm.jsx pulls in most of the screen, so only the one call
// under test is replaced and every other endpoint stays as it is.
vi.mock('../../api/endpoints', async (importOriginal) => {
  const actual = await importOriginal()
  return { ...actual, events: { ...actual.events, downloadAttachment: (...a) => downloadAttachment(...a) } }
})

const { ParticipantPoster } = await import('./EventForm')

const source = readFileSync(
  join(dirname(fileURLToPath(import.meta.url)), 'EventForm.jsx'), 'utf8')

beforeAll(() => {
  URL.createObjectURL = vi.fn((blob) => 'blob:' + (blob?.name ?? 'x'))
  URL.revokeObjectURL = vi.fn()
})

const poster = (id, name) => ({
  attachment_id: id, purpose: 'poster', original_filename: name,
  file_size_bytes: 1024, mime_type: 'image/png',
})

beforeEach(() => {
  downloadAttachment.mockReset()
  downloadAttachment.mockImplementation((id) =>
    Promise.resolve({ data: Object.assign(new Blob(['x']), { name: 'poster-' + id }) }))
})

describe('the poster a participant is shown', () => {
  it('is the most recently uploaded one, not the first', async () => {
    // Stored in upload order, as the API returns them.
    render(<ParticipantPoster saved={{ attachments: [
      poster(11, 'draft.png'), poster(12, 'revised.png'), poster(13, 'final.png'),
    ] }} />)

    await waitFor(() => expect(downloadAttachment).toHaveBeenCalled())
    expect(downloadAttachment.mock.calls[0]).toEqual([13])
    expect(screen.getByText('1 / 3')).toBeTruthy()
  })

  it('still lets the older posters be reached, in newest-first order', async () => {
    const user = userEvent.setup()
    render(<ParticipantPoster saved={{ attachments: [
      poster(11, 'draft.png'), poster(12, 'revised.png'), poster(13, 'final.png'),
    ] }} />)

    await waitFor(() => expect(downloadAttachment).toHaveBeenCalled())

    const next = screen.getAllByRole('button').find((b) => /next|›|→/i.test(b.textContent))
      ?? screen.getAllByRole('button').at(-1)
    await user.click(next)

    await waitFor(() => expect(downloadAttachment).toHaveBeenCalledTimes(2))
    expect(downloadAttachment.mock.calls[1]).toEqual([12])
  })

  it('ignores documents that are not posters', async () => {
    render(<ParticipantPoster saved={{ attachments: [
      { attachment_id: 40, purpose: 'budget_document', original_filename: 'budget.xlsx' },
      poster(12, 'poster.png'),
      { attachment_id: 99, purpose: 'general', original_filename: 'notes.pdf' },
    ] }} />)

    await waitFor(() => expect(downloadAttachment).toHaveBeenCalled())
    expect(downloadAttachment.mock.calls).toEqual([[12]])
  })

  it('shows a neutral empty state when the event has no poster', () => {
    render(<ParticipantPoster saved={{ attachments: [] }} />)

    expect(screen.getByText('No poster available')).toBeTruthy()
    expect(downloadAttachment).not.toHaveBeenCalled()
  })

  it('does not reorder the stored attachments it was given', async () => {
    const attachments = [poster(11, 'a.png'), poster(13, 'c.png'), poster(12, 'b.png')]
    render(<ParticipantPoster saved={{ attachments } }/>)

    await waitFor(() => expect(downloadAttachment).toHaveBeenCalled())
    expect(attachments.map((a) => a.attachment_id)).toEqual([11, 13, 12])
  })

  it('fetches through the authenticated download route, with no public URL', () => {
    expect(source).toMatch(/events\.downloadAttachment\(/)
    expect(source).not.toMatch(/localhost|127\.0\.0\.1/)
  })
})

describe('the Details tab copy', () => {
  it('no longer carries the Narrative Report sentence', () => {
    expect(source).not.toMatch(/available in its own tab/i)
    expect(source).not.toMatch(/Narrative Report:\s*available/i)
  })

  it('keeps the Narrative Report tab and its workflow', () => {
    expect(source).toContain("'Narrative Report'")
    expect(source).toMatch(/STAFF_TABS\s*=\s*\[[^\]]*'Narrative Report'/)
  })

  it('no longer says external participants are added by name only', () => {
    expect(source).not.toMatch(/added by name only/i)
  })

  it('carries the replacement wording exactly', () => {
    // Written across two source lines, so compare with whitespace collapsed.
    const flat = source.replace(/\s+/g, ' ')
    expect(flat).toContain(
      'External participants do not receive institutional accounts. '
      + 'Add and manage them from the Attendance tab after saving the event.')
  })
})
