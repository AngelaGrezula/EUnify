<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, EventInvitation, CollaboratorType,
                AttendanceSession, Classification, Department, Survey, SurveyQuestion};
use App\Services\SurveyService;
use Illuminate\Support\Facades\Hash;

/**
 * A READ-ONLY PREVIEW SHOWS THE EVENT, NOT ITS ATTENDANCE OR SURVEY DATA.
 *
 * view() admits read-only previews (Internal events for every institutional
 * account, Public events for everyone). The attendance-sessions list and the
 * survey endpoints used to authorize on view() alone, so such a viewer could
 * read the session configuration (geofence coordinates, radius, GPS
 * tolerance, record counts), the survey list with submission counts, and the
 * questionnaire itself.
 */
class ReadOnlyPreviewDataAccessTest extends TestCase
{
    use UsesEunifySchema;

    private Department $cea;
    private Department $ccms;

    private const MANAGEMENT_SESSION_FIELDS = ['geofence_latitude', 'geofence_longitude',
        'geofence_radius_meters', 'gps_tolerance_meters', 'qr_rotation_seconds', 'records_count', 'has_records'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cea  = Department::firstOrCreate(['department_code' => 'CEA'],  ['department_name' => 'College of Engineering and Architecture']);
        $this->ccms = Department::firstOrCreate(['department_code' => 'CCMS'], ['department_name' => 'College of Computing and Multimedia Studies']);
    }

    private function user(string $email, array $roles, string $type = 'Faculty', ?Department $dept = null): User
    {
        $u = User::create([
            'first_name' => 'R', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'R'.substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active',
            'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh(['roles', 'classifications']);
    }

    /** A CCMS-targeted event with a geofenced session and an open survey with one question. */
    private function scenario(User $owner, array $over = []): array
    {
        $event = Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Preview '.uniqid(), 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->subHour(), 'end_datetime' => now()->addHours(3),
            'visibility_type' => 'Internal', 'event_status' => 'Published', 'published_at' => now(),
            'enable_registration' => false, 'enable_attendance' => false, 'enable_surveys' => true,
        ], $over));
        $event->departments()->sync([$this->ccms->department_id]);

        $session = AttendanceSession::create(['event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2),
            'grace_minutes' => 15, 'require_geofence' => true,
            'geofence_latitude' => 13.9411, 'geofence_longitude' => 121.6232,
            'geofence_radius_meters' => 80, 'gps_tolerance_meters' => 30,
            'qr_rotation_seconds' => 60, 'session_status' => 'Open']);

        $survey = Survey::create(['event_id' => $event->event_id, 'title' => 'Evaluation',
            'opening_datetime' => now()->subHour(), 'closing_datetime' => now()->addDay(),
            'anonymous_mode' => false, 'survey_status' => 'Open']);
        $q = SurveyQuestion::create(['survey_id' => $survey->survey_id,
            'question_text' => 'Secret question text', 'question_type' => 'ShortText', 'display_order' => 1]);

