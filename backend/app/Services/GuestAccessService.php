<?php
namespace App\Services;

use App\Models\{Event, GuestParticipant, EventExternalParticipant, EventRegistration};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Guest participant access: identity, discovery and participation.
 *
 * DISCOVERY AND PARTICIPATION ARE TWO SEPARATE GATES and are kept separate
 * deliberately:
 *
 *   VISIBILITY                  -> may a guest SEE this event?
 *   allow_external_participants -> may a guest TAKE PART in it?
 *
 * A Public event with external participation off stays visible and is simply
 * not registerable; collapsing the two would hide events that should be
 * discoverable, or offer registration that the organizer disabled.
 */
class GuestAccessService
{
    /**
     * Find or create the master guest identity for an email.
     *
     * One identity per email across the institution, so the same person
     * attending three events is one guest, not three.
     */
    public function identityFor(string $email, array $profile = []): GuestParticipant
    {
        $email = GuestParticipant::normaliseEmail($email);

        $guest = GuestParticipant::whereRaw('LOWER(email) = ?', [$email])->first();

        if ($guest) {
            // Fill only blanks: a returning guest may add an organization, but
            // a later submission must not silently rewrite their identity.
            $fill = array_filter([
                'contact_number' => $guest->contact_number ?: ($profile['contact_number'] ?? null),
                'organization'   => $guest->organization   ?: ($profile['organization'] ?? null),
            ]);
            if ($fill) $guest->update($fill);
            return $guest;
        }

        return GuestParticipant::create([
            'full_name'        => $profile['full_name'] ?? 'Guest',
            'email'            => $email,
            'contact_number'   => $profile['contact_number'] ?? null,
            'organization'     => $profile['organization'] ?? null,
            'participant_type' => $profile['participant_type'] ?? 'External Participant',
            // SET EXPLICITLY, not left to the column default.
            //
            // create() inserts only the attributes handed to it; a column with a
            // DATABASE default is not read back into the model. The row was
            // correctly 'Active' while the returned object had status = NULL, so
            // isActive() said false and registration answered 403 to every new
            // guest. A value a business rule reads immediately after creation
            // must be set here, in the application.
            'status'           => 'Active',
        ]);
    }

    // ---- One-time verification -------------------------------------------

    /** How long an issued code stays usable. */
    public const CODE_TTL_MINUTES = 10;

    /** Wrong guesses allowed against one issued code before it is burned. */
    public const MAX_CODE_ATTEMPTS = 5;

    /**
     * Issue a fresh one-time code and return the RAW value.
     *
     * The raw code is returned to the caller so a delivery mechanism can send
     * it; only its SHA-256 hash is stored, so the database never holds a usable
     * code. Writing the new hash overwrites any previous one, which is what
     * makes issuing a new code invalidate the old one - there is no second live
     * code to forget about.
     *
     * Digits and upper-case letters minus the pairs people mistype (0/O, 1/I),
     * because this is read off a screen or an email and typed back by hand.
     */
    public function issueVerificationCode(GuestParticipant $guest): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $guest->forceFill([
            'verification_code_hash'  => hash('sha256', $code),
            'verification_expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
            'verification_attempts'   => 0,
        ])->save();

