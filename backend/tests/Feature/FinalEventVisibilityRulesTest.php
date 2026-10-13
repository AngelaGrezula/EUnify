<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventAttachment, EventCollaborator, CollaboratorType,
                AttendanceSession, Classification, Department, GuestParticipant, Notification};
use App\Services\{GuestAccessService, NotificationService, QrTokenService};
use Illuminate\Support\Facades\{Gate, Hash};

/**
 * THE FINAL VISIBILITY RULES - discovery, read-only viewing, participant
 * lists, participation, management and notifications kept apart.
 *
 *   Public          discoverable and readable by every account; targeting
 *                   restricts participation and notifications only (Rule A).
 *   Internal        discoverable and readable by every institutional account;
 *                   a non-matching viewer gets a READ-ONLY preview
 *                   (can_participate=false, no meeting link, poster only) and
 *                   the event stays out of their participant lists.
 *   Invitation-Only invitation AND every selected targeting dimension.
 *   Guests          Public only; joining follows allow_external_participants.
 *   Management      (collaborators, activity log, internal documents) only for
 *                   the administrator, owner and invited collaborators.
 */
class FinalEventVisibilityRulesTest extends TestCase
{
    use UsesEunifySchema;

    private Department $cea;
    private Department $ccms;
    private Classification $faculty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cea  = Department::firstOrCreate(['department_code' => 'CEA'],  ['department_name' => 'College of Engineering and Architecture']);
        $this->ccms = Department::firstOrCreate(['department_code' => 'CCMS'], ['department_name' => 'College of Computing and Multimedia Studies']);
        $this->faculty = Classification::firstOrCreate(['classification_name' => 'Faculty']);
    }

    private function user(string $email, array $roles, string $type = 'Faculty', ?Department $dept = null, string $status = 'Active'): User
    {
        $u = User::create([
            'first_name' => 'F', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'V'.substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => $status,
            'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh(['roles', 'classifications']);
    }

    private function event(User $owner, array $over = [], array $deptIds = [], array $classIds = []): Event
    {
        $e = Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Final '.uniqid(), 'description' => 'd', 'event_mode' => 'Hybrid',
            'venue_text' => 'Hall', 'meeting_link' => 'https://meet.example.edu/secret',
            'start_datetime' => now()->addDays(2), 'end_datetime' => now()->addDays(2)->addHours(2),
            'visibility_type' => 'Internal', 'event_status' => 'Published', 'published_at' => now(),
            'enable_registration' => true, 'enable_attendance' => true,
            'allow_external_participants' => false,
        ], $over));
        $e->departments()->sync($deptIds);
        $e->targetClassifications()->sync($classIds);
        return $e->fresh();
    }

    private function attach(Event $e, string $purpose, string $name): void
    {
        EventAttachment::create(['event_id' => $e->event_id, 'purpose' => $purpose,
            'original_filename' => $name, 'stored_path' => 'x/'.$name, 'mime_type' => 'application/pdf',
            'file_size_bytes' => 10, 'uploaded_by' => $e->organizer_id]);
    }

    private function calendar(User $u): array
    {
        return array_column($this->actingAs($u, 'sanctum')
            ->getJson('/api/v1/events/calendar?from='.now()->toDateString().'&to='.now()->addDays(10)->toDateString())
            ->assertOk()->json('data'), 'event_id');
    }

    private function upcoming(User $u): array
    {
        return array_column($this->actingAs($u, 'sanctum')
            ->getJson('/api/v1/events?tab=upcoming&scope=participant')->assertOk()->json('data'), 'event_id');
    }

    /* =================================================== Internal: read-only preview */

    /** The reported case: target changed to another department, Liza taps it on mobile. */
    public function test_a_non_matching_internal_user_gets_a_read_only_preview_not_a_403(): void
    {
        $owner = $this->user('own1.fv@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $liza  = $this->user('liza.fv@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty', $this->cea);
        $event = $this->event($owner, [], [$this->ccms->department_id]);
        $this->attach($event, 'poster', 'poster.png');
        $this->attach($event, 'budget_document', 'budget-2026.xlsx');

        $this->assertContains($event->event_id, $this->calendar($liza), 'discoverable on the calendar');
        $this->assertNotContains($event->event_id, $this->upcoming($liza), 'not in the participant list');

        $res = $this->actingAs($liza, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk()
            ->assertJsonPath('data.can_participate', false)
            ->assertJsonPath('data.meeting_link', null);
        $this->assertSame(['poster'], array_column($res->json('data.attachments'), 'purpose'),
            'Internal documents are not listed in a preview.');

        // Basic read endpoints the details screens call keep working.
        $this->actingAs($liza, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/program-items")->assertOk();
        $this->actingAs($liza, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/sessions")->assertForbidden();

        // Every participant action is refused.
        $this->actingAs($liza, 'sanctum')->postJson("/api/v1/events/{$event->event_id}/register")->assertForbidden();
        $session = AttendanceSession::create(['event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2),
            'grace_minutes' => 15, 'require_geofence' => false, 'qr_rotation_seconds' => 60,
            'session_status' => 'Open']);
        $token = app(QrTokenService::class)->currentToken($session);
        $this->actingAs($liza, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $session->session_id, 'token_value' => $token->token_value])->assertForbidden();

        // And the management data stays with the people running it.
        $this->actingAs($liza, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/collaborators")->assertForbidden();
        $this->actingAs($liza, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/activity-logs")->assertForbidden();
        $this->assertFalse($liza->can('update', $event));
        $this->assertFalse($liza->can('viewReport', $event));
    }

    public function test_a_matching_internal_user_sees_it_in_upcoming_and_may_participate(): void
    {
        $owner = $this->user('own2.fv@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $match = $this->user('m2.fv@mseuf.edu.ph', ['Participant'], 'Faculty', $this->cea);
        $event = $this->event($owner, [], [$this->cea->department_id], [$this->faculty->classification_id]);
        $this->attach($event, 'budget_document', 'budget.xlsx');

        $this->assertContains($event->event_id, $this->calendar($match));
        $this->assertContains($event->event_id, $this->upcoming($match));
        $res = $this->actingAs($match, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk()
            ->assertJsonPath('data.can_participate', true)
            ->assertJsonPath('data.meeting_link', 'https://meet.example.edu/secret');
        $this->assertSame([], $res->json('data.attachments'), 'participants see the poster only');
        $this->actingAs($match, 'sanctum')->postJson("/api/v1/events/{$event->event_id}/register")->assertSuccessful();
    }

    /** Suspended/inactive accounts are not recognized institutional accounts. */
    public function test_an_unrecognized_account_is_not_given_the_internal_preview(): void
    {
        $owner = $this->user('own3.fv@mseuf.edu.ph', ['Organizer'], 'Staff');
        $suspended = $this->user('sus.fv@mseuf.edu.ph', ['Participant'], 'Faculty', null, 'Suspended');
        $event = $this->event($owner);

        $this->assertFalse($suspended->isInstitutionalAccount());
        $this->assertFalse($suspended->can('view', $event));
        $this->assertFalse($suspended->can('participate', $event));
        $this->assertSame([], Event::whereKey($event->event_id)->audienceIncludes($suspended)->pluck('event_id')->all());
    }

    /* =================================================== Public (Rule A) */

    public function test_a_targeted_public_event_is_seen_by_all_and_only_the_target_is_notified(): void
    {
        $owner   = $this->user('own4.fv@mseuf.edu.ph', ['Organizer'], 'Staff');
        $faculty = $this->user('f4.fv@mseuf.edu.ph', ['Participant'], 'Faculty');
        $student = $this->user('s4.fv@mseuf.edu.ph', ['Participant'], 'Student');
        $targeted   = $this->event($owner, ['visibility_type' => 'Public'], [], [$this->faculty->classification_id]);
        $untargeted = $this->event($owner, ['visibility_type' => 'Public']);

        foreach ([$faculty, $student] as $u) {
            $this->assertContains($targeted->event_id, $this->calendar($u));
            $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$targeted->event_id}")->assertOk();
        }
        $this->actingAs($student, 'sanctum')->postJson("/api/v1/events/{$targeted->event_id}/register")->assertForbidden();
        $this->actingAs($faculty, 'sanctum')->postJson("/api/v1/events/{$targeted->event_id}/register")->assertSuccessful();

        $svc = app(NotificationService::class);
        $svc->notifyEventAudience($targeted, 'Targeted', 'm', 'Announcement');
        $svc->notifyEventAudience($untargeted, 'Untargeted', 'm', 'Announcement');
        $got = fn (User $u, string $t) => Notification::where('user_id', $u->user_id)->where('title', $t)->exists();
        $this->assertTrue($got($faculty, 'Targeted'));
        $this->assertFalse($got($student, 'Targeted'), 'targeting narrows participant notifications');
        $this->assertTrue($got($faculty, 'Untargeted'));
        $this->assertTrue($got($student, 'Untargeted'));
    }

    /* =================================================== Owner, collaborators, admin */

    public function test_owner_management_is_separate_from_participant_lists(): void
    {
        $owner = $this->user('own5.fv@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty', $this->cea);
        $event = $this->event($owner, [], [$this->ccms->department_id]);
        $this->attach($event, 'budget_document', 'budget.xlsx');

        $this->assertContains($event->event_id, $this->calendar($owner));
        $this->assertNotContains($event->event_id, $this->upcoming($owner));
        $this->assertContains($event->event_id, array_column($this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/events?tab=upcoming&scope=staff')->assertOk()->json('data'), 'event_id'));
        $res = $this->actingAs($owner, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk();
        $this->assertSame(['budget_document'], array_column($res->json('data.attachments'), 'purpose'));
        $this->actingAs($owner, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/collaborators")->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/activity-logs")->assertOk();
        $this->assertTrue($owner->can('update', $event));
    }

    public function test_collaborators_keep_their_access_and_gain_no_participation(): void
    {
        $owner   = $this->user('own6.fv@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $pending = $this->user('pc.fv@mseuf.edu.ph', ['Organizer'], 'Student', $this->cea);
        $accepted = $this->user('ac.fv@mseuf.edu.ph', ['Organizer', 'Participant'], 'Student', $this->cea);
        $event = $this->event($owner, ['visibility_type' => 'Invitation-Only']);
        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer'])->collaborator_type_id;
        EventCollaborator::create(['event_id' => $event->event_id, 'user_id' => $pending->user_id,
            'collaborator_type_id' => $type, 'invitation_status' => 'Pending', 'invited_by' => $owner->user_id]);
        EventCollaborator::create(['event_id' => $event->event_id, 'user_id' => $accepted->user_id,
            'collaborator_type_id' => $type, 'invitation_status' => 'Accepted', 'can_edit_event' => true,
            'invited_by' => $owner->user_id]);

        foreach ([$pending, $accepted] as $c) {
            $this->assertContains($event->event_id, $this->calendar($c));
            $this->actingAs($c, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk()
                ->assertJsonPath('data.can_participate', false);
            $this->actingAs($c, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/collaborators")->assertOk();
        }
        $this->assertFalse($pending->can('update', $event));
        $this->assertTrue($accepted->can('update', $event));
        $this->assertNotContains($event->event_id, $this->upcoming($accepted));
    }

    public function test_the_administrator_sees_and_manages_everything(): void
    {
        $admin = $this->user('adm.fv@mseuf.edu.ph', ['Administrator'], 'Staff');
        $owner = $this->user('own7.fv@mseuf.edu.ph', ['Organizer'], 'Staff');
        $ids = [
            $this->event($owner, [], [$this->ccms->department_id])->event_id,
            $this->event($owner, ['visibility_type' => 'Invitation-Only'])->event_id,
            $this->event($owner, ['visibility_type' => 'Public'], [], [$this->faculty->classification_id])->event_id,
        ];
        $cal = $this->calendar($admin);
        foreach ($ids as $id) {
            $this->assertContains($id, $cal);
            $this->actingAs($admin, 'sanctum')->getJson("/api/v1/events/{$id}/collaborators")->assertOk();
        }
    }

    /* =================================================== WebSocket channels */

    /**
     * Channel authorization uses viewReport / manageAttendance, never view(), so
     * the wider read-only preview opens no live attendance or report stream.
     */
    public function test_a_read_only_viewer_is_refused_every_realtime_channel(): void
    {
        $owner  = $this->user('own8.fv@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $viewer = $this->user('v8.fv@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty', $this->cea);
        $event  = $this->event($owner, [], [$this->ccms->department_id]);
        $session = AttendanceSession::create(['event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2),
            'grace_minutes' => 15, 'require_geofence' => false, 'qr_rotation_seconds' => 60,
            'session_status' => 'Open']);

        $this->assertTrue($viewer->can('view', $event), 'fixture: the preview is allowed');
        $this->assertFalse(Gate::forUser($viewer)->allows('viewReport', $event));
        $this->assertFalse(Gate::forUser($viewer)->allows('manageAttendance', $event));

        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'test-key', 'secret' => 'test-secret', 'app_id' => 'test-app',
            'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
        ]]);
        // Channels are registered on the broadcaster that existed at boot (the
        // null driver unless the environment configures Reverb); register the
        // SAME routes/channels.php callbacks on the Reverb driver used here.
        require base_path('routes/channels.php');
        foreach (['private-event.'.$event->event_id, 'private-session.'.$session->session_id] as $channel) {
            $this->actingAs($viewer, 'sanctum')->postJson('/api/broadcasting/auth',
                ['socket_id' => '1234.5678', 'channel_name' => $channel])->assertForbidden();
            $this->actingAs($owner, 'sanctum')->postJson('/api/broadcasting/auth',
                ['socket_id' => '1234.5678', 'channel_name' => $channel])->assertOk();
        }
    }

    /* =================================================== Guests */

    private function guestToken(): string
    {
        $this->postJson('/api/v1/guest/register', [
            'full_name' => 'Juan Dela Cruz', 'email' => 'juan.fv@example.com',
            'organization' => 'ABC Company', 'participant_type' => 'Industry Partner',
        ])->assertCreated();
        $guest = GuestParticipant::where('email', 'juan.fv@example.com')->firstOrFail();
        $code = app(GuestAccessService::class)->issueVerificationCode($guest);
        $this->app['auth']->forgetGuards();
        return $this->postJson('/api/v1/guest/verify', ['email' => $guest->email, 'code' => $code])
            ->assertOk()->json('data.token');
    }

    private function asGuest(string $token): self
    {
        $this->app['auth']->forgetGuards();
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_a_guest_reads_public_details_with_joining_off_and_never_sees_internal_or_invite_only(): void
    {
        $owner    = $this->user('own9.fv@mseuf.edu.ph', ['Organizer'], 'Staff');
        $public   = $this->event($owner, ['visibility_type' => 'Public', 'allow_external_participants' => false]);
        $internal = $this->event($owner, ['allow_external_participants' => true]);
        $invite   = $this->event($owner, ['visibility_type' => 'Invitation-Only', 'allow_external_participants' => true]);
        $token = $this->guestToken();

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$public->event_id}")->assertOk()
            ->assertJsonPath('data.can_participate', false)
            ->assertJsonPath('data.meeting_link', null);
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$public->event_id}/register")
            ->assertStatus(403);

        foreach ([$internal, $invite] as $e) {
            $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}")->assertForbidden();
        }
        $cal = array_column($this->asGuest($token)->getJson('/api/v1/guest/calendar?from='
            .now()->toDateString().'&to='.now()->addDays(10)->toDateString())->assertOk()->json('data.events'), 'event_id');
        $this->assertContains($public->event_id, $cal);
        $this->assertNotContains($internal->event_id, $cal);
        $this->assertNotContains($invite->event_id, $cal);
    }

    public function test_a_registered_guest_receives_the_meeting_link(): void
    {
        $owner  = $this->user('own10.fv@mseuf.edu.ph', ['Organizer'], 'Staff');
        $public = $this->event($owner, ['visibility_type' => 'Public', 'allow_external_participants' => true]);
        $token  = $this->guestToken();

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$public->event_id}")->assertOk()
            ->assertJsonPath('data.meeting_link', null);
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$public->event_id}/register")->assertSuccessful();
        $this->asGuest($token)->getJson("/api/v1/guest/events/{$public->event_id}")->assertOk()
            ->assertJsonPath('data.registered', true)
            ->assertJsonPath('data.meeting_link', 'https://meet.example.edu/secret');
    }
}
