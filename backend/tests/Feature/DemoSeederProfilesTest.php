<?php
namespace Tests\Feature;

use App\Models\{AttendanceRecord, AttendanceSession, Event, EventRegistration, Survey, SurveySubmission, User};
use App\Services\CertificateService;
use App\Services\Reporting\EventAnalyticsService;
use App\Support\DemoData\DemoDataCleaner;
use Database\Seeders\{DefenseSeeder, EvaluationSeeder};
use Database\Seeders\Demo\{DemoDataset, DemoRoster};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesEunifySchema;
use Tests\TestCase;

/**
 * THE TWO DEMO PROFILES, SEEDED FOR REAL AGAINST THE TEST SCHEMA.
 *
 * Every assertion reads the data back through the application's own code
 * (EventAnalyticsService, SurveyService eligibility, CertificateService,
 * the conflict check, the session API), not through the seeder's own idea of
 * what it wrote.
 */
class DemoSeederProfilesTest extends TestCase
{
    use UsesEunifySchema;

    /** Generated per test run: no fixed password is ever written into the repository. */
    private static ?string $pw = null;
    private static function password(): string { return self::$pw ??= 'Ev'.bin2hex(random_bytes(5)).'7x'; }
    private const TZ = 'Asia/Manila';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function clock(string $at): void
    {
        Carbon::setTestNow(Carbon::parse($at, self::TZ));
    }

    private function seedProfile(string $class): void
    {
        /** @var DemoDataset $seeder */
        $seeder = (new $class())->withPassword(self::password());
        $seeder->run();
    }

    /** @return \Illuminate\Support\Collection<int, Event> */
    private function demoEvents()
    {
        return (new DemoDataCleaner())->demoEvents();
    }

    private function snap(Event $e): array
    {
        return app(EventAnalyticsService::class)->snapshot($e->fresh());
    }

    private function fingerprint(): array
    {
        $ids = $this->demoEvents()->pluck('event_id');
        $sessions = AttendanceSession::whereIn('event_id', $ids)->pluck('session_id');
        return [
            'events'        => $ids->count(),
            'titles'        => $this->demoEvents()->pluck('title')->sort()->values()->all(),
            'accounts'      => (new DemoDataCleaner())->demoAccounts()->count(),
            'registrations' => EventRegistration::whereIn('event_id', $ids)->count(),
            'sessions'      => $sessions->count(),
            'records'       => AttendanceRecord::whereIn('session_id', $sessions)->count(),
            'submissions'   => SurveySubmission::whereIn('survey_id', Survey::whereIn('event_id', $ids)->pluck('survey_id'))->count(),
        ];
    }

    /** A real (non-demo) organizer, event and registration that cleanup must never touch. */
    private function realData(): array
    {
        $org = User::where('email', 'm.santos@mseuf.edu.ph')->firstOrFail();
        $ana = User::where('email', 'a.reyes@mseuf.edu.ph')->firstOrFail();
        $event = Event::create([
            'organizer_id' => $org->user_id, 'category_id' => DB::table('event_categories')->value('category_id'),
            'venue_id' => null, 'venue_text' => 'Faculty Lounge', 'title' => 'Real Department Meeting',
            'description' => 'A real event.', 'event_mode' => 'On-Ground',
            'start_datetime' => '2026-12-01 09:00', 'end_datetime' => '2026-12-01 10:00',
            'event_status' => 'Published', 'enable_registration' => true, 'published_at' => now(),
        ]);
        $reg = EventRegistration::create(['event_id' => $event->event_id, 'user_id' => $ana->user_id,
            'registration_status' => 'Registered', 'registered_at' => now()]);
        return [$event, $reg, $ana];
    }

    // ===================================================== evaluation profile

    public function test_evaluation_profile_reports_exactly_the_documented_reference_figures(): void
    {
        $this->clock('2026-10-14 10:00');
        $this->seedProfile(EvaluationSeeder::class);

        $ref = Event::where('title', EvaluationSeeder::REFERENCE_EVENT)->firstOrFail();
        $a = $this->snap($ref);

        $this->assertSame('Completed', $ref->event_status);
        $this->assertSame(10, $a['registration']['registered']);
        $this->assertSame(8, $a['attendance']['attended']);
        $this->assertEquals(80.0, $a['attendance']['attendance_rate']);
        $this->assertSame(['Present' => 7, 'Late' => 1], array_filter($a['attendance']['records_by_status']));
        $this->assertSame(6, $a['survey']['response_count']);
        $this->assertEquals(4.33, $a['survey']['overall_rating']['average']);
        $this->assertFalse($a['event']['schedule']['outside_event_dates']);

        $averages = collect($a['survey']['questions'])->where('type', 'Rating')->pluck('average', 'question')->all();
        $this->assertEquals([
            'The objectives of the activity were clearly presented.'          => 4.33,
            'The speaker or facilitator demonstrated mastery of the subject.' => 4.5,
            'The venue was suitable for the activity.'                         => 4.17,
            'Overall, the event was well organized.'                           => 4.33,
        ], $averages);

        $certs = app(CertificateService::class);
        $eligible = EventRegistration::where('event_id', $ref->event_id)->get()
            ->filter(fn ($r) => $certs->isEligible($ref, $r->user_id))->count();
        $this->assertSame(6, $eligible);
    }