        return [$event->fresh(), $session, $survey, $q];
    }

    private function assertNoManagementFields(array $sessions): void
    {
        foreach ($sessions as $s) {
            foreach (self::MANAGEMENT_SESSION_FIELDS as $f) {
                $this->assertArrayNotHasKey($f, $s, "participant session payload must not carry {$f}");
            }
        }
    }

    public function test_a_non_matching_internal_viewer_sees_the_event_but_no_attendance_or_survey_data(): void
    {
        $owner  = $this->user('own1.ro@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $viewer = $this->user('liza.ro@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty', $this->cea);
        [$event, , $survey, $q] = $this->scenario($owner);

        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk()
            ->assertJsonPath('data.can_participate', false);

        $res = $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/sessions")
            ->assertForbidden();
        $this->assertStringNotContainsString('13.9411', $res->getContent());

        $res = $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/surveys")
            ->assertForbidden();
        $this->assertStringNotContainsString('submissions_count', $res->getContent());

        $res = $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}")
            ->assertForbidden()->assertJsonPath('error.code', 'SURVEY_NOT_ELIGIBLE');
        $this->assertStringNotContainsString('Secret question text', $res->getContent());

        $this->actingAs($viewer, 'sanctum')->postJson("/api/v1/surveys/{$survey->survey_id}/submit",
            ['answers' => [['question_id' => $q->question_id, 'answer_text' => 'x']]])->assertForbidden();

        $mine = $this->actingAs($viewer, 'sanctum')->getJson('/api/v1/my-surveys')->assertOk()->json('data');
        $this->assertNotContains($survey->survey_id, array_column($mine, 'survey_id'),
            'my-surveys lists only the viewer\'s own surveys');

        // Management routes stay management-only.
        foreach (["/api/v1/surveys/{$survey->survey_id}/results", "/api/v1/surveys/{$survey->survey_id}/responses",
                  "/api/v1/surveys/{$survey->survey_id}/access-requests"] as $url) {
            $this->actingAs($viewer, 'sanctum')->getJson($url)->assertForbidden();
        }
    }

    public function test_a_matching_participant_gets_the_participant_shapes(): void
    {
        $owner = $this->user('own2.ro@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $match = $this->user('m2.ro@mseuf.edu.ph', ['Participant'], 'Student', $this->ccms);
        [$event, $session, $survey, $q] = $this->scenario($owner);

        $sessions = $this->actingAs($match, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/sessions")
            ->assertOk()->json('data');
        $this->assertCount(1, $sessions);
        $this->assertSame($session->session_id, $sessions[0]['session_id']);
        $this->assertTrue($sessions[0]['require_geofence']);
        $this->assertSame('Open', $sessions[0]['effective_status']);
        $this->assertArrayHasKey('require_checkout', $sessions[0]);
        $this->assertNoManagementFields($sessions);

        $list = $this->actingAs($match, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/surveys")
            ->assertOk()->json('data');
        $this->assertSame($survey->survey_id, $list[0]['survey_id']);
        $this->assertArrayNotHasKey('submissions_count', $list[0]);

        $this->actingAs($match, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}")->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.questions.0.question_text', 'Secret question text');

        $this->actingAs($match, 'sanctum')->postJson("/api/v1/surveys/{$survey->survey_id}/submit",
            ['answers' => [['question_id' => $q->question_id, 'answer_text' => 'Good']]])->assertCreated();
        $mine = collect($this->actingAs($match, 'sanctum')->getJson('/api/v1/my-surveys')->json('data'))
            ->firstWhere('survey_id', $survey->survey_id);
        $this->assertSame('SURVEY_DONE', $mine['state']);
    }

    /** Someone who already answered keeps their past submission visible, even if the targeting later changes. */
    public function test_a_past_respondent_keeps_their_survey_after_the_targeting_changes(): void
    {
        $owner = $this->user('own3.ro@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $p     = $this->user('p3.ro@mseuf.edu.ph', ['Participant'], 'Student', $this->ccms);
        [$event, , $survey, $q] = $this->scenario($owner);
        app(SurveyService::class)->submitResponse($survey, $p->user_id, null,
            [['question_id' => $q->question_id, 'answer_text' => 'Done']]);

        $event->departments()->sync([$this->cea->department_id]);   // no longer targets them

        $this->actingAs($p, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}")->assertOk()
            ->assertJsonPath('data.already_submitted', true);
        $this->actingAs($p, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/surveys")->assertOk();
        $mine = collect($this->actingAs($p, 'sanctum')->getJson('/api/v1/my-surveys')->json('data'))
            ->firstWhere('survey_id', $survey->survey_id);
        $this->assertSame('SURVEY_DONE', $mine['state']);
    }

    /**
     * FULL DATA FOLLOWS THE EXPLICIT PERMISSION, NOT THE RELATIONSHIP.
     *
     * Administrator, owner, and collaborators granted can_manage_attendance /
     * can_manage_survey get the full session configuration and the survey
     * management data. An accepted collaborator WITHOUT those rights, and a
     * pending one, get the schedule only and no survey counts or questionnaire
     * - viewReport / viewManagement are not management permissions.
     */
    public function test_full_session_and_survey_data_require_the_explicit_management_permission(): void
    {
        $owner = $this->user('own4.ro@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $admin = $this->user('adm4.ro@mseuf.edu.ph', ['Administrator'], 'Staff');
        $attMgr  = $this->user('att4.ro@mseuf.edu.ph', ['Organizer'], 'Faculty', $this->cea);
        $survMgr = $this->user('srv4.ro@mseuf.edu.ph', ['Organizer'], 'Faculty', $this->cea);
        $plain   = $this->user('acc4.ro@mseuf.edu.ph', ['Organizer'], 'Faculty', $this->cea);
        $pending = $this->user('pen4.ro@mseuf.edu.ph', ['Organizer'], 'Faculty', $this->cea);
        [$event, , $survey] = $this->scenario($owner);
        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer'])->collaborator_type_id;
        $collab = fn (User $u, string $status, array $perms = []) => EventCollaborator::create(array_merge([
            'event_id' => $event->event_id, 'user_id' => $u->user_id, 'collaborator_type_id' => $type,
            'invitation_status' => $status, 'invited_by' => $owner->user_id], $perms));
        $collab($attMgr,  'Accepted', ['can_manage_attendance' => true]);
        $collab($survMgr, 'Accepted', ['can_manage_survey' => true]);
        $collab($plain,   'Accepted');
        $collab($pending, 'Pending', ['can_manage_attendance' => true, 'can_manage_survey' => true]);

        // ---- attendance sessions ----
        foreach ([$owner, $admin, $attMgr] as $u) {
            $s = $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/sessions")
                ->assertOk()->json('data.0');
            $this->assertEquals(13.9411, $s['geofence_latitude'], 'manageAttendance keeps the configuration');
            $this->assertEquals(30, $s['gps_tolerance_meters']);
            $this->assertArrayHasKey('has_records', $s);
        }
        foreach ([$survMgr, $plain, $pending] as $u) {
            $res = $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/sessions")->assertOk();
            $this->assertNoManagementFields($res->json('data'));
            $this->assertStringNotContainsString('13.9411', $res->getContent());
            $this->assertSame('Main', $res->json('data.0.session_name'), 'the schedule is still shown');
        }

        // ---- survey management data ----
        foreach ([$owner, $admin, $survMgr] as $u) {
            $list = $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/surveys")
                ->assertOk()->json('data');
            $this->assertArrayHasKey('submissions_count', $list[0]);
            $this->actingAs($u, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}")->assertOk()
                ->assertJsonPath('data.questions.0.question_text', 'Secret question text');
            $this->actingAs($u, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}/results")->assertOk();
        }
        // Not targeted (CEA vs a CCMS event) and without survey rights: no
        // counts, no questionnaire - whether accepted or still pending (even a
        // pending invitation that offers the permission grants nothing yet).
        foreach ([$attMgr, $plain, $pending] as $u) {
            $res = $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/surveys")->assertForbidden();
            $this->assertStringNotContainsString('submissions_count', $res->getContent());
            $res = $this->actingAs($u, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}")->assertForbidden();
            $this->assertStringNotContainsString('Secret question text', $res->getContent());
            $this->actingAs($u, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}/results")->assertForbidden();
        }
        // ...but they still review the basic event details.
        $this->actingAs($pending, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk();
        $this->actingAs($plain, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk();
    }

    /** A collaborator without survey rights who is ALSO an eligible participant reads it as a participant. */
    public function test_an_eligible_collaborator_without_survey_rights_gets_the_participant_view(): void
    {
        $owner = $this->user('own6.ro@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $both  = $this->user('both6.ro@mseuf.edu.ph', ['Organizer', 'Participant'], 'Student', $this->ccms);
        [$event, , $survey] = $this->scenario($owner);
        EventCollaborator::create(['event_id' => $event->event_id, 'user_id' => $both->user_id,
            'collaborator_type_id' => CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer'])->collaborator_type_id,
            'invitation_status' => 'Accepted', 'invited_by' => $owner->user_id]);

        $list = $this->actingAs($both, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/surveys")
            ->assertOk()->json('data');
        $this->assertArrayNotHasKey('submissions_count', $list[0]);
        $this->actingAs($both, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}")->assertOk()
            ->assertJsonPath('data.eligible', true);
        $this->assertNoManagementFields($this->actingAs($both, 'sanctum')
            ->getJson("/api/v1/events/{$event->event_id}/sessions")->assertOk()->json('data'));
    }

    /** Invite Only: the invitation AND every selected target, for sessions and the questionnaire alike. */
    public function test_invite_only_requires_the_invitation_and_the_targets_for_participant_data(): void
    {
        $owner = $this->user('own5.ro@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $inTarget  = $this->user('in5.ro@mseuf.edu.ph', ['Participant'], 'Student', $this->ccms);
        $outTarget = $this->user('out5.ro@mseuf.edu.ph', ['Participant'], 'Student', $this->cea);
        $uninvited = $this->user('un5.ro@mseuf.edu.ph', ['Participant'], 'Student', $this->ccms);
        [$event, , $survey] = $this->scenario($owner, ['visibility_type' => 'Invitation-Only']);
        foreach ([$inTarget, $outTarget] as $u) {
            EventInvitation::create(['event_id' => $event->event_id, 'user_id' => $u->user_id,
                'invitation_status' => 'Pending', 'invited_by' => $owner->user_id]);
        }

        $this->actingAs($inTarget, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/sessions")->assertOk();
        $this->actingAs($inTarget, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}")->assertOk();
        foreach ([$outTarget, $uninvited] as $u) {
            $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/sessions")->assertForbidden();
            $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/surveys")->assertForbidden();
            $this->actingAs($u, 'sanctum')->getJson("/api/v1/surveys/{$survey->survey_id}")->assertForbidden();
        }
    }
}
