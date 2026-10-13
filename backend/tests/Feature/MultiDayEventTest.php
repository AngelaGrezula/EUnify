<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, Venue, EventProgramItem};
use App\Services\ConflictDetectionService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\UploadedFile;
use Carbon\Carbon;

/**
 * ADVISER ITEM 1 — MULTI-DAY EVENTS.
 *
 * The event stays ONE record with a start and an end datetime. What changes is
 * that everything downstream must treat it as an interval rather than a single
 * date: the calendar, conflict detection, and the programme flow.
 */
class MultiDayEventTest extends TestCase
{
    use UsesEunifySchema;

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

    private function event(User $owner, string $start, string $end, array $over = []): Event
    {
        return Event::create(array_merge([
            'organizer_id'    => $owner->user_id,
            'category_id'     => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title'           => 'Orientation', 'description' => 'd',
            'event_mode'      => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime'  => $start, 'end_datetime' => $end,
            'visibility_type' => 'Public', 'event_status' => 'Published',
            'published_at'    => now(), 'enable_registration' => false,
        ], $over));
    }

    // ---- Duration -------------------------------------------------------

    public function test_a_single_day_event_is_still_accepted(): void
    {
        $owner = $this->user('own1.md@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner, '2026-09-15 09:00:00', '2026-09-15 17:00:00');

        $this->assertSame('2026-09-15', $e->start_datetime->toDateString());
        $this->assertSame('2026-09-15', $e->end_datetime->toDateString());
    }

    public function test_a_multi_day_event_is_one_record_spanning_several_days(): void
    {
        $owner = $this->user('own2.md@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner, '2026-09-15 09:00:00', '2026-09-17 17:00:00');

        // ONE record, not three.
        $this->assertSame(1, Event::where('title', 'Orientation')->count());

        // Compare CALENDAR DAYS, not elapsed time. Carbon 3 (Laravel 12)
        // returns a float from diffInDays, so 09:00 on the 15th to 17:00 on the
        // 17th is 2.33 and "+ 1" gives 3.33 - never equal to 3. Truncating both
        // ends to midnight measures the span the feature is actually about.
        $span = (int) $e->start_datetime->copy()->startOfDay()
                        ->diffInDays($e->end_datetime->copy()->startOfDay()) + 1;

        $this->assertSame(3, $span);
    }

    public function test_an_event_ending_before_it_starts_is_rejected(): void
    {
        $owner    = $this->user('own3.md@mseuf.edu.ph', ['Organizer']);
        $category = EventCategory::firstOrCreate(['category_name' => 'Seminar']);

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/events', [
            'title' => 'Backwards', 'description' => 'd',
            'category_id' => $category->category_id, 'event_mode' => 'On-Ground',
            'venue_text' => 'Hall',
            'start_datetime' => '2026-09-17 09:00:00',
            'end_datetime'   => '2026-09-15 17:00:00',
            'visibility_type' => 'Public',
        ])->assertStatus(422);
    }

    // ---- Calendar -------------------------------------------------------

