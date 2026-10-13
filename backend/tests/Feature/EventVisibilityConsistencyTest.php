<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, EventInvitation,
                CollaboratorType, Classification, Department};
use Illuminate\Support\Facades\Hash;

/**
 * A FEED MUST NOT OFFER AN EVENT THE DETAILS ENDPOINT REFUSES.
 *
 * The defect: the mobile app showed "This action is unauthorized." when a
 * manually created event was opened, while seeded events always opened.
 *
 * Every mobile path into an event ends in GET /events/{id}, which authorizes
 * EventPolicy::view(). The feeds that OFFER events used their own rules:
 *
 *   /events/calendar   filtered by status only, so it handed everyone every
 *                      Invitation-Only event - which view() refuses (403) -
 *                      while view() also refused Internal events targeted
 *                      at someone else.
 *
 * Final rule: the calendar lists exactly what view() admits. Internal events
 * are discoverable by every institutional account and open as a read-only
 * preview (can_participate=false) for a non-matching viewer; Invitation-Only
 * needs the invitation AND the targeting.
 *
 * The owner finds their own event in the ORGANIZER views (calendar, the staff
 * listing) and opens it. The participant Upcoming list stays an eligibility
 * list: ownership does not add an event the targeting excludes.
 *
 * Seeded events are Internal and untargeted, so view() admits everyone and the
 * mismatch never showed; manually created events usually carry targeting.
 *
 * The fix narrows the calendar to the policy's audience (Event::scopeAudienceIncludes).
 * Nothing is widened beyond what
 * EventPolicy already allows - the negative cases below pin that.
 */
class EventVisibilityConsistencyTest extends TestCase
{
    use UsesEunifySchema;

