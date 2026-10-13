<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, CollaboratorType};
use Illuminate\Support\Facades\Hash;

/**
 * ISSUE 1 - EVENT LIFECYCLE AUTHORITY.
 *
 * Publish / save draft / put on hold / cancel belong to the MAIN ORGANIZER
 * (the event's owner) and to an ADMINISTRATOR. They are ownership, not an
 * editing grant, so an accepted collaborator never receives them however many
 * capabilities the owner handed over.
 *
 * The reported symptom was in the web client, but these tests pin the
 * server-side contract the client renders from: EventPolicy::publish and the
 * can_manage_lifecycle flag on EventResource.
 */
class EventLifecyclePermissionsTest extends TestCase
{
    use UsesEunifySchema;

    private function role(string $name): Role
    {
        return Role::firstOrCreate(['role_name' => $name]);
    }

    private function user(string $email, array $roles): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach($this->role($r)->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, string $status = 'Draft'): Event
    {
        $category = EventCategory::firstOrCreate(['category_name' => 'Seminar']);
        return Event::create([
            'organizer_id' => $owner->user_id, 'category_id' => $category->category_id,
            'title' => 'Lifecycle Event', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(3), 'end_datetime' => now()->addDays(3)->addHours(3),
            'visibility_type' => 'Internal', 'event_status' => $status,
            'enable_registration' => false,
        ]);
    }

    private function collaborator(Event $event, User $user, array $grants, string $status = 'Accepted'): EventCollaborator
    {
        $type = CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer']);
        return EventCollaborator::create([
            'event_id' => $event->event_id, 'user_id' => $user->user_id,
            'collaborator_type_id' => $type->collaborator_type_id,
            'invitation_status' => $status, 'invited_by' => $event->organizer_id,
            ...$grants,
        ]);
    }

    // ---- ADMINISTRATOR: unchanged ----------------------------------------

    public function test_administrator_may_manage_the_lifecycle_of_any_event(): void
    {
        $admin  = $this->user('admin.lc@mseuf.edu.ph', ['Administrator']);
        $owner  = $this->user('owner.lc@mseuf.edu.ph', ['Organizer']);
        $event  = $this->event($owner);

        $this->assertTrue($admin->can('publish', $event));
        $this->assertTrue($admin->can('update', $event));
    }

    // ---- MAIN ORGANIZER: same authority as the administrator -------------

    public function test_main_organizer_may_manage_the_lifecycle_of_their_own_event(): void
    {
        $owner = $this->user('owner2.lc@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);

        $this->assertTrue($owner->can('publish', $event));
        $this->assertTrue($owner->can('update', $event));
    }

    public function test_organizer_lifecycle_authority_matches_administrator_authority(): void
    {
        $admin = $this->user('admin3.lc@mseuf.edu.ph', ['Administrator']);
        $owner = $this->user('owner3.lc@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);

        $this->assertSame($admin->can('publish', $event), $owner->can('publish', $event),
            'The main organizer must hold the same lifecycle authority as an administrator on their own event.');
    }

    public function test_organizer_may_publish_their_own_event_over_the_api(): void
    {
        $owner = $this->user('owner4.lc@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/publish")
            ->assertOk();

        $this->assertSame('Published', $event->fresh()->event_status);
    }

    public function test_organizer_may_put_their_own_published_event_on_hold_and_cancel_it(): void
    {
        $owner = $this->user('owner5.lc@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner, 'Published');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/status", ['event_status' => 'On-Hold'])
            ->assertOk();
        $this->assertSame('On-Hold', $event->fresh()->event_status);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/status", ['event_status' => 'Cancelled'])
            ->assertOk();
        $this->assertSame('Cancelled', $event->fresh()->event_status);
    }

    // ---- COLLABORATOR ONLY: never lifecycle ------------------------------

    public function test_accepted_collaborator_with_every_grant_still_cannot_publish(): void
    {
        $owner = $this->user('owner6.lc@mseuf.edu.ph', ['Organizer']);
        $mate  = $this->user('mate6.lc@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);

        $this->collaborator($event, $mate, [
            'can_edit_event' => true, 'can_manage_attendance' => true, 'can_manage_survey' => true,
        ]);

        $this->assertFalse($mate->can('publish', $event),
            'Collaboration is an editing grant. It must never confer lifecycle authority.');
        // The capabilities they WERE granted still work.
        $this->assertTrue($mate->can('update', $event));
    }

    public function test_collaborator_publish_and_status_change_are_refused_by_the_api(): void
    {
        $owner = $this->user('owner7.lc@mseuf.edu.ph', ['Organizer']);
        $mate  = $this->user('mate7.lc@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $this->collaborator($event, $mate, ['can_edit_event' => true]);

        $this->actingAs($mate, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/publish")
            ->assertForbidden();

        $this->actingAs($mate, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/status", ['event_status' => 'Cancelled'])
            ->assertForbidden();

        $this->assertSame('Draft', $event->fresh()->event_status);
    }

    // ---- The flag the client renders from --------------------------------

    public function test_can_manage_lifecycle_flag_separates_owner_from_collaborator(): void
    {
        $owner = $this->user('owner8.lc@mseuf.edu.ph', ['Organizer']);
        $mate  = $this->user('mate8.lc@mseuf.edu.ph', ['Organizer']);
        $admin = $this->user('admin8.lc@mseuf.edu.ph', ['Administrator']);
        $event = $this->event($owner);
        $this->collaborator($event, $mate, [
            'can_edit_event' => true, 'can_manage_attendance' => true, 'can_manage_survey' => true,
        ]);

        $this->actingAs($owner, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()->assertJsonPath('data.can_manage_lifecycle', true)
            ->assertJsonPath('data.is_owner', true);

        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()->assertJsonPath('data.can_manage_lifecycle', true);

        $this->actingAs($mate, 'sanctum')->getJson("/api/v1/events/{$event->event_id}")
            ->assertOk()
            ->assertJsonPath('data.can_manage_lifecycle', false)
            ->assertJsonPath('data.is_owner', false);
    }

    public function test_creating_an_event_makes_the_creator_its_main_organizer(): void
    {
        $organizer = $this->user('creator.lc@mseuf.edu.ph', ['Organizer']);
        $category  = EventCategory::firstOrCreate(['category_name' => 'Seminar']);

        $response = $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/events', [
            'title' => 'Brand New', 'description' => 'd',
            'category_id' => $category->category_id, 'event_mode' => 'On-Ground',
            'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(5)->toDateTimeString(),
            'end_datetime'   => now()->addDays(5)->addHours(2)->toDateTimeString(),
            'visibility_type' => 'Internal',
        ])->assertCreated();

        // This is what the create screen needs in order to offer PUBLISH /
        // SAVE DRAFT / PUT ON HOLD / CANCEL rather than a lone SAVE CHANGES.
        $response->assertJsonPath('data.is_owner', true)
                 ->assertJsonPath('data.can_manage_lifecycle', true);
    }
}
