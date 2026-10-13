/**
 * WHO MAY DO WHAT ON AN EVENT FORM.
 *
 * Extracted from EventForm so the rules are one pure function that can be
 * tested directly, instead of a chain of derivations tangled up with render
 * state. The values it returns are exactly the ones the form used before.
 *
 * THE THREE ACTORS - kept genuinely separate:
 *
 *   ADMINISTRATOR   full lifecycle authority on any event. Unchanged.
 *   MAIN ORGANIZER  the event's owner. Same lifecycle authority as an
 *                   administrator, on THEIR OWN event: publish, save draft,
 *                   put on hold, cancel.
 *   COLLABORATOR    only what the main organizer granted them - edit, manage
 *                   attendance, manage survey. NEVER lifecycle.
 *
 * THE BUG THIS FIXES: lifecycle authority was read solely from the saved
 * event's `is_owner` flag. While CREATING an event nothing is saved yet, so
 * `is_owner` was undefined and an Organizer fell through to the collaborator
 * shape of the action bar - a lone SAVE CHANGES button. An Administrator was
 * unaffected because they matched on their role instead, which made the defect
 * look role-based when it was really "ownership is unknown before first save".
 *
 * The person creating an event IS its main organizer: the API sets
 * organizer_id to the creating user (EventService::create). So on a new event
 * a staff user holds owner authority by definition, and on a saved event the
 * server states it through can_manage_lifecycle (EventPolicy::publish).
 */

/** Event statuses whose records may still be edited at all. */
const EDITABLE_STATUSES = ['Draft', 'Published', 'On-Hold']

/**
 * @param {object}  args
 * @param {object|null} args.saved    the saved event from the API, or null while creating
 * @param {boolean} args.isNew        true on /events/new, before the first save
 * @param {boolean} args.isAdmin      viewer holds the Administrator role
 * @param {boolean} args.isStaff      viewer holds Organizer or Administrator
 */