    public function test_evaluation_statuses_are_true_at_the_moment_of_seeding(): void
    {
        foreach (['2026-10-14 10:00', '2026-10-14 23:40', '2027-03-02 06:15'] as $at) {
            $this->clock($at);
            $this->seedProfile(EvaluationSeeder::class);
            $now = now();

            $events = $this->demoEvents()->keyBy('title');
            $this->assertCount(15, $events, "at {$at}");
            $this->assertSame(['Campus Safety Orientation', 'Faculty Development Week'],
                $events->where('event_status', 'Ongoing')->keys()->sort()->values()->all(), "at {$at}");

            foreach ($events as $e) {
                match ($e->event_status) {
                    'Ongoing'   => $this->assertTrue($e->start_datetime->lte($now) && $e->end_datetime->gt($now), "{$e->title} at {$at}"),
                    'Published' => $this->assertTrue($e->start_datetime->gt($now), "{$e->title} at {$at}"),
                    'Completed' => $this->assertTrue($e->end_datetime->lte($now), "{$e->title} at {$at}"),
                    default     => null,
                };
            }

            // The single live session is open, and a participant already checked in cannot check in twice.
            $live = AttendanceSession::where('event_id', $events['Campus Safety Orientation']->event_id)->sole();
            $this->assertSame('Open', $live->session_status);
            $p1 = User::where('email', DemoRoster::email('demo.participant01'))->firstOrFail();
            $this->assertSame(1, AttendanceRecord::where('session_id', $live->session_id)->where('user_id', $p1->user_id)->count());
            $this->assertTrue(AttendanceRecord::where('session_id', $live->session_id)->get()
                ->every(fn ($r) => $r->check_in_time->lte($now)));
        }
    }

    public function test_upcoming_events_carry_no_attendance_and_registration_is_open(): void
    {
        $this->clock('2026-10-14 10:00');
        $this->seedProfile(EvaluationSeeder::class);

        foreach ($this->demoEvents()->where('event_status', 'Published') as $e) {
            $this->assertSame(0, AttendanceRecord::whereIn('session_id', $e->attendanceSessions()->pluck('session_id'))->count(), $e->title);
            $this->assertTrue($e->attendanceSessions()->get()->every(fn ($s) => $s->session_status === 'Scheduled'), $e->title);
            if ($e->enable_registration) {
                $this->assertNull(\App\Services\EventService::registrationWindowBlockReason($e), $e->title);
            }
        }
        $full = Event::where('title', 'Hands-on Spreadsheet Clinic')->firstOrFail();
        $this->assertSame(0, $full->capacityRemaining());
    }

    public function test_the_generated_zoom_report_imports_inside_the_webinar(): void
    {
        $this->clock('2026-10-14 10:00');
        $this->seedProfile(EvaluationSeeder::class);
        $webinar = Event::where('title', 'Online Teaching Tools Webinar')->firstOrFail();
        $csv = \Illuminate\Support\Facades\Storage::disk('local')->get(EvaluationSeeder::ZOOM_SAMPLE);

        $result = app(\App\Services\OnlineAttendanceService::class)
            ->apply($webinar, $csv, 'zoom', $webinar->organizer_id, 'evaluation_zoom_attendance.csv');

        $this->assertSame(6, $result['matched_attendees']);
        $this->assertSame(1, $result['unmatched_attendees']);
        $this->assertSame(6, $result['attendance_created']);
        $session = AttendanceSession::where('event_id', $webinar->event_id)->sole();
        foreach (AttendanceRecord::where('session_id', $session->session_id)->get() as $r) {
            $this->assertTrue($r->check_in_time->between($webinar->start_datetime, $webinar->end_datetime));
        }
        $a = $this->snap($webinar);
        $this->assertSame(6, $a['attendance']['attended']);
        $this->assertFalse($a['event']['schedule']['outside_event_dates']);
    }

