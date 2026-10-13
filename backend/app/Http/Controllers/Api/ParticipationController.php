<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ParticipantSummaryResource;
use App\Models\{Event, EventRegistration, EventExternalParticipant, User};
use App\Mail\VerificationCodeMail;
use App\Services\{EventService, FileStorageService, ActivityLogger};
use App\Services\Mail\CodeDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

class ParticipationController extends Controller
{
    public function __construct(
        private EventService $events,
        private FileStorageService $files,
        private CodeDeliveryService $mail,
    ) {}

    /**
     * Register the CURRENT user as a participant.
     *
     * Two gates, deliberately. 'view' is visibility - may this person see the
     * event at all. 'participate' is eligibility - is this event actually FOR
     * them. Only 'view' used to be checked, and EventPolicy::view() returns
     * true for an invited collaborator so they can read an event before
     * accepting. That let an accepted collaborator who was NOT in the target
     * audience register as a participant: collaboration silently became
     * participation. The eligibility gate is the one that decides here.
     */
    public function register(Request $request, Event $event)
    {
        $this->authorize('view', $event);
        $this->authorize('participate', $event);
        $registration = $this->events->register($event, $request->user()->user_id, null);
        return $this->ok([
            'registration_id'     => $registration->registration_id,
            'registration_status' => $registration->registration_status,
            'capacity_remaining'  => $event->fresh()->capacityRemaining(),
        ], [], 201);
    }

    public function cancelRegistration(Request $request, Event $event)
    {
        $this->events->cancelRegistration($event, $request->user()->user_id);
        return $this->ok(['message' => 'Registration cancelled.']);
    }

    /** Organizer roster. Returns the RESTRICTED participant view, never full profiles. */
    public function registrations(Request $request, Event $event)
    {
        $this->authorize('manageAttendance', $event);

        $internal = User::whereIn('user_id',
            EventRegistration::where('event_id',$event->event_id)
                ->where('registration_status','Registered')->whereNotNull('user_id')->pluck('user_id')
        )->with('department','classifications')->get();

        $external = $event->externalParticipants()->get()
            ->map(fn ($g) => ['external_participant_id'=>$g->external_participant_id,
                              'full_name'=>$g->full_name,'organization'=>$g->organization,'is_external'=>true]);

        return $this->ok([
            'internal' => ParticipantSummaryResource::collection($internal),
            'external' => $external,
            'total'    => $internal->count() + $external->count(),
            'capacity' => $event->participant_limit,
        ]);
    }

    /**
     * Add an external/one-time participant.
     * Only full_name is required. No institutional identifiers are collected,
     * and NO row is ever written to `users`.
     */
    public function addExternalParticipant(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        if (! $event->allow_external_participants) {
            return $this->fail('EXTERNAL_PARTICIPATION_DISABLED',
                'Enable external participation on this event first.', 403);
        }

        /**
         * EMAIL IS REQUIRED HERE NOW.
         *
         * It was nullable, and the response returned the raw access code when
         * no address was given - the organizer was the delivery channel. That
         * exception is removed: an access code is a credential, and the only
         * channel for one is the inbox it belongs to. A walk-in guest with no
         * address is recorded through Manual attendance entry instead, which is
         * attributed and asks for a reason.
         *
         * The column itself is still VARCHAR(255) NULL and is deliberately
         * left that way: rows added before this change may have no address,
         * and tightening the constraint would invalidate them. The requirement
         * is enforced here, where new rows are created.
         */
        $data = $request->validate([
            'full_name'      => ['required','string','max:200'],
            'email'          => ['required','email','max:255'],
            'contact_number' => ['nullable','string','max:30'],
            'organization'   => ['nullable','string','max:200'],
        ], [
            'email.required' => 'An email address is required: the access code is sent to it.',
            'email.email'    => 'Enter a valid email address so the access code can be delivered.',
        ]);

        /**
         * NOTHING IS CREATED UNTIL THE EMAIL CAN BE SENT.
         *
         * The code is minted, the row is written, and only then was the email
         * attempted - so a mail outage left a participant holding a credential
         * that had been delivered to nobody. The transport is checked FIRST
         * now: on a refusal no participant row and no code exist, and the
         * organizer is told what to fix.
         */
        if (! CodeDeliveryService::canDeliver()) {
            return $this->fail('EMAIL_NOT_CONFIGURED',
                'This participant was not added, because the access code could not be emailed. '
                .'No code has been issued.', 503, ['hint' => CodeDeliveryService::configurationHint()]);
        }

        // A one-time access code, stored only as a hash.
        $accessCode = strtoupper(Str::random(8));

        $guest = EventExternalParticipant::create([
            ...$data,
            'event_id'         => $event->event_id,
            'access_code_hash' => hash('sha256', $accessCode),
            'added_by'         => $request->user()->user_id,
        ]);

        /**
         * THE CODE GOES TO THE PARTICIPANT, AND IS RETURNED TO NOBODY.
         *
         * There is no "shown once" branch any more: email is required above, so
         * there is always an address to send it to. If the send still fails the
         * row is removed again rather than left behind with an undeliverable
         * credential - the organizer re-adds once mail is working.
         */
        $sent = $this->mail->send($guest->email, VerificationCodeMail::EVENT_ACCESS,
            $accessCode, $guest->full_name, null, $event->title);

        if (! $sent) {
            // Nothing partial is kept. The row was created moments ago by this
            // request and nothing can reference it yet.
            $guest->delete();

            return $this->fail('ACCESS_CODE_NOT_SENT',
                'This participant was not added, because the access code could not be emailed to '
                .$guest->email.'. No code has been issued.', 503,
                ['hint' => CodeDeliveryService::configurationHint()]);
        }

        // Audited only once the participant really has been added. Logging
        // before the send would have left an audit entry for a row that the
        // failure path then removes.
        ActivityLogger::log('event.external_participant_added','Registration',
            "Added external participant {$guest->full_name}",
            $request->user()->user_id,'Event',$event->event_id);

        return $this->ok([
            'external_participant_id' => $guest->external_participant_id,
            'full_name'               => $guest->full_name,
            'email_sent'              => true,
            'message'                 => "Added. The access code has been emailed to {$guest->email}.",
        ], [], 201);
    }

