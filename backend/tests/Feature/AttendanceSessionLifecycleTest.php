<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceRecord, Department};
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ONLINE EVENTS TAKE QR ATTENDANCE LIKE ON-GROUND ONES.
 *
 * The defect was in the clients: an Online session the organizer opened (and
 * whose QR the Attendance tab showed) was rendered read-only - "Not recorded",
 * nothing to press - on the web, the mobile app and the guest screens. The
 * server never distinguished the modes. These tests pin the server side of
 * the whole lifecycle for both modes, through the real HTTP routes:
 * create, open, participant sees Open, check in, duplicate scan, close,
 * refused while closed, reopen, check in again - and the gates that must not
 * move: eligibility, registration and the QR itself.
 */
class AttendanceSessionLifecycleTest extends TestCase
{
    use UsesEunifySchema;

    public static function modes(): array
    {
        return ['Online' => ['Online'], 'On-Ground' => ['On-Ground']];
    }

    private function user(string $email, array $roles, string $type = 'Student', ?Department $dept = null): User
    {
        $u = User::create([
            'first_name' => 'L', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'L'.substr(md5($email), 0, 7),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active',
            'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, string $mode, array $over = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => "Lifecycle {$mode} ".uniqid(), 'description' => 'd', 'event_mode' => $mode,
            'venue_text' => $mode === 'Online' ? null : 'Hall',
            'meeting_link' => $mode === 'Online' ? 'https://meet.example.edu/x' : null,
            'start_datetime' => now()->subHour(), 'end_datetime' => now()->addHours(4),
            'visibility_type' => 'Internal', 'event_status' => 'Ongoing', 'published_at' => now()->subDay(),
            'enable_registration' => false, 'enable_attendance' => true,
        ], $over));
    }

    private function createSession(User $owner, Event $e): int
    {
        return $this->actingAs($owner, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/sessions", [
            'session_name'  => 'Main',
            'session_start' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
            'session_end'   => now()->addHours(2)->format('Y-m-d H:i:s'),
            'require_geofence' => false,
        ])->assertCreated()->json('data.session_id');
    }

    private function qr(User $owner, int $sessionId): string
    {
        return $this->actingAs($owner, 'sanctum')->getJson("/api/v1/sessions/{$sessionId}/qr")
            ->assertOk()->json('data.token_value');
    }

    private function checkIn(User $u, int $sessionId, string $token)
    {
        return $this->actingAs($u, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $sessionId, 'token_value' => $token]);
    }

    private function participantSession(User $u, Event $e, int $sessionId): array
    {
        $rows = $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$e->event_id}/sessions")
            ->assertOk()->json('data');
        return collect($rows)->firstWhere('session_id', $sessionId);
    }

    #[DataProvider('modes')]
    public function test_create_open_check_in_close_refuse_reopen(string $mode): void
    {
        $owner = $this->user("own.{$mode}.lc@mseuf.edu.ph", ['Organizer'], 'Faculty');
        $a = $this->user("a.{$mode}.lc@mseuf.edu.ph", ['Participant']);
        $b = $this->user("b.{$mode}.lc@mseuf.edu.ph", ['Participant']);
        $e = $this->event($owner, $mode);

        $sid = $this->createSession($owner, $e);
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/sessions/{$sid}/open")->assertOk();

        // The participant sees the session as Open - not "not recorded".
        $row = $this->participantSession($a, $e, $sid);
        $this->assertSame('Open', $row['effective_status']);
        $this->assertTrue($row['is_open']);

        // Opening a session marks nobody present.
        $this->assertSame(0, AttendanceRecord::where('session_id', $sid)->count());

        // Check in with the organizer's current QR.
        $token = $this->qr($owner, $sid);
        $this->checkIn($a, $sid, $token)->assertCreated()
            ->assertJsonPath('data.attendance_method', 'QR');
        $this->assertContains(AttendanceRecord::where('session_id', $sid)->where('user_id', $a->user_id)
            ->value('attendance_status'), ['Present', 'Late']);

        // A second scan does not create a second record.
        $this->checkIn($a, $sid, $this->qr($owner, $sid))->assertOk();
        $this->assertSame(1, AttendanceRecord::where('session_id', $sid)->where('user_id', $a->user_id)->count());

        // Closed: no further check-ins through this session.
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/sessions/{$sid}/close")->assertOk();
        $this->assertSame('Closed', $this->participantSession($b, $e, $sid)['effective_status']);
        $this->checkIn($b, $sid, $token)->assertStatus(409)->assertJsonPath('error.code', 'SESSION_NOT_OPEN');
        $this->assertSame(0, AttendanceRecord::where('session_id', $sid)->where('user_id', $b->user_id)->count());

        // Reopened: the workflow is restored.
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/sessions/{$sid}/open")->assertOk();
        $this->assertSame('Open', $this->participantSession($b, $e, $sid)['effective_status']);
        $this->checkIn($b, $sid, $this->qr($owner, $sid))->assertCreated();
        $this->assertSame(2, AttendanceRecord::where('session_id', $sid)->count());
    }

    #[DataProvider('modes')]
    public function test_holding_the_qr_does_not_make_an_ineligible_user_eligible(string $mode): void
    {
        $ccms  = Department::firstOrCreate(['department_code' => 'CCMS'], ['department_name' => 'College of Computing and Multimedia Studies']);
        $cea   = Department::firstOrCreate(['department_code' => 'CEA'],  ['department_name' => 'College of Engineering and Architecture']);
        $owner = $this->user("own2.{$mode}.lc@mseuf.edu.ph", ['Organizer'], 'Faculty', $ccms);
        $outsider = $this->user("out.{$mode}.lc@mseuf.edu.ph", ['Participant'], 'Student', $cea);
        $e = $this->event($owner, $mode);
        $e->departments()->sync([$ccms->department_id]);

        $sid = $this->createSession($owner, $e);
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/sessions/{$sid}/open")->assertOk();

        $this->checkIn($outsider, $sid, $this->qr($owner, $sid))->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_ELIGIBLE');
        $this->assertSame(0, AttendanceRecord::where('session_id', $sid)->count());
        // Nor does the read-only preview hand them the session list.
        $this->actingAs($outsider, 'sanctum')->getJson("/api/v1/events/{$e->event_id}/sessions")->assertForbidden();
    }

    #[DataProvider('modes')]
    public function test_registration_is_still_required_when_the_event_asks_for_it(string $mode): void
    {
        $owner = $this->user("own3.{$mode}.lc@mseuf.edu.ph", ['Organizer'], 'Faculty');
        $reg   = $this->user("reg.{$mode}.lc@mseuf.edu.ph", ['Participant']);
        $unreg = $this->user("unr.{$mode}.lc@mseuf.edu.ph", ['Participant']);
        $e = $this->event($owner, $mode, ['enable_registration' => true]);
        EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $reg->user_id,
            'registration_status' => 'Registered']);

        $sid = $this->createSession($owner, $e);
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/sessions/{$sid}/open")->assertOk();
        $token = $this->qr($owner, $sid);

        $this->assertSame(403, $this->checkIn($unreg, $sid, $token)->status());
        $this->checkIn($reg, $sid, $token)->assertCreated();
    }

    /** A wrong code is refused whatever the mode. */
    #[DataProvider('modes')]
    public function test_an_invalid_qr_is_refused(string $mode): void
    {
        $owner = $this->user("own4.{$mode}.lc@mseuf.edu.ph", ['Organizer'], 'Faculty');
        $p = $this->user("p4.{$mode}.lc@mseuf.edu.ph", ['Participant']);
        $e = $this->event($owner, $mode);
        $sid = $this->createSession($owner, $e);
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/sessions/{$sid}/open")->assertOk();

        $this->assertGreaterThanOrEqual(400, $this->checkIn($p, $sid, 'not-a-real-token')->status());
        $this->assertSame(0, AttendanceRecord::where('session_id', $sid)->count());
    }
}
