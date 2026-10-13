<?php
namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class EventResource extends JsonResource
{
    /**
     * Does this user qualify as a target participant?
     *
     * The rule itself now lives in EventPolicy::participate(), which is the
     * same gate ParticipationController enforces on register. It used to be
     * reimplemented here, which meant the flag the client rendered and the
     * permission the API applied were two separate pieces of code that could
     * disagree - and did, because register() only ever checked view().
     *
     * Note what is NOT consulted: collaboration. Being a collaborator is an
     * event-management grant, never participant eligibility.
     */
    protected function viewerMayParticipate($user): bool
    {
        return $user->can('participate', $this->resource);
    }

    public function toArray($request): array
    {
        $viewer = $request->user();
        // Asked once and reused below: the listing renders this resource per
        // event, and participate() runs its own queries.
        $mayParticipate = $viewer ? $this->viewerMayParticipate($viewer) : false;

        return [
            'event_id'        => $this->event_id,
            'title'           => $this->title,
            'description'     => $this->description,
            'speakers'        => $this->speakers,
            'event_mode'      => $this->event_mode,
            'venue'           => $this->whenLoaded('venue', fn () => $this->venue ? [
                'venue_id'   => $this->venue->venue_id,
                'venue_name' => $this->venue->venue_name,
            ] : null),
            'venue_text'      => $this->venue_text,
            // The link is the way IN to an Online/Hybrid event, so it goes to
            // the people the event is for and to the people running it - see
            // EventPolicy::viewMeetingLink. A viewer who can only SEE the event
            // gets null, and both clients already hide the row when it is empty.
            'meeting_link'    => ($viewer && ($mayParticipate || $viewer->can('viewMeetingLink', $this->resource)))
                                 ? $this->meeting_link : null,
            'start_datetime'  => $this->start_datetime?->toIso8601String(),
            'end_datetime'    => $this->end_datetime?->toIso8601String(),
            'category'        => $this->whenLoaded('category', fn () => $this->category?->category_name),
            // #5 - the form needs the ID to re-select the category when a draft
            // is reopened. 'category' is a display NAME, so reading
            // category.category_id from it always yielded undefined and the
            // picker silently cleared on every save/reload.
            // The VIEWER's own collaboration on this event, so the client can
            // show Accept/Decline while pending and enforce view-only before
            // acceptance. Null when the viewer is not a collaborator.
            'my_collaboration' => $this->when(
                $request->user() !== null,
                fn () => optional(
                    $this->collaborators()
                        ->where('user_id', $request->user()->user_id)
                        ->whereIn('invitation_status', ['Pending','Accepted'])
                        ->first()
                )?->only(['event_collaborator_id','invitation_status',
                          'can_edit_event','can_manage_attendance','can_manage_survey'])
            ),
            // F - CALENDAR VISIBILITY IS NOT ELIGIBILITY.
            // A broader calendar may surface an event the viewer is not part
            // of. can_participate says whether they may actually register,
            // check in or answer the survey; the client locks the event when
            // this is false instead of offering workflows that would 403.
            'can_participate' => $mayParticipate,
            'is_owner'        => $request->user()
                                 && (int) $this->organizer_id === (int) $request->user()->user_id,
            // MAIN-ORGANIZER LIFECYCLE AUTHORITY - publish / save draft / put
            // on hold / cancel. Mirrors EventPolicy::publish exactly, so the
            // buttons the client shows are the actions the API will accept.
            // True for the event OWNER and for an Administrator; an accepted
            // collaborator gets FALSE no matter which permissions they hold,
            // because lifecycle is ownership, not an editing grant.
            'can_manage_lifecycle' => $request->user()
                                 ? $request->user()->can('publish', $this->resource)
                                 : false,
            'has_collaborators' => $this->whenLoaded('collaborators',
                                     fn () => $this->collaborators->isNotEmpty()),
            'category_id'     => $this->category_id,
            'venue_id'        => $this->venue_id,
            'organizer'       => $this->whenLoaded('organizer', fn () => $this->organizer?->full_name),
            'visibility_type' => $this->visibility_type,
            'event_status'    => $this->event_status,
            'enable_registration'         => (bool) $this->enable_registration,
            'registration_start'          => $this->registration_start?->toIso8601String(),
            'registration_end'            => $this->registration_end?->toIso8601String(),
            'participant_limit'           => $this->participant_limit,
            'allow_external_participants' => (bool) $this->allow_external_participants,
            'enable_attendance'           => (bool) $this->enable_attendance,
            'enable_surveys'              => (bool) $this->enable_surveys,
            'enable_certificates'         => (bool) $this->enable_certificates,
            // THE VIEWER'S CERTIFICATE STATE, AS CertificateService DECIDED IT.
            //
            // Absent unless a caller attached it, so listings that do not need
            // it pay nothing - the evaluation is four queries per event and
            // there is no reason an organizer's listing should run them.
            //
            // The shape is CertificateService::evaluate()'s own return value
            // (enabled / eligible / requirements / satisfied / missing), passed
            // through untouched. A client renders this; it never recomputes it,
            // because the requirement matrix is independently configurable and
            // only the server knows which requirements are switched on.
            'certificate'                 => $this->whenNotNull($this->certificate_state),
            // Whether THIS viewer's attendance was recorded, by the same
            // Present/Late rule the certificate uses. Absent unless a caller
            // attached it. null means attendance does not apply to this event,
            // which a client must be able to tell from "did not attend".
            'my_attended'                 => $this->when(
                                                array_key_exists('my_attended', $this->resource->getAttributes()),
                                                fn () => $this->my_attended === null ? null : (bool) $this->my_attended),
            'registered_count'            => $this->when(isset($this->registrations_count), $this->registrations_count),
            // B3 - whether the CURRENT viewer is registered, so a client can
            // switch its Register / Cancel Registration control immediately.
            'is_registered'               => $this->when(isset($this->my_registration_count),
                                                fn () => (bool) $this->my_registration_count),
            // IS REGISTRATION OPEN RIGHT NOW? EventService's own predicate:
            // registration enabled, the event in a registerable status
            // (Published or Ongoing), the opening time reached and the closing
            // time not passed. The event's lifecycle is not a shortcut for the
            // window - an event already under way still registers people while
            // the organizer's period is open. A client shows Register on this
            // and nothing else - `can_participate` and `can_cancel_registration`
            // answer different questions and were standing in for it.
            'registration_open'           => \App\Services\EventService::registrationWindowBlockReason($this->resource) === null,
            // WHETHER CANCELLING IS STILL ALLOWED, decided by the one rule in
            // EventService. A client offering Cancel Registration after the
            // event has started, or after the registration window closed, was
            // offering an action the server refuses - and the web client had
            // its own copy of the rule, which had already drifted from this one.
            'can_cancel_registration'     => \App\Services\EventService::cancellationBlockReason($this->resource) === null,
            'departments'                 => $this->whenLoaded('departments', fn () => $this->departments->pluck('department_name')),
            'target_classifications'      => $this->whenLoaded('targetClassifications', fn () => $this->targetClassifications->pluck('classification_name')),
            // Id lists so the event form can rehydrate its pickers on edit.
            'department_id_list'          => $this->whenLoaded('departments', fn () => $this->departments->pluck('department_id')),
            'target_classification_id_list' => $this->whenLoaded('targetClassifications', fn () => $this->targetClassifications->pluck('classification_id')),
            'program_items'               => $this->whenLoaded('programItems', fn () => $this->programItems->map(fn ($p) => [
                'program_item_id' => $p->program_item_id,
                'start_time'      => $p->start_time,
                'end_time'        => $p->end_time,
                'activity_name'   => $p->activity_name,
                'speaker_name'    => $p->speaker_name,
            ])),
            // Attachments are metadata only; the file itself is fetched through
            // a policy-checked download route, never a public URL.
            //
            // A viewer who is not running the event sees the participant-facing
            // ones (the poster) only - the same rule the download route applies
            // - so a read-only preview does not list internal documents such as
            // the budget file by name. EventPolicy::viewManagement.
            'attachments'                 => $this->whenLoaded('attachments', fn () => $this->attachments
                ->filter(fn ($a) => $a->isPublicToParticipants()
                    || ($viewer && $viewer->can('viewManagement', $this->resource)))
                ->values()->map(fn ($a) => [
                'attachment_id'     => $a->attachment_id,
                'purpose'           => $a->purpose,
                'original_filename' => $a->original_filename,
                'file_size_bytes'   => $a->file_size_bytes,
            ])),
            'published_at'    => $this->published_at?->toIso8601String(),
        ];
    }
}