    public function externalParticipants(Request $request, Event $event)
    {
        $this->authorize('manageAttendance', $event);
        return $this->ok($event->externalParticipants()->get(
            ['external_participant_id','full_name','organization','created_at']
        ));
    }

    public function removeExternalParticipant(Request $request, Event $event, EventExternalParticipant $participant)
    {
        $this->authorize('update', $event);
        $participant->delete();
        return response()->noContent();
    }

    // ---------- Attachments ----------

    /**
     * Upload a file against an event.
     *
     * 'budget_document'          -> stored and nothing more. The system does not
     *                               read, parse, itemize, or total its contents.
     *                               Budget proposal creation is out of scope.
     * 'online_attendance_report' -> stored and nothing more. Never parsed, never
     *                               identity-matched, no third-party API called.
     */
    public function uploadAttachment(Request $request, Event $event)
    {
        $this->authorize('update', $event);
        $request->validate([
            'file'    => ['required','file'],
            'purpose' => ['required','in:poster,budget_document,online_attendance_report,general'],
        ]);

        $attachment = $this->files->store($event, $request->file('file'),
            $request->input('purpose'), $request->user()->user_id);

        return $this->ok([
            'attachment_id'     => $attachment->attachment_id,
            'purpose'           => $attachment->purpose,
            'original_filename' => $attachment->original_filename,
            'file_size_bytes'   => $attachment->file_size_bytes,
        ], [], 201);
    }

    /** Policy-gated stream. Never a public URL. */
    public function downloadAttachment(Request $request, $attachmentId)
    {
        $attachment = \App\Models\EventAttachment::with('event')->findOrFail($attachmentId);
        $event = $attachment->event;
        $user  = $request->user();

        $allowed = $attachment->isPublicToParticipants()
            ? $user->can('view', $event)
            : $user->can('update', $event);

        if (! $allowed) {
            return $this->fail('FORBIDDEN','You do not have permission to download this file.',403);
        }

        ActivityLogger::log('attachment.downloaded','Events',
            "Downloaded {$attachment->original_filename}", $user->user_id,
            'EventAttachment',$attachment->attachment_id);

        return Storage::disk('local')->download($attachment->stored_path, $attachment->original_filename);
    }

    public function deleteAttachment(Request $request, $attachmentId)
    {
        $attachment = \App\Models\EventAttachment::with('event')->findOrFail($attachmentId);
        $this->authorize('update', $attachment->event);
        Storage::disk('local')->delete($attachment->stored_path);
        $attachment->delete();
        return response()->noContent();
    }
}
