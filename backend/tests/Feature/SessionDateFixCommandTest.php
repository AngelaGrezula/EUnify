<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceSession, AttendanceRecord,
    AttendanceAdjustment, SessionQrToken, ActivityLog, EventReport};
use App\Services\Reporting\{EventAnalyticsService, GeminiNarrativeService, ReportPdfService};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{DB, Hash};

/**
 * eunify:session-date-fix - the one-day event whose second session was saved
 * on the next day.
 *
 * The event's own saved date decides which session is wrong; only that
 * session's start/end move; every attendance row, adjustment and QR token
 * stays byte-for-byte the same; nothing is written without --apply and a
 * confirmation; and a window that cannot fit is reported, not invented.
 */
class SessionDateFixCommandTest extends TestCase
{
    use UsesEunifySchema;

    private const TZ = 'Asia/Manila';

    private function user(string $prefix, array $roles, string $type = 'Student'): User
    {
        $email = $prefix.'.'.uniqid().'@mseuf.edu.ph';
        $u = User::create(['first_name' => ucfirst($prefix), 'last_name' => 'Fix', 'email' => $email,
            'employee_number' => 'F'.substr(md5($email), 0, 8), 'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active']);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $o, string $start, string $end): Event
    {
        return Event::create(['organizer_id' => $o->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'OneDay '.uniqid(), 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => Carbon::parse($start, self::TZ), 'end_datetime' => Carbon::parse($end, self::TZ),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => now()->subMonth(),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => false]);
    }

    private function sessionAt(Event $e, string $name, string $start, string $end): AttendanceSession
    {
        return AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => $name,
            'session_start' => Carbon::parse($start, self::TZ), 'session_end' => Carbon::parse($end, self::TZ),
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
    }

