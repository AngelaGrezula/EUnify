<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, CollaboratorType,
                Classification, Department, AttendanceSession, EventRegistration,
                Survey, AttendanceRecord};
use Illuminate\Support\Facades\Hash;

/**
 * TWO AUTHORIZATION CORRECTIONS.
 *
 * ---------------------------------------------------------------------------
 * 1. A PUBLIC EVENT IS VISIBLE TO EVERYONE. IT IS NOT FOR EVERYONE.
 *
 * EventPolicy::participate() returned true the moment it saw
 * visibility_type === 'Public', before any targeting was consulted. So a
 * public event targeted at one department was open to every Participant in
 * the institution, and the organizer's targeting silently did nothing.
 *
 * That conflated two different questions:
 *
 *   view()        may this person DISCOVER AND READ the event?
 *                 Public still means everyone. UNCHANGED.
 *   participate() is this event actually FOR this person?
 *                 Targeting now applies to Public as well as Internal.
 *
 * A public announcement of a CCMS faculty workshop is still a CCMS faculty
 * workshop. A public event with NO targeting is unaffected, because an empty
 * dimension has never been a filter.
 *
 * The leak was not only on the registration route. AttendanceService::
 * assertEligible() checked registration only when the event REQUIRED
 * registration, so on an event with registration switched off anyone holding
 * a valid QR code could check in to a targeted event they were never part of.
 * And SurveyService::isEligible()'s open-event fall-through let the same
 * person answer the evaluation, which would then be counted in the
 * organizer's analytics. Both now ask the one policy.
 *
 * ---------------------------------------------------------------------------
 * 2. HOLDING THE ORGANIZER ROLE IS NOT A RELATIONSHIP TO AN EVENT.
 *
 * An organizer who does not own an event, was never invited to collaborate on
 * it, and holds no other permission must get the same read-only experience as
 * an uninvolved participant. The API already refused them on every mutation -
 * these tests pin that it keeps refusing, and that nobody who SHOULD have
 * access lost any.
 *
 * The interface half is covered in web/src/lib/eventPermissions.test.js.
 */
class PublicTargetingAndOrganizerAccessTest extends TestCase
{
    use UsesEunifySchema;

    private Department $ccms;
    private Department $cba;
    private Classification $faculty;
    private Classification $student;

    protected function setUp(): void
    {
        parent::setUp();

        // Reference rows resolved by their natural unique key, the same
        // convention as CollaboratorParticipantSeparationTest and
        // AttendanceFlowTest. The seeded schema already ships these.
        $this->ccms = Department::firstOrCreate(
            ['department_code' => 'CCMS'],
            ['department_name' => 'College of Computing and Multimedia Studies']
        );
        $this->cba = Department::firstOrCreate(
            ['department_code' => 'CBA'],
            ['department_name' => 'College of Business and Accountancy']
        );
        $this->faculty = Classification::firstOrCreate(['classification_name' => 'Faculty']);
        $this->student = Classification::firstOrCreate(['classification_name' => 'Student']);
    }

    private function role(string $name): Role
    {
        return Role::firstOrCreate(['role_name' => $name]);
    }

