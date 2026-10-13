<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, CollaboratorType, AttendanceSession,
                AttendanceRecord, AttendanceAdjustment, ActivityLog};
use Illuminate\Support\Facades\Hash;

/**
 * THE ROSTER: paged, filtered, and correctable by the people who manage
 * attendance - and nobody else.
 */
class RosterCorrectionTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $email, array $roles, string $type = 'Student'): User
    {
        $u = User::create([
            'first_name' => ucfirst(strtok($email, '.')), 'last_name' => 'Roster', 'email' => $email,
            'employee_number' => 'R'.substr(md5($email), 0, 8),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    /** @return array{0: Event, 1: User, 2: AttendanceSession} */
    private function scenario(): array
    {
        $owner = $this->user('owner.'.uniqid().'@mseuf.edu.ph', ['Organizer'], 'Faculty');
        $event = Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Roster '.uniqid(), 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->subHours(5), 'end_datetime' => now()->subHour(),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => now()->subDay(),
            'enable_attendance' => true,
        ]);
        $session = AttendanceSession::create(['event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => now()->subHours(4), 'session_end' => now()->subHours(2), 'grace_minutes' => 15,
            'require_checkout' => true, 'require_geofence' => false, 'qr_rotation_seconds' => 60,
            'session_status' => 'Closed']);
        return [$event, $owner, $session];
    }

    private function record(AttendanceSession $s, User $u, string $status, $in, $out = null): AttendanceRecord
    {
        return AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $u->user_id,
            'attendance_status' => $status, 'attendance_method' => 'QR', 'check_in_time' => $in, 'check_out_time' => $out]);
    }

    public function test_the_roster_is_paged_searchable_and_filterable(): void
    {
        [, $owner, $s] = $this->scenario();
        for ($i = 1; $i <= 30; $i++) {
            $u = $this->user("p{$i}.".uniqid().'@mseuf.edu.ph', ['Participant']);
            $this->record($s, $u, $i <= 25 ? 'Present' : 'Late', now()->subHours(4)->addMinutes($i));
        }
        $rec = AttendanceRecord::where('session_id', $s->session_id)->first();
        $rec->update(['location_flagged' => true]);

        $p1 = $this->actingAs($owner, 'sanctum')->getJson("/api/v1/sessions/{$s->session_id}/records")->assertOk();
        $this->assertCount(25, $p1->json('data'));
        $this->assertSame(30, $p1->json('meta.total'));
        $this->assertSame(2, $p1->json('meta.last_page'));
        $this->assertSame(30, $p1->json('meta.session_total'));
        $this->assertSame(1, $p1->json('meta.flagged_total'));

        $p2 = $this->actingAs($owner, 'sanctum')->getJson("/api/v1/sessions/{$s->session_id}/records?page=2")->assertOk();
        $this->assertCount(5, $p2->json('data'));
        $this->assertEmpty(array_intersect(array_column($p1->json('data'), 'attendance_id'),
                                           array_column($p2->json('data'), 'attendance_id')), 'no overlap between pages');

        $late = $this->actingAs($owner, 'sanctum')->getJson("/api/v1/sessions/{$s->session_id}/records?status=Late")->assertOk();
        $this->assertSame(5, $late->json('meta.total'));
        $flagged = $this->actingAs($owner, 'sanctum')->getJson("/api/v1/sessions/{$s->session_id}/records?flagged=1")->assertOk();
        $this->assertSame(1, $flagged->json('meta.total'));
        $name = $rec->user->first_name.' '.$rec->user->last_name;   // "P1 Roster" - not P10..P19
        $search = $this->actingAs($owner, 'sanctum')->getJson("/api/v1/sessions/{$s->session_id}/records?search=".urlencode($name))->assertOk();
        $this->assertSame(1, $search->json('meta.total'));
    }

    public function test_an_organizer_corrects_times_in_place_with_an_audit_trail(): void
    {
        [, $owner, $s] = $this->scenario();
        $p = $this->user('pc.'.uniqid().'@mseuf.edu.ph', ['Participant']);
        $in = $s->session_start->copy()->addMinutes(5);
        $r = $this->record($s, $p, 'Present', $in, $in->copy()->addMinutes(3));   // accidental early check-out

        $newIn  = $s->session_start->copy()->addMinutes(2);
        $newOut = $s->session_end->copy()->subMinutes(5);
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times", [
            'check_in_time' => $newIn->format('Y-m-d H:i:s'), 'check_out_time' => $newOut->format('Y-m-d H:i:s'),
            'reason' => 'Participant tapped check-out by mistake',
        ])->assertOk()->assertJsonPath('data.manually_corrected', true);

        $r->refresh();
        $this->assertSame($newIn->format('Y-m-d H:i'), $r->check_in_time->format('Y-m-d H:i'));
        $this->assertSame($newOut->format('Y-m-d H:i'), $r->check_out_time->format('Y-m-d H:i'));
        $this->assertSame('Present', $r->attendance_status, 'status is not silently recomputed');
        $this->assertSame(1, AttendanceRecord::where('session_id', $s->session_id)->where('user_id', $p->user_id)->count());

        $adj = AttendanceAdjustment::where('attendance_id', $r->attendance_id)->latest('adjustment_id')->first();
        $this->assertSame('OrganizerOverride', $adj->adjustment_type);
        $this->assertSame($owner->user_id, (int) $adj->requested_by);
        $this->assertStringContainsString('tapped check-out by mistake', $adj->reason);

        $log = ActivityLog::where('action_type', 'attendance.time_corrected')->where('target_id', $r->attendance_id)->latest('log_id')->first();
        $this->assertNotNull($log, 'the correction is in the audit log');
        $this->assertArrayHasKey('before', $log->changes_json);
        $this->assertArrayHasKey('after', $log->changes_json);
        $this->assertSame($owner->user_id, (int) $log->user_id);

        $row = collect($this->actingAs($owner, 'sanctum')->getJson("/api/v1/sessions/{$s->session_id}/records")->json('data'))
            ->firstWhere('attendance_id', $r->attendance_id);
        $this->assertTrue($row['manually_corrected'], 'the roster marks the record as corrected');

        // Clearing an accidental check-out, and changing the status explicitly.
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times", [
            'clear_check_out' => true, 'attendance_status' => 'Late', 'reason' => 'Arrived after the grace period',
        ])->assertOk();
        $r->refresh();
        $this->assertNull($r->check_out_time);
        $this->assertSame('Late', $r->attendance_status);
    }

    public function test_invalid_times_are_refused_and_nothing_changes(): void
    {
        [, $owner, $s] = $this->scenario();
        $p = $this->user('pi.'.uniqid().'@mseuf.edu.ph', ['Participant']);
        $in = $s->session_start->copy()->addMinutes(5);
        $r = $this->record($s, $p, 'Present', $in);
        $post = fn (array $body) => $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times", $body + ['reason' => 'fix it']);

        $post(['check_out_time' => $in->copy()->subMinute()->format('Y-m-d H:i:s')])
            ->assertStatus(422)->assertJsonPath('error.code', 'CHECKOUT_BEFORE_CHECKIN');
        $post(['check_in_time' => now()->addDay()->format('Y-m-d H:i:s')])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_IN_FUTURE');
        $post(['check_in_time' => $s->session_start->copy()->subDays(3)->format('Y-m-d H:i:s')])
            ->assertStatus(422)->assertJsonPath('error.code', 'TIME_OUTSIDE_SESSION');
        $post(['check_in_time' => $in->format('Y-m-d H:i:s')])
            ->assertStatus(422)->assertJsonPath('error.code', 'NOTHING_TO_CHANGE');
        $this->actingAs($owner, 'sanctum')->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times",
            ['check_in_time' => $in->format('Y-m-d H:i:s')])->assertStatus(422);   // reason required

        $r->refresh();
        $this->assertSame($in->format('Y-m-d H:i'), $r->check_in_time->format('Y-m-d H:i'));
        $this->assertNull($r->check_out_time);
        $this->assertSame(0, AttendanceAdjustment::where('attendance_id', $r->attendance_id)->count());
    }

    public function test_only_attendance_managers_may_correct(): void
    {
        [$event, $owner, $s] = $this->scenario();
        $p = $this->user('pu.'.uniqid().'@mseuf.edu.ph', ['Participant']);
        $r = $this->record($s, $p, 'Present', $s->session_start->copy()->addMinutes(5));
        $body = ['check_in_time' => $s->session_start->copy()->addMinutes(1)->format('Y-m-d H:i:s'), 'reason' => 'nope'];

        $stranger = $this->user('st.'.uniqid().'@mseuf.edu.ph', ['Organizer'], 'Faculty');
        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer'])->collaborator_type_id;
        $noPerm = $this->user('np.'.uniqid().'@mseuf.edu.ph', ['Organizer'], 'Faculty');
        EventCollaborator::create(['event_id' => $event->event_id, 'user_id' => $noPerm->user_id,
            'collaborator_type_id' => $type, 'invitation_status' => 'Accepted', 'invited_by' => $owner->user_id]);
        $withPerm = $this->user('wp.'.uniqid().'@mseuf.edu.ph', ['Organizer'], 'Faculty');
        EventCollaborator::create(['event_id' => $event->event_id, 'user_id' => $withPerm->user_id,
            'collaborator_type_id' => $type, 'invitation_status' => 'Accepted', 'can_manage_attendance' => true,
            'invited_by' => $owner->user_id]);

        foreach ([$p, $stranger, $noPerm] as $u) {
            $this->assertSame(403, $this->actingAs($u, 'sanctum')
                ->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times", $body)->status());
            $this->assertSame(403, $this->actingAs($u, 'sanctum')
                ->getJson("/api/v1/sessions/{$s->session_id}/records")->status());
        }
        $this->assertSame(0, AttendanceAdjustment::where('attendance_id', $r->attendance_id)->count());

        $this->actingAs($withPerm, 'sanctum')->postJson("/api/v1/attendance/{$r->attendance_id}/correct-times", $body)->assertOk();
    }

    public function test_my_attendance_history_pages_newest_first_and_stays_compatible(): void
    {
        [, $owner, $s] = $this->scenario();
        $p = $this->user('ph.'.uniqid().'@mseuf.edu.ph', ['Participant']);
        // One record per session, so make sessions.
        for ($i = 0; $i < 13; $i++) {
            $sess = AttendanceSession::create(['event_id' => $s->event_id, 'session_name' => "S{$i}",
                'session_start' => now()->subHours(4), 'session_end' => now()->subHours(2),
                'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
            $this->record($sess, $p, 'Present', now()->subHours(4)->addMinutes($i));
        }
        $page1 = $this->actingAs($p, 'sanctum')->getJson('/api/v1/my-attendance?page=1&per_page=10')->assertOk();
        $this->assertCount(10, $page1->json('data'));
        $this->assertSame(13, $page1->json('meta.total'));
        $this->assertSame('S12', $page1->json('data.0.session_name'), 'newest first');
        $this->assertNotNull($page1->json('data.0.event_title'));
        $page2 = $this->actingAs($p, 'sanctum')->getJson('/api/v1/my-attendance?page=2&per_page=10')->assertOk();
        $this->assertCount(3, $page2->json('data'));

        // Without paging parameters: the full list as before, no meta.
        $all = $this->actingAs($p, 'sanctum')->getJson('/api/v1/my-attendance')->assertOk();
        $this->assertCount(13, $all->json('data'));
        $this->assertNull($all->json('meta'));
        $this->actingAs($p, 'sanctum')->getJson('/api/v1/my-attendance?per_page=500')->assertStatus(422);
    }
}
