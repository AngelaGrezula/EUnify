<?php
namespace App\Policies;

use App\Models\{Event, User, EventCollaborator};

/**
 * Resource-level authorization: "may THIS user act on THIS event?"
 *
 * Two-stage model. The role gate (middleware) asks whether a user may attempt
 * an action at all; this policy asks whether they are related to this specific
 * record in a way that permits it.
 */
class EventPolicy
{
    public function view(User $user, Event $event): bool
    {
        if ($user->isAdministrator()) return true;
        if ($event->organizer_id === $user->user_id) return true;
        // An INVITED collaborator may VIEW the event before deciding - they
        // cannot judge an invitation without seeing what it is for. Pending
        // grants viewing only; every mutation policy below still requires an
        // Accepted collaboration, so this opens no write path.
        //
        // This is also why the audience check cannot be relied on here:
        // collaboration is deliberately independent of participant targeting,
        // so an invited person often does NOT match the event's audience.
        if ($this->isInvitedCollaborator($user, $event)) return true;

        // Participants never see drafts.
        if (! $event->isVisibleToParticipants()) return false;

        return match ($event->visibility_type) {
            'Public'          => true,
            // DISCOVERY, NOT ELIGIBILITY. Every recognized institutional
            // account may open the basic details of a published Internal
            // event; targeting decides participate(), the participant lists
            // and notifications, and the clients show a non-matching viewer a
            // read-only "not intended for you" view (can_participate=false).
            'Internal'        => $user->isInstitutionalAccount(),
            'Invitation-Only' => $this->isInvitedAndTargeted($user, $event),
            default           => false,
        };
    }

    public function update(User $user, Event $event): bool
    {
        if (! $event->isEditable()) return false;   // Ongoing events are read-only
        if ($user->isAdministrator()) return true;
        if ($event->organizer_id === $user->user_id) return true;
        return $this->collaboratorCan($user, $event, 'can_edit_event');
    }

    /** Only the MAIN organizer may publish - not a collaborator with edit rights. */
    public function publish(User $user, Event $event): bool
    {
        return $event->organizer_id === $user->user_id || $user->isAdministrator();
    }

    /**
     * PARTICIPANT ELIGIBILITY - "is this event actually FOR this person?"
     *
     * Deliberately separate from view(). Seeing an event (calendar awareness,
     * a collaboration invitation) never implies being one of its participants.
     * Collaboration is NOT consulted here at all: an accepted collaborator who
     * is not in the target audience is still not a participant, so they cannot
     * register, check in or answer the survey as one.
     *
     * This rule was previously duplicated inside EventResource. It lives here
     * now so the flag the client renders and the gate the API enforces can
     * never drift apart.
     */
    public function participate(User $user, Event $event): bool
    {
        // The people running the event are always able to take part in it.
        if ((int) $event->organizer_id === (int) $user->user_id) return true;
        if ($user->isAdministrator()) return true;

        // Participation is a Participant-role action.
        if (! $user->hasRole('Participant')) return false;

        /**
         * INVITATION-ONLY: A VALID INVITATION AND THE TARGETING.
         *
         * The invitation is required; selected targeting narrows it further
         * (OR within a dimension, AND across). Empty targeting adds nothing,
         * and never makes the event open to the uninvited.
         */
        if ($event->visibility_type === 'Invitation-Only') {
            return $this->isInvitedAndTargeted($user, $event);
        }

        /**
         * PUBLIC AND INTERNAL BOTH HONOUR TARGETING.
         *
         * `visibility_type === 'Public'` used to return true here, before any
         * targeting was consulted, so a department- or classification-targeted
         * PUBLIC event was open to everyone with the Participant role and the
         * organizer's targeting silently did nothing.
         *
         * That conflated two different questions. Visibility answers "who may
         * DISCOVER AND READ this event" - and Public still means everyone, in
         * view() below, which is untouched. Targeting answers "who is this
         * event actually FOR", and a public announcement of a CCMS faculty
         * workshop is still a CCMS faculty workshop.
         *
         * Internal keeps exactly the rule it had; Public now runs the same one.
         * A public event with no targeting configured is unaffected, because an
         * empty dimension has never been a filter.
         */
        if ($event->visibility_type === 'Internal' && ! $user->isInstitutionalAccount()) {
            return false;
        }

        return $this->matchesParticipantTargeting($user, $event);
    }

    /**
     * EVENT MANAGEMENT READ ACCESS - the people running the event.
     *
     * Administrator, main organizer, or an invited (Pending/Accepted)
     * collaborator - the same people who get the staff view on the web. Used
     * for data that is about running the event rather than attending it (its
     * activity log, its collaborator list, its non-poster attachments), so
     * widening view() for read-only previews exposes none of it.
     */
    public function viewManagement(User $user, Event $event): bool
    {
        if ($user->isAdministrator()) return true;
        if ((int) $event->organizer_id === (int) $user->user_id) return true;
        return $this->isInvitedCollaborator($user, $event);
    }

    /**
     * MAY THIS VIEWER RECEIVE THE MEETING LINK?
     *
     * For an Online or Hybrid event the link is the way in - holding it is
     * taking part. Both clients already said so ("available once you are
     * registered") but the API sent `meeting_link` to every viewer, so anyone
     * who could merely SEE a targeted public event could read it straight out
     * of the JSON. Hiding it in the interface was the only thing in the way.
     *
     * The link goes to the people the event is FOR (participate(), which
     * already admits the owner and administrators) and to accepted
     * collaborators, who run the event and edit this field. Seeing the event
     * is not enough; the rest of the public description is unaffected.
     */
    public function viewMeetingLink(User $user, Event $event): bool
    {
        return $this->participate($user, $event)
            || $this->isAcceptedCollaborator($user, $event);
    }

