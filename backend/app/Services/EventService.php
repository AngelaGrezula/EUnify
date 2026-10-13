<?php
namespace App\Services;

use App\Models\{Event, EventRegistration, EventCollaborator, User};
use App\Services\AttendanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;

class EventService
{
    public function __construct(
        private ConflictDetectionService $conflicts,
        private NotificationService $notifications,
    ) {}

    /**
     * IS THE EVENT DONE, so a report may be written for it?
     *
     * ONE LIFECYCLE, REUSED. This is the same reading of an event's life the
     * rest of EUnify uses - the stored status, with `end_datetime` as the fact
     * when the status has not caught up (an event left at Ongoing after it
     * finished is still finished). It adds no new state and stores nothing.
     *
     *   Completed / Archived      -> done, report away
     *   Published / Ongoing       -> done only once end_datetime has passed
     *   Draft                     -> never held
     *   On-Hold                   -> paused, not concluded
     *   Cancelled                 -> did not happen; there is nothing to report
     *
     * @return string|null null when a report may be written, else why not
     */
    public static function reportBlockReason(Event $event): ?string
    {
        return match ($event->event_status) {
            'Completed', 'Archived' => null,
            'Draft'     => 'This event is still a draft, so it has not been held yet.',
            'On-Hold'   => 'This event is on hold. A report can be written once it has been held and completed.',
            'Cancelled' => 'This event was cancelled, so there is no event to report on.',
            default     => ($event->end_datetime && now()->greaterThan($event->end_datetime))
                ? null
                : 'This event has not finished yet. A report can be written once it is over.',
        };
    }

    public static function isReportable(Event $event): bool
    {
        return self::reportBlockReason($event) === null;
    }

    public function create(array $data, User $organizer): Event
    {
        return DB::transaction(function () use ($data, $organizer) {
            $event = Event::create([...$data,
                'organizer_id' => $organizer->user_id,
                'event_status' => 'Draft',
            ]);

            $event->departments()->sync($data['department_ids'] ?? []);
            $event->targetClassifications()->sync($data['target_classification_ids'] ?? []);

            ActivityLogger::log('event.created', 'Events', "Created event: {$event->title}",
                $organizer->user_id, 'Event', $event->event_id);

            return $event->fresh(['category','venue','departments','targetClassifications']);
        });
    }