        return $code;
    }

    /**
     * Redeem a code. Returns the guest on success; fails the request otherwise.
     *
     * SINGLE USE: the hash is cleared the moment it is accepted, so replaying
     * the same code cannot open a second session.
     *
     * The comparison is hash_equals against the stored hash, so it is constant
     * time and the code itself is never compared in plaintext. Every decision
     * here is made from stored state, never from anything the client sent
     * beyond the code being tested.
     */
    public function verifyCode(GuestParticipant $guest, string $code): GuestParticipant
    {
        if (! $guest->verification_code_hash || ! $guest->verification_expires_at) {
            $this->fail(422, 'NO_VERIFICATION_PENDING',
                'There is no verification in progress for this email. Please request a new code.');
        }

        if ($guest->verification_expires_at->isPast()) {
            $this->clearVerification($guest);
            $this->fail(422, 'CODE_EXPIRED', 'That code has expired. Please request a new one.');
        }

        if ($guest->verification_attempts >= self::MAX_CODE_ATTEMPTS) {
            $this->clearVerification($guest);
            $this->fail(429, 'TOO_MANY_ATTEMPTS',
                'Too many incorrect attempts. Please request a new code.');
        }

        if (! hash_equals($guest->verification_code_hash, hash('sha256', trim($code)))) {
            // Count the failure against THIS code, so guessing burns the code
            // rather than being retryable for as long as the attacker likes.
            $guest->forceFill(['verification_attempts' => $guest->verification_attempts + 1])->save();

            $remaining = max(0, self::MAX_CODE_ATTEMPTS - $guest->verification_attempts);
            $this->fail(422, 'INVALID_CODE', $remaining > 0
                ? "That code is not correct. {$remaining} attempt(s) remaining."
                : 'That code is not correct, and no attempts remain. Please request a new code.');
        }

        $this->clearVerification($guest);

        return $guest->fresh();
    }

    /** Burn the current code. */
    protected function clearVerification(GuestParticipant $guest): void
    {
        $guest->forceFill([
            'verification_code_hash'  => null,
            'verification_expires_at' => null,
            'verification_attempts'   => 0,
        ])->save();
    }

    /**
     * Events this guest may DISCOVER.
     *
     * Public  -> discoverable.
     * Internal -> never, even when allow_external_participants is on. The
     *             external flag governs participation, not visibility.
     * Invitation-Only -> only when this guest already has an event-specific
     *             participation row, which is how an organizer admits them.
     */
    public function discoverableEvents(GuestParticipant $guest)
    {
        $linkedEventIds = EventExternalParticipant::where('guest_participant_id', $guest->guest_participant_id)
            ->pluck('event_id');

        return Event::with('category','venue')
            ->whereIn('event_status', ['Published','Ongoing','Completed'])
            ->where(fn ($q) => $q
                ->where('visibility_type', 'Public')
                ->orWhere(fn ($inv) => $inv
                    ->where('visibility_type', 'Invitation-Only')
                    ->whereIn('event_id', $linkedEventIds)))
            ->orderBy('start_datetime')
            ->get();
    }

    /**
     * May this guest SEE this event at all?
     *
     * The discovery half of the rule, expressed once so the calendar, the
     * events list and the details view cannot drift apart. It deliberately
     * ignores allow_external_participants: that flag governs PARTICIPATION.
     * A Public event with external participation switched off is still a public
     * university event and stays discoverable - it simply cannot be joined,
     * which is what participationBlocker() reports.
     */
    public function canDiscover(Event $event, GuestParticipant $guest): bool
    {
        if (! in_array($event->event_status, ['Published','Ongoing','Completed'], true)) {
            return false;
        }

        if ($event->visibility_type === 'Public') return true;

        // Internal is never discoverable by a guest, whatever else is set.
        if ($event->visibility_type === 'Invitation-Only') {
            return $this->linkFor($event, $guest, false) !== null;
        }

        return false;
    }

    /** May this guest register for this event? Returns null when allowed. */
    public function participationBlocker(Event $event, GuestParticipant $guest): ?string
    {
        if ($event->visibility_type === 'Internal') {
            return 'This event is limited to university participants.';
        }

        if (! $event->allow_external_participants) {
            return 'External participation is not available for this event.';
        }

        if ($event->visibility_type === 'Invitation-Only'
            && ! $this->linkFor($event, $guest, false)) {
            return 'This event is by invitation only.';
        }

        if (! in_array($event->event_status, ['Published','Ongoing'], true)) {
            return 'Registration is not open for this event.';
        }

        return null;
    }

    /**
     * Register the guest for an event.
     *
     * Reuses the EXISTING participation architecture: an
     * event_external_participants row for the event-specific relationship and
     * an event_registrations row for the registration itself. No guest-specific
     * registration table.
     */
    public function register(Event $event, GuestParticipant $guest): array
    {
        if ($blocker = $this->participationBlocker($event, $guest)) {
            $this->fail(403, 'PARTICIPATION_NOT_ALLOWED', $blocker);
        }

        // THE SAME REGISTRATION-WINDOW RULE THE UNIVERSITY PATH ENFORCES.
        //
        // This path checked visibility, external participation and the event
        // status, and then accepted the registration - it never consulted
        // enable_registration, registration_start or registration_end at all.
        // So an organizer who switched registration off, or whose registration
        // period had ended, still had guests registering, while the guest UI
        // correctly showed them nothing. The rule and the button now agree,
        // and both audiences answer to one predicate.
        //
        // THE SAME CALL THE UNIVERSITY PATH MAKES, with no audience parameter.
        // The registerable statuses are identical for both; what stays
        // guest-specific is participationBlocker above - visibility, external
        // participation and invitation - which is a permission, not a window.
        switch (EventService::registrationWindowBlockReason($event)) {
            case 'NOT_ENABLED':
                $this->fail(403, 'REGISTRATION_NOT_ENABLED',
                    'Registration is not enabled for this event.');
            case 'NOT_OPEN_STATUS':
                $this->fail(422, 'REGISTRATION_CLOSED', 'This event is not open for registration.');
            case 'NOT_YET_OPEN':
                $this->fail(422, 'REGISTRATION_NOT_OPEN',
                    'Registration for this event has not opened yet.');
            case 'ENDED':
                $this->fail(422, 'REGISTRATION_CLOSED', 'The registration period has ended.');
        }

        return DB::transaction(function () use ($event, $guest) {
            $link = $this->linkFor($event, $guest, true);

            $existing = EventRegistration::where('event_id', $event->event_id)
                ->where('external_participant_id', $link->external_participant_id)
                ->first();

            if ($existing && $existing->registration_status === 'Registered') {
                $this->fail(409, 'ALREADY_REGISTERED', 'You are already registered for this event.');
            }

            $registration = $existing
                ? tap($existing)->update(['registration_status' => 'Registered', 'registered_at' => now()])
                : EventRegistration::create([
                    'event_id'                => $event->event_id,
                    'external_participant_id' => $link->external_participant_id,
                    'registration_status'     => 'Registered',
                    'registered_at'           => now(),
                ]);

            return [
                'registration_id'         => $registration->registration_id,
                'external_participant_id' => $link->external_participant_id,
                'registration_status'     => 'Registered',
            ];
        });
    }

    /**
     * The guest's event-specific participation row, created on demand.
     *
     * added_by is the event's organizer: the column is NOT NULL and records who
     * the participation belongs to administratively. A self-registering guest
     * is attributed to the event owner rather than to a user who never acted.
     */
    public function linkFor(Event $event, GuestParticipant $guest, bool $create): ?EventExternalParticipant
    {
        $link = EventExternalParticipant::where('event_id', $event->event_id)
            ->where('guest_participant_id', $guest->guest_participant_id)
            ->first();

        if ($link || ! $create) return $link;

        return EventExternalParticipant::create([
            'event_id'             => $event->event_id,
            'guest_participant_id' => $guest->guest_participant_id,
            'full_name'            => $guest->full_name,
            'email'                => $guest->email,
            'contact_number'       => $guest->contact_number,
            'organization'         => $guest->organization,
            'added_by'             => $event->organizer_id,
        ]);
    }

    protected function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