    // ======================================================== defense profile

    public function test_defense_profile_spreads_events_from_august_to_the_following_year(): void
    {
        $this->clock('2026-11-20 10:30');
        $this->seedProfile(DefenseSeeder::class);

        $months = $this->demoEvents()->groupBy(fn ($e) => $e->start_datetime->format('Y-m'))->map->count();
        $this->assertSame(['2026-08' => 6, '2026-09' => 8, '2026-10' => 18, '2026-11' => 18, '2027-01' => 3, '2027-02' => 3],
            $months->sortKeys()->all());

        $now = now();
        foreach ($this->demoEvents() as $e) {
            if ($e->event_status === 'Completed') $this->assertTrue($e->end_datetime->lte($now), $e->title);
            if ($e->event_status === 'Published') {
                $this->assertTrue($e->start_datetime->gt($now), $e->title);
                $this->assertSame(0, AttendanceRecord::whereIn('session_id', $e->attendanceSessions()->pluck('session_id'))->count());
            }
        }
        // The Institutional Planning Conference runs 08:00-17:00 on 20 Nov: Ongoing at 10:30.
        $this->assertSame('Ongoing', Event::where('title', 'Institutional Planning Conference')->value('event_status'));
        $this->assertGreaterThanOrEqual(30, $this->demoEvents()->where('event_status', 'Completed')->count());
    }

    // ================================================ the date-consistency rule

    public function test_no_seeded_session_falls_outside_its_event_in_either_profile(): void
    {
        foreach ([[EvaluationSeeder::class, '2026-10-14 10:00'], [DefenseSeeder::class, '2026-10-14 10:00'],
                  [DefenseSeeder::class, '2026-12-15 16:00']] as [$class, $at]) {
            $this->clock($at);
            $this->seedProfile($class);

            foreach ($this->demoEvents() as $e) {
                $sessions = $e->attendanceSessions()->get();
                $days = DemoDataset::calendarDays($e->start_datetime, $e->end_datetime);
                $this->assertLessThanOrEqual($days, $sessions->count(), $e->title);
                foreach ($sessions as $s) {
                    $this->assertTrue($s->session_start->gte($e->start_datetime) && $s->session_end->lte($e->end_datetime),
                        "{$class}: {$e->title} / {$s->session_name}");
                }
                if ($sessions->isNotEmpty()) {
                    $this->assertFalse($this->snap($e)['event']['schedule']['outside_event_dates'], "{$class}: {$e->title}");
                }
            }
        }

        $cyber = Event::where('title', 'Cybersecurity Awareness Week')->firstOrFail();
        $this->assertSame(['Day 1', 'Day 2', 'Day 3'],
            $cyber->attendanceSessions()->orderBy('session_start')->pluck('session_name')->all());
        $this->assertSame(['2026-10-05', '2026-10-06', '2026-10-07'],
            $cyber->attendanceSessions()->orderBy('session_start')->get()
                ->map(fn ($s) => $s->session_start->toDateString())->all());
    }

    public function test_every_survey_response_comes_from_an_eligible_participant(): void
    {
        $this->clock('2026-11-25 09:00');
        $this->seedProfile(DefenseSeeder::class);

        $surveys = app(\App\Services\SurveyService::class);
        $checked = 0;
        foreach (Survey::whereIn('event_id', $this->demoEvents()->pluck('event_id'))->get() as $sv) {
            foreach (SurveySubmission::where('survey_id', $sv->survey_id)->get() as $sub) {
                $this->assertTrue($surveys->isEligible($sv, $sub->user_id), "submission #{$sub->submission_id}");
                $checked++;
            }
        }
        $this->assertGreaterThan(100, $checked);
    }

    // ================================================== replacement and safety

    public function test_rerunning_a_profile_creates_no_duplicates(): void
    {
        $this->clock('2026-10-14 10:00');
        $this->seedProfile(DefenseSeeder::class);
        $first = $this->fingerprint();
        $this->seedProfile(DefenseSeeder::class);

        $this->assertSame($first, $this->fingerprint());
        $this->assertSame(56, $first['events']);
        $this->assertSame(44, $first['accounts']);
    }

