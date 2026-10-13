<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceSession, AttendanceRecord, Survey, SurveyQuestion};
use App\Services\SurveyService;
use App\Services\Reporting\{EventAnalyticsService, GeminiNarrativeService, NarrativeValidator};
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{DB, Hash, Http};

/**
 * A THREE-DAY EVENT (5-7 Oct 2026) WITH A STRAY "DAY 4" SESSION ON 8 OCT.
 *
 *  - the demo seeder no longer creates that fourth session (Carbon 3's
 *    fractional diffInDays was the cause)
 *  - a stray session already in the data stays a visible DATA ISSUE: it is
 *    never numbered "Day 4", never makes the event four days long, and the
 *    dry-run names it with everything that depends on it - changing nothing
 *  - per-day figures come from each day's own records; the event's distinct
 *    attendees are never their sum
 *  - Gemini receives event, day, session and survey facts separately, with ids
 */
class MultiDayScheduleIntegrityTest extends TestCase
{
    use UsesEunifySchema;

    private const TZ = 'Asia/Manila';

    private function user(string $prefix, array $roles = ['Participant'], string $type = 'Student'): User
    {
        $email = $prefix . '.' . uniqid() . '@mseuf.edu.ph';
        $u = User::create(['first_name' => ucfirst($prefix), 'last_name' => 'Mds', 'email' => $email,
            'employee_number' => 'M' . substr(md5($email), 0, 8), 'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active']);
        foreach ($roles as $r) $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    private function at(string $t): Carbon { return Carbon::parse($t, self::TZ); }

    private function event(User $owner): Event
    {
        return Event::create(['organizer_id' => $owner->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Workshop'])->category_id,
            'title' => 'Cybersecurity Awareness Week', 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => $this->at('2026-10-05 08:30'), 'end_datetime' => $this->at('2026-10-07 16:00'),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => $this->at('2026-09-20 08:00'),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => true]);
    }

    private function makeSession(Event $e, string $name, string $date): AttendanceSession
    {
        return AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => $name,
            'session_start' => $this->at("{$date} 08:30"), 'session_end' => $this->at("{$date} 16:00"),
            'require_geofence' => false, 'qr_rotation_seconds' => 30, 'session_status' => 'Closed']);
    }

    /** 10 registered; the same people attend several days; 7 records on the stray 8 Oct session. */
    private function scenario(): array
    {
        $o = $this->user('own', ['Organizer'], 'Faculty');
        $e = $this->event($o);
        $p = [];
        for ($i = 1; $i <= 10; $i++) {
            $p[$i] = $this->user("p{$i}");
            EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $p[$i]->user_id, 'registration_status' => 'Registered']);
        }
        $mark = fn ($s, $u, $st) => AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $u->user_id,
            'attendance_status' => $st, 'attendance_method' => 'Manual', 'check_in_time' => $s->session_start]);
        $s = [1 => $this->makeSession($e, 'Day 1', '2026-10-05'), 2 => $this->makeSession($e, 'Day 2', '2026-10-06'),
              3 => $this->makeSession($e, 'Day 3', '2026-10-07')];
        foreach (range(1, 8) as $i) $mark($s[1], $p[$i], $i === 8 ? 'Late' : 'Present');           // 7 P + 1 L
        foreach (range(1, 9) as $i) $mark($s[2], $p[$i], $i >= 8 ? 'Late' : 'Present');            // 7 P + 2 L
        foreach (range(2, 7) as $i) $mark($s[3], $p[$i], 'Present');                                 // 6 P
        $mark($s[3], $p[10], 'Absent');
        // The stray session, as the old seeder stored it.
        $stray = $this->makeSession($e, 'Day 4', '2026-10-08');
        foreach (range(1, 7) as $i) $mark($stray, $p[$i], 'Present');
        return compact('o', 'e', 'p', 's', 'stray');
    }

    private function snap(Event $e): array
    {
        return app(EventAnalyticsService::class)->snapshot($e->fresh());
    }

    // ------------------------------------------------------------- the seeder

    public function test_the_seeder_counts_whole_calendar_days(): void
    {
        $this->assertSame(3, DemoScenarioSeeder::calendarDays($this->at('2026-10-05 08:30'), $this->at('2026-10-07 16:00')));
        $this->assertSame(1, DemoScenarioSeeder::calendarDays($this->at('2026-10-06 13:00'), $this->at('2026-10-06 15:00')));
        $this->assertSame(5, DemoScenarioSeeder::calendarDays($this->at('2026-10-12 08:00'), $this->at('2026-10-16 17:00')));
    }

    public function test_seeded_history_creates_no_session_outside_the_event(): void
    {
        $e = $this->event($this->user('own2', ['Organizer'], 'Faculty'));
        // The windows the demo seeders write sessions from (DemoDataset::sessionWindows).
        foreach (DemoScenarioSeeder::sessionWindows($e->start_datetime, $e->end_datetime) as $w) {
            AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => $w['name'],
                'session_start' => $w['start'], 'session_end' => $w['end'], 'session_status' => 'Closed']);
        }

        $sessions = AttendanceSession::where('event_id', $e->event_id)->orderBy('session_start')->get();
        $this->assertSame(['Day 1', 'Day 2', 'Day 3'], $sessions->pluck('session_name')->all(), 'no Day 4');
        $this->assertSame(['2026-10-05', '2026-10-06', '2026-10-07'],
            $sessions->map(fn ($s) => $s->session_start->setTimezone(self::TZ)->toDateString())->all());
        foreach ($sessions as $s) {
            $this->assertTrue($s->session_start->gte($e->start_datetime) && $s->session_end->lte($e->end_datetime));
        }
        $this->assertFalse($this->snap($e)['event']['schedule']['outside_event_dates']);
    }

    // ------------------------------------------- a stray session is a data issue

    public function test_a_stray_session_is_flagged_and_never_becomes_a_scheduled_day(): void
    {
        ['e' => $e] = $this->scenario();
        $a = $this->snap($e);

        $this->assertTrue($a['event']['schedule']['outside_event_dates']);
        $daily = $a['attendance']['daily'];
        $this->assertSame([1, 2, 3, null], array_column($daily, 'day'));
        $this->assertSame([false, false, false, true], array_column($daily, 'outside_event_dates'));
        $this->assertSame('2026-10-08', $daily[3]['date']);
        $this->assertSame(7, $daily[3]['record_count']);

        $f = GeminiNarrativeService::facts($a);
        $this->assertSame(3, $f['event_summary']['recorded_event_day_count']);
        $this->assertSame(3, $f['event_summary']['scheduled_session_day_count']);
        $this->assertTrue($f['event_summary']['sessions_outside_recorded_event_dates']);
        $this->assertSame([true, true, true, false], array_column($f['daily_attendance'], 'within_recorded_event_dates'));
        $this->assertFalse(collect($f['sessions'])->firstWhere('name', 'Day 4')['within_recorded_event_dates']);
        $this->assertStringContainsString('do not reconcile or explain the discrepancy; EUnify reports it',
            GeminiNarrativeService::SYSTEM_INSTRUCTION);

        // A narrative that turns it into a fourth scheduled day is caught.
        // (Every sentence below that does not state the stray date also gets schedule_mismatch_not_disclosed.)
        $this->assertContains('duration_mismatch', array_column(NarrativeValidator::check('The four-day workshop was well organized.', $a), 'type'));
        // "Day 4" is the stray session's own name: naming it as part of the programme is flagged ...
        $this->assertContains('outside_session_as_scheduled', array_column(NarrativeValidator::check('On Day 4, the program closed.', $a), 'type'));
        // ... and with no session of that name, "Day 4" is not a day of this event at all.
        AttendanceSession::where('session_name', 'Day 4')->update(['session_name' => 'Extra session']);
        $renamed = $this->snap($e);
        $this->assertContains('unsupported_day', array_column(NarrativeValidator::check('On Day 4, the program closed.', $renamed), 'type'));
        $this->assertNotContains('duration_mismatch', array_column(NarrativeValidator::check('The three-day workshop was well organized.', $a), 'type'));
        $this->assertSame([], array_column(NarrativeValidator::check(
            'The three-day workshop ran from Oct 5 to Oct 7, 2026; a further session recorded on Oct 8, 2026 falls outside the recorded dates.', $a), 'type'));
    }

    public function test_the_dry_run_names_the_stray_session_and_its_records_without_changing_anything(): void
    {
        ['e' => $e, 'stray' => $stray] = $this->scenario();
        $before = [DB::table('attendance_sessions')->where('event_id', $e->event_id)->get()->toArray(),
                   DB::table('attendance_records')->where('session_id', $stray->session_id)->get()->toArray()];

        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id])
            ->expectsOutputToContain('DATA ISSUE: 1 session(s) fall outside the event\'s recorded dates')
            ->expectsOutputToContain('Nothing was changed.')
            ->assertSuccessful();
        $this->artisan('eunify:session-date-fix', ['event' => $e->event_id, '--apply' => true])
            ->expectsOutputToContain('not stored as a one-day event')->assertFailed();

        $this->assertEquals($before, [DB::table('attendance_sessions')->where('event_id', $e->event_id)->get()->toArray(),
                                      DB::table('attendance_records')->where('session_id', $stray->session_id)->get()->toArray()]);
        $this->assertSame(7, AttendanceRecord::where('session_id', $stray->session_id)->count());
    }

    // --------------------------------------------------- per-day vs event-wide

    public function test_daily_figures_come_from_each_days_records_and_never_sum_into_the_event(): void
    {
        ['e' => $e, 'stray' => $stray] = $this->scenario();
        // Without the stray session, to read the scheduled days alone.
        AttendanceRecord::where('session_id', $stray->session_id)->delete();
        $stray->delete();
        $a = $this->snap($e);
        $daily = $a['attendance']['daily'];

        $this->assertSame([['Present' => 7, 'Late' => 1, 'Absent' => 0, 'Excused' => 0],
                           ['Present' => 7, 'Late' => 2, 'Absent' => 0, 'Excused' => 0],
                           ['Present' => 6, 'Late' => 0, 'Absent' => 1, 'Excused' => 0]], array_column($daily, 'records_by_status'));
        $this->assertSame([8, 9, 6], array_column($daily, 'attended'));
        $this->assertSame([8, 9, 7], array_column($daily, 'record_count'));
        // People 1-9 attended at least once; person 10 only has an Absent record.
        $this->assertSame(9, $a['attendance']['attended']);
        $this->assertSame(23, array_sum(array_column($daily, 'attended')), 'the days\' attendees add up to 23, not 9');
        $this->assertSame(24, $a['attendance']['record_count']);
        $this->assertEquals(90.0, $a['attendance']['attendance_rate']);

        // An event-wide statement that also mentions a date is still event-wide.
        $this->assertSame([], NarrativeValidator::check('The workshop, which began on Oct 5, 2026, drew 9 distinct attendees.', $a));
        $this->assertSame(['records_as_people'], array_column(NarrativeValidator::check('In total, 24 participants attended.', $a), 'type'));
        $this->assertSame(['summed_sessions'], array_column(NarrativeValidator::check('Altogether, 23 participants attended.', $a), 'type'));
    }

    public function test_survey_responses_are_not_read_as_attendee_counts(): void
    {
        ['e' => $e, 'p' => $p, 'stray' => $stray] = $this->scenario();
        AttendanceRecord::where('session_id', $stray->session_id)->delete();
        $stray->delete();
        $sv = Survey::create(['event_id' => $e->event_id, 'title' => 'Week evaluation', 'opening_datetime' => $this->at('2026-10-07 16:00'),
            'closing_datetime' => now()->addMonth(), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        $q = SurveyQuestion::create(['survey_id' => $sv->survey_id, 'question_text' => 'Overall', 'question_type' => 'Rating',
            'rating_scale' => 5, 'display_order' => 1, 'is_required' => true]);
        $svc = app(SurveyService::class);
        foreach ([1, 2, 3, 4, 5, 6] as $i) $svc->submitResponse($sv, $p[$i]->user_id, null, [['question_id' => $q->question_id, 'rating_value' => 4]]);
        $a = $this->snap($e);

        $this->assertSame([], NarrativeValidator::check('6 of the 10 registered participants responded to the evaluation survey.', $a));
        $this->assertSame(['figure_mismatch'], array_column(NarrativeValidator::check('7 of the 10 registered participants responded to the survey.', $a), 'type'));

        // Gemini gets the survey and question identities with the figures, and none of them pass as numbers.
        $f = GeminiNarrativeService::facts($a);
        $this->assertSame([['survey_id' => $sv->survey_id, 'title' => 'Week evaluation', 'submitted_responses' => 6]], $f['survey_summary']['surveys']);
        $this->assertSame($q->question_id, $f['survey_summary']['questions'][0]['question_id']);
        $this->assertSame([(string) $sv->survey_id],
            GeminiNarrativeService::ungroundedNumbers("Survey {$sv->survey_id} received 6 responses.", $f), 'an id is not a figure');
    }

    public function test_gemini_receives_separately_scoped_facts_with_identities(): void
    {
        ['o' => $o, 'e' => $e, 's' => $s] = $this->scenario();
        config(['eunify.gemini.api_key' => 'test-key-not-real', 'eunify.gemini.model' => 'gemini-test', 'broadcasting.default' => 'null']);
        \Illuminate\Support\Facades\Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [[
            'content' => ['parts' => [['text' => 'The three-day workshop drew 9 distinct attendees.']]], 'finishReason' => 'STOP']]])]);

        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        Http::assertSent(function (HttpRequest $req) use ($s) {
            $text = $req->data()['contents'][0]['parts'][0]['text'];
            $facts = json_decode(substr($text, strlen("FACTS (JSON):\n"), -strlen("\n\nWrite the narrative sections now, as a JSON object, following every rule.")), true);
            $day2 = $facts['daily_attendance'][1];
            return array_keys($facts) === ['event_summary', 'daily_attendance', 'sessions', 'survey_summary']
                && $facts['event_summary']['attendance']['distinct_attendees'] === 9
                && $day2['date'] === '2026-10-06' && $day2['day'] === 2 && $day2['distinct_attendees'] === 9
                && $facts['sessions'][0]['session_id'] === $s[1]->session_id && $facts['sessions'][0]['date'] === '2026-10-05'
                && end($facts['daily_attendance'])['within_recorded_event_dates'] === false;
        });
    }
}