    /**
     * Publish is the hard gate.
     * On save we only WARN about conflicts (a draft holds no venue).
     * Here we BLOCK, because a published event reserves the room.
     */
    public function publish(Event $event): Event
    {
        if ($event->event_status !== 'Draft' && $event->event_status !== 'On-Hold') {
            $this->fail(422, 'INVALID_STATUS', 'Only a draft or on-hold event can be published.');
        }

        if ($event->event_mode !== 'Online' && ! $event->venue_id && ! $event->venue_text) {
            $this->fail(422, 'INCOMPLETE_EVENT', 'A venue is required for on-ground and hybrid events.');
        }
        if ($event->event_mode !== 'On-Ground' && ! $event->meeting_link) {
            $this->fail(422, 'INCOMPLETE_EVENT', 'A meeting link is required for online and hybrid events.');
        }

        // AN IMPOSSIBLE CERTIFICATE CONFIGURATION MUST NOT REACH PARTICIPANTS.
        //
        // Certificate requirements are configurable while the event is a draft,
        // deliberately: an organizer plans "attendance plus the evaluation"
        // before writing the evaluation. Publishing is where that plan becomes a
        // promise, so it is where the promise has to be keepable. Requiring
        // survey completion for an event with no survey would make every
        // participant permanently ineligible, which is why this blocks rather
        // than warns.
        if ($event->enable_certificates) {
            $config = \App\Models\EventCertificate::where('event_id', $event->event_id)->first();

            if ($config && $config->require_survey
                && ! ($event->enable_surveys && $event->surveys()->exists())) {
                $this->fail(422, 'CERTIFICATE_REQUIRES_SURVEY',
                    'This event\'s certificate requires survey completion, but the event has '
                  . 'no survey. Create the event survey, or turn off the survey requirement '
                  . 'in the Certificate tab, before publishing.');
            }
        }

        $result = $this->conflicts->check($event->venue_id, $event->start_datetime, $event->end_datetime, $event->event_id);
        if ($result['has_conflict']) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'SCHEDULE_CONFLICT',
                    'message' => 'Another event is already booked in this venue at that time.',
                    'details' => $result['conflicts'],
                ],
            ], 409));
        }

        $event->update(['event_status' => 'Published', 'published_at' => now()]);

        $this->notifications->notifyEventAudience($event,
            "New event: {$event->title}",
            "{$event->title} has been scheduled for {$event->start_datetime->format('M j, Y g:i A')}.",
            'Announcement');

        ActivityLogger::log('event.published', 'Events', "Published event: {$event->title}",
            auth()->id(), 'Event', $event->event_id);

        return $event->fresh();
    }

    public function changeStatus(Event $event, string $status): Event
    {
        $allowed = [
            'Draft'     => ['Published','Cancelled'],
            'Published' => ['Ongoing','On-Hold','Cancelled'],
            'Ongoing'   => ['Completed','On-Hold'],
            'On-Hold'   => ['Published','Cancelled'],
            'Completed' => ['Archived'],
            'Cancelled' => ['Archived'],
        ];
        if (! in_array($status, $allowed[$event->event_status] ?? [], true)) {
            $this->fail(422, 'INVALID_TRANSITION', "Cannot move an event from {$event->event_status} to {$status}.");
        }
        $event->update(['event_status' => $status]);
        ActivityLogger::log('event.status_changed', 'Events', "Status changed to {$status}",
            auth()->id(), 'Event', $event->event_id);
        return $event->fresh();
    }

    /**
     * Register a participant.
     * Capacity is checked under a row lock: without it, two simultaneous
     * registrations at capacity 50 would both read 49 and both succeed.
     */
    public function register(Event $event, ?int $userId, ?int $externalParticipantId): EventRegistration
    {
        // Exactly one participant. Mirrors the database trigger
        // trg_registration_participant_bi/bu (see the SQL file for why this is a
        // trigger and not a CHECK constraint).
        AttendanceService::assertExactlyOneParticipant($userId, $externalParticipantId);

        return DB::transaction(function () use ($event, $userId, $externalParticipantId) {
            $locked = Event::where('event_id', $event->event_id)->lockForUpdate()->first();

            // THE SHARED WINDOW RULE. Same predicate the API reports as
            // `registration_open`, so the button a client shows and the request
            // the server accepts can no longer disagree. Each reason keeps its
            // own code and message; only NOT_YET_OPEN is new, and it closes a
            // gap where registration_start was stored but never enforced.
            switch (self::registrationWindowBlockReason($locked)) {
                case 'NOT_ENABLED':
                    $this->fail(403, 'REGISTRATION_NOT_ENABLED', 'Registration is not enabled for this event.');
                case 'NOT_OPEN_STATUS':
                    $this->fail(422, 'REGISTRATION_CLOSED', 'This event is not open for registration.');
                case 'NOT_YET_OPEN':
                    $this->fail(422, 'REGISTRATION_NOT_OPEN',
                        'Registration for this event has not opened yet.');
                case 'ENDED':
                    $this->fail(422, 'REGISTRATION_CLOSED', 'The registration period has ended.');
            }

            $existing = EventRegistration::where('event_id', $locked->event_id)
                ->when($userId, fn ($q) => $q->where('user_id', $userId))
                ->when($externalParticipantId, fn ($q) => $q->where('external_participant_id', $externalParticipantId))
                ->first();

            if ($existing && $existing->registration_status === 'Registered') {
                $this->fail(409, 'ALREADY_REGISTERED', 'You are already registered for this event.');
            }

            $remaining = $locked->capacityRemaining();
            if ($remaining !== null && $remaining <= 0) {
                $this->fail(409, 'EVENT_FULL', 'This event has reached its participant limit.');
            }

            if ($existing) {
                // Reactivate a cancelled registration rather than duplicating.
                $existing->update(['registration_status' => 'Registered', 'registered_at' => now(), 'cancelled_at' => null]);
                $registration = $existing;
            } else {
                $registration = EventRegistration::create([
                    'event_id'                => $locked->event_id,
                    'user_id'                 => $userId,
                    'external_participant_id' => $externalParticipantId,
                    'registration_status'     => 'Registered',
                    'registered_at'           => now(),
                ]);
            }

            if ($userId) {
                $this->notifications->send($userId, 'Registration confirmed',
                    "You are registered for {$locked->title}.", 'System', $locked->event_id);
            }

            ActivityLogger::log('event.registered', 'Registration', "Registered for {$locked->title}",
                $userId, 'Event', $locked->event_id);

            return $registration;
        });
    }

    /**
     * Cancel a registration, while it is still legitimate to do so.
     *
     * Refused once the event has started or the registration window has closed:
     * by then the organizer has planned numbers around the list, and freeing a
     * slot nobody can claim helps no one. The row is marked Cancelled rather
     * than deleted, so registration history survives.
     */
    /**
     * IS REGISTRATION CURRENTLY OPEN? null when it is, otherwise why not.
     *
     * THE ONE DEFINITION OF THE REGISTRATION WINDOW. register() enforces it and
     * the API reports it as `registration_open`, so a client can offer Register
     * exactly when the server would accept one, instead of inferring it from a
     * field that means something else.
     *
     * It is pure field arithmetic - no queries - so a listing can report it for
     * every event it returns without cost.
     *
     * registration_start IS CHECKED HERE, AND WAS NOT CHECKED ANYWHERE BEFORE.
     * The column is stored, validated on save and returned by the API, but no
     * server path consulted it: registration was accepted before the organizer
     * said it opened. Only the web client enforced it, locally, which is the
     * same drift in the other direction.
     *
     * CAPACITY IS DELIBERATELY NOT PART OF THIS. A full event has an open
     * window; what it lacks is room, which is a different sentence to show a
     * participant ("Event full", not "Registration closed") and a count the
     * clients already hold. register() still checks it, after the
     * already-registered check, exactly where it always did.
     *
     * THE LIFECYCLE IS NOT A SHORTCUT FOR THE WINDOW. Registration is governed
     * by the period the ORGANIZER configured; the event's status only says
     * whether the event is one people may join at all. An event already under
     * way still accepts registrations while its window is open - walking up to
     * a running event is ordinary - and an event whose window has closed
     * refuses them however early it is.
     *
     * ONE RULE FOR BOTH AUDIENCES. This briefly took an $allowOngoing flag so a
     * guest could register at a running event while an internal participant
     * could not. That was a difference in the RULE rather than in a permission,
     * which is precisely the drift these passes exist to remove: the same event
     * in the same state would have answered two different questions depending
     * on who asked. The registerable statuses are now the same for everyone,
     * and they match the set the guest participation gate has always used.
     * Audience-specific gates (visibility, external participation, invitation,
     * classification targeting) remain where they belong, in the permission
     * checks that run alongside this one.
     */
    public const REGISTERABLE_STATUSES = ['Published', 'Ongoing'];

    public static function registrationWindowBlockReason(Event $event): ?string
    {
        if (! $event->enable_registration) return 'NOT_ENABLED';

        if (! in_array($event->event_status, self::REGISTERABLE_STATUSES, true)) {
            return 'NOT_OPEN_STATUS';
        }

        if ($event->registration_start && now()->lessThan($event->registration_start)) {
            return 'NOT_YET_OPEN';
        }

        if ($event->registration_end && now()->greaterThan($event->registration_end)) {
            return 'ENDED';
        }

        return null;
    }

    /**
     * WHY CANCELLATION IS BLOCKED, OR null WHEN IT IS ALLOWED.
     *
     * THE ONE COPY OF THE RULE. cancelRegistration() enforces it, and the API
     * reports it as `can_cancel_registration` so a client can hide the action
     * instead of offering a button the server will refuse. It was previously
     * reimplemented in the web client as well, which is how the two came to
     * disagree; there is now one.
     *
     * CANCELLATION FOLLOWS THE ORGANIZER'S REGISTRATION PERIOD - the same
     * period that governs registering - so this delegates rather than
     * restating it. Undoing a registration is the inverse of making one, and
     * the window the organizer configured is what says when either may happen.
     *
     * THE LIFECYCLE IS NOT THE RULE. This used to refuse the moment an event
     * became Ongoing, under the name EVENT_ALREADY_STARTED, regardless of the
     * configured period: an organizer who left registration open through a
     * running event still had people locked into a registration they could no
     * longer withdraw. An event under way with an open window now cancels
     * normally, and an event whose window has closed refuses whether it has
     * started or not.
     *
     * A FINISHED EVENT STILL REFUSES, and falls out of the same predicate
     * rather than needing its own clause: Completed, Cancelled and Archived are
     * not registerable statuses, so the window is shut for them by definition.
     *
     * KEPT AS ITS OWN NAMED PREDICATE even though it currently delegates
     * wholesale. Registration and cancellation are two questions that happen to
     * share one answer today; collapsing them into a single function would mean
     * a future change to one silently changed the other.
     *
     * Returns the block reason, so distinct refusals stay distinct.
     */
    public static function cancellationBlockReason(Event $event): ?string
    {
        return self::registrationWindowBlockReason($event);
    }

    public function cancelRegistration(Event $event, int $userId): void
    {
        // Each refusal keeps its own code and its own sentence, so a participant
        // is told which condition stopped them rather than a generic "no".
        switch (self::cancellationBlockReason($event)) {
            case 'NOT_ENABLED':
                $this->fail(422, 'REGISTRATION_NOT_ENABLED',
                    'Registration is not enabled for this event, so there is nothing to cancel.');
            case 'NOT_OPEN_STATUS':
                // Completed, Cancelled, Archived or Draft. EVENT_ALREADY_STARTED
                // was the old name and is no longer accurate: an event that has
                // merely STARTED can still be cancelled out of.
                $this->fail(422, 'EVENT_NOT_CANCELLABLE',
                    'This event is no longer open, so registration can no longer be cancelled. '
                  . 'Contact the organizer if you cannot attend.');
            case 'NOT_YET_OPEN':
                $this->fail(422, 'REGISTRATION_NOT_OPEN',
                    'Registration for this event has not opened yet.');
            case 'ENDED':
                $this->fail(422, 'REGISTRATION_CLOSED',
                    'The registration period has ended, so registration can no longer be cancelled. '
                  . 'Contact the organizer if you cannot attend.');
        }

        $existing = EventRegistration::where('event_id', $event->event_id)
            ->where('user_id', $userId)->where('registration_status', 'Registered')->first();

        if (! $existing) {
            $this->fail(404, 'NOT_REGISTERED', 'You are not registered for this event.');
        }

        EventRegistration::where('event_id', $event->event_id)->where('user_id', $userId)
            ->update(['registration_status' => 'Cancelled', 'cancelled_at' => now()]);
        ActivityLogger::log('event.registration_cancelled', 'Registration',
            "Cancelled registration for {$event->title}", $userId, 'Event', $event->event_id);
    }

    /** Permissions apply only once a collaborator has ACCEPTED. */
    public function respondToCollaboration(EventCollaborator $collaborator, bool $accept): EventCollaborator
    {
        $collaborator->update([
            'invitation_status' => $accept ? 'Accepted' : 'Declined',
            'responded_at'      => now(),
        ]);

        $this->notifications->send($collaborator->event->organizer_id,
            'Collaboration ' . ($accept ? 'accepted' : 'declined'),
            ($collaborator->user->full_name ?? 'A user') . ' has ' . ($accept ? 'accepted' : 'declined')
                . " your collaboration request for {$collaborator->event->title}.",
            'System', $collaborator->event_id);

        return $collaborator->fresh();
    }

    protected function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
