import { describe, it, expect } from 'vitest'
import { resolveEventPermissions, isLockedForViewer } from './eventPermissions'

/**
 * ISSUE 1 - event lifecycle authority.
 *
 * The rule under test: lifecycle (publish / save draft / put on hold / cancel)
 * belongs to the MAIN ORGANIZER and to an ADMINISTRATOR, and to nobody else.
 * A collaborator never gets it, however many permissions they were granted.
 */

const ADMIN     = { isAdmin: true,  isStaff: true }
const ORGANIZER = { isAdmin: false, isStaff: true }
const PARTICIPANT = { isAdmin: false, isStaff: false }

/** A saved event as the API returns it. */
const event = (over = {}) => ({
  event_id: 12,
  event_status: 'Draft',
  is_owner: false,
  can_manage_lifecycle: false,
  my_collaboration: null,
  ...over,
})

describe('administrator - behaviour must be unchanged', () => {
  it('has lifecycle authority when creating an event', () => {
    const p = resolveEventPermissions({ saved: null, isNew: true, ...ADMIN })
    expect(p.canManageLifecycle).toBe(true)
    expect(p.readOnly).toBe(false)
  })

  it('has lifecycle authority on an event owned by someone else', () => {
    const p = resolveEventPermissions({
      saved: event({ is_owner: false, can_manage_lifecycle: true }),
      isNew: false, ...ADMIN,
    })
    expect(p.canManageLifecycle).toBe(true)
    expect(p.canManageCollaborators).toBe(true)
  })

  it('still edits a published event', () => {
    const p = resolveEventPermissions({
      saved: event({ event_status: 'Published', can_manage_lifecycle: true }),
      isNew: false, ...ADMIN,
    })
    expect(p.canManageLifecycle).toBe(true)
    expect(p.readOnly).toBe(false)
  })
})

describe('main organizer', () => {
  // THE REGRESSION. Nothing is saved yet, so is_owner cannot exist - but the
  // creator IS the main organizer. This returned false before the fix, which
  // collapsed the action bar to a single SAVE CHANGES button.
  it('has lifecycle authority while CREATING their own event', () => {
    const p = resolveEventPermissions({ saved: null, isNew: true, ...ORGANIZER })
    expect(p.canManageLifecycle).toBe(true)
    expect(p.readOnly).toBe(false)
  })

  it('has lifecycle authority when EDITING an event they own', () => {
    const p = resolveEventPermissions({
      saved: event({ is_owner: true, can_manage_lifecycle: true }),
      isNew: false, ...ORGANIZER,
    })
    expect(p.canManageLifecycle).toBe(true)
    expect(p.canManageCollaborators).toBe(true)
    expect(p.canEditDetails).toBe(true)
  })

  it('matches administrator authority exactly on its own event', () => {
    const own = event({ is_owner: true, can_manage_lifecycle: true })
    const asOrganizer = resolveEventPermissions({ saved: own, isNew: false, ...ORGANIZER })
    const asAdmin     = resolveEventPermissions({ saved: own, isNew: false, ...ADMIN })
    expect(asOrganizer.canManageLifecycle).toBe(asAdmin.canManageLifecycle)
    expect(asOrganizer.readOnly).toBe(asAdmin.readOnly)
  })

  it('falls back to is_owner when the response predates can_manage_lifecycle', () => {
    const { can_manage_lifecycle, ...legacy } = event({ is_owner: true })
    const p = resolveEventPermissions({ saved: legacy, isNew: false, ...ORGANIZER })
    expect(p.canManageLifecycle).toBe(true)
  })
})

