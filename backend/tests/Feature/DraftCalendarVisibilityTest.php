<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, CollaboratorType};
use Illuminate\Support\Facades\Hash;

/**
 * A DRAFT IS VISIBLE ONLY TO THE PEOPLE WORKING ON IT.
 *
 * The organizer calendar exempted the Organizer ROLE from status filtering, so
 * every organizer received every event in the window - including drafts other
 * people had created and never published. An Admin's draft appeared on an
 * unrelated organizer's calendar although EventPolicy::view() refuses that
 * organizer the event itself.
 *
 * The calendar now applies the policy's own draft rule: administrator, owner,
 * or invited (Pending/Accepted) collaborator. No other status is affected.
 */
class DraftCalendarVisibilityTest extends TestCase
{
    use UsesEunifySchema;

    private const WINDOW = '/api/v1/events/calendar?from=2026-10-01&to=2026-10-31';

    private function user(string $email, array $roles): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, string $status, string $title): Event
    {
        return Event::create([
            'organizer_id'    => $owner->user_id,
            'category_id'     => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title'           => $title, 'description' => 'd',
            'event_mode'      => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime'  => '2026-10-15 09:00:00', 'end_datetime' => '2026-10-15 17:00:00',
            'visibility_type' => 'Public', 'event_status' => $status,
            'published_at'    => $status === 'Draft' ? null : now(),
            'enable_registration' => false,
        ]);
    }

    private function collaborate(Event $event, User $user, string $status): void
    {
        EventCollaborator::create([
            'event_id' => $event->event_id, 'user_id' => $user->user_id,
            'collaborator_type_id' => CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer'])->collaborator_type_id,
            'invitation_status' => $status, 'invited_by' => $event->organizer_id,
        ]);
    }

    private function calendarIds(User $user): array
    {
        return array_column($this->actingAs($user, 'sanctum')
            ->getJson(self::WINDOW)->assertOk()->json('data'), 'event_id');
    }

    public function test_an_unrelated_organizer_does_not_see_an_admin_draft(): void
    {
        $admin = $this->user('admin.dcv@mseuf.edu.ph', ['Administrator']);
        $draft = $this->event($admin, 'Draft', 'Admin Draft');
        $other = $this->user('other.dcv@mseuf.edu.ph', ['Organizer']);

        $this->assertNotContains($draft->event_id, $this->calendarIds($other),
            'A draft must not appear on the calendar of an organizer with no access to it.');
    }

    public function test_the_creator_sees_their_own_draft(): void
    {
        $owner = $this->user('owner.dcv@mseuf.edu.ph', ['Organizer']);
        $draft = $this->event($owner, 'Draft', 'My Draft');

        $this->assertContains($draft->event_id, $this->calendarIds($owner));
    }

    public function test_an_accepted_collaborator_sees_the_draft(): void
    {
        $admin = $this->user('admin2.dcv@mseuf.edu.ph', ['Administrator']);
        $draft = $this->event($admin, 'Draft', 'Shared Draft');
        $collab = $this->user('collab.dcv@mseuf.edu.ph', ['Organizer']);
        $this->collaborate($draft, $collab, 'Accepted');

        $this->assertContains($draft->event_id, $this->calendarIds($collab));
    }

    public function test_a_pending_collaborator_sees_the_draft_as_the_policy_allows(): void
    {
        $admin = $this->user('admin3.dcv@mseuf.edu.ph', ['Administrator']);
        $draft = $this->event($admin, 'Draft', 'Invited Draft');
        $invitee = $this->user('invitee.dcv@mseuf.edu.ph', ['Organizer']);
        $this->collaborate($draft, $invitee, 'Pending');

        $this->assertContains($draft->event_id, $this->calendarIds($invitee));
    }

    public function test_a_declined_collaborator_does_not_see_the_draft(): void
    {
        $admin = $this->user('admin4.dcv@mseuf.edu.ph', ['Administrator']);
        $draft = $this->event($admin, 'Draft', 'Declined Draft');
        $declined = $this->user('declined.dcv@mseuf.edu.ph', ['Organizer']);
        $this->collaborate($draft, $declined, 'Declined');

        $this->assertNotContains($draft->event_id, $this->calendarIds($declined));
    }

    public function test_an_administrator_keeps_seeing_every_draft(): void
    {
        $owner = $this->user('owner5.dcv@mseuf.edu.ph', ['Organizer']);
        $draft = $this->event($owner, 'Draft', 'Organizer Draft');
        $admin = $this->user('admin5.dcv@mseuf.edu.ph', ['Administrator']);

        $this->assertContains($draft->event_id, $this->calendarIds($admin));
    }

    /** Only drafts changed: every other status keeps its existing visibility. */
    public function test_non_draft_events_stay_visible_to_an_unrelated_organizer(): void
    {
        $admin = $this->user('admin6.dcv@mseuf.edu.ph', ['Administrator']);
        $other = $this->user('other6.dcv@mseuf.edu.ph', ['Organizer']);

        $ids = [];
        foreach (['Published', 'Ongoing', 'On-Hold', 'Completed', 'Cancelled', 'Archived'] as $status) {
            $ids[$status] = $this->event($admin, $status, "Admin {$status}")->event_id;
        }

        $seen = $this->calendarIds($other);
        foreach ($ids as $status => $id) {
            $this->assertContains($id, $seen, "{$status} events must not be hidden by the draft rule.");
        }
    }

    public function test_a_participant_still_never_sees_a_draft(): void
    {
        $admin = $this->user('admin7.dcv@mseuf.edu.ph', ['Administrator']);
        $draft = $this->event($admin, 'Draft', 'Hidden Draft');
        $published = $this->event($admin, 'Published', 'Visible Event');
        $participant = $this->user('part7.dcv@mseuf.edu.ph', ['Participant']);

        $seen = $this->calendarIds($participant);
        $this->assertNotContains($draft->event_id, $seen);
        $this->assertContains($published->event_id, $seen);
    }
}
