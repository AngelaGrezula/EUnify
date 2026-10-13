<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Http\Controllers\Api\EventController;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, Department};
use Illuminate\Support\Facades\Hash;

/**
 * EVENT SEARCH, FILTERS AND PAGING NARROW THE AUTHORIZED LIST; THEY NEVER WIDEN IT.
 */
class EventSearchAndPaginationTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $email, array $roles, string $type = 'Student', ?Department $dept = null): User
    {
        $u = User::create([
            'first_name' => 'S', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'S'.substr(md5($email), 0, 7),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active', 'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, array $over = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Event '.uniqid(), 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(5)->setTime(9, 0), 'end_datetime' => now()->addDays(5)->setTime(11, 0),
            'visibility_type' => 'Public', 'event_status' => 'Published', 'published_at' => now(),
        ], $over));
    }

    private function list(User $u, array $params): array
    {
        $res = $this->actingAs($u, 'sanctum')->getJson('/api/v1/events?'.http_build_query($params))->assertOk();
        return ['ids' => array_column($res->json('data'), 'event_id'), 'meta' => $res->json('meta')];
    }

    public function test_search_matches_title_and_speaker_partially_and_case_insensitively(): void
    {
        $owner = $this->user('own1.srch@mseuf.edu.ph', ['Organizer'], 'Faculty');
        $p = $this->user('p1.srch@mseuf.edu.ph', ['Participant']);
        $a = $this->event($owner, ['title' => 'Robotics Bootcamp']);
        $b = $this->event($owner, ['title' => 'Other', 'speakers' => 'Dr. Maria Clara Santos']);
        $c = $this->event($owner, ['title' => 'Unrelated']);

        $ids = $this->list($p, ['tab' => 'all', 'scope' => 'participant', 'search' => 'robot'])['ids'];
        $this->assertSame([$a->event_id], $ids);
        $ids = $this->list($p, ['tab' => 'all', 'scope' => 'participant', 'search' => 'CLARA'])['ids'];
        $this->assertSame([$b->event_id], $ids);
        $this->assertNotContains($c->event_id, $ids);
        // A typed wildcard is literal.
        $this->assertSame([], $this->list($p, ['tab' => 'all', 'scope' => 'participant', 'search' => '%'])['ids']);
    }

    public function test_search_by_date_in_the_supported_formats(): void
    {
        $owner = $this->user('own2.srch@mseuf.edu.ph', ['Organizer'], 'Faculty');
        $p = $this->user('p2.srch@mseuf.edu.ph', ['Participant']);
        $day = now()->addDays(20)->setTime(9, 0);
        $on    = $this->event($owner, ['title' => 'On the day', 'start_datetime' => $day, 'end_datetime' => $day->copy()->addHours(2)]);
        $span  = $this->event($owner, ['title' => 'Spanning', 'start_datetime' => $day->copy()->subDay(), 'end_datetime' => $day->copy()->addDay()]);
        $other = $this->event($owner, ['title' => 'Elsewhere', 'start_datetime' => $day->copy()->addDays(3), 'end_datetime' => $day->copy()->addDays(3)->addHour()]);

        foreach ([$day->format('Y-m-d'), $day->format('m/d/Y'), $day->format('F j, Y'), $day->format('M j Y')] as $q) {
            $ids = $this->list($p, ['tab' => 'all', 'scope' => 'participant', 'search' => $q])['ids'];
            sort($ids);
            $expected = [$on->event_id, $span->event_id]; sort($expected);
            $this->assertSame($expected, $ids, "search '{$q}'");
            $this->assertNotContains($other->event_id, $ids);
        }
        $this->assertNotNull(EventController::searchDateRange($day->format('F Y')), 'a month is a range');
        $this->assertNull(EventController::searchDateRange('robotics'));
    }

    public function test_search_never_reveals_events_the_viewer_cannot_list(): void
    {
        $ccms = Department::firstOrCreate(['department_code' => 'CCMS'], ['department_name' => 'College of Computing and Multimedia Studies']);
        $owner = $this->user('own3.srch@mseuf.edu.ph', ['Organizer'], 'Faculty', $ccms);
        $outsider = $this->user('out3.srch@mseuf.edu.ph', ['Participant']);
        $this->event($owner, ['title' => 'Secret Invite Summit', 'visibility_type' => 'Invitation-Only']);
        $this->event($owner, ['title' => 'Secret Draft Summit', 'event_status' => 'Draft', 'published_at' => null]);
        $targeted = $this->event($owner, ['title' => 'Secret Internal Summit', 'visibility_type' => 'Internal']);
        $targeted->departments()->sync([$ccms->department_id]);

        $this->assertSame([], $this->list($outsider, ['tab' => 'all', 'scope' => 'participant', 'search' => 'Secret'])['ids']);
        // The owner finds all three in their organizer listing.
        $this->assertCount(3, $this->list($owner, ['tab' => 'all', 'scope' => 'staff', 'search' => 'secret'])['ids']);
    }

    public function test_filters_combine_with_search_and_pages_are_reported(): void
    {
        $owner = $this->user('own4.srch@mseuf.edu.ph', ['Organizer'], 'Faculty');
        $p = $this->user('p4.srch@mseuf.edu.ph', ['Participant']);
        for ($i = 0; $i < 7; $i++) {
            $this->event($owner, ['title' => "Workshop {$i}", 'event_mode' => $i % 2 ? 'Online' : 'On-Ground',
                'meeting_link' => 'https://m.e/x', 'start_datetime' => now()->addDays(10 + $i), 'end_datetime' => now()->addDays(10 + $i)->addHour()]);
        }
        $first = $this->list($p, ['tab' => 'upcoming', 'scope' => 'participant', 'search' => 'workshop', 'per_page' => 3]);
        $this->assertSame(7, $first['meta']['total']);
        $this->assertSame(3, $first['meta']['last_page']);
        $this->assertSame(1, $first['meta']['from']);
        $this->assertSame(3, $first['meta']['to']);
        $third = $this->list($p, ['tab' => 'upcoming', 'scope' => 'participant', 'search' => 'workshop', 'per_page' => 3, 'page' => 3]);
        $this->assertCount(1, $third['ids']);

        $online = $this->list($p, ['tab' => 'upcoming', 'scope' => 'participant', 'search' => 'workshop', 'event_mode' => 'Online']);
        $this->assertSame(3, $online['meta']['total']);

        // Date range overlap.
        $ranged = $this->list($p, ['tab' => 'upcoming', 'scope' => 'participant', 'search' => 'workshop',
            'date_from' => now()->addDays(10)->toDateString(), 'date_to' => now()->addDays(11)->toDateString()]);
        $this->assertSame(2, $ranged['meta']['total']);

        $this->actingAs($p, 'sanctum')->getJson('/api/v1/events?per_page=500')->assertStatus(422);
        $this->actingAs($p, 'sanctum')->getJson('/api/v1/events?event_mode=Teleport')->assertStatus(422);
    }

    public function test_relationship_filters_only_narrow(): void
    {
        $owner = $this->user('own5.srch@mseuf.edu.ph', ['Organizer', 'Participant'], 'Faculty');
        $other = $this->user('oth5.srch@mseuf.edu.ph', ['Organizer'], 'Faculty');
        $mine   = $this->event($owner, ['title' => 'Mine']);
        $theirs = $this->event($other, ['title' => 'Theirs']);
        EventRegistration::create(['event_id' => $theirs->event_id, 'user_id' => $owner->user_id, 'registration_status' => 'Registered']);

        $this->assertSame([$mine->event_id], $this->list($owner, ['tab' => 'all', 'scope' => 'staff', 'relationship' => 'owned'])['ids']);
        $this->assertSame([$theirs->event_id], $this->list($owner, ['tab' => 'all', 'scope' => 'participant', 'relationship' => 'registered'])['ids']);
    }
}