describe('collaborator only - never gets lifecycle authority', () => {
  const accepted = (grants) => event({
    is_owner: false,
    can_manage_lifecycle: false,
    my_collaboration: { invitation_status: 'Accepted', ...grants },
  })

  it('is denied lifecycle even with every collaborator permission granted', () => {
    const p = resolveEventPermissions({
      saved: accepted({ can_edit_event: true, can_manage_attendance: true, can_manage_survey: true }),
      isNew: false, ...ORGANIZER,
    })
    expect(p.canManageLifecycle).toBe(false)
    expect(p.canManageCollaborators).toBe(false)
    expect(p.asCollaborator).toBe(true)
  })

  it('keeps the granted capabilities it does have', () => {
    const p = resolveEventPermissions({
      saved: accepted({ can_edit_event: true, can_manage_attendance: true, can_manage_survey: false }),
      isNew: false, ...ORGANIZER,
    })
    expect(p.canEditDetails).toBe(true)
    expect(p.attendReadOnly).toBe(false)
    expect(p.surveyReadOnly).toBe(true)
  })

  // Permissions are independent: survey-only must not lock the Survey tab.
  it('granted survey management only still writes the Survey tab', () => {
    const p = resolveEventPermissions({
      saved: accepted({ can_edit_event: false, can_manage_attendance: false, can_manage_survey: true }),
      isNew: false, ...ORGANIZER,
    })
    expect(p.surveyReadOnly).toBe(false)
    expect(p.readOnly).toBe(true)       // Details stays locked
    expect(p.canManageLifecycle).toBe(false)
  })

  it('is read-only everywhere while the invitation is still pending', () => {
    const p = resolveEventPermissions({
      saved: event({ my_collaboration: { invitation_status: 'Pending', can_edit_event: true } }),
      isNew: false, ...ORGANIZER,
    })
    expect(p.pendingCollaborator).toBe(true)
    expect(p.readOnly).toBe(true)
    expect(p.canManageLifecycle).toBe(false)
  })

  // An owner is never demoted by a stray collaboration row on their own event.
  it('does not demote an owner who also has a collaboration row', () => {
    const p = resolveEventPermissions({
      saved: event({ is_owner: true, can_manage_lifecycle: true,
                     my_collaboration: { invitation_status: 'Accepted', can_edit_event: false } }),
      isNew: false, ...ORGANIZER,
    })
    expect(p.canManageLifecycle).toBe(true)
    expect(p.asCollaborator).toBe(false)
  })
})

describe('collaborator save action - issue 1', () => {
  const grantedCollaborator = (grants) => event({
    is_owner: false, can_manage_lifecycle: false,
    my_collaboration: { invitation_status: 'Accepted', ...grants },
  })

  // THE REGRESSION. A collaborator granted edit rights but WITHOUT the global
  // Organizer role got the read-only participant view, so no Save rendered.
  it('lets a granted collaborator edit and save even without the Organizer role', () => {
    const p = resolveEventPermissions({
      saved: grantedCollaborator({ can_edit_event: true }),
      isNew: false, isAdmin: false, isStaff: false,
    })
    expect(p.isEventStaff).toBe(true)
    expect(p.canEditDetails).toBe(true)
    expect(p.readOnly).toBe(false)          // Save is enabled
    expect(p.canManageLifecycle).toBe(false) // but still no ownership
  })

  it('does not let a collaborator WITHOUT edit permission save details', () => {
    const p = resolveEventPermissions({
      saved: grantedCollaborator({ can_edit_event: false, can_manage_attendance: true }),
      isNew: false, isAdmin: false, isStaff: false,
    })
    expect(p.canEditDetails).toBe(false)
    expect(p.readOnly).toBe(true)
    expect(p.canManageLifecycle).toBe(false)
    // The grant they DO hold still works.
    expect(p.attendReadOnly).toBe(false)
  })

  it('gives a collaborator no staff access at all without any grant', () => {
    const p = resolveEventPermissions({
      saved: grantedCollaborator({}),
      isNew: false, isAdmin: false, isStaff: false,
    })
    expect(p.isEventStaff).toBe(false)
    expect(p.readOnly).toBe(true)
  })

  it('does not promote a pending collaborator', () => {
    const p = resolveEventPermissions({
      saved: event({ my_collaboration: { invitation_status: 'Pending', can_edit_event: true } }),
      isNew: false, isAdmin: false, isStaff: false,
    })
    expect(p.pendingCollaborator).toBe(true)
    expect(p.readOnly).toBe(true)
    expect(p.canManageLifecycle).toBe(false)
  })

  it('leaves owner and administrator lifecycle authority untouched', () => {
    const owner = resolveEventPermissions({
      saved: event({ is_owner: true, can_manage_lifecycle: true }),
      isNew: false, isAdmin: false, isStaff: true,
    })
    const admin = resolveEventPermissions({
      saved: event({ can_manage_lifecycle: true }),
      isNew: false, isAdmin: true, isStaff: true,
    })
    expect(owner.canManageLifecycle).toBe(true)
    expect(admin.canManageLifecycle).toBe(true)
  })
})

describe('status and role locks', () => {
  it('locks a plain participant (no collaboration) out of editing', () => {
    const p = resolveEventPermissions({
      saved: event({ event_status: 'Published' }), isNew: false, ...PARTICIPANT,
    })
    expect(p.baseLocked).toBe(true)
    expect(p.readOnly).toBe(true)
  })

  it.each(['Ongoing', 'Completed', 'Cancelled', 'Archived'])(
    'makes a %s event read-only even for the owner', (event_status) => {
      const p = resolveEventPermissions({
        saved: event({ event_status, is_owner: true, can_manage_lifecycle: true }),
        isNew: false, ...ORGANIZER,
      })
      expect(p.readOnly).toBe(true)
    })

  it.each(['Draft', 'Published', 'On-Hold'])(
    'keeps a %s event editable for the owner', (event_status) => {
      const p = resolveEventPermissions({
        saved: event({ event_status, is_owner: true, can_manage_lifecycle: true }),
        isNew: false, ...ORGANIZER,
      })
      expect(p.readOnly).toBe(false)
    })
})

