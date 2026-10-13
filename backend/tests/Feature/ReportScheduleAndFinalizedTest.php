<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceSession, AttendanceRecord, EventReport};
use App\Services\Reporting\{EventAnalyticsService, GeminiNarrativeService, ReportPdfService};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * SCHEDULE CONSISTENCY, STALE FIGURES AND THE FINALIZED REPORT.
 *
 *  - The event's dates and its sessions cannot drift apart any more: a session
 *    cannot be moved outside the event, nor the event shrunk away from its
 *    sessions. Data that already disagrees is reported, never changed.
 *  - The report, the AI facts and the PDF carry the days sessions actually ran.
 *  - A draft lists figures that moved since its narrative was saved; an
 *    approved report keeps the figures it was approved with, and its PDF
 *    matches them, whatever happens to attendance afterwards.
 */
class ReportScheduleAndFinalizedTest extends TestCase
{
    use UsesEunifySchema;

    private const TZ = 'Asia/Manila';

    private function user(string $prefix, array $roles, string $type = 'Student'): User
    {
        $email = $prefix.'.'.uniqid().'@mseuf.edu.ph';
        $u = User::create(['first_name' => ucfirst($prefix), 'last_name' => 'Sch', 'email' => $email,
            'employee_number' => 'H'.substr(md5($email), 0, 8), 'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active']);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, string $start, string $end, array $over = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Sched '.uniqid(), 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => Carbon::parse($start, self::TZ), 'end_datetime' => Carbon::parse($end, self::TZ),
            'visibility_type' => 'Public', 'event_status' => 'Published', 'published_at' => now()->subWeek(),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => true,
        ], $over));
    }

    private function sessionAt(Event $e, string $name, string $start, string $end): AttendanceSession
    {
        return AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => $name,
            'session_start' => Carbon::parse($start, self::TZ), 'session_end' => Carbon::parse($end, self::TZ),
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
    }

    // ------------------------------------------------------------ schedule rules

    public function test_a_session_cannot_be_moved_outside_its_event(): void
    {
        $o = $this->user('own', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-12-19 08:00', '2026-12-19 17:00');
        $s = $this->sessionAt($e, 'Day 1', '2026-12-19 09:00', '2026-12-19 11:00');

        $this->actingAs($o, 'sanctum')->patchJson("/api/v1/sessions/{$s->session_id}",
            ['session_start' => '2026-12-20 09:00:00', 'session_end' => '2026-12-20 11:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'SESSION_OUTSIDE_EVENT');
        $this->assertSame('2026-12-19', $s->fresh()->session_start->format('Y-m-d'));

        // Inside the window, and renaming, still work.
        $this->actingAs($o, 'sanctum')->patchJson("/api/v1/sessions/{$s->session_id}",
            ['session_start' => '2026-12-19 13:00:00', 'session_end' => '2026-12-19 15:00:00'])->assertOk();
        $this->actingAs($o, 'sanctum')->patchJson("/api/v1/sessions/{$s->session_id}", ['session_name' => 'Afternoon'])->assertOk();
    }

    public function test_the_event_cannot_be_shrunk_away_from_its_sessions(): void
    {
        $o = $this->user('own2', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-12-19 08:00', '2026-12-20 17:00');
        $this->sessionAt($e, 'Day 1', '2026-12-19 09:00', '2026-12-19 11:00');
        $this->sessionAt($e, 'Day 2', '2026-12-20 09:00', '2026-12-20 11:00');

        $this->actingAs($o, 'sanctum')->patchJson("/api/v1/events/{$e->event_id}", ['end_datetime' => '2026-12-19 17:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'SESSIONS_OUTSIDE_EVENT')
            ->assertJsonPath('error.details.sessions', ['Day 2']);
        $this->assertSame('2026-12-20', $e->fresh()->end_datetime->format('Y-m-d'));
    }

    public function test_a_two_day_schedule_is_reported_as_two_days_everywhere(): void
    {
        $o = $this->user('own3', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-08-19 08:00', '2026-08-20 17:00', ['event_status' => 'Completed']);
        $this->sessionAt($e, 'Day 1', '2026-08-19 09:00', '2026-08-19 12:00');
        $this->sessionAt($e, 'Day 2', '2026-08-20 09:00', '2026-08-20 12:00');

        $a = app(EventAnalyticsService::class)->snapshot($e->fresh());
        $this->assertSame('Aug 19-20, 2026', $a['event']['date_label']);
        $this->assertTrue($a['event']['is_multi_day']);
        $this->assertSame(['2026-08-19', '2026-08-20'], $a['event']['schedule']['session_dates']);
        $this->assertFalse($a['event']['schedule']['outside_event_dates']);

        $facts = GeminiNarrativeService::facts($a);
        $this->assertTrue($facts['event_summary']['recorded_as_multi_day']);
        $this->assertSame(['2026-08-19', '2026-08-20'], $facts['event_summary']['session_dates']);
        $this->assertArrayNotHasKey('sessions_outside_recorded_event_dates', $facts['event_summary']);
    }

    /**
     * EXISTING DATA THAT ALREADY DISAGREES (the reported sample: a one-day event
     * whose sessions ran on Aug 19 and Aug 20). Nothing is changed; the report,
     * the AI facts and the PDF all say where the sessions ran, and that the
     * event's own dates do not cover them.
     */
    public function test_sessions_outside_the_event_dates_are_flagged_not_silently_rewritten(): void
    {
        $o = $this->user('own4', ['Organizer'], 'Faculty');
        $e = $this->event($o, '2026-08-19 08:00', '2026-08-19 17:00', ['event_status' => 'Completed']);
        // Written directly, as legacy data would be (the API now refuses this).
        $this->sessionAt($e, 'Day 1', '2026-08-19 09:00', '2026-08-19 12:00');
        $this->sessionAt($e, 'Day 2', '2026-08-20 09:00', '2026-08-20 12:00');

        $a = app(EventAnalyticsService::class)->snapshot($e->fresh());
        $this->assertSame('Aug 19, 2026', $a['event']['date_label'], 'the event record is reported as it is');
        $this->assertSame('Aug 19-20, 2026', $a['event']['schedule']['session_date_label']);
        $this->assertTrue($a['event']['schedule']['outside_event_dates']);

        $facts = GeminiNarrativeService::facts($a);
        $this->assertTrue($facts['event_summary']['sessions_outside_recorded_event_dates']);
        $this->assertSame('Aug 19-20, 2026', $facts['event_summary']['session_date_label']);

        $html = ReportPdfService::html(['analytics' => $a, 'report_status' => 'Finalized', 'had_ai_draft' => false,
            'narrative' => 'N.', 'version_number' => 1, 'report_id' => 1, 'saved_by' => 'X',
            'version_saved' => now()->toIso8601String(), 'exported_at' => now()->toIso8601String()]);
        $this->assertStringContainsString('Attendance sessions held', $html);
        $this->assertStringContainsString("outside the event&#039;s recorded dates", $html);
        $this->assertSame('2026-08-19', $e->fresh()->end_datetime->format('Y-m-d'), 'data is not modified');
    }

    // ------------------------------------------------------------ stale figures and the approved version

    public function test_a_draft_flags_moved_figures_and_an_approved_report_keeps_its_own(): void
    {
        $o = $this->user('own5', ['Organizer'], 'Faculty');
        $e = $this->event($o, now()->subDays(3)->format('Y-m-d 08:00'), now()->subDays(3)->format('Y-m-d 17:00'),
                          ['event_status' => 'Completed', 'enable_surveys' => false]);
        $s = $this->sessionAt($e, 'Main', now()->subDays(3)->format('Y-m-d 09:00'), now()->subDays(3)->format('Y-m-d 11:00'));
        $p1 = $this->user('p1', ['Participant']); $p2 = $this->user('p2', ['Participant']);
        foreach ([$p1, $p2] as $p) EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $p->user_id, 'registration_status' => 'Registered']);
        AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $p1->user_id, 'attendance_status' => 'Present',
            'attendance_method' => 'QR', 'check_in_time' => $s->session_start]);

        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->assertStatus(201)->json('data.report_id');
        $v1 = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'One of two registered participants attended.'])->assertStatus(201)->json('data.current.version_id');

        // Attendance changes after the narrative was saved.
        AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $p2->user_id, 'attendance_status' => 'Late',
            'attendance_method' => 'Manual', 'check_in_time' => $s->session_start]);

        $draft = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->assertSame('live', $draft->json('data.analytics_basis'));
        $this->assertSame(2, $draft->json('data.analytics.attendance.attended'));
        $moved = collect($draft->json('data.stale_figures'))->keyBy('metric');
        $this->assertSame(1, $moved['attendance.attended']['saved']);
        $this->assertSame(2, $moved['attendance.attended']['live']);

        // The organizer edits the draft to match, then approves.
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'Both registered participants attended.', 'base_version_id' => $v1])->assertStatus(201);
        $this->assertSame([], $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->json('data.stale_figures'));
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();

        // Later changes do not alter what was approved.
        $p3 = $this->user('p3', ['Participant']);
        AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $p3->user_id, 'attendance_status' => 'Present',
            'attendance_method' => 'Manual', 'check_in_time' => $s->session_start]);
        $final = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->assertSame('saved_with_version', $final->json('data.analytics_basis'));
        $this->assertSame(2, $final->json('data.analytics.attendance.attended'));
        $this->assertSame('Both registered participants attended.', $final->json('data.current.narrative'));

        // The PDF is built from that approved version and its figures.
        $this->actingAs($o, 'sanctum')->get("/api/v1/reports/{$id}/pdf")->assertOk();
        $version = EventReport::find($id)->currentVersion;
        $this->assertSame(2, $version->payload()['analytics']['attendance']['attended']);
        $html = ReportPdfService::html(['analytics' => $version->payload()['analytics'], 'report_status' => 'Finalized',
            'had_ai_draft' => false, 'narrative' => $version->narrative(), 'version_number' => $version->version_number,
            'report_id' => $id, 'saved_by' => 'X', 'version_saved' => null, 'exported_at' => 'now']);
        $this->assertStringContainsString('Both registered participants attended.', $html);
        $this->assertStringContainsString('Surveys were not enabled for this event', $html, 'survey N/A carries into the PDF');
    }
}
