<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, AttendanceSession, AttendanceRecord, AttendanceAdjustment};
use App\Services\QrTokenService;
use Illuminate\Support\Facades\Hash;

/**
 * A CLOSED SESSION: no new check-ins, but its records stay visible to the
 * organizer with their status, method and times; QR, manual and corrected
 * records sit side by side without disturbing each other.
 */
class SessionRecordsVisibilityTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $prefix, array $roles, string $type = 'Student'): User
    {
        $email = $prefix.'.'.uniqid().'@mseuf.edu.ph';
        $u = User::create(['first_name' => ucfirst($prefix), 'last_name' => 'Vis', 'email' => $email,
            'employee_number' => 'V'.substr(md5($email), 0, 8), 'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active']);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    public function test_a_closed_session_refuses_check_in_but_keeps_its_records_visible(): void
    {
        $o = $this->user('own', ['Organizer'], 'Faculty');
        $e = Event::create(['organizer_id' => $o->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Closed '.uniqid(), 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->subHours(2), 'end_datetime' => now()->addHours(3),
            'visibility_type' => 'Public', 'event_status' => 'Ongoing', 'published_at' => now()->subDay(),
            'enable_registration' => false, 'enable_attendance' => true]);
        $s = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Main',
            'session_start' => now()->subMinutes(60), 'session_end' => now()->addHours(2), 'grace_minutes' => 15,
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Open']);
        [$early, $late, $walkIn, $after] = [$this->user('early', ['Participant']), $this->user('late', ['Participant']),
                                             $this->user('walkin', ['Participant']), $this->user('after', ['Participant'])];

        // QR check-in after the 15-minute grace: Late, method QR, time recorded.
        $token = $this->actingAs($o, 'sanctum')->getJson("/api/v1/sessions/{$s->session_id}/qr")->json('data.token_value');
        $this->actingAs($late, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $s->session_id, 'token_value' => $token])->assertCreated()
            ->assertJsonPath('data.attendance_status', 'Late')->assertJsonPath('data.attendance_method', 'QR');
        // An earlier arrival recorded directly as Present.
        AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $early->user_id,
            'attendance_status' => 'Present', 'attendance_method' => 'QR', 'check_in_time' => now()->subMinutes(55)]);
        // A manual record by the organizer, audited.
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/sessions/{$s->session_id}/manual",
            ['user_id' => $walkIn->user_id, 'attendance_status' => 'Present', 'reason' => 'Signed the paper sheet'])
            ->assertCreated();

        // Close it: no further check-ins.
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/sessions/{$s->session_id}/close")->assertOk();
        $fresh = app(QrTokenService::class)->currentToken($s->fresh());
        $this->actingAs($after, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $s->session_id, 'token_value' => $fresh->token_value])
            ->assertStatus(409)->assertJsonPath('error.code', 'SESSION_NOT_OPEN');

        // The organizer still sees every record, with status, method and times.
        $rows = collect($this->actingAs($o, 'sanctum')->getJson("/api/v1/sessions/{$s->session_id}/records")
            ->assertOk()->json('data'))->keyBy('user_id');
        $this->assertCount(3, $rows);
        $this->assertSame(['Late', 'QR'], [$rows[$late->user_id]['attendance_status'], $rows[$late->user_id]['attendance_method']]);
        $this->assertNotNull($rows[$late->user_id]['check_in_time']);
        $this->assertSame(['Present', 'Manual'], [$rows[$walkIn->user_id]['attendance_status'], $rows[$walkIn->user_id]['attendance_method']]);
        $this->assertTrue($rows[$walkIn->user_id]['manually_corrected'], 'the manual record is marked');
        $this->assertFalse($rows[$early->user_id]['manually_corrected']);
        $this->assertSame(1, AttendanceAdjustment::where('session_id', $s->session_id)->count());
        $this->assertSame(0, AttendanceRecord::where('session_id', $s->session_id)->where('user_id', $after->user_id)->count());
    }
}
