<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventProgramItem};
use Illuminate\Support\Facades\Hash;

/**
 * EVENT DAY DATE INTEGRITY.
 *
 * A date-only column must survive the round trip unchanged. The bug this pins:
 * the 'date' cast serializes through Carbon's toJSON(), which converts to UTC.
 * With APP_TIMEZONE=Asia/Manila a stored 2026-09-11 was emitted as
 * '2026-09-10T16:00:00Z', so any client reading the first ten characters got
 * the PREVIOUS day. The fix is 'date:Y-m-d' - no conversion - NOT an offset.
 */
class EventDayDateTest extends TestCase
{
    use UsesEunifySchema;

    private function organizer(string $email = 'own.day@mseuf.edu.ph'): User
    {
        $u = User::create([
            'first_name' => 'O', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ]);
        $u->roles()->attach(Role::firstOrCreate(['role_name' => 'Organizer'])->role_id,
            ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    private function event(User $owner): Event
    {
        return Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Three Day Event', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => '2026-09-11 00:00:00',
            'end_datetime'   => '2026-09-13 23:59:00',
            'visibility_type' => 'Public', 'event_status' => 'Draft',
            'enable_registration' => false,
        ]);
    }

    /** Sept 11 in, Sept 11 out. Repeated for each day of the range. */
    public function test_a_stored_event_day_is_returned_unshifted(): void
    {
        $o = $this->organizer(); $e = $this->event($o);

        foreach (['2026-09-11', '2026-09-12', '2026-09-13'] as $day) {
            $this->actingAs($o, 'sanctum')
                ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                    'event_day' => $day, 'start_time' => '09:00',
                    'activity_name' => "Activity {$day}",
                ])->assertCreated()
                // The API must emit the same calendar date it was given.
                ->assertJsonPath('data.event_day', $day);
        }
    }

    public function test_the_listing_returns_each_day_unshifted(): void
    {
        $o = $this->organizer('own2.day@mseuf.edu.ph'); $e = $this->event($o);

        foreach (['2026-09-11', '2026-09-12', '2026-09-13'] as $day) {
            $this->actingAs($o, 'sanctum')
                ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                    'event_day' => $day, 'start_time' => '09:00', 'activity_name' => 'X',
                ])->assertCreated();
        }

        $days = array_column($this->actingAs($o, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/program-items")
            ->assertOk()->json('data'), 'event_day');

        $this->assertSame(['2026-09-11', '2026-09-12', '2026-09-13'], $days);
    }

    /** The serialized value must be a plain date, carrying no time or zone. */
    public function test_event_day_serializes_as_a_plain_date_without_a_timezone(): void
    {
        $o = $this->organizer('own3.day@mseuf.edu.ph'); $e = $this->event($o);

        $day = $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                'event_day' => '2026-09-11', 'start_time' => '09:00', 'activity_name' => 'X',
            ])->assertCreated()->json('data.event_day');

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $day,
            'A date-only value must not be emitted with a time or a Z suffix.');
        $this->assertStringNotContainsString('T', $day);
        $this->assertStringNotContainsString('Z', $day);
    }

    public function test_the_first_and_last_day_of_the_range_are_both_accepted(): void
    {
        $o = $this->organizer('own4.day@mseuf.edu.ph'); $e = $this->event($o);

        foreach (['2026-09-11', '2026-09-13'] as $day) {
            $this->actingAs($o, 'sanctum')
                ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                    'event_day' => $day, 'start_time' => '10:00', 'activity_name' => 'Edge',
                ])->assertCreated()->assertJsonPath('data.event_day', $day);
        }

        // A day outside the span is still refused - the boundary did not move.
        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                'event_day' => '2026-09-14', 'start_time' => '10:00', 'activity_name' => 'Outside',
            ])->assertStatus(422);
    }

    public function test_a_single_day_event_still_accepts_an_item_with_no_day(): void
    {
        $o = $this->organizer('own5.day@mseuf.edu.ph');
        $e = Event::create([
            'organizer_id' => $o->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'One Day', 'description' => 'd', 'event_mode' => 'On-Ground',
            'venue_text' => 'Hall',
            'start_datetime' => '2026-09-11 09:00:00', 'end_datetime' => '2026-09-11 17:00:00',
            'visibility_type' => 'Public', 'event_status' => 'Draft', 'enable_registration' => false,
        ]);

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                'start_time' => '09:00', 'activity_name' => 'Opening',
            ])->assertCreated()->assertJsonPath('data.event_day', null);
    }
}
