<?php
namespace App\Services;

use App\Models\{Event, AttendanceSession, AttendanceRecord, User,
                EventExternalParticipant, GuestParticipant, OnlineAttendanceImport};
use App\Services\OnlineAttendance\{OnlineAttendanceParser, ZoomCsvParser, ParsedAttendee};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Reconciles an online meeting platform's attendance export into EUnify.
 *
 * FOR ONLINE EVENTS THIS REPLACES CHECK-IN, NOT THE ATTENDANCE MODEL. Matched
 * attendees become ordinary attendance_records with method 'Online Report', so
 * CertificateService, Event Reports and anything built later read them exactly
 * like a QR check-in. There is no parallel online-attendance system.
 *
 * MATCHING IS BY EXACT EMAIL, normalised for case and whitespace only. Display
 * names are never used: "Juan Dela Cruz" and "J. Dela Cruz" may or may not be
 * the same person, and guessing wrong grants attendance to the wrong participant.
 * Anything unmatched is reported for the organizer to review, never resolved
 * automatically and never turned into a new account or guest.
 */
class OnlineAttendanceService
{
    /** Platform adapters. Adding one here is the only change a new platform needs. */
    protected array $parsers = [];

    public function __construct()
    {
        $zoom = new ZoomCsvParser();
        $this->parsers[$zoom->key()] = $zoom;
    }

    public function parserFor(string $platform): OnlineAttendanceParser
    {
        return $this->parsers[$platform]
            ?? throw new \InvalidArgumentException("No parser for platform [{$platform}].");
    }

    /**
     * Parse, match and apply.
     *
     * @param bool $dryRun when true nothing is written - used to preview a report
     */
    public function apply(Event $event, string $csv, string $platform, int $actorId,
                          ?string $originalName = null, bool $dryRun = false): array
    {
        if ($event->event_mode === 'On-Ground') {
            $this->fail(422, 'ONLINE_REPORT_NOT_APPLICABLE',
                'This event is On-Ground. Online attendance reports apply to Online and Hybrid events.');
        }
        if (! $event->enable_attendance) {
            $this->fail(422, 'ATTENDANCE_DISABLED', 'Attendance is not enabled for this event.');
        }

        try {
            $attendees = $this->parserFor($platform)->parse($csv);
        } catch (\RuntimeException $e) {
            $this->fail(422, 'INVALID_REPORT', $e->getMessage());
        }

        if ($attendees === []) {
            $this->fail(422, 'NO_ATTENDEES',
                'No participant rows with email addresses were found in that report.');
        }

        $session  = $dryRun ? null : $this->sessionFor($event);
        $matched  = [];
        $unmatched = [];
        $created = 0; $updated = 0;

        foreach ($attendees as $attendee) {
            $identity = $this->identify($event, $attendee->email);

            if ($identity === null) {
                // NOT created as a user or guest. Reported only.
                $unmatched[] = [
                    'email' => $attendee->email,
                    'name'  => $attendee->displayName,
                    'duration_minutes' => $attendee->durationMinutes,
                ];
                continue;
            }

            $matched[] = $attendee->email;

            if (! $dryRun) {
                [$isNew] = $this->recordAttendance($session, $identity, $attendee, $actorId);
                $isNew ? $created++ : $updated++;
            }
        }

        $registered = $event->registrations()->where('registration_status', 'Registered')->count();

        $summary = [
            'platform'                => $platform,
            'total_rows'              => count($attendees),
            'registered_participants' => $registered,
            'matched_attendees'       => count($matched),
            'unmatched_attendees'     => count($unmatched),
            // Registered people who never appear in the report. They receive NO
            // attendance - registering is not attending.
            'registered_not_found'    => max(0, $registered - count($matched)),
            'attendance_created'      => $created,
            'attendance_updated'      => $updated,
            'unmatched'               => $unmatched,
            'dry_run'                 => $dryRun,
        ];

        if (! $dryRun) {
            OnlineAttendanceImport::create([
                'event_id'        => $event->event_id,
                'session_id'      => $session?->session_id,
                'platform'        => $platform,
                'original_name'   => $originalName,
                'file_checksum'   => hash('sha256', $csv),
                'total_rows'      => $summary['total_rows'],
                'matched_count'   => $summary['matched_attendees'],
                'unmatched_count' => $summary['unmatched_attendees'],
                'created_count'   => $created,
                'updated_count'   => $updated,
                'unmatched_json'  => $unmatched,
                'imported_by'     => $actorId,
            ]);
        }

        return $summary;
    }

