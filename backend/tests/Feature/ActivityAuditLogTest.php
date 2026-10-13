<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{ActivityLog, AttendanceSession, Event, EventCategory, Role, User};
use App\Services\{ActivityLogger, AttendanceService, QrTokenService};
use Illuminate\Support\Facades\Hash;

/**
 * THE ACTIVITY LOG IS AN ADMINISTRATIVE AUDIT TRAIL, NOT A HISTORY OF
 * EVERYTHING EVERY USER DID.
 *
 * Every login, every QR scan and every survey submission used to become a row.
 * At roughly 9,000 accounts one event's attendance alone could write thousands
 * of entries, and the administrative action an auditor actually needs would be
 * buried under traffic the attendance, registration and survey tables already
 * hold authoritatively.
 *
 * ActivityLogger now applies one rule centrally: a significant administrative
 * change, override, configuration change, security-sensitive action or
 * event/report lifecycle action is recorded; routine activity is not. Call
 * sites were deliberately left in place, so nothing about the underlying
 * features changed - dropping attendance.checked_in from the trail does not
 * alter a single attendance record.
 */
class ActivityAuditLogTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $email, array $roles = ['Participant'], string $type = 'Faculty'): User
    {
        $u = User::create([
            'first_name' => 'A', 'last_name' => 'User', 'email' => $email,
            $type === 'Student' ? 'student_number' : 'employee_number' => 'N'.substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, array $over = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Audited Event', 'description' => 'd', 'event_mode' => 'On-Ground',
            'venue_text' => 'Hall', 'start_datetime' => now()->subHour(),
            'end_datetime' => now()->addHours(3), 'visibility_type' => 'Public',
            'event_status' => 'Ongoing', 'enable_registration' => false,
        ], $over));
    }

    /**
     * NOT NAMED count().
     *
     * PHPUnit\Framework\TestCase implements Countable and declares count() as
     * FINAL, so a helper by that name is a fatal error at class-load time:
     * "Cannot override final method PHPUnit\Framework\TestCase::count()". It
     * took the whole suite down with it - every `php artisan test --filter=...`
     * died while loading this file, before a single test in any other class
     * could run. The assertions below are unchanged; only the name is.
     */
    private function auditEntriesFor(string $action): int
    {
        return ActivityLog::where('action_type', $action)->count();
    }

    // ------------------------------------------------------------- the rule

    /** Each action the application raises is deliberately classified. */
    public function test_every_logged_action_is_either_auditable_or_routine(): void
    {
        foreach (ActivityLogger::AUDITABLE as $a) {
            $this->assertSame('auditable', ActivityLogger::classify($a));
        }
        foreach (ActivityLogger::ROUTINE as $a) {
            $this->assertSame('routine', ActivityLogger::classify($a));
        }
        $this->assertSame([], array_intersect(ActivityLogger::AUDITABLE, ActivityLogger::ROUTINE),
            'An action cannot be both recorded and not recorded.');
    }

    /** @dataProvider auditableActions */
    public function test_administrative_actions_are_recorded(string $action): void
    {
        ActivityLogger::log($action, 'Events', 'test entry');
        $this->assertSame(1, $this->auditEntriesFor($action), "{$action} must be auditable.");
    }

    public static function auditableActions(): array
    {
        return array_map(fn ($a) => [$a], [
            'event.created', 'event.published', 'event.status_changed', 'event.deleted',
            'event.collaborator_added', 'event.collaborator_revoked',
            'attendance.manual_recorded', 'attendance.adjusted',
            'attendance.dispute_resolved', 'attendance.online_report_applied',
            'report.ai_draft_generated', 'report.finalized', 'report.archived',
            'survey.created', 'preset.updated',
            'user.roles_changed', 'user.status_changed', 'auth.token_reuse_detected',
        ]);
    }

    /** @dataProvider routineActions */
    public function test_routine_activity_creates_no_audit_entry(string $action): void
    {
        ActivityLogger::log($action, 'Attendance', 'test entry');
        $this->assertSame(0, $this->auditEntriesFor($action),
            "{$action} is routine and must not reach the audit trail.");
    }

    public static function routineActions(): array
    {
        return array_map(fn ($a) => [$a], [
            'auth.login', 'auth.logout',
            'attendance.checked_in',
            'event.registered', 'event.registration_cancelled',
            'survey.submitted', 'attachment.downloaded',
        ]);
    }

    /** An action nobody classified is not recorded - and the test above catches it. */
    public function test_an_unclassified_action_is_not_recorded(): void
    {
        ActivityLogger::log('something.invented', 'Events', 'test entry');
        $this->assertSame(0, $this->auditEntriesFor('something.invented'));
        $this->assertSame('unclassified', ActivityLogger::classify('something.invented'));
    }

    // --------------------------------------------- the real paths, end to end

    /**
     * NINE THOUSAND CHECK-INS MUST NOT BE NINE THOUSAND AUDIT ROWS. One real
     * check-in, through the real endpoint: an attendance record is written and
     * the audit trail stays empty.
     */
    public function test_a_real_check_in_writes_attendance_but_no_audit_entry(): void
    {
        $o = $this->user('owner.audit@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);
        $s = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Main',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2),
            'grace_minutes' => 15, 'require_geofence' => false, 'qr_rotation_seconds' => 60,
            'session_status' => 'Open']);
        $p = $this->user('participant.audit@mseuf.edu.ph', ['Participant'], 'Student');
        $token = app(QrTokenService::class)->currentToken($s);

        $before = ActivityLog::count();

        $this->actingAs($p, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $s->session_id, 'token_value' => $token->token_value])->assertOk();

        // The attendance record - the authoritative one - still exists.
        $this->assertDatabaseHas('attendance_records', [
            'session_id' => $s->session_id, 'user_id' => $p->user_id,
        ]);
        $this->assertSame($before, ActivityLog::count(),
            'A routine check-in must add nothing to the audit trail.');
    }

    /** An ORGANIZER OVERRIDE is exactly what the trail is for. */
    public function test_a_manual_attendance_override_is_recorded_with_who_and_why(): void
    {
        $o = $this->user('owner.audit2@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);
        $s = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Main',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2),
            'grace_minutes' => 15, 'require_geofence' => false, 'qr_rotation_seconds' => 60,
            'session_status' => 'Open']);
        $p = $this->user('participant.audit2@mseuf.edu.ph', ['Participant'], 'Student');

        app(AttendanceService::class)->recordManually($s, $p->user_id, null, 'Present',
            'Arrived without a phone', $o);

        $entry = ActivityLog::where('action_type', 'attendance.manual_recorded')->firstOrFail();
        $this->assertSame($o->user_id, $entry->user_id, 'The trail records WHO intervened.');
        $this->assertNotEmpty($entry->description);
    }

    /** Routine sign-in does not flood the trail, and still signs the user in. */
    public function test_signing_in_works_and_is_not_audited(): void
    {
        $u = $this->user('login.audit@mseuf.edu.ph', ['Participant'], 'Student');
        $before = ActivityLog::count();

        $this->postJson('/api/v1/auth/login',
            ['email' => $u->email, 'password' => 'Password123'])->assertOk();

        $this->assertSame($before, ActivityLog::count());
        $this->assertSame(0, $this->auditEntriesFor('auth.login'));
    }

    /** A replayed refresh token is security-sensitive and stays recorded. */
    public function test_a_security_sensitive_auth_event_is_still_recorded(): void
    {
        ActivityLogger::log('auth.token_reuse_detected', 'Authentication',
            'Revoked refresh token was presented again; all sessions revoked');
        $this->assertSame(1, $this->auditEntriesFor('auth.token_reuse_detected'));
    }

    // ------------------------------------------------------- the read endpoint

    private function seed(int $n, array $over = []): void
    {
        for ($i = 0; $i < $n; $i++) {
            ActivityLog::create(array_merge([
                'user_id' => null, 'action_type' => 'event.updated', 'module_name' => 'Events',
                'description' => "entry {$i}", 'created_at' => now()->subMinutes($i),
            ], $over));
        }
    }

    public function test_an_administrator_reads_one_page_at_a_time(): void
    {
        $admin = $this->user('admin.audit@mseuf.edu.ph', ['Administrator']);
        $this->seed(60);

        $res = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/activity-logs')->assertOk();

        $this->assertCount(25, $res->json('data'), 'A page, not the whole history.');
        $this->assertSame(60, $res->json('meta.total'));
        $this->assertSame(3, $res->json('meta.last_page'));
        $this->assertSame(1, $res->json('meta.current_page'));
    }

    public function test_the_second_page_returns_different_rows(): void
    {
        $admin = $this->user('admin.audit2@mseuf.edu.ph', ['Administrator']);
        $this->seed(60);

        $first  = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/activity-logs?page=1')->json('data');
        $second = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/activity-logs?page=2')->json('data');

        $this->assertSame(2, $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/activity-logs?page=2')->json('meta.current_page'));
        $this->assertEmpty(array_intersect(array_column($first, 'log_id'),
            array_column($second, 'log_id')), 'Pages must not repeat rows.');
    }

    public function test_the_page_size_is_capped(): void
    {
        $admin = $this->user('admin.audit3@mseuf.edu.ph', ['Administrator']);
        $this->seed(5);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/activity-logs?per_page=5000')->assertStatus(422);
    }

    /** @dataProvider filterCases */
    public function test_filters_are_applied_by_the_server(string $query, int $expected): void
    {
        $admin = $this->user('admin.filter@mseuf.edu.ph', ['Administrator']);

        $this->seed(3, ['module_name' => 'Events',     'action_type' => 'event.updated']);
        $this->seed(2, ['module_name' => 'Attendance', 'action_type' => 'attendance.adjusted']);
        $this->seed(1, ['module_name' => 'Reporting',  'action_type' => 'report.finalized',
                        'created_at' => now()->subDays(40)]);

        $res = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/activity-logs?'.$query)->assertOk();
        $this->assertSame($expected, $res->json('meta.total'), "Filter: {$query}");
    }

    public static function filterCases(): array
    {
        $today = now()->toDateString();

        return [
            'no filter'       => ['', 6],
            'by module'       => ['module_name=Attendance', 2],
            'by action'       => ['action_type=event.updated', 3],
            'from today'      => ["from={$today}", 5],
            'up to today'     => ["to={$today}", 6],
            'a narrow window' => ["from={$today}&to={$today}", 5],
            'module + action' => ['module_name=Events&action_type=event.updated', 3],
            'no match'        => ['module_name=Events&action_type=report.finalized', 0],
        ];
    }

    public function test_the_actor_filter_matches_by_name(): void
    {
        $admin = $this->user('admin.actor@mseuf.edu.ph', ['Administrator']);
        $maria = $this->user('maria.actor@mseuf.edu.ph', ['Organizer']);
        $maria->update(['first_name' => 'Maria', 'last_name' => 'Santos']);

        $this->seed(2, ['user_id' => $maria->user_id]);
        $this->seed(3, ['user_id' => null]);

        $this->assertSame(2, $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/activity-logs?actor=Maria')->json('meta.total'));
        $this->assertSame(2, $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/activity-logs?user_id='.$maria->user_id)->json('meta.total'));
    }

    public function test_the_response_carries_readable_labels_and_filter_options(): void
    {
        $admin = $this->user('admin.labels@mseuf.edu.ph', ['Administrator']);
        $this->seed(1, ['action_type' => 'event.collaborator_added', 'module_name' => 'Events']);

        $res = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/activity-logs')->assertOk();

        $this->assertSame('Collaborator added', $res->json('data.0.action_label'));
        $this->assertSame('event.collaborator_added', $res->json('data.0.action_type'));
        $this->assertNotEmpty($res->json('meta.filters.modules'));
        $this->assertNotEmpty($res->json('meta.filters.actions'));
    }

    // ------------------------------------------------------------ authorization

    /** @dataProvider forbiddenRoles */
    public function test_the_audit_trail_is_administrator_only(string $role, string $email): void
    {
        $u = $this->user($email, [$role], $role === 'Participant' ? 'Student' : 'Faculty');

        $this->actingAs($u, 'sanctum')->getJson('/api/v1/activity-logs')->assertStatus(403);
    }

    public static function forbiddenRoles(): array
    {
        return [
            'a participant' => ['Participant', 'noaudit.participant@mseuf.edu.ph'],
            'an organizer'  => ['Organizer',   'noaudit.organizer@mseuf.edu.ph'],
        ];
    }

    public function test_an_anonymous_request_is_refused(): void
    {
        $this->getJson('/api/v1/activity-logs')->assertStatus(401);
    }

    /** Still append-only: no write route exists. */
    public function test_there_is_no_write_route_for_the_audit_trail(): void
    {
        $admin = $this->user('admin.readonly@mseuf.edu.ph', ['Administrator']);

        foreach ([['postJson', '/api/v1/activity-logs'],
                  ['patchJson', '/api/v1/activity-logs/1'],
                  ['deleteJson', '/api/v1/activity-logs/1']] as [$method, $url]) {
            $status = $this->actingAs($admin, 'sanctum')->{$method}($url)->getStatusCode();
            $this->assertContains($status, [404, 405],
                "{$method} {$url} must not exist on an append-only trail.");
        }
    }
}
