<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, CollaboratorType,
                Classification, Department};
use Illuminate\Support\Facades\Hash;

/**
 * ISSUE 2 - COLLABORATOR IS NOT A PARTICIPANT.
 *
 * Collaboration is an event-management grant from the owner. Participant
 * eligibility is a property of the event's targeting. They are separate
 * concepts and neither implies the other.
 *
 * The bug: the listing applied its collaboration clause unconditionally, so a
 * collaborator's event appeared in their participant (mobile) list even when
 * the event did not target them at all. Two smaller leaks of the same shape
 * are covered here too - registering, and answering the survey.
 */
class CollaboratorParticipantSeparationTest extends TestCase
{
    use UsesEunifySchema;

    private Department $ccms;
    private Department $cba;
    private Classification $faculty;
    private Classification $student;

    protected function setUp(): void
    {
        parent::setUp();

        // REUSE THE SEEDED REFERENCE DATA. EUnify_Final_Database.sql ships the
        // institution's departments, so the test database always already has
        // CCMS and CBA - as codes, under their full college names.
        //
        // Looking them up by department_code is what makes this deterministic.
        // Keying on department_name instead means the search misses (the
        // seeded name is 'College of Computing and Multimedia Studies', not
        // 'CCMS'), firstOrCreate falls through to an INSERT, and the new row
        // collides with the seeded one on uq_departments_code.
        //
        // Same convention as every other fixture here and in AttendanceFlowTest:
        // reference rows are resolved by their natural unique key
        // (role_name, category_name, classification_name, department_code).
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

    private function user(string $email, array $roles, ?Department $dept = null, ?Classification $class = null): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
            'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach($this->role($r)->role_id, ['assigned_at' => now()]);
        }
        if ($class) $u->classifications()->attach($class->classification_id);
        return $u->fresh(['roles', 'classifications']);
    }

    /** A published Internal event targeted at Faculty in CCMS. */
    private function targetedEvent(User $owner): Event
    {
        $category = EventCategory::firstOrCreate(['category_name' => 'Seminar']);
        $event = Event::create([
            'organizer_id' => $owner->user_id, 'category_id' => $category->category_id,
            'title' => 'CCMS Faculty Day', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(4), 'end_datetime' => now()->addDays(4)->addHours(3),
            'visibility_type' => 'Internal', 'event_status' => 'Published',
            'enable_registration' => true, 'published_at' => now(),
        ]);
        $event->departments()->sync([$this->ccms->department_id]);
        $event->targetClassifications()->sync([$this->faculty->classification_id]);
        return $event;
    }

    private function accept(Event $event, User $user): EventCollaborator
    {
        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer']);
        return EventCollaborator::create([
            'event_id' => $event->event_id, 'user_id' => $user->user_id,
            'collaborator_type_id' => $type->collaborator_type_id,
            'invitation_status' => 'Accepted', 'invited_by' => $event->organizer_id,
            'can_edit_event' => true,
        ]);
    }

    private function participantEventIds(User $user): array
    {
        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/events?scope=participant&tab=upcoming')
            ->assertOk();

        return array_column($response->json('data'), 'event_id');
    }

    // ---- CASE 1: accepted collaborator, NOT targeted ---------------------

    public function test_collaborator_who_is_not_targeted_does_not_see_the_event_as_a_participant(): void
    {
        $owner = $this->user('own1.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);

        // In CBA, not CCMS - the event does not target them.
        $outsider = $this->user('out1.sep@mseuf.edu.ph', ['Organizer', 'Participant'], $this->cba, $this->faculty);
        $this->accept($event, $outsider);

        $this->assertNotContains($event->event_id, $this->participantEventIds($outsider),
            'Collaboration must not put an untargeted event in the participant list.');
    }

    public function test_collaborator_who_is_not_targeted_is_not_participant_eligible(): void
    {
        $owner = $this->user('own2.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);
        $outsider = $this->user('out2.sep@mseuf.edu.ph', ['Organizer', 'Participant'], $this->cba, $this->faculty);
        $this->accept($event, $outsider);

        $this->assertFalse($outsider->can('participate', $event));

        // They keep their event-management access on the organizer side.
        $this->assertTrue($outsider->can('view', $event));
        $this->assertTrue($outsider->can('update', $event));
    }

    public function test_collaborator_status_does_not_let_an_untargeted_user_register(): void
    {
        $owner = $this->user('own3.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);
        $outsider = $this->user('out3.sep@mseuf.edu.ph', ['Organizer', 'Participant'], $this->cba, $this->faculty);
        $this->accept($event, $outsider);

        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/register")
            ->assertForbidden();
    }

    // ---- CASE 2: accepted collaborator, targeted -------------------------

    public function test_collaborator_who_is_targeted_still_sees_the_event_as_a_participant(): void
    {
        $owner = $this->user('own4.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);

        // Faculty in CCMS - genuinely part of the audience.
        $insider = $this->user('in4.sep@mseuf.edu.ph', ['Organizer', 'Participant'], $this->ccms, $this->faculty);
        $this->accept($event, $insider);

        $this->assertContains($event->event_id, $this->participantEventIds($insider));
        $this->assertTrue($insider->can('participate', $event));
    }

    // ---- CASE 3: non-collaborator, targeted - unchanged ------------------

    public function test_targeted_non_collaborator_visibility_is_unchanged(): void
    {
        $owner = $this->user('own5.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);

        $participant = $this->user('in5.sep@mseuf.edu.ph', ['Participant'], $this->ccms, $this->faculty);

        $this->assertContains($event->event_id, $this->participantEventIds($participant));
        $this->assertTrue($participant->can('participate', $event));
    }

    public function test_untargeted_non_collaborator_still_sees_nothing(): void
    {
        $owner = $this->user('own6.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);

        $other = $this->user('out6.sep@mseuf.edu.ph', ['Participant'], $this->cba, $this->student);

        $this->assertNotContains($event->event_id, $this->participantEventIds($other));
    }

    // ---- The organizer side must not lose anything -----------------------

    public function test_collaborator_still_sees_the_event_in_the_staff_listing(): void
    {
        $owner = $this->user('own7.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);
        $outsider = $this->user('out7.sep@mseuf.edu.ph', ['Organizer', 'Participant'], $this->cba, $this->faculty);
        $this->accept($event, $outsider);

        $ids = array_column($this->actingAs($outsider, 'sanctum')
            ->getJson('/api/v1/events?scope=staff&tab=collaborations')
            ->assertOk()->json('data'), 'event_id');

        $this->assertContains($event->event_id, $ids,
            'Removing the participant leak must not remove legitimate collaborator access.');
    }

    public function test_pending_collaborator_still_sees_their_invitation_on_the_staff_side(): void
    {
        $owner = $this->user('own8.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);
        $invitee = $this->user('inv8.sep@mseuf.edu.ph', ['Organizer'], $this->cba, $this->faculty);

        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer']);
        EventCollaborator::create([
            'event_id' => $event->event_id, 'user_id' => $invitee->user_id,
            'collaborator_type_id' => $type->collaborator_type_id,
            'invitation_status' => 'Pending', 'invited_by' => $owner->user_id,
        ]);

        $ids = array_column($this->actingAs($invitee, 'sanctum')
            ->getJson('/api/v1/events?scope=staff&tab=collaborations')
            ->assertOk()->json('data'), 'event_id');

        $this->assertContains($event->event_id, $ids);
    }

    public function test_invited_user_without_the_organizer_role_can_still_reach_their_invitation(): void
    {
        $owner = $this->user('own12.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);
        // Participant role only, and not in the event's audience either.
        $invitee = $this->user('inv12.sep@mseuf.edu.ph', ['Participant'], $this->cba, $this->student);

        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer']);
        EventCollaborator::create([
            'event_id' => $event->event_id, 'user_id' => $invitee->user_id,
            'collaborator_type_id' => $type->collaborator_type_id,
            'invitation_status' => 'Pending', 'invited_by' => $owner->user_id,
        ]);

        // Asking for collaborations answers the collaboration question...
        $collabIds = array_column($this->actingAs($invitee, 'sanctum')
            ->getJson('/api/v1/events?tab=collaborations')
            ->assertOk()->json('data'), 'event_id');
        $this->assertContains($event->event_id, $collabIds);

        // ...but the participant list stays clean.
        $this->assertNotContains($event->event_id, $this->participantEventIds($invitee));
    }

    // ---- REGRESSION: the listing must work without a tab parameter --------

    /**
     * `tab` is optional - EventController::index defaults it to 'upcoming'.
     *
     * The collaboration clause consults $tab for its COLLABORATIONS exception,
     * and $tab was not captured in the query closure's `use` list. PHP does not
     * inherit scope into closures, so it was undefined there. It surfaced ONLY
     * on the participant scope: the condition is `$wantsOrganizer || $tab ===
     * 'collaborations'`, and `||` short-circuits, so the staff scope never
     * evaluated $tab and never tripped the warning. These pin both paths.
     */
    public function test_event_listing_works_without_a_tab_parameter_on_the_participant_scope(): void
    {
        $owner = $this->user('own13.sep@mseuf.edu.ph', ['Organizer']);
        $this->targetedEvent($owner);
        $participant = $this->user('par13.sep@mseuf.edu.ph', ['Participant'], $this->ccms, $this->faculty);

        $this->actingAs($participant, 'sanctum')
            ->getJson('/api/v1/events?scope=participant')
            ->assertOk();
    }

    public function test_event_listing_works_without_a_tab_parameter_on_the_staff_scope(): void
    {
        $owner = $this->user('own14.sep@mseuf.edu.ph', ['Organizer']);
        $this->targetedEvent($owner);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/events?scope=staff')
            ->assertOk();
    }

    public function test_event_listing_works_with_neither_tab_nor_scope(): void
    {
        $owner = $this->user('own15.sep@mseuf.edu.ph', ['Organizer']);
        $this->targetedEvent($owner);
        $participant = $this->user('par15.sep@mseuf.edu.ph', ['Participant'], $this->ccms, $this->faculty);

        $this->actingAs($participant, 'sanctum')->getJson('/api/v1/events')->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson('/api/v1/events')->assertOk();
    }

    // ---- can_participate is the flag the clients lock on -----------------

    public function test_can_participate_is_false_for_an_untargeted_collaborator(): void
    {
        $owner = $this->user('own9.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);
        $outsider = $this->user('out9.sep@mseuf.edu.ph', ['Organizer', 'Participant'], $this->cba, $this->faculty);
        $this->accept($event, $outsider);

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('data.can_participate', false);
    }

    // ---- Answering the survey is a participant right, not a collaborator one

    public function test_collaboration_alone_no_longer_makes_someone_eligible_to_answer_the_survey(): void
    {
        $owner = $this->user('own11.sep@mseuf.edu.ph', ['Organizer']);
        $event = $this->targetedEvent($owner);
        $mate  = $this->user('mate11.sep@mseuf.edu.ph', ['Organizer', 'Participant'], $this->ccms, $this->faculty);
        $this->accept($event, $mate);

        $survey = \App\Models\Survey::create([
            'event_id' => $event->event_id, 'title' => 'Evaluation',
            'opening_datetime' => now()->subHour(), 'closing_datetime' => now()->addDay(),
            'anonymous_mode' => false, 'survey_status' => 'Open',
        ]);

        // enable_registration is on for this event and the collaborator never
        // registered, so the registration gate must still apply to them.
        $this->assertFalse(
            app(\App\Services\SurveyService::class)->isEligible($survey, $mate->user_id),
            'Collaboration must not bypass the survey eligibility gates.'
        );

        // The main organizer runs the event and stays eligible.
        $this->assertTrue(
            app(\App\Services\SurveyService::class)->isEligible($survey, $owner->user_id)
        );
    }

    public function test_owner_and_administrator_participation_is_unaffected(): void
    {
        $owner = $this->user('own10.sep@mseuf.edu.ph', ['Organizer']);
        $admin = $this->user('adm10.sep@mseuf.edu.ph', ['Administrator']);
        $event = $this->targetedEvent($owner);

        $this->assertTrue($owner->can('participate', $event));
        $this->assertTrue($admin->can('participate', $event));
    }
}