    /**
     * Which EUnify participant does this email belong to?
     *
     * Institutional users first, then this event's external participants, then
     * a master guest identity that has registered for the event. Returns null
     * when nobody matches - deliberately, so the caller reports it rather than
     * inventing an identity.
     *
     * @return array{user_id: ?int, external_participant_id: ?int}|null
     */
    protected function identify(Event $event, string $email): ?array
    {
        $email = strtolower(trim($email));

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user) return ['user_id' => $user->user_id, 'external_participant_id' => null];

        $external = EventExternalParticipant::where('event_id', $event->event_id)
            ->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($external) {
            return ['user_id' => null, 'external_participant_id' => $external->external_participant_id];
        }

        // A master guest who registered for this event gains an event-specific
        // row; match through it so the guest's attendance lands on that row.
        $guest = GuestParticipant::whereRaw('LOWER(email) = ?', [$email])->first();
        if ($guest) {
            $link = EventExternalParticipant::where('event_id', $event->event_id)
                ->where('guest_participant_id', $guest->guest_participant_id)->first();
            if ($link) {
                return ['user_id' => null, 'external_participant_id' => $link->external_participant_id];
            }
        }

        return null;
    }

    /**
     * Create or update the participant's attendance record.
     *
     * IDEMPOTENT. Re-uploading the same report updates the existing record
     * rather than adding a second one, so an organizer who uploads twice does
     * not double the attendance count.
     *
     * @return array{0: bool} whether the record was newly created
     */
    protected function recordAttendance(AttendanceSession $session, array $identity,
                                        ParsedAttendee $attendee, int $actorId): array
    {
        $existing = AttendanceRecord::where('session_id', $session->session_id)
            ->when($identity['user_id'], fn ($q, $id) => $q->where('user_id', $id))
            ->when($identity['external_participant_id'],
                   fn ($q, $id) => $q->where('external_participant_id', $id))
            ->first();

        $payload = [
            'attendance_method'       => 'Online Report',
            'online_join_at'          => $attendee->joinAt,
            'online_leave_at'         => $attendee->leaveAt,
            'online_duration_minutes' => $attendee->durationMinutes,
            'online_session_count'    => $attendee->sessionCount,
            'recorded_by'             => $actorId,
        ];

        if ($existing) {
            // A later report may carry corrected timings. Presence in a valid
            // report satisfies attendance, so the status is raised to Present
            // only if it was not already a qualifying status.
            if (! in_array($existing->attendance_status, ['Present', 'Late'], true)) {
                $payload['attendance_status'] = 'Present';
            }
            // A QR check-in (or an organizer's manual record) in this session
            // keeps its own method and recorder: the report adds its timings,
            // it does not rewrite how the person was actually checked in.
            if ($existing->attendance_method !== 'Online Report'
                && in_array($existing->attendance_status, ['Present', 'Late'], true)) {
                unset($payload['attendance_method'], $payload['recorded_by']);
            }
            $existing->update($payload);
            return [false];
        }

        AttendanceRecord::create($payload + [
            'session_id'              => $session->session_id,
            'user_id'                 => $identity['user_id'],
            'external_participant_id' => $identity['external_participant_id'],
            'attendance_status'       => 'Present',
            'check_in_time'           => $attendee->joinAt ?? now(),
        ]);

        return [true];
    }

    /**
     * The session online attendance is recorded against.
     *
     * Reuses an existing online session if one is already there, so repeated
     * imports stay on the same session and remain idempotent.
     */
    protected function sessionFor(Event $event): AttendanceSession
    {
        $existing = AttendanceSession::where('event_id', $event->event_id)
            ->where('session_name', 'Online Attendance')->first();

        return $existing ?: AttendanceSession::create([
            'event_id'         => $event->event_id,
            'session_name'     => 'Online Attendance',
            'session_start'    => $event->start_datetime,
            'session_end'      => $event->end_datetime,
            'session_status'   => 'Closed',
            'require_geofence' => false,
        ]);
    }

    protected function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