/**
 * ISSUE 2 - AN UNRELATED ORGANIZER GETS THE READ-ONLY VIEW.
 *
 * Holding the Organizer role globally is not a relationship to a particular
 * event. isEventStaff used to be `isStaff || hasCollaboratorGrant`, so any
 * organizer opening anybody's event got the full staff-side form: every tab,
 * the collaborators section, the action bar. None of it worked - the backend
 * policies refuse an unrelated organizer on every mutation - so the screen
 * offered controls that could only ever fail.
 *
 * The staff screen now needs an actual relationship to THIS event: creating
 * it, owning it, being an administrator, or holding an invitation on it.
 *
 * These assert the UI half. The API half is enforced by EventPolicy and is
 * covered in tests/Feature/PublicTargetingAndOrganizerAccessTest.php.
 */
describe('an organizer with no relationship to the event', () => {
  /** Owned by somebody else, no collaboration, no lifecycle authority. */
  const unrelated = (over = {}) => resolveEventPermissions({
    saved: event({ event_status: 'Draft', is_owner: false,
                   can_manage_lifecycle: false, my_collaboration: null, ...over }),
    isNew: false, ...ORGANIZER,
  })

  it('does not get the staff-side screen', () => {
    expect(unrelated().isEventStaff).toBe(false)
  })

  it('gets exactly the read-only shape a plain participant gets', () => {
    const organizer = unrelated()
    const participant = resolveEventPermissions({
      saved: event({ event_status: 'Draft' }), isNew: false, ...PARTICIPANT,
    })

    expect(organizer.isEventStaff).toBe(participant.isEventStaff)
    expect(organizer.baseLocked).toBe(participant.baseLocked)
    expect(organizer.readOnly).toBe(participant.readOnly)
    expect(organizer.flowReadOnly).toBe(participant.flowReadOnly)
    expect(organizer.surveyReadOnly).toBe(participant.surveyReadOnly)
    expect(organizer.attendReadOnly).toBe(participant.attendReadOnly)
  })

  it('has no management capability of any kind', () => {
    const p = unrelated()

    expect(p.baseLocked).toBe(true)
    expect(p.readOnly).toBe(true)
    expect(p.flowReadOnly).toBe(true)
    expect(p.surveyReadOnly).toBe(true)
    expect(p.attendReadOnly).toBe(true)
    expect(p.canManageLifecycle).toBe(false)
    expect(p.canManageCollaborators).toBe(false)
    expect(p.isOwner).toBe(false)
    expect(p.isOwnerOrAdmin).toBe(false)
  })

  it.each(['Draft', 'Published', 'On-Hold', 'Ongoing', 'Completed', 'Cancelled'])(
    'stays read-only on a %s event', (event_status) => {
      const p = unrelated({ event_status })
      expect(p.isEventStaff).toBe(false)
      expect(p.readOnly).toBe(true)
    })

  /**
   * A public event is readable by everyone. That has never been a management
   * grant, and the resolver does not consult visibility at all - which is the
   * point. Asserted so a future change cannot quietly make it one.
   */
  it('is not promoted by the event being public', () => {
    const p = unrelated({ visibility_type: 'Public' })

    expect(p.isEventStaff).toBe(false)
    expect(p.canManageLifecycle).toBe(false)
  })

  it('is not promoted by a declined or revoked collaboration', () => {
    for (const invitation_status of ['Declined', 'Revoked']) {
      const p = unrelated({ my_collaboration: { invitation_status, can_edit_event: true } })
      expect(p.readOnly, invitation_status).toBe(true)
      expect(p.canManageLifecycle, invitation_status).toBe(false)
    }
  })
})

