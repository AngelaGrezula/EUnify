<?php
namespace App\Services;

use Illuminate\Support\Carbon;

use App\Models\{AttendanceSession, AttendanceRecord, AttendanceAdjustment, Event, EventRegistration, User};
use App\Observers\AttendanceRecordObserver;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Attendance business rules.
 *
 * THE FLOW (final, approved):
 *   Organizer creates a session -> system mints a rotating QR -> organizer
 *   displays it -> PARTICIPANT SCANS IT -> server validates the token, then
 *   optionally the location -> record written -> confirmation shown.
 *
 * There is no participant-generated QR and no organizer-scans-participant path.
 * The participant's "Confirm Attendance" UI element is a RESULT DISPLAY only;
 * it never establishes attendance by itself.
 */
class AttendanceService
{
    /**
     * Bring session statuses into line with their schedule.
     *
     * The scheduler in routes/console.php does this every minute, but that
     * needs `schedule:run` to be wired up on the server. Calling this whenever
     * sessions are read means the state is correct even without cron - which is
     * what a marker or a demo machine will actually have.
     *
     * Only the two automatic transitions happen here:
     *     Scheduled -> Open    at session_start
     *     Open      -> Closed  at session_end
     *
     * A session an organizer opened early is already Open, so it is untouched;
     * one they closed early is already Closed and is never reopened. Attendance
     * records are not affected.
     */
    public function syncSchedule(?int $eventId = null): void
    {
        $scoped = fn ($q) => $eventId ? $q->where('event_id', $eventId) : $q;

        $scoped(AttendanceSession::where('session_status', 'Scheduled'))
            ->where('session_start', '<=', now())
            ->where('session_end', '>', now())
            ->update(['session_status' => 'Open']);

        $scoped(AttendanceSession::whereIn('session_status', ['Scheduled', 'Open']))
            ->where('session_end', '<=', now())
            ->update(['session_status' => 'Closed']);
    }

    public function __construct(
        private QrTokenService $qr,
        private GeofenceService $geo,
    ) {}