    /**
     * THE REGRESSION. The calendar used to match on start_datetime alone, so an
     * event that began before the window but ran into it was invisible.
     */
    public function test_calendar_returns_an_event_that_started_before_the_window(): void
    {
        $owner = $this->user('own4.md@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner, '2026-09-28 09:00:00', '2026-10-03 17:00:00');

        $ids = array_column($this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/events/calendar?from=2026-10-01&to=2026-10-31')
            ->assertOk()->json('data'), 'event_id');

        $this->assertContains($e->event_id, $ids,
            'An event running into the window must appear on that month calendar.');
    }

    public function test_calendar_exposes_the_day_span(): void
    {
        $owner = $this->user('own5.md@mseuf.edu.ph', ['Organizer']);
        $this->event($owner, '2026-09-15 09:00:00', '2026-09-17 17:00:00');

        $row = collect($this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/events/calendar?from=2026-09-01&to=2026-09-30')
            ->assertOk()->json('data'))->firstWhere('title', 'Orientation');

        $this->assertSame('2026-09-15', $row['start_date']);
        $this->assertSame('2026-09-17', $row['end_date']);
        $this->assertTrue($row['is_multi_day']);
    }

    public function test_calendar_marks_a_single_day_event_as_not_multi_day(): void
    {
        $owner = $this->user('own6.md@mseuf.edu.ph', ['Organizer']);
        $this->event($owner, '2026-09-15 09:00:00', '2026-09-15 17:00:00');

        $row = collect($this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/events/calendar?from=2026-09-01&to=2026-09-30')
            ->assertOk()->json('data'))->firstWhere('title', 'Orientation');

        $this->assertFalse($row['is_multi_day']);
    }

    public function test_calendar_excludes_an_event_entirely_outside_the_window(): void
    {
        $owner = $this->user('own7.md@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner, '2026-11-01 09:00:00', '2026-11-02 17:00:00');

        $ids = array_column($this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/events/calendar?from=2026-09-01&to=2026-09-30')
            ->assertOk()->json('data'), 'event_id');

        $this->assertNotContains($e->event_id, $ids);
    }

    // ---- Conflict detection ---------------------------------------------

    /**
     * A short event sitting INSIDE a multi-day event's span must conflict.
     * Reducing the multi-day event to its start date would miss this entirely.
     */
    public function test_a_short_event_inside_a_multi_day_span_conflicts(): void
    {
        $owner = $this->user('own8.md@mseuf.edu.ph', ['Organizer']);
        $venue = Venue::firstOrCreate(['venue_name' => 'Gymnasium'], ['is_active' => 1]);

        $this->event($owner, '2026-09-15 09:00:00', '2026-09-17 17:00:00',
            ['venue_id' => $venue->venue_id, 'venue_text' => null]);

        $result = app(ConflictDetectionService::class)->check(
            $venue->venue_id,
            Carbon::parse('2026-09-16 14:00:00'),
            Carbon::parse('2026-09-16 16:00:00')
        );

        $this->assertTrue($result['checked']);
        $this->assertTrue($result['has_conflict'],
            'A meeting on day 2 of a three-day event must be reported as a conflict.');
    }

    public function test_two_overlapping_multi_day_events_conflict(): void
    {
        $owner = $this->user('own9.md@mseuf.edu.ph', ['Organizer']);
        $venue = Venue::firstOrCreate(['venue_name' => 'Gymnasium'], ['is_active' => 1]);

        $this->event($owner, '2026-09-15 09:00:00', '2026-09-17 17:00:00',
            ['venue_id' => $venue->venue_id, 'venue_text' => null]);

        $result = app(ConflictDetectionService::class)->check(
            $venue->venue_id,
            Carbon::parse('2026-09-16 09:00:00'),
            Carbon::parse('2026-09-19 17:00:00')
        );

        $this->assertTrue($result['has_conflict']);
    }

    public function test_a_multi_day_event_does_not_conflict_with_a_later_one(): void
    {
        $owner = $this->user('own10.md@mseuf.edu.ph', ['Organizer']);
        $venue = Venue::firstOrCreate(['venue_name' => 'Gymnasium'], ['is_active' => 1]);

        $this->event($owner, '2026-09-15 09:00:00', '2026-09-17 17:00:00',
            ['venue_id' => $venue->venue_id, 'venue_text' => null]);

        $result = app(ConflictDetectionService::class)->check(
            $venue->venue_id,
            Carbon::parse('2026-09-18 09:00:00'),
            Carbon::parse('2026-09-19 17:00:00')
        );

        $this->assertFalse($result['has_conflict']);
    }

    // ---- Day-specific programme flow ------------------------------------

    public function test_programme_items_can_be_assigned_to_a_day(): void
    {
        $owner = $this->user('own11.md@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner, '2026-09-15 09:00:00', '2026-09-17 17:00:00');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                'event_day' => '2026-09-16', 'start_time' => '09:00',
                'activity_name' => 'Session B',
            ])->assertCreated();

        $this->assertSame('2026-09-16',
            EventProgramItem::where('event_id', $e->event_id)->first()->event_day->toDateString());
    }

    public function test_a_day_outside_the_event_is_refused(): void
    {
        $owner = $this->user('own12.md@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner, '2026-09-15 09:00:00', '2026-09-17 17:00:00');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                'event_day' => '2026-09-20', 'start_time' => '09:00',
                'activity_name' => 'Ghost Session',
            ])->assertStatus(422);

        $this->assertSame(0, EventProgramItem::where('event_id', $e->event_id)->count());
    }

    /** Existing single-day flows have no day and must keep working untouched. */
    public function test_programme_items_without_a_day_are_still_accepted(): void
    {
        $owner = $this->user('own13.md@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner, '2026-09-15 09:00:00', '2026-09-15 17:00:00');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/program-items", [
                'start_time' => '09:00', 'activity_name' => 'Opening',
            ])->assertCreated();

        $this->assertNull(EventProgramItem::where('event_id', $e->event_id)->first()->event_day);
    }

    public function test_programme_items_are_returned_grouped_by_day_in_order(): void
    {
        $owner = $this->user('own14.md@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner, '2026-09-15 09:00:00', '2026-09-17 17:00:00');

        foreach ([['2026-09-17', 'Closing'], ['2026-09-15', 'Opening'], [null, 'Legacy item']] as [$day, $name]) {
            $this->actingAs($owner, 'sanctum')
                ->postJson("/api/v1/events/{$e->event_id}/program-items", array_filter([
                    'event_day' => $day, 'start_time' => '09:00', 'activity_name' => $name,
                ]))->assertCreated();
        }

        $names = array_column($this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/program-items")
            ->assertOk()->json('data'), 'activity_name');

        // Undated items first, then dated items in chronological order.
        $this->assertSame(['Legacy item', 'Opening', 'Closing'], $names);
    }
}