    /**
     * TARGETING IS AND. Every dimension the organizer actually used must
     * match; a dimension left empty is not a filter.
     *
     * Within a dimension any selected value matches (OR); across dimensions
     * every used one must match (AND). Used for participation on every
     * visibility and for discovering an Invitation-Only event; it is NOT a
     * visibility rule for Public or Internal events.
     */
    protected function matchesParticipantTargeting(User $user, Event $event): bool
    {
        $targetClassifications = $event->targetClassifications()
            ->pluck('classifications.classification_id');
        if ($targetClassifications->isNotEmpty()) {
            // The account type counts as a classification - see
            // User::targetingClassificationIds().
            $mine = $user->targetingClassificationIds();
            if ($mine->intersect($targetClassifications)->isEmpty()) return false;
        }

        $targetDepartments = $event->departments()->pluck('departments.department_id');
        if ($targetDepartments->isNotEmpty()
            && ! $targetDepartments->contains($user->department_id)) {
            return false;
        }

        return true;
    }

    /**
     * Configure the Certificate of Participation.
     *
     * Deliberately NOT gated on isEditable(), unlike update(). A certificate is
     * a POST-EVENT artifact: the organizer normally sets it up once attendance
     * is final, which is exactly when the event has reached Completed and
     * update() starts refusing. Requiring an editable event would make the
     * feature unusable for its main case.
     *
     * Same people as update() otherwise - administrator, main organizer, or a
     * collaborator granted can_edit_event - so this widens WHEN, never WHO.
     */
    public function manageCertificate(User $user, Event $event): bool
    {
        if ($user->isAdministrator()) return true;
        if ((int) $event->organizer_id === (int) $user->user_id) return true;
        return $this->collaboratorCan($user, $event, 'can_edit_event');
    }

    public function manageAttendance(User $user, Event $event): bool
    {
        if ($user->isAdministrator()) return true;
        if ($event->organizer_id === $user->user_id) return true;
        return $this->collaboratorCan($user, $event, 'can_manage_attendance');
    }

    public function manageSurvey(User $user, Event $event): bool
    {
        if ($user->isAdministrator()) return true;
        if ($event->organizer_id === $user->user_id) return true;
        return $this->collaboratorCan($user, $event, 'can_manage_survey');
    }

    // ---- EVENT REPORT (Sprint 4) -------------------------------------------
    //
    // Three levels, all built from the existing owner / administrator /
    // collaborator checks - no new permission system:
    //
    //   viewReport     read the report, its history and the PDF
    //                  -> administrator, main organizer, ACCEPTED collaborator
    //                     (the same people the Event Activity listing already
    //                     shows the event to)
    //   manageReport   create the report, request a Gemini draft, edit and save
    //                  -> administrator, main organizer, collaborator granted
    //                     can_edit_event (the same people as manageCertificate:
    //                     a report is written after the event, so this cannot
    //                     require an editable event)
    //   approveReport  finalize (approve), reopen, archive
    //                  -> the MAIN ORGANIZER or an administrator only. The
    //                     organizer has the final say over the report.
    //
    // Participants and guests have none of these. A pending, declined or
    // revoked collaborator has none either.

    public function viewReport(User $user, Event $event): bool
    {
        if ($user->isAdministrator()) return true;
        if ((int) $event->organizer_id === (int) $user->user_id) return true;
        return $this->isAcceptedCollaborator($user, $event);
    }

    public function manageReport(User $user, Event $event): bool
    {
        if ($user->isAdministrator()) return true;
        if ((int) $event->organizer_id === (int) $user->user_id) return true;
        return $this->collaboratorCan($user, $event, 'can_edit_event');
    }

    public function approveReport(User $user, Event $event): bool
    {
        return $user->isAdministrator() || (int) $event->organizer_id === (int) $user->user_id;
    }

    public function delete(User $user, Event $event): bool
    {
        return $event->organizer_id === $user->user_id || $user->isAdministrator();
    }

    /** Permissions apply ONLY when the collaborator has accepted. */
    protected function collaboratorCan(User $user, Event $event, string $permission): bool
    {
        return EventCollaborator::where('event_id', $event->event_id)
            ->where('user_id', $user->user_id)
            ->where('invitation_status', 'Accepted')
            ->where($permission, true)
            ->exists();
    }

    /** Invited and not yet resolved, or already accepted: may VIEW. */
    protected function isInvitedCollaborator(User $user, Event $event): bool
    {
        return EventCollaborator::where('event_id', $event->event_id)
            ->where('user_id', $user->user_id)
            ->whereIn('invitation_status', ['Pending', 'Accepted'])->exists();
    }

    protected function isAcceptedCollaborator(User $user, Event $event): bool
    {
        return EventCollaborator::where('event_id', $event->event_id)
            ->where('user_id', $user->user_id)
            ->where('invitation_status', 'Accepted')->exists();
    }

    /**
     * INVITATION-ONLY AUDIENCE: the existing invitation (any invitation row,
     * as before) AND every selected targeting dimension. Used by view() and
     * participate() alike, and mirrored by Event::scopeAudienceIncludes().
     */
    protected function isInvitedAndTargeted(User $user, Event $event): bool
    {
        return $event->invitations()->where('user_id', $user->user_id)->exists()
            && $this->matchesParticipantTargeting($user, $event);
    }

}