    public function test_switching_profiles_replaces_demo_data_and_preserves_real_data(): void
    {
        $this->clock('2026-10-14 10:00');
        [$real, $realReg, $ana] = $this->realData();
        $usersBefore = User::whereNotIn('user_id', (new DemoDataCleaner())->demoAccounts()->pluck('user_id'))->count();

        $this->seedProfile(DefenseSeeder::class);
        // A defense-only demo account that a real event now references.
        $p30 = User::where('email', DemoRoster::email('demo.participant30'))->firstOrFail();
        EventRegistration::create(['event_id' => $real->event_id, 'user_id' => $p30->user_id,
            'registration_status' => 'Registered', 'registered_at' => now()]);

        $this->seedProfile(EvaluationSeeder::class);

        $titles = $this->demoEvents()->pluck('title');
        $this->assertCount(15, $titles);
        $this->assertFalse($titles->contains('Cybersecurity Awareness Week'), 'no defense event is left behind');

        $accounts = (new DemoDataCleaner())->demoAccounts()->pluck('email');
        $this->assertSame(16, $accounts->count(), '15 evaluation accounts + 1 kept');
        $this->assertTrue($accounts->contains($p30->email), 'kept because real data references it');
        $this->assertFalse($accounts->contains(DemoRoster::email('demo.participant31')));

        // Real data is exactly as it was.
        $this->assertNotNull(Event::find($real->event_id));
        $this->assertNotNull(EventRegistration::find($realReg->registration_id));
        $this->assertSame(2, EventRegistration::where('event_id', $real->event_id)->count());
        $this->assertNotNull(User::find($ana->user_id));
        $this->assertSame($usersBefore,
            User::whereNotIn('user_id', (new DemoDataCleaner())->demoAccounts()->pluck('user_id'))->count());
    }

    public function test_legacy_demo_data_with_a_stray_day_four_is_replaced(): void
    {
        $this->clock('2026-10-14 10:00');
        // What the ORIGINAL DemoScenarioSeeder left behind: its own organizer
        // account (DEMO-0002 numbering) and a 5-7 October event with a fourth
        // session on 8 October.
        $org = User::create(['first_name' => 'Ramon', 'last_name' => 'Bautista', 'email' => 'demo.organizer1@mseuf.edu.ph',
            'employee_number' => 'DEMO-0002', 'account_type' => 'Faculty', 'account_status' => 'Active']);
        $ana = User::where('email', 'a.reyes@mseuf.edu.ph')->firstOrFail();
        [$real, $realReg] = $this->realData();
        $old = Event::create([
            'organizer_id' => $org->user_id, 'category_id' => DB::table('event_categories')->value('category_id'),
            'venue_id' => DB::table('venues')->value('venue_id'), 'title' => 'Cybersecurity Awareness Week',
            'description' => "Old demo.\n\n".DemoDataCleaner::MARKER, 'event_mode' => 'On-Ground',
            'start_datetime' => '2026-10-05 08:30', 'end_datetime' => '2026-10-07 16:00', 'event_status' => 'Completed',
        ]);
        foreach (['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08'] as $i => $d) {
            $s = AttendanceSession::create(['event_id' => $old->event_id, 'session_name' => 'Day '.($i + 1),
                'session_start' => "{$d} 08:30", 'session_end' => "{$d} 16:00", 'session_status' => 'Closed']);
            AttendanceRecord::withoutEvents(fn () => AttendanceRecord::create(['session_id' => $s->session_id,
                'user_id' => $ana->user_id, 'attendance_method' => 'Manual', 'attendance_status' => 'Present',
                'check_in_time' => "{$d} 08:35"]));
        }
        $this->assertTrue($this->snap($old)['event']['schedule']['outside_event_dates'], 'the reported warning');

        $this->seedProfile(DefenseSeeder::class);

        $this->assertNull(Event::withTrashed()->find($old->event_id));
        $new = Event::where('title', 'Cybersecurity Awareness Week')->sole();
        $this->assertSame(3, $new->attendanceSessions()->count());
        $this->assertFalse($this->snap($new)['event']['schedule']['outside_event_dates']);
        $this->assertSame(0, AttendanceSession::whereDate('session_start', '2026-10-08')
            ->where('event_id', $new->event_id)->count());
        // The old event's records were demo data; the real event and its registration are untouched.
        $this->assertNotNull(Event::find($real->event_id));
        $this->assertNotNull(EventRegistration::find($realReg->registration_id));
        $this->assertNotNull(User::find($ana->user_id));
        $this->assertSame('DEMO-O001', $org->fresh()->employee_number, 'the legacy demo organizer was clean, so it was updated in place');
    }

