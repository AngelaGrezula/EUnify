<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, CollaboratorType};
use Illuminate\Support\Facades\Hash;

/**
 * COLLABORATOR UPDATE AUTHORIZATION.
 *
 * Editing an event is a PER-EVENT GRANT, not a role. PATCH /events/{event} is
 * therefore authorized by EventPolicy::update - administrator, main organizer,
 * or an ACCEPTED collaborator holding can_edit_event - and not by the
 * role:Organizer,Administrator middleware, which used to reject a legitimately
 * granted collaborator before the policy ever ran.
 *
 * The boundary these tests defend: being able to SAVE an edit is not the same
 * as holding lifecycle authority. Publish, status changes and delete stay with
 * the owner and the administrator.
 */
class CollaboratorUpdateAuthorizationTest extends TestCase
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
            'title' => 'Original Title', 'description' => 'Original description',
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

    // ---- 1. Granted collaborator WITHOUT the Organizer role can save --------

    public function test_granted_collaborator_without_the_organizer_role_can_update_the_event(): void
    {
        $owner = $this->user('own1.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        // Participant role only - the exact account the role middleware used to
        // reject before the policy could read their grant.
        $mate  = $this->user('mate1.cua@mseuf.edu.ph', ['Participant']);
        $this->collaborator($event, $mate, ['can_edit_event' => true]);

        $this->actingAs($mate, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", [
                'title'       => 'Updated By Collaborator',
                'description' => 'Contributed content',
            ])
            ->assertOk();

        // The change is actually persisted, not merely accepted.
        $fresh = $event->fresh();
        $this->assertSame('Updated By Collaborator', $fresh->title);
        $this->assertSame('Contributed content', $fresh->description);
    }

    public function test_granted_collaborator_holding_the_organizer_role_can_still_update(): void
    {
        $owner = $this->user('own2.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $mate  = $this->user('mate2.cua@mseuf.edu.ph', ['Organizer']);
        $this->collaborator($event, $mate, ['can_edit_event' => true]);

        $this->actingAs($mate, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Also Fine'])
            ->assertOk();

        $this->assertSame('Also Fine', $event->fresh()->title);
    }

    // ---- 2. Collaborator WITHOUT the edit grant is refused ------------------

    public function test_collaborator_without_edit_permission_is_refused_and_nothing_changes(): void
    {
        $owner = $this->user('own3.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        // Attendance rights only - no event-edit grant.
        $mate  = $this->user('mate3.cua@mseuf.edu.ph', ['Organizer']);
        $this->collaborator($event, $mate, ['can_edit_event' => false, 'can_manage_attendance' => true]);

        $this->actingAs($mate, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Should Not Persist'])
            ->assertForbidden();

        $this->assertSame('Original Title', $event->fresh()->title);
    }

    public function test_pending_collaborator_cannot_update_before_accepting(): void
    {
        $owner = $this->user('own4.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $mate  = $this->user('mate4.cua@mseuf.edu.ph', ['Organizer']);
        $this->collaborator($event, $mate, ['can_edit_event' => true], 'Pending');

        $this->actingAs($mate, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Too Early'])
            ->assertForbidden();

        $this->assertSame('Original Title', $event->fresh()->title);
    }

    public function test_revoked_collaborator_cannot_update(): void
    {
        $owner = $this->user('own5.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $mate  = $this->user('mate5.cua@mseuf.edu.ph', ['Organizer']);
        $this->collaborator($event, $mate, ['can_edit_event' => true], 'Revoked');

        $this->actingAs($mate, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Revoked Edit'])
            ->assertForbidden();

        $this->assertSame('Original Title', $event->fresh()->title);
    }

    /**
     * Opening the route to the policy must not open it to everyone. A user with
     * no relationship to the event is still refused - by the policy now, rather
     * than by the role middleware.
     */
    public function test_an_unrelated_user_still_cannot_update(): void
    {
        $owner     = $this->user('own6.cua@mseuf.edu.ph', ['Organizer']);
        $event     = $this->event($owner);
        $stranger  = $this->user('stranger6.cua@mseuf.edu.ph', ['Participant']);
        $organizer = $this->user('other6.cua@mseuf.edu.ph', ['Organizer']);

        $this->actingAs($stranger, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Nope'])
            ->assertForbidden();

        // Holding Organizer on some OTHER event grants nothing here either.
        $this->actingAs($organizer, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Also Nope'])
            ->assertForbidden();

        $this->assertSame('Original Title', $event->fresh()->title);
    }

    // ---- 3. Save capability is NOT lifecycle authority ---------------------

    public function test_collaborator_with_edit_permission_still_cannot_publish_hold_or_cancel(): void
    {
        $owner = $this->user('own7.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $mate  = $this->user('mate7.cua@mseuf.edu.ph', ['Organizer']);
        $this->collaborator($event, $mate, [
            'can_edit_event' => true, 'can_manage_attendance' => true, 'can_manage_survey' => true,
        ]);

        // They CAN save an edit...
        $this->actingAs($mate, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Edited'])
            ->assertOk();

        // ...and still hold no lifecycle authority whatsoever.
        $this->actingAs($mate, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/publish")->assertForbidden();
        $this->actingAs($mate, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/status", ['event_status' => 'On-Hold'])
            ->assertForbidden();
        $this->actingAs($mate, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/status", ['event_status' => 'Cancelled'])
            ->assertForbidden();
        $this->actingAs($mate, 'sanctum')
            ->deleteJson("/api/v1/events/{$event->event_id}")->assertForbidden();

        $fresh = $event->fresh();
        $this->assertSame('Draft', $fresh->event_status);
        $this->assertNotNull($fresh);   // not deleted
        $this->assertFalse($mate->can('publish', $fresh));
    }

    public function test_a_non_organizer_collaborator_gains_no_other_organizer_route(): void
    {
        $owner = $this->user('own8.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $mate  = $this->user('mate8.cua@mseuf.edu.ph', ['Participant']);
        $this->collaborator($event, $mate, ['can_edit_event' => true]);

        // Creating events and managing collaborators stay role-gated.
        $category = EventCategory::firstOrCreate(['category_name' => 'Seminar']);
        $this->actingAs($mate, 'sanctum')->postJson('/api/v1/events', [
            'title' => 'Mine Now', 'description' => 'd',
            'category_id' => $category->category_id, 'event_mode' => 'On-Ground',
            'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(6)->toDateTimeString(),
            'end_datetime'   => now()->addDays(6)->addHours(2)->toDateTimeString(),
            'visibility_type' => 'Internal',
        ])->assertForbidden();

        $this->actingAs($mate, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/collaborators", [
                'user_id' => $owner->user_id, 'collaborator_type_id' => 1,
            ])->assertForbidden();
    }

    /** An Ongoing event is read-only for everyone, collaborator included. */
    public function test_collaborator_cannot_update_an_event_that_is_not_editable(): void
    {
        $owner = $this->user('own9.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner, 'Ongoing');
        $mate  = $this->user('mate9.cua@mseuf.edu.ph', ['Organizer']);
        $this->collaborator($event, $mate, ['can_edit_event' => true]);

        $this->actingAs($mate, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Live Edit'])
            ->assertForbidden();

        $this->assertSame('Original Title', $event->fresh()->title);
    }

    // ---- 4 & 5. Owner and administrator behaviour unchanged ----------------

    public function test_main_organizer_can_still_update_and_use_lifecycle_actions(): void
    {
        $owner = $this->user('own10.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Owner Edit'])
            ->assertOk();
        $this->assertSame('Owner Edit', $event->fresh()->title);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/publish")->assertOk();
        $this->assertSame('Published', $event->fresh()->event_status);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/status", ['event_status' => 'On-Hold'])
            ->assertOk();
        $this->assertSame('On-Hold', $event->fresh()->event_status);
    }

    public function test_administrator_behaviour_is_unchanged(): void
    {
        $owner = $this->user('own11.cua@mseuf.edu.ph', ['Organizer']);
        $admin = $this->user('adm11.cua@mseuf.edu.ph', ['Administrator']);
        $event = $this->event($owner);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Admin Edit'])
            ->assertOk();
        $this->assertSame('Admin Edit', $event->fresh()->title);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/publish")->assertOk();
        $this->assertSame('Published', $event->fresh()->event_status);
    }

    /** The response contract is unchanged: still an EventResource payload. */
    public function test_collaborator_update_returns_the_same_event_resource_shape(): void
    {
        $owner = $this->user('own12.cua@mseuf.edu.ph', ['Organizer']);
        $event = $this->event($owner);
        $mate  = $this->user('mate12.cua@mseuf.edu.ph', ['Participant']);
        $this->collaborator($event, $mate, ['can_edit_event' => true]);

        $this->actingAs($mate, 'sanctum')
            ->patchJson("/api/v1/events/{$event->event_id}", ['title' => 'Shape Check'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Shape Check')
            ->assertJsonPath('data.is_owner', false)
            // Saving an edit must not report lifecycle authority.
            ->assertJsonPath('data.can_manage_lifecycle', false);
    }
}
