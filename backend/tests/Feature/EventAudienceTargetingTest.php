<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventInvitation, Classification, Department, Notification};
use Illuminate\Support\Facades\Hash;

/**
 * WHO A TARGETED EVENT IS FOR - one rule, every surface.
 *
 * The reported case ("Try123"): an Internal event targeted at Faculty, created
 * and published through the API by the administrator, did not appear in the
 * calendar or Upcoming list of Liza Coronel - an Organizer+Participant whose
 * account type is Faculty - and opening it returned 403.
 *
 * Cause: targeting compared the event's classifications with the optional
 * user_classifications rows only. The account type (Faculty / Staff /
 * Student) was never consulted, so an account with no row was not "Faculty".
 * The calendar also used OR across dimensions while the lists, participate()
 * and notifications used AND.
 *
 * Rules pinned here: empty dimension = no filter; OR within a dimension; AND
 * across dimensions; the account type counts as the same-named
 * classification; Public stays discoverable by all (registration is gated by
 * targeting); Invitation-Only is decided by the invitation.
 */
class EventAudienceTargetingTest extends TestCase
{
    use UsesEunifySchema;

    private Department $cea;
    private Department $ccms;
    private Classification $faculty;
    private Classification $staff;
    private Classification $grad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cea  = Department::firstOrCreate(['department_code' => 'CEA'],  ['department_name' => 'College of Engineering and Architecture']);
        $this->ccms = Department::firstOrCreate(['department_code' => 'CCMS'], ['department_name' => 'College of Computing and Multimedia Studies']);
        $this->faculty = Classification::firstOrCreate(['classification_name' => 'Faculty']);
        $this->staff   = Classification::firstOrCreate(['classification_name' => 'Staff']);
        $this->grad    = Classification::firstOrCreate(['classification_name' => 'Graduate Student']);
    }

    /** No user_classifications row unless $extra is given - like real and seeded accounts. */
    private function user(string $email, array $roles, string $type, ?Department $dept = null, array $extra = []): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'A'.substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active',
            'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        foreach ($extra as $c) $u->classifications()->attach($c->classification_id);
        return $u->fresh(['roles', 'classifications']);
    }

    private function create(User $as, array $over = []): Event
    {
        $category = EventCategory::firstOrCreate(['category_name' => 'Seminar']);
        $r = $this->actingAs($as, 'sanctum')->postJson('/api/v1/events', array_merge([
            'title' => 'Aud '.uniqid(), 'description' => 'd', 'category_id' => $category->category_id,
            'event_mode' => 'Online', 'meeting_link' => 'https://meet.example.edu/aud',
            'start_datetime' => now()->addDay()->setTime(9, 0)->format('Y-m-d H:i:s'),
            'end_datetime'   => now()->addDay()->setTime(11, 0)->format('Y-m-d H:i:s'),
            'visibility_type' => 'Internal', 'enable_registration' => false,
            'enable_attendance' => true, 'enable_surveys' => true,
            'department_ids' => [], 'target_classification_ids' => [],
        ], $over));
        $this->assertContains($r->status(), [200, 201], $r->getContent());
        $id = $r->json('data.event_id') ?? $r->json('data.event.event_id');
        $this->actingAs($as, 'sanctum')->postJson("/api/v1/events/{$id}/publish")->assertOk();
        return Event::findOrFail($id);
    }

    private function calendar(User $u): array
    {
        return array_column($this->actingAs($u, 'sanctum')
            ->getJson('/api/v1/events/calendar?from='.now()->toDateString().'&to='.now()->addDays(10)->toDateString())
            ->assertOk()->json('data'), 'event_id');
    }

    private function listing(User $u, string $scope): array
    {
        return array_column($this->actingAs($u, 'sanctum')
            ->getJson("/api/v1/events?tab=upcoming&scope={$scope}")->assertOk()->json('data'), 'event_id');
    }

    /**
     * AN INTERNAL EVENT FOR SOMEONE ELSE: discoverable and readable, not joinable.
     *
     * On the calendar and opens (200) with can_participate=false and no
     * meeting link; not in the participant Upcoming list; participate() and
     * registration refused.
     */
    private function assertReadOnlyPreview(User $u, Event $e, string $label): void
    {
        $e = $e->fresh();
        $this->assertContains($e->event_id, $this->calendar($u), "$label: calendar (discoverable)");
        $this->assertNotContains($e->event_id, $this->listing($u, 'participant'), "$label: not in Upcoming");
        $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$e->event_id}")->assertOk()
            ->assertJsonPath('data.can_participate', false)
            ->assertJsonPath('data.meeting_link', null);
        $this->assertFalse($u->can('participate', $e), "$label: participate");
        if ($u->hasRole('Participant')) {
            $this->actingAs($u, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/register")->assertForbidden();
        }
    }

    /** Calendar, Upcoming, details and participate() all give the same answer. */
    private function assertAudience(bool $in, User $u, Event $e, string $label): void
    {
        $e = $e->fresh();
        $this->assertSame($in, in_array($e->event_id, $this->calendar($u), true), "$label: calendar");
        $this->assertSame($in, in_array($e->event_id, $this->listing($u, 'participant'), true), "$label: Upcoming");
        $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$e->event_id}")->assertStatus($in ? 200 : 403);
        $this->assertSame($in, $u->can('participate', $e), "$label: participate");
    }

    /* ============================================================ Try123 */

    public function test_try123_a_faculty_targeted_internal_event_reaches_a_faculty_account_without_a_classification_row(): void
    {
        $admin = $this->user('admin.aud@mseuf.edu.ph', ['Administrator'], 'Staff');
        $liza  = $this->user('liza.aud@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty', $this->cea);
        $this->assertCount(0, $liza->classifications, 'precondition: no user_classifications row');

        $try = $this->create($admin, ['title' => 'Try123', 'enable_registration' => true,
            'target_classification_ids' => [$this->faculty->classification_id]]);

        $this->assertContains($try->event_id, $this->calendar($admin));
        $this->assertAudience(true, $liza, $try, 'Liza');
        $this->actingAs($liza, 'sanctum')->postJson("/api/v1/events/{$try->event_id}/register")
            ->assertSuccessful();

        // Publishing notified her as part of the Faculty audience.
        $this->assertTrue(Notification::where('user_id', $liza->user_id)
            ->where('related_event_id', $try->event_id)->exists());
    }

    public function test_try123_negative_cases_stay_refused(): void
    {
        $admin   = $this->user('admin2.aud@mseuf.edu.ph', ['Administrator'], 'Staff');
        $staff   = $this->user('staff.aud@mseuf.edu.ph', ['Organizer', 'Participant'], 'Staff', $this->cea);
        $student = $this->user('student.aud@mseuf.edu.ph', ['Participant'], 'Student', $this->cea);
        $try = $this->create($admin, ['target_classification_ids' => [$this->faculty->classification_id]]);

        $this->assertReadOnlyPreview($staff, $try, 'Staff organizer');
        $this->assertReadOnlyPreview($student, $try, 'Student');
        $this->assertFalse($staff->can('update', $try->fresh()));
        $this->assertFalse(Notification::where('user_id', $student->user_id)->where('related_event_id', $try->event_id)->exists());
    }

    /* ============================================== OR within / AND across */

    public function test_or_within_a_dimension_and_across_dimensions(): void
    {
        $owner = $this->user('owner.aud@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $facCea  = $this->user('fc.aud@mseuf.edu.ph', ['Participant'], 'Faculty', $this->cea);
        $facCcms = $this->user('fm.aud@mseuf.edu.ph', ['Participant'], 'Faculty', $this->ccms);
        $stuCea  = $this->user('sc.aud@mseuf.edu.ph', ['Participant'], 'Student', $this->cea);
        $staffCea = $this->user('tc.aud@mseuf.edu.ph', ['Participant'], 'Staff', $this->cea);

        $facultyAndCea = $this->create($owner, ['target_classification_ids' => [$this->faculty->classification_id],
                                                 'department_ids' => [$this->cea->department_id]]);
        $this->assertAudience(true,  $facCea,  $facultyAndCea, 'Faculty+CEA / Faculty CEA');
        $this->assertReadOnlyPreview($facCcms, $facultyAndCea, 'Faculty+CEA / Faculty CCMS (AND, not OR)');
        $this->assertReadOnlyPreview($stuCea,  $facultyAndCea, 'Faculty+CEA / Student CEA (AND, not OR)');

        $facultyOrStaff = $this->create($owner, ['target_classification_ids' =>
            [$this->faculty->classification_id, $this->staff->classification_id]]);
        $this->assertAudience(true,  $facCcms,  $facultyOrStaff, 'Faculty|Staff / Faculty');
        $this->assertAudience(true,  $staffCea, $facultyOrStaff, 'Faculty|Staff / Staff');
        $this->assertReadOnlyPreview($stuCea,   $facultyOrStaff, 'Faculty|Staff / Student');

        $ceaOnly = $this->create($owner, ['department_ids' => [$this->cea->department_id]]);
        $this->assertAudience(true,  $stuCea,  $ceaOnly, 'CEA only / Student CEA');
        $this->assertReadOnlyPreview($facCcms, $ceaOnly, 'CEA only / Faculty CCMS');

        $untargeted = $this->create($owner);
        foreach ([$facCea, $facCcms, $stuCea, $staffCea] as $u) {
            $this->assertAudience(true, $u, $untargeted, 'untargeted');
        }
    }

    public function test_an_explicit_classification_row_still_counts_alongside_the_account_type(): void
    {
        $owner = $this->user('owner2.aud@mseuf.edu.ph', ['Organizer'], 'Staff');
        $gradStudent = $this->user('grad.aud@mseuf.edu.ph', ['Participant'], 'Student', null, [$this->grad]);
        $plainStudent = $this->user('stu2.aud@mseuf.edu.ph', ['Participant'], 'Student');
        $event = $this->create($owner, ['target_classification_ids' => [$this->grad->classification_id]]);

        $this->assertAudience(true,  $gradStudent,  $event, 'Graduate Student row');
        $this->assertReadOnlyPreview($plainStudent, $event, 'Student without the row');
    }

    /* ============================================ Public and Invitation-Only */

    public function test_a_targeted_public_event_is_discoverable_by_all_but_only_the_target_may_participate(): void
    {
        $owner   = $this->user('owner3.aud@mseuf.edu.ph', ['Organizer'], 'Staff');
        $faculty = $this->user('f3.aud@mseuf.edu.ph', ['Participant'], 'Faculty');
        $student = $this->user('s3.aud@mseuf.edu.ph', ['Participant'], 'Student');
        $event = $this->create($owner, ['visibility_type' => 'Public',
            'target_classification_ids' => [$this->faculty->classification_id]]);

        foreach ([$faculty, $student] as $u) {
            $this->assertContains($event->event_id, $this->calendar($u));
            $this->actingAs($u, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk();
        }
        $this->assertTrue($faculty->can('participate', $event->fresh()));
        $this->assertFalse($student->can('participate', $event->fresh()));
    }

    public function test_invitation_only_is_decided_by_the_invitation_and_empty_targeting_never_opens_it(): void
    {
        $owner   = $this->user('owner4.aud@mseuf.edu.ph', ['Organizer'], 'Staff');
        $invitee = $this->user('inv.aud@mseuf.edu.ph', ['Participant'], 'Faculty');
        $other   = $this->user('oth.aud@mseuf.edu.ph', ['Participant'], 'Faculty');
        $event = $this->create($owner, ['visibility_type' => 'Invitation-Only']);
        EventInvitation::create(['event_id' => $event->event_id, 'user_id' => $invitee->user_id,
                                 'invitation_status' => 'Pending', 'invited_by' => $owner->user_id]);

        $this->assertAudience(true,  $invitee, $event, 'invitee');
        $this->assertAudience(false, $other,   $event, 'not invited (Faculty, no targeting)');
    }

    /** Invitation-Only with targeting: the invitation AND every selected dimension. */
    public function test_a_targeted_invitation_only_event_needs_the_invitation_and_a_targeting_match(): void
    {
        $owner = $this->user('owner6.aud@mseuf.edu.ph', ['Organizer'], 'Staff', $this->ccms);
        $event = $this->create($owner, ['visibility_type' => 'Invitation-Only',
            'target_classification_ids' => [$this->faculty->classification_id],
            'department_ids' => [$this->cea->department_id]]);

        $match       = $this->user('i1.aud@mseuf.edu.ph', ['Participant'], 'Faculty', $this->cea);
        $wrongClass  = $this->user('i2.aud@mseuf.edu.ph', ['Participant'], 'Student', $this->cea);
        $wrongDept   = $this->user('i3.aud@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty', $this->ccms);
        $notInvited  = $this->user('i4.aud@mseuf.edu.ph', ['Participant'], 'Faculty', $this->cea);
        foreach ([$match, $wrongClass, $wrongDept] as $u) {
            EventInvitation::create(['event_id' => $event->event_id, 'user_id' => $u->user_id,
                                     'invitation_status' => 'Pending', 'invited_by' => $owner->user_id]);
        }

        $this->assertAudience(true,  $match,      $event, 'invited, Faculty in CEA');
        $this->assertAudience(false, $wrongClass, $event, 'invited, Student in CEA');
        $this->assertAudience(false, $wrongDept,  $event, 'invited, Faculty in CCMS');
        $this->assertAudience(false, $notInvited, $event, 'not invited, Faculty in CEA');

        // Invited users outside the targeting are not notified either.
        $sent = app(\App\Services\NotificationService::class)
            ->notifyEventAudience($event->fresh(), 'T', 'M', 'Announcement');
        $this->assertSame(1, $sent);
        $this->assertTrue(Notification::where('user_id', $match->user_id)
            ->where('related_event_id', $event->event_id)->where('title', 'T')->exists());

        // The owner keeps their organizer access whatever the targeting.
        $this->assertContains($event->event_id, $this->calendar($owner));
        $this->assertContains($event->event_id, $this->listing($owner, 'staff'));
        $this->actingAs($owner, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk();
    }

    /** OR within a dimension still applies to an invited user. */
    public function test_an_invited_user_matching_one_of_several_selected_classifications_is_admitted(): void
    {
        $owner = $this->user('owner7.aud@mseuf.edu.ph', ['Organizer'], 'Staff');
        $event = $this->create($owner, ['visibility_type' => 'Invitation-Only',
            'target_classification_ids' => [$this->faculty->classification_id, $this->staff->classification_id]]);
        $staffInvitee   = $this->user('i5.aud@mseuf.edu.ph', ['Participant'], 'Staff');
        $studentInvitee = $this->user('i6.aud@mseuf.edu.ph', ['Participant'], 'Student');
        foreach ([$staffInvitee, $studentInvitee] as $u) {
            EventInvitation::create(['event_id' => $event->event_id, 'user_id' => $u->user_id,
                                     'invitation_status' => 'Pending', 'invited_by' => $owner->user_id]);
        }

        $this->assertAudience(true,  $staffInvitee,   $event, 'invited Staff, Faculty|Staff');
        $this->assertAudience(false, $studentInvitee, $event, 'invited Student, Faculty|Staff');
    }

    /* ========================================================= the owner */

    public function test_the_owner_finds_their_own_event_in_the_organizer_views_whatever_its_targeting(): void
    {
        $liza  = $this->user('liza2.aud@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty', $this->cea);
        $event = $this->create($liza, ['target_classification_ids' => [$this->staff->classification_id],
                                       'department_ids' => [$this->ccms->department_id]]);

        $this->assertContains($event->event_id, $this->calendar($liza));
        $this->assertContains($event->event_id, $this->listing($liza, 'staff'));
        $this->actingAs($liza, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")->assertOk();
        $this->assertTrue($liza->can('update', $event->fresh()));
        // The participant list is an eligibility list; ownership does not add to it.
        $this->assertNotContains($event->event_id, $this->listing($liza, 'participant'));

        $stranger = $this->user('str.aud@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty', $this->cea);
        $this->assertReadOnlyPreview($stranger, $event, 'unrelated organizer');
        $this->assertNotContains($event->event_id, $this->listing($stranger, 'staff'));
    }

    /* ======================================================= admin, seeds */

    public function test_the_administrator_sees_every_published_event_and_seeded_events_still_reach_everyone(): void
    {
        $admin = $this->user('admin3.aud@mseuf.edu.ph', ['Administrator'], 'Staff');
        $owner = $this->user('owner5.aud@mseuf.edu.ph', ['Organizer'], 'Staff');
        $u     = $this->user('p5.aud@mseuf.edu.ph', ['Participant'], 'Student', $this->ccms);

        $targeted = $this->create($owner, ['target_classification_ids' => [$this->faculty->classification_id]]);
        $invite   = $this->create($owner, ['visibility_type' => 'Invitation-Only']);
        $seeded   = Event::create([
            'organizer_id' => $owner->user_id, 'category_id' => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Seeded '.uniqid(), 'description' => 'd', 'event_mode' => 'Online', 'meeting_link' => 'https://m.e/s',
            'start_datetime' => now()->addDays(2), 'end_datetime' => now()->addDays(2)->addHour(),
            'visibility_type' => 'Internal', 'event_status' => 'Published', 'published_at' => now(),
        ]);

        $cal = $this->calendar($admin);
        foreach ([$targeted, $invite, $seeded] as $e) $this->assertContains($e->event_id, $cal);
        $this->assertAudience(true, $u, $seeded, 'seeded untargeted');
    }
}