describe('the people who KEEP their access - no regression', () => {
  it('the owner still gets the staff screen and lifecycle authority', () => {
    const p = resolveEventPermissions({
      saved: event({ is_owner: true, can_manage_lifecycle: true }),
      isNew: false, ...ORGANIZER,
    })

    expect(p.isEventStaff).toBe(true)
    expect(p.readOnly).toBe(false)
    expect(p.canManageLifecycle).toBe(true)
    expect(p.canManageCollaborators).toBe(true)
  })

  it('an administrator still gets it on an event they do not own', () => {
    const p = resolveEventPermissions({
      saved: event({ is_owner: false, can_manage_lifecycle: true }),
      isNew: false, ...ADMIN,
    })

    expect(p.isEventStaff).toBe(true)
    expect(p.readOnly).toBe(false)
    expect(p.canManageLifecycle).toBe(true)
  })

  it('an accepted collaborator with a grant still gets it, with no Organizer role', () => {
    const p = resolveEventPermissions({
      saved: event({ my_collaboration: {
        invitation_status: 'Accepted', can_edit_event: true,
        can_manage_attendance: false, can_manage_survey: false } }),
      isNew: false, ...PARTICIPANT,
    })

    expect(p.isEventStaff).toBe(true)
    expect(p.readOnly).toBe(false)
    expect(p.canManageLifecycle).toBe(false)   // still never lifecycle
  })

  it('an organizer CREATING an event is its owner-to-be', () => {
    const p = resolveEventPermissions({ saved: null, isNew: true, ...ORGANIZER })

    expect(p.isEventStaff).toBe(true)
    expect(p.readOnly).toBe(false)
    expect(p.canManageLifecycle).toBe(true)
  })

  /**
   * A PENDING invitee keeps the locked staff layout they have always had, so
   * they can see what they are being asked to join before deciding. Every
   * control stays locked by pendingCollaborator.
   */
  it('a pending collaborator still sees the locked staff layout', () => {
    const p = resolveEventPermissions({
      saved: event({ my_collaboration: {
        invitation_status: 'Pending', can_edit_event: true } }),
      isNew: false, ...ORGANIZER,
    })

    expect(p.isEventStaff).toBe(true)
    expect(p.pendingCollaborator).toBe(true)
    expect(p.readOnly).toBe(true)
    expect(p.canManageLifecycle).toBe(false)
  })
})

/**
 * A PUBLIC EVENT ALWAYS OPENS - TARGETING DECIDES WHO JOINS, NOT WHO READS.
 *
 * The card lock predates targeting on public events: back then a Public event
 * was always joinable, so can_participate === false only ever described an
 * Internal event for another group. Once Public honoured targeting, an
 * outsider could see a public card but never open it. Opening is reading;
 * the server still refuses registration, check-in and the survey.
 */
describe('isLockedForViewer - opening an event from its card', () => {
  it('a targeted PUBLIC event opens for a participant it is not for', () => {
    expect(isLockedForViewer({ visibility_type: 'Public', can_participate: false }, false)).toBe(false)
  })

  it('a targeted INTERNAL event stays locked for a participant it is not for', () => {
    expect(isLockedForViewer({ visibility_type: 'Internal', can_participate: false }, false)).toBe(true)
  })

  it('an event the participant may join is never locked', () => {
    expect(isLockedForViewer({ visibility_type: 'Internal', can_participate: true }, false)).toBe(false)
    expect(isLockedForViewer({ visibility_type: 'Public',   can_participate: true }, false)).toBe(false)
  })

  it('a missing flag is not a lock', () => {
    expect(isLockedForViewer({ visibility_type: 'Internal' }, false)).toBe(false)
  })

  it('staff are never locked, as before', () => {
    expect(isLockedForViewer({ visibility_type: 'Internal', can_participate: false }, true)).toBe(false)
  })
})

/**
 * THE UNRELATED ORGANIZER, END TO END ON THE RESOLVER.
 *
 * Holding the Organizer role on a public event they have no relationship to
 * must give exactly the read-only participant layout: no staff screen, every
 * module locked, no lifecycle or collaborator controls - even when the server
 * payload says the event is public and published.
 */
describe('an unrelated organizer on someone else\'s public event', () => {
  const ORGANIZER_ONLY = { isAdmin: false, isStaff: true }
  const strangers = {
    event_id: 9, event_status: 'Published', visibility_type: 'Public',
    is_owner: false, can_manage_lifecycle: false, my_collaboration: null,
    can_participate: false,
  }

  it('gets no management capability at all', () => {
    const p = resolveEventPermissions({ saved: strangers, isNew: false, ...ORGANIZER_ONLY })

    expect(p.isEventStaff).toBe(false)
    expect(p.canManageLifecycle).toBe(false)
    expect(p.canManageCollaborators).toBe(false)
    expect(p.readOnly).toBe(true)
    expect(p.flowReadOnly).toBe(true)
    expect(p.surveyReadOnly).toBe(true)
    expect(p.attendReadOnly).toBe(true)
  })

  it('a declined invitation grants nothing either', () => {
    const p = resolveEventPermissions({
      saved: { ...strangers, my_collaboration: { invitation_status: 'Declined', can_edit_event: true } },
      isNew: false, ...ORGANIZER_ONLY,
    })
    expect(p.canManageLifecycle).toBe(false)
    expect(p.readOnly).toBe(true)
  })
})