    /**
     * Validate a scan and record attendance.
     * Checks run in a deliberate order so the participant gets the most
     * actionable error first.
     */
    /**
     * PARTICIPANT EXCLUSIVITY (application-level enforcement).
     *
     * event_registrations, attendance_records and survey_submissions must each
     * reference EXACTLY ONE participant: user_id OR external_participant_id.
     *
     * This cannot be a CHECK constraint - MySQL error 3823 forbids a CHECK on a
     * column that carries a foreign-key referential action, and these columns are
     * FKs declared ON UPDATE CASCADE. The database enforces the rule with BEFORE
     * INSERT / BEFORE UPDATE triggers instead; this method enforces it first so
     * callers get a clean 422 rather than a raw SQL error.
     */
    public static function assertExactlyOneParticipant(?int $userId, ?int $externalParticipantId): void
    {
        if (($userId === null) === ($externalParticipantId === null)) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'PARTICIPANT_REQUIRED',
                    'message' => 'Specify exactly one participant: an institutional user or an external participant.',
                ],
            ], 422));
        }
    }

    public function checkIn(
        AttendanceSession $session,
        ?string $tokenValue,
        ?string $shortCode,
        ?int $userId,
        ?int $externalParticipantId,
        ?float $lat, ?float $lng, ?float $accuracy,
        ?bool $locationMocked = null, ?string $platform = null
    ): array {
        // 0. Exactly one participant. Mirrors the database trigger.
        self::assertExactlyOneParticipant($userId, $externalParticipantId);

        // 1. QR token must resolve and still be within its validity window.
        $token = $this->qr->resolve($session, $tokenValue, $shortCode);
        if (! $token) {
            $this->fail(400, 'QR_EXPIRED', 'The code on screen has changed. Please scan again.');
        }

        // 2. Session must be open AND still inside its own window. isOpen() now
        //    answers both: a session the organizer opened manually stops being
        //    open at session_end, so nobody can scan into an expired window.
        //    Same error code as before - only the wording says which it is.
        if (! $session->isOpen()) {
            $this->fail(409, 'SESSION_NOT_OPEN', $session->hasExpired()
                ? 'This attendance session ended at '.$session->session_end->format('g:i A').'.'
                : 'This attendance session is not open.');
        }

        // 3. Participant must be eligible for this event.
        $this->assertEligible($session->event, $userId, $externalParticipantId);

        // 4. Duplicate scan is a no-op, not an error condition.
        $existing = AttendanceRecord::where('session_id', $session->session_id)
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($externalParticipantId, fn ($q) => $q->where('external_participant_id', $externalParticipantId))
            ->first();
        if ($existing) {
            return ['record' => $existing, 'already' => true];
        }

        // 5. Optional geofence validation - only when the session requires it.
        //    QR-only attendance remains fully valid.
        $geofencePassed = null;
        $distance       = null;
        $method         = 'QR';

        if ($session->require_geofence) {
            if ($lat === null || $lng === null) {
                $this->fail(422, 'LOCATION_REQUIRED', 'This session requires you to be at the venue. Please enable location.');
            }
            if ($accuracy !== null && $accuracy > config('eunify.gps_max_accuracy_meters')) {
                // Reject rather than record a misleading coordinate.
                $this->fail(422, 'LOCATION_TOO_IMPRECISE',
                    'Your location is not precise enough. Move to an open area, or ask the organizer to record you manually.');
            }

            $distance = round($this->geo->haversineMeters(
                $lat, $lng, (float) $session->geofence_latitude, (float) $session->geofence_longitude
            ), 2);

            $geofencePassed = $this->geo->isWithin($distance, $session->effectiveRadiusMeters());
            $method = 'QR+Geofence';

            if (! $geofencePassed) {
                $this->fail(403, 'OUTSIDE_GEOFENCE',
                    sprintf('You appear to be %.0f m from the venue. You must be within %.0f m to check in.',
                        $distance, $session->effectiveRadiusMeters()));
            }
        }

        // 6. LOCATION INTEGRITY - detect and FLAG, never auto-reject.
        //
        // Geofencing answers "are these coordinates inside the venue". It
        // cannot answer "are these coordinates real": a mock-location app
        // reports whatever it likes and passes the distance check perfectly.
        // These are different problems and this one has no complete answer on
        // the current stack, so the honest behaviour is to record what we know
        // and let a person decide. A flagged check-in is still a check-in.
        [$flagged, $flagReason] = $this->evaluateLocationIntegrity(
            $session, $locationMocked, $platform, $lat, $lng);

        $now    = now();
        $status = $session->deriveStatus($now);

        $record = AttendanceRecord::create([
            'session_id'                  => $session->session_id,
            'user_id'                     => $userId,
            'external_participant_id'     => $externalParticipantId,
            'attendance_method'           => $method,
            'attendance_status'           => $status,
            'qr_token_id'                 => $token->qr_token_id,
            'latitude'                    => $lat,
            'longitude'                   => $lng,
            'gps_accuracy_meters'         => $accuracy,
            'distance_from_center_meters' => $distance,
            'geofence_passed'             => $geofencePassed,
            'location_flagged'            => $flagged,
            'location_flag_reason'        => $flagReason,
            'check_in_time'               => $now,
        ]);

        ActivityLogger::log('attendance.checked_in', 'Attendance',
            "Check-in recorded as {$status} for session {$session->session_name}",
            $userId, 'AttendanceRecord', $record->attendance_id);

        return ['record' => $record, 'already' => false];
    }

    public function checkOut(AttendanceSession $session, ?int $userId, ?int $externalParticipantId): AttendanceRecord
    {
        $record = AttendanceRecord::where('session_id', $session->session_id)
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($externalParticipantId, fn ($q) => $q->where('external_participant_id', $externalParticipantId))
            ->first();

        if (! $record) {
            $this->fail(409, 'NOT_CHECKED_IN', 'You have not checked in to this session.');
        }

        // CHECKING OUT IS A ONE-TIME TRANSITION, AND THE SERVER SAYS SO.
        //
        // This used to overwrite check_out_time with now() every time it was
        // called, so a second request silently moved the recorded departure
        // later - rewriting evidence about when someone actually left, which is
        // exactly what an attendance record exists to preserve. A duplicate
        // scan, a double tap, a replayed request or a stale client all had that
        // effect.
        //
        // The client hiding the button is a courtesy, not the rule. The rule is
        // here, so a repeated request is refused however it arrives.
        if ($record->check_out_time) {
            $this->fail(409, 'ALREADY_CHECKED_OUT',
                'You have already checked out of this session.');
        }

        // THE WRITE ITSELF ENFORCES THE RULE, not only the read above.
        //
        // A read-then-write leaves a window: two requests arriving together
        // (a double tap, a retry racing the original) can both read an empty
        // check_out_time and both write, the second moving the recorded time.
        // This UPDATE only matches a row whose check_out_time is still NULL, so
        // the database stamps it at most once; whichever request loses matches
        // nothing and is refused exactly like a later second attempt. The
        // original time is never overwritten, and no row is ever added.
        $claimed = AttendanceRecord::whereKey($record->getKey())
            ->whereNull('check_out_time')
            ->update(['check_out_time' => now()]);

        if ($claimed === 0) {
            $this->fail(409, 'ALREADY_CHECKED_OUT',
                'You have already checked out of this session.');
        }

        $record->refresh();

        // ANNOUNCE THE CHECK-OUT. The atomic claim above is a QUERY-BUILDER
        // update, and those bypass Eloquent model events entirely - so
        // AttendanceRecordObserver never saw a check-out and nothing was ever
        // broadcast for it. The organizer's roster showed the departure only
        // after a page refresh.
        //
        // The write itself is unchanged: this raises the SAME attendance.updated
        // event the observer raises, through the same helper, after the claim
        // has succeeded. No second broadcast system, no new event, and a
        // broadcasting failure still cannot fail the check-out (Realtime
        // swallows it).
        AttendanceRecordObserver::announce($record);

        return $record;
    }

    /** Manual fallback. Also the ONLINE-event path: no third-party API is ever called. */
    public function recordManually(AttendanceSession $session, ?int $userId, ?int $externalParticipantId,
        string $status, string $reason, User $actor): AttendanceRecord
    {
        self::assertExactlyOneParticipant($userId, $externalParticipantId);

        return DB::transaction(function () use ($session, $userId, $externalParticipantId, $status, $reason, $actor) {
            $record = AttendanceRecord::updateOrCreate(
                ['session_id' => $session->session_id, 'user_id' => $userId, 'external_participant_id' => $externalParticipantId],
                ['attendance_method' => 'Manual', 'attendance_status' => $status,
                 'check_in_time' => now(), 'recorded_by' => $actor->user_id]
            );

            AttendanceAdjustment::create([
                'attendance_id'     => $record->attendance_id,
                'session_id'        => $session->session_id,
                'adjustment_type'   => 'OrganizerOverride',
                'requested_by'      => $actor->user_id,
                'requested_status'  => $status,
                'reason'            => $reason,          // mandatory
                'adjustment_status' => 'Applied',        // effective immediately
                'resolved_by'       => $actor->user_id,
                'resolved_at'       => now(),
            ]);

            ActivityLogger::log('attendance.manual_recorded', 'Attendance',
                "Manual attendance recorded as {$status}. Reason: {$reason}",
                $actor->user_id, 'AttendanceRecord', $record->attendance_id);

            return $record;
        });
    }

    /** Organizer correction: applied immediately, always with a reason. */
    public function adjust(AttendanceRecord $record, string $newStatus, string $reason, User $actor): AttendanceAdjustment
    {
        return DB::transaction(function () use ($record, $newStatus, $reason, $actor) {
            $previous = $record->attendance_status;
            $record->update(['attendance_status' => $newStatus]);

            $adjustment = AttendanceAdjustment::create([
                'attendance_id'     => $record->attendance_id,
                'session_id'        => $record->session_id,
                'adjustment_type'   => 'OrganizerOverride',
                'requested_by'      => $actor->user_id,
                'previous_status'   => $previous,
                'requested_status'  => $newStatus,
                'reason'            => $reason,
                'adjustment_status' => 'Applied',
                'resolved_by'       => $actor->user_id,
                'resolved_at'       => now(),
            ]);

            ActivityLogger::log('attendance.adjusted', 'Attendance',
                "Status changed {$previous} -> {$newStatus}. Reason: {$reason}",
                $actor->user_id, 'AttendanceRecord', $record->attendance_id,
                ['previous' => $previous, 'new' => $newStatus]);

            return $adjustment;
        });
    }

    /**
     * ORGANIZER CORRECTION OF CHECK-IN / CHECK-OUT TIMES (and optionally the
     * status) ON AN EXISTING RECORD.
     *
     * For an accidental check-out (clear it), a mistimed check-in, or a missing
     * check-out. It edits THIS record in place - one record per person per
     * session, never a second one - and a person with no record is recorded
     * through recordManually() first, which is itself idempotent.
     *
     * The status is NOT recomputed from the new time: Present/Late was decided
     * by the existing rules at check-in, and changing it stays an explicit
     * organizer decision (attendance_status), exactly as adjust() does.
     *
     * Audit: an Applied OrganizerOverride adjustment (who, when, why - the
     * existing correction trail, which the roster reads to mark the record as
     * corrected) and an ActivityLog entry carrying the before/after values.
     *
     * @param array{check_in_time?: ?string, check_out_time?: ?string,
     *              clear_check_out?: bool, attendance_status?: ?string} $changes
     */
    public function correctTimes(AttendanceRecord $record, array $changes, string $reason, User $actor): AttendanceRecord
    {
        $session = $record->session;
        $before = [
            'check_in_time'     => $record->check_in_time?->toIso8601String(),
            'check_out_time'    => $record->check_out_time?->toIso8601String(),
            'attendance_status' => $record->attendance_status,
        ];

        /**
         * WHICH TIMES ARE ACTUALLY BEING CORRECTED.
         *
         * A submitted time counts as a correction when it differs from the
         * stored one at minute precision - the form pre-fills both fields
         * from the record (minutes only), so re-sending an untouched value is
         * not a correction. An untouched time keeps its stored value exactly.
         *
         * Only corrected times are held to the date and no-future rules
         * below. Records written under the earlier 12-hour allowance can hold
         * a time those rules would now refuse; leaving such a time untouched
         * must not block an unrelated correction (the other time, or the
         * status). A newly submitted time is never exempt.
         */
        $submitted = fn (string $key) => array_key_exists($key, $changes) && $changes[$key] !== null
            ? Carbon::parse($changes[$key]) : null;
        $sameMinute = fn (?Carbon $a, $b) => $a && $b && $a->format('Y-m-d H:i') === $b->format('Y-m-d H:i');

        $newIn  = $submitted('check_in_time');
        $inChanged = $newIn !== null && ! $sameMinute($newIn, $record->check_in_time);
        $in = $inChanged ? $newIn : $record->check_in_time;

        $newOut = ! empty($changes['clear_check_out']) ? null : $submitted('check_out_time');
        $outChanged = $newOut !== null && ! $sameMinute($newOut, $record->check_out_time);
        $out = ! empty($changes['clear_check_out']) ? null
             : ($outChanged ? $newOut : $record->check_out_time);
        $status = $changes['attendance_status'] ?? $record->attendance_status;

        // LOGICALLY CONSISTENT TIMES.
        //
        // ON THE SESSION'S CALENDAR DAY(S): the local date of each corrected
        // time must lie between the local dates of session_start and
        // session_end, inclusive. A one-day session therefore accepts only its
        // own date (any time that day, for an early arrival or a late
        // check-out); a session that legitimately runs overnight or across
        // several days accepts each date it spans. The previous or next day is
        // never accepted just because it is close to the session.
        //
        // NOT IN THE FUTURE: nothing later than the current server time.
        $tz        = config('app.timezone');
        $firstDay  = $session->session_start->copy()->setTimezone($tz)->toDateString();
        $lastDay   = $session->session_end->copy()->setTimezone($tz)->toDateString();
        $now       = now();
        foreach (['check-in' => $inChanged ? $in : null, 'check-out' => $outChanged ? $out : null] as $label => $t) {
            if ($t === null) continue;   // not corrected in this request
            if ($t->gt($now)) {
                $this->fail(422, 'TIME_IN_FUTURE', "The {$label} time cannot be in the future.");
            }
            $day = $t->copy()->setTimezone($tz)->toDateString();
            if ($day < $firstDay || $day > $lastDay) {
                $this->fail(422, 'TIME_OUTSIDE_SESSION', $firstDay === $lastDay
                    ? "The {$label} time must be on {$firstDay}, the date of \"{$session->session_name}\"."
                    : "The {$label} time must be between {$firstDay} and {$lastDay}, the dates of \"{$session->session_name}\".");
            }
        }
        if ($out !== null && $in === null) {
            $this->fail(422, 'CHECKOUT_WITHOUT_CHECKIN', 'A check-out needs a check-in time.');
        }
        if ($out !== null && $in !== null && $out->lt($in)) {
            $this->fail(422, 'CHECKOUT_BEFORE_CHECKIN', 'The check-out time cannot be before the check-in time.');
        }

        $after = [
            'check_in_time'     => $in?->toIso8601String(),
            'check_out_time'    => $out?->toIso8601String(),
            'attendance_status' => $status,
        ];
        if ($after === $before) {
            $this->fail(422, 'NOTHING_TO_CHANGE', 'These values are already recorded.');
        }

        return DB::transaction(function () use ($record, $session, $in, $out, $status, $before, $after, $reason, $actor) {
            $record->update(['check_in_time' => $in, 'check_out_time' => $out, 'attendance_status' => $status]);

            AttendanceAdjustment::create([
                'attendance_id'     => $record->attendance_id,
                'session_id'        => $session->session_id,
                'adjustment_type'   => 'OrganizerOverride',
                'requested_by'      => $actor->user_id,
                'previous_status'   => $before['attendance_status'],
                'requested_status'  => $status,
                'reason'            => '[Time correction] '.$reason,
                'adjustment_status' => 'Applied',
                'resolved_by'       => $actor->user_id,
                'resolved_at'       => now(),
            ]);

            ActivityLogger::log('attendance.time_corrected', 'Attendance',
                "Corrected attendance in {$session->session_name}. Reason: {$reason}",
                $actor->user_id, 'AttendanceRecord', $record->attendance_id,
                ['before' => $before, 'after' => $after]);

            return $record->fresh();
        });
    }

    /** Participant dispute: created Pending. Changes NOTHING until resolved. */
    public function raiseDispute(AttendanceSession $session, ?AttendanceRecord $record,
        string $requestedStatus, string $reason, User $actor): AttendanceAdjustment
    {
        return AttendanceAdjustment::create([
            'attendance_id'     => $record?->attendance_id,
            'session_id'        => $session->session_id,
            'adjustment_type'   => 'ParticipantDispute',
            'requested_by'      => $actor->user_id,
            'previous_status'   => $record?->attendance_status,
            'requested_status'  => $requestedStatus,
            'reason'            => $reason,
            'adjustment_status' => 'Pending',
        ]);
    }

    public function resolveDispute(AttendanceAdjustment $adjustment, bool $approve, User $actor): AttendanceAdjustment
    {
        $resolved = DB::transaction(function () use ($adjustment, $approve, $actor) {
            if ($approve && $adjustment->attendance_id) {
                AttendanceRecord::where('attendance_id', $adjustment->attendance_id)
                    ->update(['attendance_status' => $adjustment->requested_status]);
            }
            $adjustment->update([
                'adjustment_status' => $approve ? 'Approved' : 'Rejected',
                'resolved_by'       => $actor->user_id,
                'resolved_at'       => now(),
            ]);
            return $adjustment;
        });

        // RESOLVING A DISPUTE IS AN ADMINISTRATIVE DECISION ABOUT EVIDENCE, and
        // it was not recorded anywhere a reviewer would look. The adjustment row
        // holds the detail; this puts the decision in the audit trail with the
        // status it changed the record to.
        ActivityLogger::log('attendance.dispute_resolved', 'Attendance',
            sprintf('Attendance dispute #%d %s%s', $adjustment->adjustment_id,
                $approve ? 'approved' : 'rejected',
                $approve ? " - status set to {$adjustment->requested_status}" : ''),
            $actor->user_id, 'AttendanceRecord', $adjustment->attendance_id);

        // SAME GAP AS CHECK-OUT. Approving a dispute rewrites attendance_status
        // with a query-builder update, which bypasses the observer, so the
        // corrected status never reached an open roster either. Announced here,
        // AFTER the transaction has committed - never for a change that rolled
        // back - through the same single event. The rule itself is unchanged.
        if ($approve && $adjustment->attendance_id
            && $record = AttendanceRecord::find($adjustment->attendance_id)) {
            AttendanceRecordObserver::announce($record);
        }

        return $resolved;
    }

    /** Live counters for the polling endpoint (Sprint 3 uses polling, not WebSockets). */
    public function liveStats(AttendanceSession $session): array
    {
        $counts = AttendanceRecord::where('session_id', $session->session_id)
            ->selectRaw('attendance_status, COUNT(*) as c')->groupBy('attendance_status')
            ->pluck('c', 'attendance_status');

        $event    = $session->event;
        $expected = $event->enable_registration
            ? $event->activeRegistrationCount()
            : ($event->participant_limit ?? 0);

        // THE WHOLE EVENT, by the report's own rule: distinct participants
        // with a Present or Late record in ANY of the event's sessions. The
        // counts above are THIS session's; on a multi-session event the two
        // differ legitimately, and the Attendance tab shows both so it can
        // never silently disagree with the Narrative Report's "Attended".
        $sessionIds = $event->attendanceSessions()->pluck('session_id');
        $qualifying = AttendanceRecord::whereIn('session_id', $sessionIds)
            ->whereIn('attendance_status', ['Present', 'Late']);
        $eventAttended = (clone $qualifying)->whereNotNull('user_id')->distinct()->count('user_id')
                       + (clone $qualifying)->whereNotNull('external_participant_id')
                             ->distinct()->count('external_participant_id');

        return [
            // Scope of the four counts below: the selected session.
            'scope'           => 'session',
            // Has the EVENT finished? The same rule as the web isEventPast():
            // a declared finish, or the saved end time has passed. Decided here,
            // on the server clock, so the Attendance tab picks the past-event
            // card even where a parent screen does not pass eventEnded.
            'event_ended'     => in_array($event->event_status, ['Completed', 'Cancelled', 'Archived'], true)
                                 || ($event->end_datetime !== null && $event->end_datetime->lt(now())),
            'session_count'   => $sessionIds->count(),
            'event_attended_count' => $eventAttended,
            'signed_in_count' => (int) ($counts['Present'] ?? 0) + (int) ($counts['Late'] ?? 0),
            'present_count'   => (int) ($counts['Present'] ?? 0),
            'late_count'      => (int) ($counts['Late'] ?? 0),
            'expected_count'  => $expected,
            'recent_check_ins'=> AttendanceRecord::where('session_id', $session->session_id)
                ->with('user:user_id,first_name,last_name')
                ->orderByDesc('check_in_time')->limit(10)
                ->get()->map(fn ($r) => [
                    'name'   => $r->user?->full_name ?? $r->externalParticipant?->full_name ?? 'Guest',
                    'status' => $r->attendance_status,
                    'time'   => $r->check_in_time?->toIso8601String(),
                ]),
        ];
    }

    /**
     * What, if anything, is suspicious about this location report?
     *
     * DETECT AND FLAG, NEVER REJECT. Geofencing answers "are these coordinates
     * inside the venue". It cannot answer "are these coordinates real": a
     * mock-location app reports whatever it likes and passes the distance check
     * perfectly. These are different problems, and this one has no complete
     * answer on the current stack, so we record what we know and let a person
     * decide. A flagged check-in is still a check-in.
     *
     * ANDROID exposes a per-fix mock flag through expo-location
     * (LocationObject.mocked) - a direct statement from the platform that the
     * coordinate came from a mock provider. That is strong enough to flag on.
     *
     * iOS exposes no equivalent through the current stack. We record that the
     * indicator was unavailable rather than inventing one or implying the fix
     * was verified. "Unknown" is NOT "suspicious": flagging every iOS check-in
     * would bury the Android signals that actually mean something.
     *
     * Only evaluated when the session uses location at all - a QR-only session
     * collects no coordinates and so has nothing to be suspicious about.
     *
     * @return array{0: bool, 1: string|null} [flagged, reason]
     */
    protected function evaluateLocationIntegrity(
        AttendanceSession $session, ?bool $mocked, ?string $platform, ?float $lat, ?float $lng
    ): array {
        if (! $session->require_geofence || $lat === null || $lng === null) {
            return [false, null];
        }

        if ($mocked === true) {
            return [true, 'Device reported a mock location provider (Android). '
                        . 'Verify this attendance manually.'];
        }

        if ($mocked === null) {
            $note = $platform === 'ios'
                ? 'Mock-location indicator unavailable on iOS; location integrity not verified.'
                : 'Mock-location indicator not supplied by the client; location integrity not verified.';

            // Deliberately NOT flagged - see the note above about "unknown".
            return [false, $note];
        }

        return [false, null];
    }

    /**
     * May this person check THEMSELVES in to this event?
     *
     * Only the self-service path (checkIn) comes here. recordManually() does
     * not: a manual record is the organizer's own decision about someone who
     * turned up, it is written with their user id and an OrganizerOverride
     * adjustment, and it stays theirs to make.
     *
     * THE TARGETING CHECK IS NOT REDUNDANT WITH THE REGISTRATION CHECK.
     * Registration is only consulted when the event requires registration. An
     * event with registration switched off had no audience check here at all,
     * so anyone holding a valid QR code could check in to a department- or
     * classification-targeted event they were never part of. Asking the policy
     * closes that without duplicating the rule: EventPolicy::participate is
     * the single definition of participant eligibility, and the organizer and
     * administrators pass it by their own clause there.
     */
    protected function assertEligible(Event $event, ?int $userId, ?int $externalId): void
    {
        if ($externalId) {
            if (! $event->allow_external_participants) {
                $this->fail(403, 'EXTERNAL_PARTICIPATION_DISABLED', 'External participation is not enabled for this event.');
            }
            return;
        }

        $user = $userId ? User::find($userId) : null;
        if (! $user || ! $user->can('participate', $event)) {
            $this->fail(403, 'NOT_ELIGIBLE', 'This event is not open to you.');
        }

        if ($event->enable_registration) {
            $registered = EventRegistration::where('event_id', $event->event_id)
                ->where('user_id', $userId)->where('registration_status', 'Registered')->exists();
            if (! $registered) {
                $this->fail(403, 'NOT_ELIGIBLE', 'You must be registered for this event to check in.');
            }
        }
    }

    protected function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'error'   => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