    private function record(AttendanceSession $s, User $u, string $status, string $method, string $in, ?string $out = null): AttendanceRecord
    {
        return AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $u->user_id,
            'attendance_status' => $status, 'attendance_method' => $method,
            'check_in_time' => Carbon::parse($in, self::TZ), 'check_out_time' => $out ? Carbon::parse($out, self::TZ) : null]);
    }

    /** Every dependent row of a session, exactly as stored. */
    private function rows(int $sessionId): array
    {
        return [
            DB::table('attendance_records')->where('session_id', $sessionId)->orderBy('attendance_id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('attendance_adjustments')->where('session_id', $sessionId)->orderBy('adjustment_id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('session_qr_tokens')->where('session_id', $sessionId)->orderBy('qr_token_id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function sampleEvent(): array
    {
        $o = $this->user('own', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-08-19 08:00', '2026-08-19 17:00');
        $am = $this->sessionAt($e, 'Morning', '2026-08-19 09:00', '2026-08-19 12:00');
        $pm = $this->sessionAt($e, 'Afternoon', '2026-08-20 13:00', '2026-08-20 16:00');   // the stray one
        $ps = collect(range(1, 3))->map(fn ($i) => $this->user("p$i", ['Participant']));
        foreach ($ps as $p) EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $p->user_id, 'registration_status' => 'Registered']);
        foreach ($ps as $p) $this->record($am, $p, 'Present', 'QR', '2026-08-19 09:05');
        $this->record($pm, $ps[0], 'Present', 'QR', '2026-08-19 13:02', '2026-08-19 15:58');
        $this->record($pm, $ps[1], 'Late', 'QR', '2026-08-19 13:40');
        $manual = $this->record($pm, $ps[2], 'Present', 'Manual', '2026-08-19 13:10');
        AttendanceAdjustment::create(['attendance_id' => $manual->attendance_id, 'session_id' => $pm->session_id,
            'adjustment_type' => 'OrganizerOverride', 'requested_by' => $o->user_id, 'reason' => 'Paper sheet',
            'previous_status' => null, 'requested_status' => 'Present', 'adjustment_status' => 'Applied',
            'resolved_by' => $o->user_id, 'resolved_at' => now()]);
        SessionQrToken::create(['session_id' => $pm->session_id, 'token_value' => str_repeat('a', 64), 'short_code' => 'ABC123',
            'issued_at' => now(), 'expires_at' => now()->addMinute(), 'is_active' => false]);
        return [$o, $e, $am, $pm];
    }

    public function test_inspection_identifies_the_stray_session_and_writes_nothing(): void
    {
        [, $e, $am, $pm] = $this->sampleEvent();
        $before = [$this->rows($pm->session_id), $pm->fresh()->toArray(), $am->fresh()->toArray()];

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id])
            ->expectsOutputToContain('Event day (source of truth): 2026-08-19')
            ->expectsOutputToContain("Stray session: #{$pm->session_id} \"Afternoon\" is on 2026-08-20")
            ->expectsOutputToContain('2026-08-20 13:00:00  ->  2026-08-19 13:00:00')
            ->expectsOutputToContain('Inspection only. Nothing was written.')
            ->assertSuccessful();

        $this->assertSame($before, [$this->rows($pm->session_id), $pm->fresh()->toArray(), $am->fresh()->toArray()]);
    }

    public function test_apply_moves_only_the_stray_session_and_preserves_every_attendance_row(): void
    {
        [$o, $e, $am, $pm] = $this->sampleEvent();
        $other = $this->event($o, '2026-09-01 08:00', '2026-09-01 17:00');
        $otherStray = $this->sessionAt($other, 'Elsewhere', '2026-09-02 09:00', '2026-09-02 10:00');
        $rowsBefore = $this->rows($pm->session_id);
        $amBefore = $am->fresh()->toArray();
        $eventBefore = $e->fresh()->toArray();
        $amRows = $this->rows($am->session_id);

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true, '--actor' => $o->user_id])
            ->expectsConfirmation("Move session #{$pm->session_id} to 2026-08-19 as shown above?", 'yes')
            ->expectsOutputToContain('Applied.')
            ->expectsOutputToContain('before: 3 records (2 Present, 1 Late, 1 with check-out), 1 adjustments, 1 QR tokens')
            ->expectsOutputToContain('after:  3 records (2 Present, 1 Late, 1 with check-out), 1 adjustments, 1 QR tokens')
            ->expectsOutputToContain('outside the event dates: no')
            ->assertSuccessful();

        $fresh = AttendanceSession::find($pm->session_id);
        $this->assertSame('2026-08-19 13:00:00', $fresh->session_start->setTimezone(self::TZ)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-19 16:00:00', $fresh->session_end->setTimezone(self::TZ)->format('Y-m-d H:i:s'));
        $this->assertSame(2, AttendanceSession::where('event_id', $e->event_id)->count(), 'no session created or deleted');

        $this->assertSame($rowsBefore, $this->rows($pm->session_id), 'records, adjustments and QR tokens are byte-for-byte the same');
        $this->assertSame($amRows, $this->rows($am->session_id));
        $this->assertSame($amBefore, $am->fresh()->toArray(), 'the other session is untouched');
        $this->assertSame($eventBefore, $e->fresh()->toArray(), 'the event is untouched');
        $this->assertSame('2026-09-02', $otherStray->fresh()->session_start->format('Y-m-d'), 'other events are untouched');

        $log = ActivityLog::where('action_type', 'attendance.session_rescheduled')->where('target_id', $pm->session_id)->sole();
        $this->assertSame($o->user_id, $log->user_id);
        $this->assertSame('2026-08-20 13:00:00', $log->changes_json['before']['session_start']);
        $this->assertSame('2026-08-19 13:00:00', $log->changes_json['after']['session_start']);

        // Report figures, narrative facts and PDF now carry one day.
        $a = app(EventAnalyticsService::class)->snapshot($e->fresh());
        $this->assertSame(['2026-08-19'], $a['event']['schedule']['session_dates']);
        $this->assertFalse($a['event']['schedule']['outside_event_dates']);
        $this->assertSame(3, $a['attendance']['attended']);
        $this->assertSame(6, $a['attendance']['record_count']);
        $facts = GeminiNarrativeService::facts($a);
        $this->assertSame(['2026-08-19'], $facts['event_summary']['session_dates']);
        $this->assertArrayNotHasKey('sessions_outside_recorded_event_dates', $facts['event_summary']);
        $html = ReportPdfService::html(['analytics' => $a, 'report_status' => 'Finalized', 'had_ai_draft' => false,
            'narrative' => 'N.', 'version_number' => 1, 'report_id' => 1, 'saved_by' => 'X',
            'version_saved' => now()->toIso8601String(), 'exported_at' => now()->toIso8601String()]);
        $this->assertStringNotContainsString('Attendance sessions held', $html);
        $this->assertStringNotContainsString('Aug 20', $html);
    }

    public function test_the_direction_comes_from_the_event_record_not_from_a_guess(): void
    {
        $o = $this->user('own2', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-08-20 08:00', '2026-08-20 17:00');
        $this->sessionAt($e, 'Morning', '2026-08-20 09:00', '2026-08-20 12:00');
        $stray = $this->sessionAt($e, 'Early', '2026-08-19 09:00', '2026-08-19 10:00');

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true])
            ->expectsConfirmation("Move session #{$stray->session_id} to 2026-08-20 as shown above?", 'yes')
            ->assertSuccessful();
        $this->assertSame('2026-08-20 09:00', $stray->fresh()->session_start->setTimezone(self::TZ)->format('Y-m-d H:i'));
    }

    public function test_a_window_that_does_not_fit_the_event_is_reported_not_invented(): void
    {
        $o = $this->user('own3', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-08-19 08:00', '2026-08-19 12:00');
        $this->sessionAt($e, 'Morning', '2026-08-19 09:00', '2026-08-19 11:00');
        $stray = $this->sessionAt($e, 'Afternoon', '2026-08-20 13:00', '2026-08-20 16:00');

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true])
            ->expectsOutputToContain('which is outside the event\'s 08:00-12:00. No times were invented and nothing was changed')
            ->assertFailed();
        $this->assertSame('2026-08-20 13:00', $stray->fresh()->session_start->setTimezone(self::TZ)->format('Y-m-d H:i'));
    }

    public function test_an_event_stored_over_two_days_is_not_treated_as_one_day(): void
    {
        $o = $this->user('own4', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-08-19 08:00', '2026-08-20 17:00');
        $s = $this->sessionAt($e, 'Day 2', '2026-08-20 09:00', '2026-08-20 10:00');

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true])
            ->expectsOutputToContain('not stored as a one-day event')->assertFailed();
        $this->assertSame('2026-08-20', $s->fresh()->session_start->format('Y-m-d'));
    }

    public function test_check_ins_recorded_on_the_stray_date_need_explicit_acknowledgement(): void
    {
        $o = $this->user('own5', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-08-19 08:00', '2026-08-19 17:00');
        $stray = $this->sessionAt($e, 'Afternoon', '2026-08-20 13:00', '2026-08-20 16:00');
        $this->record($stray, $this->user('pp', ['Participant']), 'Present', 'QR', '2026-08-20 13:05');
        $rows = $this->rows($stray->session_id);

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true])
            ->expectsOutputToContain('1 check-in(s) in this session carry a timestamp that is not on 2026-08-19')
            ->expectsOutputToContain('--accept-record-times')->assertFailed();
        $this->assertSame('2026-08-20', $stray->fresh()->session_start->format('Y-m-d'));

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true, '--accept-record-times' => true])
            ->expectsConfirmation("Move session #{$stray->session_id} to 2026-08-19 as shown above?", 'yes')
            ->assertSuccessful();
        $this->assertSame('2026-08-19', $stray->fresh()->session_start->format('Y-m-d'));
        $this->assertSame($rows, $this->rows($stray->session_id), 'the recorded check-in time is kept as it was');
    }

    public function test_declining_the_confirmation_writes_nothing(): void
    {
        [, $e, , $pm] = $this->sampleEvent();
        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true])
            ->expectsConfirmation("Move session #{$pm->session_id} to 2026-08-19 as shown above?", 'no')
            ->expectsOutputToContain('Cancelled. Nothing was written.')->assertFailed();
        $this->assertSame('2026-08-20', $pm->fresh()->session_start->format('Y-m-d'));
        $this->assertSame(0, ActivityLog::where('action_type', 'attendance.session_rescheduled')->count());
    }

    /**
     * A FINALIZED report keeps the dates it was approved with. Reopened, its
     * draft reads the corrected sessions and flags the narrative's dates as
     * outdated; re-finalized, the PDF carries the single day.
     */
    public function test_finalized_report_keeps_its_figures_until_reopened_then_shows_the_corrected_dates(): void
    {
        [$o, $e, , $pm] = $this->sampleEvent();
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->assertStatus(201)->json('data.report_id');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Recorded for Aug 19, 2026; its sessions were held on Aug 19-20, 2026, outside the recorded date.'])->assertStatus(201);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id])
            ->expectsOutputToContain("Report #{$id}: FINALIZED")->assertSuccessful();
        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true])
            ->expectsConfirmation("Move session #{$pm->session_id} to 2026-08-19 as shown above?", 'yes')->assertSuccessful();

        $final = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->assertSame('saved_with_version', $final->json('data.analytics_basis'));
        $this->assertSame('Aug 19-20, 2026', $final->json('data.analytics.event.schedule.session_date_label'), 'approved version is not rewritten');

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/reopen", ['reason' => 'Session date corrected'])->assertOk();
        $draft = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->assertSame('live', $draft->json('data.analytics_basis'));
        $this->assertSame('Aug 19, 2026', $draft->json('data.analytics.event.schedule.session_date_label'));
        $this->assertFalse($draft->json('data.analytics.event.schedule.outside_event_dates'));
        $moved = collect($draft->json('data.stale_figures'))->keyBy('metric');
        $this->assertSame('Aug 19-20, 2026', $moved['event.schedule.session_date_label']['saved']);
        $this->assertSame('Aug 19, 2026', $moved['event.schedule.session_date_label']['live']);

        $vid = $draft->json('data.current.version_id');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'Held on Aug 19, 2026.', 'base_version_id' => $vid])->assertStatus(201);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
        $this->actingAs($o, 'sanctum')->get("/api/v1/reports/{$id}/pdf")->assertOk();
        $version = EventReport::find($id)->currentVersion;
        $html = ReportPdfService::html(['analytics' => $version->payload()['analytics'], 'report_status' => 'Finalized',
            'had_ai_draft' => false, 'narrative' => $version->narrative(), 'version_number' => $version->version_number,
            'report_id' => $id, 'saved_by' => 'X', 'version_saved' => null, 'exported_at' => 'now']);
        $this->assertStringContainsString('Aug 19, 2026', $html);
        $this->assertStringNotContainsString('Attendance sessions held', $html);
        $this->assertStringNotContainsString('Aug 20', $html);
    }
}