export function resolveEventPermissions({ saved, isNew, isAdmin, isStaff }) {
  const collaboration = saved?.my_collaboration ?? null
  const accepted = collaboration?.invitation_status === 'Accepted'

  // A collaborator whose invitation is still PENDING may inspect the event but
  // must not change anything until they accept. Same for Declined/Revoked.
  // Owners and administrators are unaffected.
  const pendingCollaborator =
    !!collaboration && !accepted && !saved?.is_owner && !isAdmin

  // OWNERSHIP.
  //
  // While creating, the viewer will be the main organizer the moment the event
  // is saved, so staff hold owner authority immediately. Once saved, ownership
  // comes from the server. `can_manage_lifecycle` is the authoritative flag
  // (it mirrors EventPolicy::publish); `is_owner` is the fallback for a
  // response predating that field, so an older cached payload still works.
  const isOwner = isNew ? isStaff : !!saved?.is_owner
  const isOwnerOrAdmin = isOwner || isAdmin

  const collab = accepted ? collaboration : null
  const asCollaborator = !!collab && !isOwnerOrAdmin

  // STAFF-SIDE ACCESS IS PER-EVENT, NOT PURELY PER-ROLE.
  //
  // isStaff answers "does this account hold Organizer/Administrator globally".
  // An accepted collaboration is a per-event grant from the owner and is
  // deliberately independent of role - the backend says so explicitly
  // (EventPolicy::update allows an accepted can_edit_event collaborator with
  // no role condition). Gating the form on the global role alone meant a
  // collaborator who was granted edit rights but does not hold Organizer got
  // the read-only participant view, so the Save action never rendered and the
  // contribution they were invited to make could not be saved.
  //
  // This grants nothing new: it only lets a grant the owner ALREADY made take
  // effect on the screen. Every capability below is still read from that
  // grant, and lifecycle stays owner/admin-only.
  const hasCollaboratorGrant = !!collab
    && (!!collab.can_edit_event || !!collab.can_manage_attendance || !!collab.can_manage_survey)

  /**
   * HOLDING THE ORGANIZER ROLE IS NOT A RELATIONSHIP TO THIS EVENT.
   *
   * `isStaff` answers "does this account hold Organizer or Administrator
   * globally". On its own it was enough to open the full staff-side form, so
   * an organizer who did not own an event, was never invited to collaborate on
   * it and had no other permission still got the editing layout: every tab,
   * the collaborators section, the action bar. None of it worked - the backend
   * policies refuse an unrelated organizer on every mutation - so the screen
   * offered controls that could only ever fail.
   *
   * The staff screen now requires an actual relationship to THIS event:
   *
   *   - creating it     the viewer becomes its main organizer on first save,
   *                     so staff hold owner authority immediately;
   *   - owner or admin  from the server's own is_owner / Administrator role;
   *   - collaborator    any invitation on this event, pending or accepted.
   *                     A PENDING one keeps the locked staff layout it has
   *                     always had, so an invitee can still judge what they
   *                     are being asked to join; pendingCollaborator continues
   *                     to lock every control.
   *
   * An unrelated organizer falls through to the participant read-only view -
   * the same screen an uninvolved participant sees. This GRANTS NOTHING: it
   * stops the interface offering actions the API already refuses, and
   * eligibility to register or attend is a separate question answered by
   * can_participate.
   */
  const relatedToThisEvent = isOwnerOrAdmin || !!collaboration

  const isEventStaff = isNew
    ? isStaff
    : (relatedToThisEvent && (isStaff || hasCollaboratorGrant))

  // Each granted permission stands alone. A collaborator given survey
  // management but not event editing keeps the Survey tab writable.
  const canEditDetails  = !asCollaborator || !!collab.can_edit_event
  const canManageFlow   = !asCollaborator || !!collab.can_edit_event
  const canManageAttend = !asCollaborator || !!collab.can_manage_attendance
  const canManageSurvey = !asCollaborator || !!collab.can_manage_survey

  // LIFECYCLE - publish / save draft / put on hold / cancel.
  // Ownership or administrator, never a collaborator permission.
  const canManageLifecycle = isNew
    ? isOwnerOrAdmin
    : (saved?.can_manage_lifecycle ?? isOwnerOrAdmin)

  const canManageCollaborators = canManageLifecycle

  // BASE LOCK - reasons nothing may change whatever permission is held: the
  // viewer is a participant, their invitation is still pending, or the event's
  // status makes it read-only.
  const baseLocked =
    !isEventStaff ||
    pendingCollaborator ||
    (!!saved && !EDITABLE_STATUSES.includes(saved.event_status))

  return {
    isOwner,
    isOwnerOrAdmin,
    asCollaborator,
    pendingCollaborator,
    canEditDetails,
    canManageFlow,
    canManageAttend,
    canManageSurvey,
    canManageLifecycle,
    canManageCollaborators,
    baseLocked,
    isEventStaff,
    // Per-module locks. Each tab depends ONLY on its own permission.
    readOnly:       baseLocked || !canEditDetails,
    flowReadOnly:   baseLocked || !canManageFlow,
    surveyReadOnly: baseLocked || !canManageSurvey,
    attendReadOnly: baseLocked || !canManageAttend,
  }
}

/**
 * MAY THIS VIEWER OPEN THE EVENT FROM A CARD OR THE CALENDAR?
 *
 * A card is locked (greyed, not clickable) when the event appears for
 * awareness but is not for this viewer. That rule was written when a Public
 * event was always joinable, so `can_participate === false` only ever meant an
 * Internal event aimed at another group.
 *
 * Public events now honour targeting, so a CCMS-only public event reports
 * can_participate === false to a CBA participant - and the old lock made it
 * impossible for them to open at all. But Public means everyone may DISCOVER
 * AND READ it. A public event therefore always opens; the event page shows it
 * read-only with "This event is not open to you", and the server refuses
 * registration, check-in and the survey regardless. Internal keeps its lock.
 *
 * Staff are never locked here, exactly as before.
 */
export function isLockedForViewer(event, isStaff) {
  if (isStaff) return false
  if (event?.visibility_type === 'Public') return false
  return event?.can_participate === false
}

export { EDITABLE_STATUSES }