    private Department $ccms;
    private Department $cba;
    private Classification $faculty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ccms = Department::firstOrCreate(['department_code' => 'CCMS'], ['department_name' => 'College of Computing and Multimedia Studies']);
        $this->cba  = Department::firstOrCreate(['department_code' => 'CBA'],  ['department_name' => 'College of Business and Accountancy']);
        $this->faculty = Classification::firstOrCreate(['classification_name' => 'Faculty']);
    }

    private function user(string $email, array $roles, ?Department $dept = null, ?Classification $class = null): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E'.substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
            'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        if ($class) $u->classifications()->attach($class->classification_id);
        return $u->fresh(['roles', 'classifications']);
    }

    /** Create and publish through the HTTP API - the way the web form makes an event. */
    private function createViaApi(User $as, array $over = []): Event
    {
        $category = EventCategory::firstOrCreate(['category_name' => 'Seminar']);
        $created = $this->actingAs($as, 'sanctum')->postJson('/api/v1/events', array_merge([
            'title' => 'Manual '.uniqid(), 'description' => 'd', 'category_id' => $category->category_id,
            'event_mode' => 'Online', 'meeting_link' => 'https://meet.example.edu/manual',
            'start_datetime' => now()->addDays(3)->format('Y-m-d H:i:s'),
            'end_datetime'   => now()->addDays(3)->addHours(2)->format('Y-m-d H:i:s'),
            'visibility_type' => 'Internal', 'enable_registration' => false,
            'enable_attendance' => true, 'enable_surveys' => true,
            'department_ids' => [], 'target_classification_ids' => [],
        ], $over));
        $this->assertContains($created->status(), [200, 201], $created->getContent());
        $id = $created->json('data.event_id') ?? $created->json('data.event.event_id');

        $this->actingAs($as, 'sanctum')->postJson("/api/v1/events/{$id}/publish")->assertOk();
        return Event::findOrFail($id);
    }

    /** An event written straight to the table, as the demo seeder does. */
    private function seededStyle(User $owner, array $over = []): Event
    {
        $category = EventCategory::firstOrCreate(['category_name' => 'Seminar']);
        return Event::create(array_merge([
            'organizer_id' => $owner->user_id, 'category_id' => $category->category_id,
            'title' => 'Seeded '.uniqid(), 'description' => 'd', 'event_mode' => 'Online',
            'meeting_link' => 'https://meet.example.edu/seeded',
            'start_datetime' => now()->addDays(2), 'end_datetime' => now()->addDays(2)->addHour(),
            'visibility_type' => 'Internal', 'event_status' => 'Published', 'published_at' => now(),
        ], $over));
    }

    private function calendarIds(User $user): array
    {
        return array_column($this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/events/calendar?from='.now()->toDateString().'&to='.now()->addDays(10)->toDateString())
            ->assertOk()->json('data'), 'event_id');
    }

    /** The mobile Upcoming list: GET /events?tab=upcoming&scope=participant. */
    private function upcomingIds(User $user): array
    {
        return array_column($this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/events?tab=upcoming&scope=participant')
            ->assertOk()->json('data'), 'event_id');
    }

    /* =================================================== the reported case */

    /**
     * The previously failing scenario: an Organizer+Participant's own manually
     * created event, targeted at another department. The owner finds it in the
     * organizer views and opens it; ownership does not put it in the
     * participant Upcoming list, which its targeting excludes them from.
     */
    public function test_a_dual_role_owner_can_find_and_open_their_manually_created_event_on_mobile(): void
    {
        $me    = $this->user('dual.evc@mseuf.edu.ph', ['Organizer', 'Participant'], $this->ccms);
        $event = $this->createViaApi($me, ['department_ids' => [$this->cba->department_id]]);

        $this->assertContains($event->event_id, $this->calendarIds($me));
        $this->assertContains($event->event_id, array_column($this->actingAs($me, 'sanctum')
            ->getJson('/api/v1/events?tab=upcoming&scope=staff')->assertOk()->json('data'), 'event_id'),
            'The owner\'s own event must be in their organizer listing.');
        $this->assertNotContains($event->event_id, $this->upcomingIds($me),
            'Ownership does not make a CBA-targeted event part of a CCMS user\'s participant list.');

        $this->actingAs($me, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()->assertJsonPath('data.title', $event->title);
    }

    /**
     * The 403 path, final rule: an Internal event targeted at another
     * department is still OFFERED on the calendar (discovery), and opening it
     * now succeeds as a read-only preview instead of "This action is
     * unauthorized." - can_participate=false, no meeting link, no
     * registration, and it stays out of the participant Upcoming list.
     */
    public function test_a_targeted_internal_event_is_offered_and_opens_read_only(): void
    {
        $owner = $this->user('owner.evc@mseuf.edu.ph', ['Organizer'], $this->cba);
        $me    = $this->user('dual2.evc@mseuf.edu.ph', ['Organizer', 'Participant'], $this->ccms);
        $event = $this->createViaApi($owner, ['department_ids' => [$this->cba->department_id]]);

        $this->assertContains($event->event_id, $this->calendarIds($me));
        $this->assertNotContains($event->event_id, $this->upcomingIds($me));

        $this->actingAs($me, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('data.can_participate', false)
            ->assertJsonPath('data.meeting_link', null);

        // Participation is still refused.
        $this->actingAs($me, 'sanctum')->postJson("/api/v1/events/{$event->event_id}/register")
            ->assertForbidden();
    }

    public function test_another_users_invitation_only_event_is_not_offered_and_stays_refused(): void
    {
        $owner = $this->user('owner2.evc@mseuf.edu.ph', ['Organizer'], $this->cba);
        $me    = $this->user('dual3.evc@mseuf.edu.ph', ['Organizer', 'Participant'], $this->ccms);
        $event = $this->createViaApi($owner, ['visibility_type' => 'Invitation-Only']);

        $this->assertNotContains($event->event_id, $this->calendarIds($me));
        $this->actingAs($me, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertForbidden();
    }

    /** Seeing another organizer's Internal event (read-only) grants nothing else. */
    public function test_an_unrelated_organizer_gains_nothing(): void
    {
        $owner    = $this->user('owner3.evc@mseuf.edu.ph', ['Organizer', 'Participant'], $this->cba);
        $stranger = $this->user('stranger.evc@mseuf.edu.ph', ['Organizer', 'Participant'], $this->ccms);
        $event    = $this->createViaApi($owner, ['department_ids' => [$this->cba->department_id]]);

        $this->assertNotContains($event->event_id, $this->upcomingIds($stranger));
        $this->assertContains($event->event_id, $this->calendarIds($stranger), 'Internal: discoverable');
        $this->assertTrue($stranger->can('view', $event), 'read-only preview');
        $this->assertFalse($stranger->can('participate', $event));
        $this->assertFalse($stranger->can('update', $event));
        $this->assertFalse($stranger->can('viewManagement', $event));
        $this->assertNotContains($event->event_id, array_column($this->actingAs($stranger, 'sanctum')
            ->getJson('/api/v1/events?tab=upcoming&scope=staff')->assertOk()->json('data'), 'event_id'));
        $this->actingAs($stranger, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/collaborators")
            ->assertForbidden();
        $this->actingAs($stranger, 'sanctum')->getJson("/api/v1/events/{$event->event_id}/activity-logs")
            ->assertForbidden();
        $this->actingAs($stranger, 'sanctum')->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'x'])
            ->assertForbidden();
    }

    /** The owner's DRAFT stays out of the participant list - the status filter still applies. */
    public function test_the_owners_draft_is_not_added_to_the_participant_list(): void
    {
        $me    = $this->user('dual4.evc@mseuf.edu.ph', ['Organizer', 'Participant'], $this->ccms);
        $draft = $this->seededStyle($me, ['event_status' => 'Draft', 'published_at' => null,
                                          'title' => 'My draft '.uniqid()]);

        $this->assertNotContains($draft->event_id, $this->upcomingIds($me));
        $this->assertContains($draft->event_id, $this->calendarIds($me), 'Drafts stay on the owner\'s calendar.');
    }

    /* =================================================== nothing that worked stops working */

    public function test_seeded_untargeted_events_still_open_for_everyone(): void
    {
        $owner = $this->user('owner5.evc@mseuf.edu.ph', ['Organizer'], $this->cba);
        $me    = $this->user('part5.evc@mseuf.edu.ph', ['Participant'], $this->ccms);
        $event = $this->seededStyle($owner);

        $this->assertContains($event->event_id, $this->calendarIds($me));
        $this->assertContains($event->event_id, $this->upcomingIds($me));
        $this->actingAs($me, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk();
    }

    public function test_the_targeted_audience_still_sees_and_opens_the_event(): void
    {
        $owner  = $this->user('owner6.evc@mseuf.edu.ph', ['Organizer'], $this->cba);
        $inDept = $this->user('indept.evc@mseuf.edu.ph', ['Participant'], $this->ccms);
        $inCls  = $this->user('incls.evc@mseuf.edu.ph',  ['Participant'], null, $this->faculty);

        $byDept = $this->createViaApi($owner, ['department_ids' => [$this->ccms->department_id]]);
        $byCls  = $this->createViaApi($owner, ['target_classification_ids' => [$this->faculty->classification_id]]);

        $this->assertContains($byDept->event_id, $this->calendarIds($inDept));
        $this->actingAs($inDept, 'sanctum')->getJson("/api/v1/events/{$byDept->event_id}")->assertOk();

        $this->assertContains($byCls->event_id, $this->calendarIds($inCls));
        $this->actingAs($inCls, 'sanctum')->getJson("/api/v1/events/{$byCls->event_id}")->assertOk();
    }

    public function test_invitees_collaborators_and_administrators_keep_their_calendar_entries(): void
    {
        $owner   = $this->user('owner7.evc@mseuf.edu.ph', ['Organizer'], $this->cba);
        $invitee = $this->user('invitee.evc@mseuf.edu.ph', ['Participant'], $this->ccms);
        $collab  = $this->user('collab.evc@mseuf.edu.ph', ['Organizer'], $this->ccms);
        $admin   = $this->user('admin.evc@mseuf.edu.ph', ['Administrator']);

        $private = $this->createViaApi($owner, ['visibility_type' => 'Invitation-Only']);
        EventInvitation::create(['event_id' => $private->event_id, 'user_id' => $invitee->user_id,
                                 'invitation_status' => 'Pending', 'invited_by' => $owner->user_id]);

        $targeted = $this->createViaApi($owner, ['department_ids' => [$this->cba->department_id]]);
        EventCollaborator::create(['event_id' => $targeted->event_id, 'user_id' => $collab->user_id,
            'collaborator_type_id' => CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer'])->collaborator_type_id,
            'invitation_status' => 'Pending', 'invited_by' => $owner->user_id]);

        $this->assertContains($private->event_id, $this->calendarIds($invitee));
        $this->assertContains($targeted->event_id, $this->calendarIds($collab));
        $this->assertContains($private->event_id, $this->calendarIds($admin));
        $this->assertContains($targeted->event_id, $this->calendarIds($admin));
        $this->assertContains($targeted->event_id, $this->calendarIds($owner));
    }

    /**
     * THE RULE ITSELF, ROW BY ROW: for every published event and every kind of
     * viewer, the calendar lists it exactly when EventPolicy::view() admits it.
     */
    public function test_for_published_events_the_calendar_matches_the_policy_exactly(): void
    {
        $owner = $this->user('owner8.evc@mseuf.edu.ph', ['Organizer'], $this->cba);
        $viewers = [
            'participant CCMS'        => $this->user('v1.evc@mseuf.edu.ph', ['Participant'], $this->ccms),
            'participant CBA'         => $this->user('v2.evc@mseuf.edu.ph', ['Participant'], $this->cba),
            'participant, no dept'    => $this->user('v3.evc@mseuf.edu.ph', ['Participant']),
            'faculty, no dept'        => $this->user('v4.evc@mseuf.edu.ph', ['Participant'], null, $this->faculty),
            'dual-role CCMS'          => $this->user('v5.evc@mseuf.edu.ph', ['Organizer', 'Participant'], $this->ccms),
            'organizer only, CCMS'    => $this->user('v6.evc@mseuf.edu.ph', ['Organizer'], $this->ccms),
        ];
        $events = [
            'Public'                    => $this->createViaApi($owner, ['visibility_type' => 'Public']),
            'Public targeted CBA'       => $this->createViaApi($owner, ['visibility_type' => 'Public', 'department_ids' => [$this->cba->department_id]]),
            'Internal untargeted'       => $this->createViaApi($owner),
            'Internal CCMS'             => $this->createViaApi($owner, ['department_ids' => [$this->ccms->department_id]]),
            'Internal CBA'              => $this->createViaApi($owner, ['department_ids' => [$this->cba->department_id]]),
            'Internal Faculty'          => $this->createViaApi($owner, ['target_classification_ids' => [$this->faculty->classification_id]]),
            'Internal CBA and Faculty'   => $this->createViaApi($owner, ['department_ids' => [$this->cba->department_id],
                                                                         'target_classification_ids' => [$this->faculty->classification_id]]),
            'Invitation-Only'           => $this->createViaApi($owner, ['visibility_type' => 'Invitation-Only']),
        ];

        $mismatches = [];
        foreach ($viewers as $who => $viewer) {
            $listed = $this->calendarIds($viewer);
            foreach ($events as $what => $event) {
                $policy = $viewer->can('view', $event->fresh());
                if (in_array($event->event_id, $listed, true) !== $policy) {
                    $mismatches[] = sprintf('%s / %s: calendar=%s policy=%s', $who, $what,
                        in_array($event->event_id, $listed, true) ? 'listed' : 'hidden', $policy ? 'allow' : 'deny');
                }
            }
        }
        $this->assertSame([], $mismatches, "Calendar and EventPolicy::view() disagree:\n".implode("\n", $mismatches));
    }
}