    public function test_a_failed_verification_rolls_back_and_keeps_the_previous_dataset(): void
    {
        $this->clock('2026-10-14 10:00');
        $this->seedProfile(EvaluationSeeder::class);
        $before = $this->fingerprint();

        // A profile whose output breaks the rule: an extra session the day after a multi-day event.
        $broken = new class extends DefenseSeeder {
            protected function seedEvent(array $s): void
            {
                parent::seedEvent($s);
                if ($s['title'] === 'Cybersecurity Awareness Week') {
                    AttendanceSession::create(['event_id' => $this->made[$s['title']]->event_id, 'session_name' => 'Day 4',
                        'session_start' => '2026-10-08 08:30', 'session_end' => '2026-10-08 16:00', 'session_status' => 'Closed']);
                }
            }
        };

        try {
            $broken->withPassword(self::password())->run();
            $this->fail('A stray session must fail verification.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rolled back', $e->getMessage());
        }

        $this->assertSame($before, $this->fingerprint(), 'the evaluation dataset is untouched');
        $this->assertSame(0, AttendanceSession::whereDate('session_start', '2026-10-08')->count());
    }

    public function test_a_missing_or_weak_password_writes_nothing(): void
    {
        $this->clock('2026-10-14 10:00');
        $before = $this->fingerprint();
        foreach (['', 'password', 'Password123', 'short1A', 'alllowercase1'] as $bad) {
            try {
                (new EvaluationSeeder())->withPassword($bad)->run();
                $this->fail("'{$bad}' was accepted");
            } catch (\RuntimeException) {}
        }
        $this->assertSame($before, $this->fingerprint());
    }

    public function test_a_real_account_using_a_demo_address_is_left_alone_and_a_substitute_is_used(): void
    {
        $this->clock('2026-10-14 10:00');
        $real = User::create(['first_name' => 'Real', 'last_name' => 'Person', 'email' => DemoRoster::email('demo.organizer1'),
            'employee_number' => 'EMP-REAL-1', 'account_type' => 'Faculty', 'account_status' => 'Active']);
        $before = DemoDataset::accountFingerprint($real->user_id);

        $this->seedProfile(EvaluationSeeder::class);

        $this->assertSame($before, DemoDataset::accountFingerprint($real->user_id), 'the real account is untouched');
        $sub = User::where('email', DemoRoster::email('demo.e1.organizer1'))->firstOrFail();
        $this->assertSame(['Organizer'], $sub->roles()->pluck('role_name')->all());
        $this->assertSame(0, Event::where('organizer_id', $real->user_id)->count(), 'no demo event was given to the real account');
        $this->assertGreaterThan(0, Event::where('organizer_id', $sub->user_id)->count());
    }

    public function test_demo_clean_removes_only_demo_records(): void
    {
        $this->clock('2026-10-14 10:00');
        [$real, $realReg] = $this->realData();
        $this->seedProfile(EvaluationSeeder::class);

        $this->artisan('eunify:demo-clean')->assertSuccessful();
        $this->assertSame(15, $this->demoEvents()->count(), 'listing deletes nothing');

        $this->artisan('eunify:demo-clean', ['--force' => true])->assertSuccessful();
        $this->assertSame(0, $this->demoEvents()->count());
        $this->assertSame(0, (new DemoDataCleaner())->demoAccounts()->count());
        $this->assertNotNull(Event::find($real->event_id));
        $this->assertNotNull(EventRegistration::find($realReg->registration_id));
    }

    // ================================= the real validation and warning still work

    public function test_the_application_still_refuses_and_flags_out_of_range_sessions(): void
    {
        $this->clock('2026-10-14 10:00');
        $this->seedProfile(EvaluationSeeder::class);
        $event = Event::where('title', 'Instructional Design Bootcamp')->firstOrFail();
        $organizer = User::find($event->organizer_id);

        // 1. The API refuses a session on the day after a multi-day event.
        $after = $event->end_datetime->copy()->addDay();
        $this->actingAs($organizer, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/sessions", [
                'session_name' => 'Day 4',
                'session_start' => $after->copy()->setTime(9, 0)->format('Y-m-d H:i:s'),
                'session_end'   => $after->copy()->setTime(16, 0)->format('Y-m-d H:i:s'),
            ])
            ->assertStatus(422)->assertJsonPath('error.code', 'SESSION_OUTSIDE_EVENT');

        // 2. A stray session that reaches the database anyway is still reported.
        AttendanceSession::create(['event_id' => $event->event_id, 'session_name' => 'Stray',
            'session_start' => $after->copy()->setTime(9, 0), 'session_end' => $after->copy()->setTime(16, 0)]);
        $this->assertTrue($this->snap($event)['event']['schedule']['outside_event_dates']);
    }
}