    private function user(string $email, array $roles,
                          ?Department $dept = null, ?Classification $class = null): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E'.substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            // The account type counts as a classification for targeting
            // (User::targetingClassificationIds()), so a "Student" fixture must
            // not be a Faculty account as well.
            'account_type' => in_array($class?->classification_name, ['Faculty', 'Staff', 'Student'], true)
                ? $class->classification_name : 'Faculty',
            'account_status' => 'Active',
            'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach($this->role($r)->role_id, ['assigned_at' => now()]);
        }
        if ($class) $u->classifications()->attach($class->classification_id);

        return $u->fresh(['roles', 'classifications']);
    }

    /** @param array $over anything to override on the event */
    private function event(User $owner, array $over = []): Event
    {
        $category = EventCategory::firstOrCreate(['category_name' => 'Seminar']);

        return Event::create(array_merge([
            'organizer_id'    => $owner->user_id,
            'category_id'     => $category->category_id,
            'title'           => 'Event '.uniqid(),
            'description'     => 'd',
            'event_mode'      => 'On-Ground',
            'venue_text'      => 'Hall',
            'start_datetime'  => now()->addDays(4),
            'end_datetime'    => now()->addDays(4)->addHours(3),
            'visibility_type' => 'Public',
            'event_status'    => 'Published',
            'published_at'    => now(),
            'enable_registration' => true,
        ], $over));
    }

    /** A PUBLIC event targeted at CCMS. The central fixture. */
    private function publicCcmsEvent(User $owner, array $over = []): Event
    {
        $event = $this->event($owner, $over);
        $event->departments()->sync([$this->ccms->department_id]);

        return $event->fresh();
    }

    /* =====================================================================
     | PART 1 - PUBLIC VISIBILITY VERSUS TARGETING
     ===================================================================== */

    /** 1. An untargeted user can still DISCOVER and READ a public event. */
    public function test_a_public_targeted_event_stays_visible_to_everyone(): void
    {
        $owner    = $this->user('own.pt@mseuf.edu.ph', ['Organizer']);
        $event    = $this->publicCcmsEvent($owner);
        $outsider = $this->user('out.pt@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->assertTrue($outsider->can('view', $event),
            'Public visibility must still mean everyone can read the event.');

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('data.title', $event->title);
    }

    /** The response tells the client it may read but not join. */
    public function test_the_event_payload_reports_that_an_untargeted_user_may_not_participate(): void
    {
        $owner    = $this->user('own.flag@mseuf.edu.ph', ['Organizer']);
        $event    = $this->publicCcmsEvent($owner);
        $outsider = $this->user('out.flag@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('data.can_participate', false);
    }

    /** 2. A user outside the target department cannot register. */
    public function test_a_user_outside_the_target_department_cannot_register_for_a_public_event(): void
    {
        $owner    = $this->user('own.reg@mseuf.edu.ph', ['Organizer']);
        $event    = $this->publicCcmsEvent($owner);
        $outsider = $this->user('out.reg@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->assertFalse($outsider->can('participate', $event));

        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/register")
            ->assertForbidden();

        $this->assertDatabaseMissing('event_registrations', [
            'event_id' => $event->event_id, 'user_id' => $outsider->user_id,
        ]);
    }

    /** 3. A user inside the target department can register. */
    public function test_a_user_inside_the_target_department_can_register(): void
    {
        $owner  = $this->user('own.in@mseuf.edu.ph', ['Organizer']);
        $event  = $this->publicCcmsEvent($owner);
        $member = $this->user('in.reg@mseuf.edu.ph', ['Participant'], $this->ccms);

        $this->assertTrue($member->can('participate', $event));

        $this->actingAs($member, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/register")
            ->assertCreated();

        $this->assertDatabaseHas('event_registrations', [
            'event_id' => $event->event_id, 'user_id' => $member->user_id,
            'registration_status' => 'Registered',
        ]);
    }

    /** 4. A public event with NO targeting keeps its previous behaviour. */
    public function test_an_untargeted_public_event_is_open_to_everyone(): void
    {
        $owner   = $this->user('own.open@mseuf.edu.ph', ['Organizer']);
        $event   = $this->event($owner);            // Public, no departments synced
        $anybody = $this->user('any.open@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->assertTrue($anybody->can('participate', $event),
            'An empty targeting dimension has never been a filter.');

        $this->actingAs($anybody, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/register")
            ->assertCreated();
    }

    /** A user with no department at all is still refused by a targeted event. */
    public function test_a_user_with_no_department_cannot_join_a_department_targeted_public_event(): void
    {
        $owner    = $this->user('own.nodept@mseuf.edu.ph', ['Organizer']);
        $event    = $this->publicCcmsEvent($owner);
        $nobody   = $this->user('no.dept@mseuf.edu.ph', ['Participant']);   // department_id null

        $this->assertFalse($nobody->can('participate', $event));
    }

    /** 5. Classification targeting is enforced on a public event too. */
    public function test_classification_targeting_is_enforced_on_a_public_event(): void
    {
        $owner = $this->user('own.class@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $event->targetClassifications()->sync([$this->faculty->classification_id]);
        $event = $event->fresh();

        $facultyMember = $this->user('fac.class@mseuf.edu.ph', ['Participant'], $this->ccms, $this->faculty);
        $studentMember = $this->user('stu.class@mseuf.edu.ph', ['Participant'], $this->ccms, $this->student);

        $this->assertTrue($facultyMember->can('participate', $event));
        $this->assertFalse($studentMember->can('participate', $event),
            'A classification-targeted public event must refuse a non-matching classification.');
    }

    /** Targeting is AND: both dimensions must match when both are used. */
    public function test_department_and_classification_targeting_are_combined_with_and(): void
    {
        $owner = $this->user('own.and@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $event->departments()->sync([$this->ccms->department_id]);
        $event->targetClassifications()->sync([$this->faculty->classification_id]);
        $event = $event->fresh();

        $both   = $this->user('both.and@mseuf.edu.ph', ['Participant'], $this->ccms, $this->faculty);
        $deptOnly  = $this->user('dept.and@mseuf.edu.ph', ['Participant'], $this->ccms, $this->student);
        $classOnly = $this->user('class.and@mseuf.edu.ph', ['Participant'], $this->cba, $this->faculty);

        $this->assertTrue($both->can('participate', $event));
        $this->assertFalse($deptOnly->can('participate', $event));
        $this->assertFalse($classOnly->can('participate', $event));
    }

    /** 6. Internal events behave exactly as they did. */
    public function test_internal_targeting_is_unchanged(): void
    {
        $owner = $this->user('own.int@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner, ['visibility_type' => 'Internal']);
        $event->departments()->sync([$this->ccms->department_id]);
        $event = $event->fresh();

        $inside  = $this->user('in.int@mseuf.edu.ph', ['Participant'], $this->ccms);
        $outside = $this->user('out.int@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->assertTrue($inside->can('participate', $event));
        $this->assertFalse($outside->can('participate', $event));
    }

    /** An untargeted Internal event is still open to the whole institution. */
    public function test_an_untargeted_internal_event_is_unchanged(): void
    {
        $owner   = $this->user('own.intopen@mseuf.edu.ph', ['Organizer']);
        $event   = $this->event($owner, ['visibility_type' => 'Internal']);
        $anybody = $this->user('any.intopen@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->assertTrue($anybody->can('participate', $event));
    }

    /**
     * Invitation-Only needs the invitation AND the selected targeting: an
     * invitation does not override targeting, and matching the targeting is
     * not an invitation.
     */
    public function test_invitation_only_requires_the_invitation_and_the_targeting(): void
    {
        $owner = $this->user('own.inv@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner, ['visibility_type' => 'Invitation-Only']);
        $event->departments()->sync([$this->ccms->department_id]);
        $event = $event->fresh();

        $invited = $this->user('inv.yes@mseuf.edu.ph', ['Participant'], $this->cba);
        $event->invitations()->create([
            'user_id' => $invited->user_id, 'invited_by' => $owner->user_id,
        ]);
        $invitedInTarget = $this->user('inv.in@mseuf.edu.ph', ['Participant'], $this->ccms);
        $event->invitations()->create([
            'user_id' => $invitedInTarget->user_id, 'invited_by' => $owner->user_id,
        ]);

        $uninvited = $this->user('inv.no@mseuf.edu.ph', ['Participant'], $this->ccms);

        $this->assertFalse($invited->can('participate', $event->fresh()),
            'An invitation does not override the selected department.');
        $this->assertTrue($invitedInTarget->can('participate', $event->fresh()));
        $this->assertFalse($uninvited->can('participate', $event->fresh()),
            'Being in the targeted department is not an invitation.');
    }

    /** 7. The attendance route cannot be used to bypass eligibility. */
    public function test_an_untargeted_user_cannot_check_in_to_a_public_targeted_event(): void
    {
        $owner = $this->user('own.chk@mseuf.edu.ph', ['Organizer']);
        // Registration OFF - this is the path that had no audience check at all.
        $event = $this->publicCcmsEvent($owner, [
            'enable_registration' => false,
            'event_status'        => 'Ongoing',
            'start_datetime'      => now()->subHour(),
            'end_datetime'        => now()->addHours(2),
        ]);

        $session = AttendanceSession::create([
            'event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => now()->subHour(), 'session_end' => now()->addHours(2),
            'grace_minutes' => 15, 'require_checkout' => false, 'require_geofence' => false,
            'qr_rotation_seconds' => 30, 'session_status' => 'Open',
        ]);

        $outsider = $this->user('out.chk@mseuf.edu.ph', ['Participant'], $this->cba);

        $response = $this->actingAs($outsider, 'sanctum')
            ->postJson('/api/v1/attendance/check-in', [
                'session_id' => $session->session_id,
                'token'      => 'whatever-the-code-is',
            ]);

        // Whichever guard answers first, the one thing that must NOT happen is
        // a recorded attendance for someone the event does not target.
        $this->assertContains($response->status(), [400, 403, 404, 422],
            'An untargeted user must not be able to check in.');
        $this->assertDatabaseMissing('attendance_records', [
            'session_id' => $session->session_id, 'user_id' => $outsider->user_id,
        ]);
    }

    /** The same route still works for someone the event DOES target. */
    public function test_eligibility_itself_does_not_block_a_targeted_user(): void
    {
        $owner  = $this->user('own.ok@mseuf.edu.ph', ['Organizer']);
        $event  = $this->publicCcmsEvent($owner, ['enable_registration' => false]);
        $member = $this->user('in.ok@mseuf.edu.ph', ['Participant'], $this->ccms);

        $this->assertTrue($member->can('participate', $event),
            'The targeted user must remain eligible; only the QR token should stop them.');
    }

    /** 8. The people who run the event keep every right they had. */
    public function test_the_owner_and_an_administrator_remain_eligible_whatever_the_targeting(): void
    {
        $owner = $this->user('own.keep@mseuf.edu.ph', ['Organizer'], $this->cba);
        $event = $this->publicCcmsEvent($owner);
        $admin = $this->user('adm.keep@mseuf.edu.ph', ['Administrator'], $this->cba);

        $this->assertTrue($owner->can('participate', $event),
            'The organizer runs the event and is never locked out of it.');
        $this->assertTrue($admin->can('participate', $event));
    }

    /** Participation is still a Participant-role action. */
    public function test_an_unrelated_organizer_is_not_a_participant_by_role(): void
    {
        $owner = $this->user('own.role@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);               // Public, untargeted
        $other = $this->user('other.role@mseuf.edu.ph', ['Organizer'], $this->ccms);

        $this->assertFalse($other->can('participate', $event),
            'Holding Organizer is not participant eligibility.');
    }

    /* =====================================================================
     | PART 2 - AN UNRELATED ORGANIZER HAS READ-ONLY ACCESS
     ===================================================================== */

    /** The unrelated organizer under test, plus somebody else's event. */
    private function strangerAndEvent(string $tag): array
    {
        $owner   = $this->user("own.{$tag}@mseuf.edu.ph", ['Organizer'], $this->ccms);
        $event   = $this->event($owner, ['visibility_type' => 'Public']);
        $stranger = $this->user("str.{$tag}@mseuf.edu.ph", ['Organizer'], $this->cba);

        return [$owner, $event, $stranger];
    }

    /** 1. They may read the event, under the existing visibility rules. */
    public function test_an_unrelated_organizer_may_view_a_public_event(): void
    {
        [, $event, $stranger] = $this->strangerAndEvent('view');

        $this->assertTrue($stranger->can('view', $event));

        $this->actingAs($stranger, 'sanctum')
            ->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk();
    }

    /** 2 and 3. Every management policy refuses them. */
    public function test_an_unrelated_organizer_holds_no_management_policy(): void
    {
        [, $event, $stranger] = $this->strangerAndEvent('policy');

        foreach (['update', 'publish', 'delete', 'manageAttendance', 'manageSurvey',
                  'manageCertificate', 'viewReport', 'manageReport', 'approveReport'] as $ability) {
            $this->assertFalse($stranger->can($ability, $event),
                "An unrelated organizer must not hold {$ability}.");
        }
    }

    /** 3. And the routes refuse a direct request, not just the interface. */
    public function test_direct_management_requests_from_an_unrelated_organizer_are_rejected(): void
    {
        [, $event, $stranger] = $this->strangerAndEvent('direct');
        $id = $event->event_id;

        $calls = [
            ['patchJson', "/api/v1/events/{$id}",            ['title' => 'Hijacked']],
            ['postJson',  "/api/v1/events/{$id}/publish",    []],
            ['postJson',  "/api/v1/events/{$id}/status",     ['event_status' => 'Cancelled']],
            ['deleteJson', "/api/v1/events/{$id}",           []],
            ['postJson',  "/api/v1/events/{$id}/sessions",   [
                'session_name'  => 'Sneaky',
                'session_start' => now()->addDays(4)->toDateTimeString(),
                'session_end'   => now()->addDays(4)->addHour()->toDateTimeString(),
            ]],
            ['patchJson', "/api/v1/events/{$id}/certificate", ['require_attendance' => true]],
            ['postJson',  "/api/v1/events/{$id}/report",      []],
            ['postJson',  "/api/v1/events/{$id}/announce",    ['title' => 'x', 'message' => 'y']],
        ];

        foreach ($calls as [$method, $url, $payload]) {
            $status = $this->actingAs($stranger, 'sanctum')->{$method}($url, $payload)->status();
            $this->assertContains($status, [403, 404, 422],
                "{$method} {$url} returned {$status}; an unrelated organizer must be refused.");
        }

        // Nothing was changed by any of it.
        $this->assertSame('Published', $event->fresh()->event_status);
        $this->assertNotSame('Hijacked', $event->fresh()->title);
    }

    /** 6. A public event grants no management rights. */
    public function test_public_visibility_does_not_grant_management(): void
    {
        $owner = $this->user('own.pubman@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner, ['visibility_type' => 'Public']);
        $stranger = $this->user('str.pubman@mseuf.edu.ph', ['Organizer'], $this->cba);

        $this->assertTrue($stranger->can('view', $event));
        $this->assertFalse($stranger->can('update', $event));
        $this->assertFalse($stranger->can('publish', $event));
        $this->assertFalse($stranger->can('manageAttendance', $event));
    }

    /** A declined or revoked collaboration grants nothing either. */
    public function test_a_declined_or_revoked_collaboration_grants_nothing(): void
    {
        [$owner, $event, $stranger] = $this->strangerAndEvent('declined');
        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer']);

        foreach (['Declined', 'Revoked'] as $status) {
            EventCollaborator::where('event_id', $event->event_id)
                ->where('user_id', $stranger->user_id)->delete();
            EventCollaborator::create([
                'event_id' => $event->event_id, 'user_id' => $stranger->user_id,
                'collaborator_type_id' => $type->collaborator_type_id,
                'invitation_status' => $status, 'invited_by' => $owner->user_id,
                'can_edit_event' => true, 'can_manage_attendance' => true,
            ]);

            $this->assertFalse($stranger->can('update', $event), "{$status} must not grant update.");
            $this->assertFalse($stranger->can('manageAttendance', $event), "{$status} must not grant attendance.");
        }
    }

    /** 4. The owner keeps everything. */
    public function test_the_owner_keeps_their_management_rights(): void
    {
        [$owner, $event] = $this->strangerAndEvent('owner');

        foreach (['view', 'update', 'publish', 'delete', 'manageAttendance',
                  'manageSurvey', 'manageCertificate', 'viewReport',
                  'manageReport', 'approveReport'] as $ability) {
            $this->assertTrue($owner->can($ability, $event),
                "The owner must keep {$ability}.");
        }
    }

    /** 4. An ACCEPTED collaborator keeps exactly what they were granted. */
    public function test_an_accepted_collaborator_keeps_the_grants_they_were_given(): void
    {
        [$owner, $event, $colleague] = $this->strangerAndEvent('collab');
        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer']);

        EventCollaborator::create([
            'event_id' => $event->event_id, 'user_id' => $colleague->user_id,
            'collaborator_type_id' => $type->collaborator_type_id,
            'invitation_status' => 'Accepted', 'invited_by' => $owner->user_id,
            'can_edit_event' => true, 'can_manage_attendance' => false,
            'can_manage_survey' => false,
        ]);

        $this->assertTrue($colleague->can('view', $event));
        $this->assertTrue($colleague->can('update', $event),      'can_edit_event was granted.');
        $this->assertTrue($colleague->can('manageReport', $event), 'manageReport follows can_edit_event.');
        $this->assertTrue($colleague->can('viewReport', $event),   'an accepted collaborator may read the report.');

        // Not granted, and lifecycle is never a collaborator right.
        $this->assertFalse($colleague->can('manageAttendance', $event));
        $this->assertFalse($colleague->can('manageSurvey', $event));
        $this->assertFalse($colleague->can('publish', $event));
        $this->assertFalse($colleague->can('approveReport', $event));
        $this->assertFalse($colleague->can('delete', $event));
    }

    /** 5. An administrator keeps everything, on an event they do not own. */
    public function test_an_administrator_keeps_their_rights_on_someone_elses_event(): void
    {
        [, $event] = $this->strangerAndEvent('admin');
        $admin = $this->user('adm.other@mseuf.edu.ph', ['Administrator'], $this->cba);

        foreach (['view', 'update', 'publish', 'delete', 'manageAttendance',
                  'manageSurvey', 'manageCertificate', 'viewReport',
                  'manageReport', 'approveReport'] as $ability) {
            $this->assertTrue($admin->can($ability, $event),
                "An administrator must keep {$ability}.");
        }
    }

    /**
     * Read-only access is not participation eligibility, and the two must not
     * be conflated in either direction.
     */
    public function test_viewing_and_participating_stay_separate_questions(): void
    {
        $owner    = $this->user('own.sep2@mseuf.edu.ph', ['Organizer']);
        $event    = $this->publicCcmsEvent($owner);
        $outsider = $this->user('out.sep2@mseuf.edu.ph', ['Participant'], $this->cba);

        // May read it, may not join it.
        $this->assertTrue($outsider->can('view', $event));
        $this->assertFalse($outsider->can('participate', $event));

        // And an unrelated organizer may read it and neither join nor manage it.
        $stranger = $this->user('str.sep2@mseuf.edu.ph', ['Organizer'], $this->cba);
        $this->assertTrue($stranger->can('view', $event));
        $this->assertFalse($stranger->can('participate', $event));
        $this->assertFalse($stranger->can('update', $event));
    }

    /* =====================================================================
     | PART 3 - PATHS THAT STILL BYPASSED ELIGIBILITY (10 October 2026)
     |
     | Found by tracing every participation route after the policy fix:
     | the meeting link, the survey form, survey access requests and
     | attendance disputes each answered to someone the event is not for.
     ===================================================================== */

    /** An Online public event targeted at CCMS, with a meeting link. */
    private function onlineCcmsEvent(User $owner): Event
    {
        return $this->publicCcmsEvent($owner, [
            'event_mode' => 'Online', 'venue_text' => null,
            'meeting_link' => 'https://meet.example.edu/ccms-only',
        ]);
    }

    /** The link is the way in, so an outsider who can only SEE the event does not get it. */
    public function test_an_outsider_does_not_receive_the_meeting_link_of_a_targeted_event(): void
    {
        $owner    = $this->user('own.ml1@mseuf.edu.ph', ['Organizer']);
        $event    = $this->onlineCcmsEvent($owner);
        $outsider = $this->user('out.ml1@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()
            // Ordinary public information is still there...
            ->assertJsonPath('data.title', $event->title)
            ->assertJsonPath('data.event_mode', 'Online')
            // ...the way in is not.
            ->assertJsonPath('data.meeting_link', null);
    }

    /** The same request from a targeted user, the owner and an unrelated organizer. */
    public function test_the_meeting_link_reaches_the_people_the_event_is_for_and_its_staff_only(): void
    {
        $owner    = $this->user('own.ml2@mseuf.edu.ph', ['Organizer']);
        $event    = $this->onlineCcmsEvent($owner);
        $insider  = $this->user('in.ml2@mseuf.edu.ph',  ['Participant'], $this->ccms);
        $stranger = $this->user('str.ml2@mseuf.edu.ph', ['Organizer'],   $this->cba);
        $link     = 'https://meet.example.edu/ccms-only';

        $this->actingAs($insider, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()->assertJsonPath('data.meeting_link', $link);

        $this->actingAs($owner, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()->assertJsonPath('data.meeting_link', $link);

        // Holding the Organizer role is not a relationship to this event.
        $this->actingAs($stranger, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()->assertJsonPath('data.meeting_link', null);
    }

    /** An accepted collaborator runs the event and edits this field, so keeps it. */
    public function test_an_accepted_collaborator_still_receives_the_meeting_link(): void
    {
        $owner     = $this->user('own.ml3@mseuf.edu.ph', ['Organizer']);
        $event     = $this->onlineCcmsEvent($owner);
        $colleague = $this->user('col.ml3@mseuf.edu.ph', ['Organizer'], $this->cba);
        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer']);
        EventCollaborator::create([
            'event_id' => $event->event_id, 'user_id' => $colleague->user_id,
            'collaborator_type_id' => $type->collaborator_type_id,
            'invitation_status' => 'Accepted', 'invited_by' => $owner->user_id,
            'can_edit_event' => true,
        ]);

        $this->actingAs($colleague, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()->assertJsonPath('data.meeting_link', 'https://meet.example.edu/ccms-only');
    }

    /** The untargeted case is unchanged: everyone who can join gets the link. */
    public function test_an_untargeted_online_event_still_gives_everyone_the_meeting_link(): void
    {
        $owner = $this->user('own.ml4@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner, ['event_mode' => 'Online', 'venue_text' => null,
                                       'meeting_link' => 'https://meet.example.edu/all']);
        $anyone = $this->user('any.ml4@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->actingAs($anyone, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()->assertJsonPath('data.meeting_link', 'https://meet.example.edu/all');
    }

    private function surveyFor(Event $event): Survey
    {
        return Survey::create([
            'event_id' => $event->event_id, 'title' => 'Evaluation',
            'opening_datetime' => now()->subHour(), 'closing_datetime' => now()->addDay(),
            'anonymous_mode' => false, 'survey_status' => 'Open',
        ]);
    }

    /**
     * The survey form route had no gate at all: a hidden event's survey was
     * readable by anyone. An Internal event is now discoverable by every
     * institutional account (read-only preview), so the event nobody else may
     * see is an Invitation-Only one they were not invited to.
     */
    public function test_a_survey_cannot_be_read_by_someone_who_cannot_see_its_event(): void
    {
        $owner  = $this->user('own.sv1@mseuf.edu.ph', ['Organizer']);
        $event  = $this->event($owner, ['visibility_type' => 'Invitation-Only']);
        $event->departments()->sync([$this->ccms->department_id]);
        $survey = $this->surveyFor($event);
        $outsider = $this->user('out.sv1@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->assertFalse($outsider->can('view', $event->fresh()), 'fixture: the event is hidden from them');

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/v1/surveys/{$survey->survey_id}")
            ->assertForbidden();
    }

    /** Readable where the event is readable - and still marked not answerable. */
    public function test_a_public_targeted_survey_is_readable_but_not_answerable_by_an_outsider(): void
    {
        $owner    = $this->user('own.sv2@mseuf.edu.ph', ['Organizer']);
        $event    = $this->publicCcmsEvent($owner, ['enable_registration' => false]);
        $survey   = $this->surveyFor($event);
        $outsider = $this->user('out.sv2@mseuf.edu.ph', ['Participant'], $this->cba);
        $owner2   = $this->user('own2.sv2@mseuf.edu.ph', ['Participant'], $this->ccms);

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/v1/surveys/{$survey->survey_id}")
            ->assertForbidden();

        // The owner still reads their own survey.
        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/surveys/{$survey->survey_id}")
            ->assertOk();
    }

    /** An approved request skips the attendance rule, so only the event's audience may file one. */
    public function test_an_outsider_cannot_request_survey_access_on_a_targeted_event(): void
    {
        $owner    = $this->user('own.sv3@mseuf.edu.ph', ['Organizer']);
        $event    = $this->publicCcmsEvent($owner, ['enable_registration' => false,
                                                    'enable_attendance' => true]);
        $survey   = $this->surveyFor($event);
        $outsider = $this->user('out.sv3@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/surveys/{$survey->survey_id}/request-access",
                       ['reason' => 'I was there but was not scanned.'])
            ->assertForbidden();

        $this->assertDatabaseMissing('survey_access_requests', [
            'survey_id' => $survey->survey_id, 'user_id' => $outsider->user_id,
        ]);
    }

    /** The legitimate case still works: a targeted participant whose attendance went unrecorded. */
    public function test_a_targeted_participant_can_still_request_survey_access(): void
    {
        $owner   = $this->user('own.sv4@mseuf.edu.ph', ['Organizer']);
        $event   = $this->publicCcmsEvent($owner, ['enable_registration' => false,
                                                   'enable_attendance' => true]);
        $survey  = $this->surveyFor($event);
        $insider = $this->user('in.sv4@mseuf.edu.ph', ['Participant'], $this->ccms);

        $this->actingAs($insider, 'sanctum')
            ->postJson("/api/v1/surveys/{$survey->survey_id}/request-access",
                       ['reason' => 'I was there but was not scanned.'])
            ->assertCreated();
    }

    private function openSession(Event $event): AttendanceSession
    {
        return AttendanceSession::create([
            'event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => now()->subHour(), 'session_end' => now()->addHours(2),
            'grace_minutes' => 15, 'require_checkout' => false, 'require_geofence' => false,
            'qr_rotation_seconds' => 30, 'session_status' => 'Open',
        ]);
    }

    /** A dispute is a participant's own claim; an outsider cannot file one. */
    public function test_an_outsider_cannot_dispute_attendance_on_a_targeted_event(): void
    {
        $owner    = $this->user('own.dp1@mseuf.edu.ph', ['Organizer']);
        $event    = $this->publicCcmsEvent($owner);
        $session  = $this->openSession($event);
        $outsider = $this->user('out.dp1@mseuf.edu.ph', ['Participant'], $this->cba);

        $this->actingAs($outsider, 'sanctum')
            ->postJson('/api/v1/attendance/dispute', [
                'session_id' => $session->session_id,
                'requested_status' => 'Present', 'reason' => 'I attended this.',
            ])->assertForbidden();

        $this->assertDatabaseMissing('attendance_adjustments', ['requested_by' => $outsider->user_id]);
    }

    /** Nobody may name somebody else's record - approval would rewrite it. */
    public function test_a_participant_cannot_dispute_someone_elses_attendance_record(): void
    {
        $owner   = $this->user('own.dp2@mseuf.edu.ph', ['Organizer']);
        $event   = $this->publicCcmsEvent($owner);
        $session = $this->openSession($event);
        $victim  = $this->user('vic.dp2@mseuf.edu.ph', ['Participant'], $this->ccms);
        $other   = $this->user('oth.dp2@mseuf.edu.ph', ['Participant'], $this->ccms);

        $record = AttendanceRecord::create([
            'session_id' => $session->session_id, 'user_id' => $victim->user_id,
            'attendance_method' => 'Manual', 'attendance_status' => 'Present',
            'check_in_time' => now(),
        ]);

        $this->actingAs($other, 'sanctum')
            ->postJson('/api/v1/attendance/dispute', [
                'session_id' => $session->session_id, 'attendance_id' => $record->attendance_id,
                'requested_status' => 'Absent', 'reason' => 'They were not there.',
            ])->assertForbidden();

        // The victim may still dispute their OWN record.
        $this->actingAs($victim, 'sanctum')
            ->postJson('/api/v1/attendance/dispute', [
                'session_id' => $session->session_id, 'attendance_id' => $record->attendance_id,
                'requested_status' => 'Late', 'reason' => 'I arrived later than recorded.',
            ])->assertCreated();
    }
}
