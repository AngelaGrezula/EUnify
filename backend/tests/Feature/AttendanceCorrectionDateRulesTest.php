<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, AttendanceSession, AttendanceRecord, AttendanceAdjustment};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * CORRECTED TIMES MUST FALL ON THE SESSION'S CALENDAR DAY(S) AND NOT IN THE FUTURE.
 *
 * The first version accepted anything within 12 hours either side of the
 * session and up to five minutes ahead of the clock, so 23:30 the evening
 * before a morning session, or 01:00 the morning after an evening one, passed.
 * The clock is frozen at 2026-10-11 16:00 (Asia/Manila) so every case is exact.
 */
class AttendanceCorrectionDateRulesTest extends TestCase
{
    use UsesEunifySchema;

    private const TZ = 'Asia/Manila';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => self::TZ]);
        date_default_timezone_set(self::TZ);
        Carbon::setTestNow(Carbon::parse('2026-10-11 16:00:00', self::TZ));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $prefix, array $roles, string $type = 'Student'): User
    {
        $email = $prefix.'.'.uniqid().'@mseuf.edu.ph';
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'Dates', 'email' => $email,
            'employee_number' => 'D'.substr(md5($email), 0, 8),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    /** @return array{0: User, 1: AttendanceRecord, 2: AttendanceSession} */
    private function sessionWithRecord(string $start, string $end, string $checkIn, ?string $checkOut = null): array
    {
        $owner = $this->user('own', ['Organizer'], 'Faculty');
        $p     = $this->user('p', ['Participant']);
        $event = Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Dates '.uniqid(), 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => Carbon::parse($start, self::TZ)->subHour(), 'end_datetime' => Carbon::parse($end, self::TZ)->addHour(),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => now()->subDays(5),
            'enable_attendance' => true,
        ]);
        $session = AttendanceSession::create(['event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => Carbon::parse($start, self::TZ), 'session_end' => Carbon::parse($end, self::TZ),
            'grace_minutes' => 15, 'require_checkout' => true, 'require_geofence' => false,
            'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
        $record = AttendanceRecord::create(['session_id' => $session->session_id, 'user_id' => $p->user_id,
            'attendance_status' => 'Present', 'attendance_method' => 'QR',
            'check_in_time' => Carbon::parse($checkIn, self::TZ),
            'check_out_time' => $checkOut ? Carbon::parse($checkOut, self::TZ) : null]);
        return [$owner, $record, $session];
    }

    private function correct(User $owner, AttendanceRecord $r, array $body)
    {
        return $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times", $body + ['reason' => 'Correcting a mistake']);
    }

    public function test_a_correction_on_the_session_date_is_accepted_including_early_and_late_that_day(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-11 08:05');

        $this->correct($owner, $r, ['check_in_time' => '2026-10-11 07:30:00',     // early arrival, same date
                                    'check_out_time' => '2026-10-11 15:00:00'])   // late check-out, same date
            ->assertOk();
        $r->refresh();
        $this->assertSame('2026-10-11 07:30', $r->check_in_time->format('Y-m-d H:i'));
        $this->assertSame('2026-10-11 15:00', $r->check_out_time->format('Y-m-d H:i'));
        $this->assertSame('Present', $r->attendance_status, 'status is not recalculated');
        $this->assertSame(1, AttendanceAdjustment::where('attendance_id', $r->attendance_id)->count());
    }

    public function test_the_previous_calendar_day_is_refused_even_within_twelve_hours(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-11 08:05');

        // 23:30 the night before is 8.5 hours before the session - accepted by
        // the old padding, refused now.
        $this->correct($owner, $r, ['check_in_time' => '2026-10-10 23:30:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_OUTSIDE_SESSION');
        $this->assertSame('2026-10-11 08:05', $r->fresh()->check_in_time->format('Y-m-d H:i'));
        $this->assertSame(0, AttendanceAdjustment::where('attendance_id', $r->attendance_id)->count());
    }

    public function test_the_next_calendar_day_is_refused_even_within_twelve_hours(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-09 18:00', '2026-10-09 20:00', '2026-10-09 18:05');

        $this->correct($owner, $r, ['check_out_time' => '2026-10-10 01:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_OUTSIDE_SESSION');
        $this->correct($owner, $r, ['check_out_time' => '2026-10-09 23:59:00'])->assertOk();
    }

    public function test_an_overnight_session_accepts_each_date_it_spans_and_nothing_beyond(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-09 22:00', '2026-10-10 02:00', '2026-10-09 22:10');

        $this->correct($owner, $r, ['check_in_time' => '2026-10-09 21:30:00',
                                    'check_out_time' => '2026-10-10 01:30:00'])->assertOk();
        $this->correct($owner, $r, ['check_out_time' => '2026-10-11 00:30:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_OUTSIDE_SESSION');
        $this->correct($owner, $r, ['check_in_time' => '2026-10-08 23:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_OUTSIDE_SESSION');
    }

    public function test_a_multi_day_session_accepts_its_middle_day(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-07 09:00', '2026-10-09 17:00', '2026-10-07 09:05');

        $this->correct($owner, $r, ['check_out_time' => '2026-10-08 12:00:00'])->assertOk();
        $this->correct($owner, $r, ['check_out_time' => '2026-10-10 08:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_OUTSIDE_SESSION');
    }

    public function test_any_time_after_the_current_server_time_is_refused(): void
    {
        // Session today, so the date rule would allow the rest of the day.
        [$owner, $r] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-11 08:05');

        // One minute ahead - the old five-minute allowance accepted this.
        $this->correct($owner, $r, ['check_out_time' => '2026-10-11 16:01:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_IN_FUTURE');
        $this->correct($owner, $r, ['check_in_time' => '2026-10-11 20:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_IN_FUTURE');
        // Exactly now is not in the future.
        $this->correct($owner, $r, ['check_out_time' => '2026-10-11 16:00:00'])->assertOk();
    }

    public function test_a_check_out_before_the_check_in_is_refused(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-11 08:30');

        $this->correct($owner, $r, ['check_out_time' => '2026-10-11 08:10:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'CHECKOUT_BEFORE_CHECKIN');
        $this->correct($owner, $r, ['check_in_time' => '2026-10-11 09:00:00', 'check_out_time' => '2026-10-11 08:45:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'CHECKOUT_BEFORE_CHECKIN');
        $this->assertNull($r->fresh()->check_out_time);
    }

    // ---- Legacy records: written under the earlier 12-hour allowance ----------

    /**
     * Check-in at 23:30 the night before an 08:00 session - accepted by the old
     * rule, outside the new one. Correcting only the check-out must not be
     * blocked by that untouched check-in; check-out-after-check-in still holds.
     */
    public function test_correcting_only_the_check_out_is_not_blocked_by_an_untouched_legacy_check_in(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-10 23:30');

        $this->correct($owner, $r, ['check_out_time' => '2026-10-11 09:45:00'])->assertOk();
        $r->refresh();
        $this->assertSame('2026-10-10 23:30', $r->check_in_time->format('Y-m-d H:i'), 'the legacy time is left exactly as it was');
        $this->assertSame('2026-10-11 09:45', $r->check_out_time->format('Y-m-d H:i'));
        $this->assertSame(1, AttendanceAdjustment::where('attendance_id', $r->attendance_id)->count(), 'audited');
        $this->assertSame(1, AttendanceRecord::where('session_id', $r->session_id)->count(), 'no second record');

        // The form re-sends the untouched check-in (minute precision): still not a correction of it.
        $this->correct($owner, $r, ['check_in_time' => '2026-10-10 23:30:00', 'check_out_time' => '2026-10-11 09:50:00'])
            ->assertOk();
        $this->assertSame('2026-10-10 23:30', $r->fresh()->check_in_time->format('Y-m-d H:i'));
    }

    /** The mirror case: a legacy check-out the next morning, correcting only the check-in. */
    public function test_correcting_only_the_check_in_is_not_blocked_by_an_untouched_legacy_check_out(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-09 18:00', '2026-10-09 20:00', '2026-10-09 18:20', '2026-10-10 01:00');

        $this->correct($owner, $r, ['check_in_time' => '2026-10-09 18:05:00'])->assertOk();
        $r->refresh();
        $this->assertSame('2026-10-09 18:05', $r->check_in_time->format('Y-m-d H:i'));
        $this->assertSame('2026-10-10 01:00', $r->check_out_time->format('Y-m-d H:i'));
    }

    public function test_a_status_only_correction_is_not_blocked_by_untouched_legacy_times(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-10 23:30', '2026-10-11 10:15');

        $this->correct($owner, $r, ['attendance_status' => 'Late'])->assertOk();
        $r->refresh();
        $this->assertSame('Late', $r->attendance_status);
        $this->assertSame('2026-10-10 23:30', $r->check_in_time->format('Y-m-d H:i'));
        $this->assertSame(1, AttendanceAdjustment::where('attendance_id', $r->attendance_id)->count());
    }

    /** Newly submitted values are never exempt - on a legacy record too. */
    public function test_a_newly_submitted_time_on_a_legacy_record_still_obeys_every_rule(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-10 23:30');

        $this->correct($owner, $r, ['check_out_time' => '2026-10-12 08:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_IN_FUTURE');
        $this->correct($owner, $r, ['check_in_time' => '2026-10-10 22:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_OUTSIDE_SESSION');
        // The final pair is still ordered: a check-out before the (legacy) check-in is refused...
        [$owner2, $r2] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-11 09:30');
        $this->correct($owner2, $r2, ['check_out_time' => '2026-10-11 09:00:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'CHECKOUT_BEFORE_CHECKIN');
        // ...and a reason and the permission are still required.
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times",
            ['attendance_status' => 'Late'])->assertStatus(422);
        $this->correct($this->user('x', ['Organizer'], 'Faculty'), $r, ['attendance_status' => 'Late'])->assertForbidden();
        $this->assertSame(0, AttendanceAdjustment::where('attendance_id', $r->attendance_id)->count());
    }

    /** The existing gates are untouched: a reason is required and only attendance managers may correct. */
    public function test_reason_and_authorization_still_apply(): void
    {
        [$owner, $r] = $this->sessionWithRecord('2026-10-11 08:00', '2026-10-11 10:00', '2026-10-11 08:05');

        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times",
            ['check_in_time' => '2026-10-11 08:00:00'])->assertStatus(422);
        $other = $this->user('other', ['Organizer'], 'Faculty');
        $this->correct($other, $r, ['check_in_time' => '2026-10-11 08:00:00'])->assertForbidden();
        $this->assertSame(0, AttendanceAdjustment::where('attendance_id', $r->attendance_id)->count());
    }
}
