<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceSession, AttendanceRecord,
                EventReport, ActivityLog, Survey, SurveyQuestion};
use App\Services\{AttendanceService, SurveyService};
use App\Services\Reporting\{EventAnalyticsService, GeminiNarrativeService, NarrativeValidator, ReportPdfService};
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Hash, Http};

/**
 * THE GEMINI NARRATIVE, FROM STORED RECORDS TO THE APPROVED PDF.
 *
 *   records -> snapshot (event-wide, per day, per session) -> facts() ->
 *   Gemini request -> NarrativeValidator -> organizer review -> finalize gate
 *   -> approved version -> PDF
 *
 * The acceptance scenario throughout: 8 registered; Day 1 (Aug 19, 2026)
 * 7 Present + 1 Late = 8 records, 8 people; Day 2 (Aug 20, 2026) 5 Present +
 * 1 Late = 6 records, 6 people. Event-wide: 8 distinct attendees, 100%,
 * 12 Present, 2 Late, 14 records. The two days' figures differ on purpose, so
 * a figure placed on the wrong day is a different number from the right one.
 */
class NarrativeAccuracyTest extends TestCase
{
    use UsesEunifySchema;

    private const TZ = 'Asia/Manila';
    private const GEMINI = 'generativelanguage.googleapis.com/*';

    /** A narrative that states every figure correctly, in its own scope. */
    private const CORRECT = "The Assessment Workshop was recorded as running from Aug 19 to Aug 20, 2026, and its attendance "
        . "sessions were held on Aug 19 and Aug 20, 2026. Of the 8 registered participants, 8 attended at least one session, "
        . "an attendance rate of 100%. Across both days, EUnify recorded 14 attendance records: 12 Present and 2 Late.\n\n"
        . "On Day 1 (Aug 19, 2026), 8 participants attended, with 7 Present and 1 Late records. "
        . "On Day 2 (Aug 20, 2026), 6 participants attended, with 5 Present and 1 Late records.\n\n"
        . "No evaluation survey was opened for this event, so no survey findings are available.";

    protected function setUp(): void
    {
        parent::setUp();
        config(['eunify.gemini.api_key' => 'test-key-not-real', 'eunify.gemini.model' => 'gemini-test',
                'broadcasting.default' => 'null']);
        \Illuminate\Support\Facades\Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    // ------------------------------------------------------------------ fixtures

    private function user(string $prefix, array $roles = ['Participant'], string $type = 'Student'): User
    {
        $email = $prefix . '.' . uniqid() . '@mseuf.edu.ph';
        $u = User::create(['first_name' => ucfirst($prefix), 'last_name' => 'Nar', 'email' => $email,
            'employee_number' => 'R' . substr(md5($email), 0, 8), 'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active']);
        foreach ($roles as $r) $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    private function at(string $t): Carbon { return Carbon::parse($t, self::TZ); }

    /** The acceptance scenario. $recordedEnd decides whether the event record covers Day 2. */
    private function scenario(string $title = 'Assessment Workshop', string $recordedEnd = '2026-08-20 17:00'): array
    {
        $owner = $this->user('own', ['Organizer'], 'Faculty');
        $e = Event::create(['organizer_id' => $owner->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => $title, 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => $this->at('2026-08-19 08:00'), 'end_datetime' => $this->at($recordedEnd),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => $this->at('2026-08-01 08:00'),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => false]);
        $d1 = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Morning Plenary',
            'session_start' => $this->at('2026-08-19 09:00'), 'session_end' => $this->at('2026-08-19 12:00'),
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
        $d2 = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Closing Workshop',
            'session_start' => $this->at('2026-08-20 13:00'), 'session_end' => $this->at('2026-08-20 16:00'),
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
        $p = [];
        for ($i = 1; $i <= 8; $i++) {
            $p[$i] = $this->user("p{$i}");
            EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $p[$i]->user_id, 'registration_status' => 'Registered']);
        }
        $mark = fn ($s, $u, $st) => AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $u->user_id,
            'attendance_status' => $st, 'attendance_method' => 'QR', 'check_in_time' => $s->session_start]);
        for ($i = 1; $i <= 7; $i++) $mark($d1, $p[$i], 'Present');
        $mark($d1, $p[8], 'Late');
        for ($i = 1; $i <= 5; $i++) $mark($d2, $p[$i], 'Present');
        $mark($d2, $p[6], 'Late');
        return compact('owner', 'e', 'd1', 'd2', 'p');
    }

    private function snapshot(Event $e): array
    {
        return app(EventAnalyticsService::class)->snapshot($e->fresh());
    }

    private function types(array $issues): array
    {
        return array_values(array_unique(array_column($issues, 'type')));
    }

    private function fakeGemini(string $text): void
    {
        Http::fake([self::GEMINI => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
        ])]);
    }

    // --------------------------------------------------------- B, C: the facts

    public function test_facts_separate_event_wide_daily_and_session_figures(): void
    {
        ['e' => $e] = $this->scenario();
        $f = GeminiNarrativeService::facts($this->snapshot($e));

        $att = $f['event_summary']['attendance'];
        $this->assertSame(8, $f['event_summary']['registration']['registered']);
        $this->assertSame(8, $att['distinct_attendees']);
        $this->assertSame(8, $att['distinct_registered_attendees']);
        $this->assertEquals(100.0, $att['attendance_rate']);
        $this->assertSame(8, $att['attendance_rate_denominator']);
        $this->assertSame(14, $att['total_attendance_records']);
        $this->assertSame(['Present' => 12, 'Late' => 2, 'Absent' => 0, 'Excused' => 0], $att['records_by_status']);
        $this->assertSame(2, $att['session_count']);
        $this->assertSame(['2026-08-19', '2026-08-20'], $f['event_summary']['session_dates']);
        $this->assertSame(2, $f['event_summary']['session_day_count']);

        $this->assertSame([
            ['day' => 1, 'date' => '2026-08-19', 'within_recorded_event_dates' => true, 'date_label' => 'Aug 19, 2026', 'sessions' => ['Morning Plenary'],
             'total_attendance_records' => 8, 'records_by_status' => ['Present' => 7, 'Late' => 1, 'Absent' => 0, 'Excused' => 0],
             'distinct_attendees' => 8],
            ['day' => 2, 'date' => '2026-08-20', 'within_recorded_event_dates' => true, 'date_label' => 'Aug 20, 2026', 'sessions' => ['Closing Workshop'],
             'total_attendance_records' => 6, 'records_by_status' => ['Present' => 5, 'Late' => 1, 'Absent' => 0, 'Excused' => 0],
             'distinct_attendees' => 6],
        ], $f['daily_attendance']);
        // Day-level people are never added up into the event figure.
        $this->assertSame(14, array_sum(array_column($f['daily_attendance'], 'distinct_attendees')));
        $this->assertSame(8, $att['distinct_attendees']);

        $this->assertSame(['session_id' => AttendanceSession::where('session_name', 'Closing Workshop')->value('session_id'),
            'name' => 'Closing Workshop', 'day' => 2, 'date' => '2026-08-20', 'start_time' => '13:00',
            'end_time' => '16:00', 'within_recorded_event_dates' => true, 'total_attendance_records' => 6,
            'records_by_status' => ['Present' => 5, 'Late' => 1, 'Absent' => 0, 'Excused' => 0], 'distinct_attendees' => 6],
            $f['sessions'][1]);
        $this->assertSame(['applicable' => false, 'reason' => 'Surveys were not enabled for this event.'], $f['survey_summary']);
    }

    public function test_several_sessions_on_one_day_are_aggregated_for_that_day_from_the_records(): void
    {
        ['e' => $e, 'p' => $p] = $this->scenario();
        $pm = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Afternoon Breakout',
            'session_start' => $this->at('2026-08-19 13:00'), 'session_end' => $this->at('2026-08-19 15:00'),
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
        foreach ([[1, 'Present'], [2, 'Absent'], [3, 'Excused']] as [$i, $st]) {
            AttendanceRecord::create(['session_id' => $pm->session_id, 'user_id' => $p[$i]->user_id,
                'attendance_status' => $st, 'attendance_method' => 'Manual', 'check_in_time' => $pm->session_start]);
        }
        $f = GeminiNarrativeService::facts($this->snapshot($e));
        $day1 = $f['daily_attendance'][0];
        $this->assertSame(['Morning Plenary', 'Afternoon Breakout'], $day1['sessions']);
        $this->assertSame(11, $day1['total_attendance_records']);
        $this->assertSame(['Present' => 8, 'Late' => 1, 'Absent' => 1, 'Excused' => 1], $day1['records_by_status']);
        $this->assertSame(8, $day1['distinct_attendees'], 'person 1 at both Aug 19 sessions is one attendee that day');
        $pmFacts = collect($f['sessions'])->firstWhere('name', 'Afternoon Breakout');
        $this->assertSame(['Present' => 1, 'Late' => 0, 'Absent' => 1, 'Excused' => 1], $pmFacts['records_by_status']);
        $this->assertSame(1, $pmFacts['distinct_attendees']);
        $this->assertSame(8, $f['event_summary']['attendance']['distinct_attendees']);
        $this->assertSame(17, $f['event_summary']['attendance']['total_attendance_records']);
    }

    public function test_the_request_carries_the_structured_facts_and_the_scope_rules(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $this->fakeGemini(json_encode([
            'overview' => 'The Assessment Workshop brought faculty together to review assessment practice.',
            'attendance_commentary' => 'Attendance was recorded at each session of the programme.',
            'survey_commentary' => 'Participants praised the workshop.',          // no survey data: never used
            'closing' => 'The workshop concluded as scheduled.',
        ]));
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        Http::assertSent(function (HttpRequest $req) {
            $instruction = $req->data()['systemInstruction']['parts'][0]['text'];
            $facts = json_decode(substr($req->data()['contents'][0]['parts'][0]['text'], strlen("FACTS (JSON):\n"),
                -strlen("\n\nWrite the narrative sections now, as a JSON object, following every rule.")), true);
            return isset($facts['event_summary'], $facts['daily_attendance'], $facts['sessions'], $facts['survey_summary'])
                && count($facts['daily_attendance']) === 2
                && str_contains($instruction, 'EUnify writes every figure in the report itself')
                && str_contains($instruction, 'Do not describe event-wide figures as a single day\'s')
                && str_contains($instruction, 'Do not treat survey respondents as event attendees')
                && str_contains($instruction, 'Never recalculate, compare or reinterpret them')
                && str_contains($instruction, 'do not reconcile or explain the discrepancy');
        });
        $v = EventReport::find($id)->currentVersion;
        $this->assertSame(0, $v->payload()['ai']['dropped_sentences']);
        $this->assertTrue($v->payload()['ai']['structured_output']);
        $paras = preg_split("/\n\s*\n/", $v->narrative());
        $this->assertSame('The Assessment Workshop brought faculty together to review assessment practice.', $paras[0]);
        $this->assertStringStartsWith('Assessment Workshop was a 2-day event, recorded from Aug 19, 2026 to Aug 20, 2026', $paras[1]);
        $this->assertStringStartsWith('8 participants registered for the event. 8 distinct participants attended', $paras[2]);
        $this->assertStringStartsWith('On Day 1 (Aug 19, 2026), 8 participants attended, with 8 attendance records (7 Present and 1 Late).', $paras[3]);
        $this->assertSame('Attendance was recorded at each session of the programme.', $paras[4]);
        $this->assertStringStartsWith('No evaluation survey findings are available', $paras[5]);
        $this->assertSame('The workshop concluded as scheduled.', end($paras));
        $this->assertStringNotContainsString('praised', $v->narrative());
    }

    // ------------------------------------------------------------ E: validation

    public function test_a_correct_narrative_passes(): void
    {
        ['e' => $e] = $this->scenario();
        $this->assertSame([], NarrativeValidator::check(self::CORRECT, $this->snapshot($e)));
    }

    public function test_a_correct_figure_on_the_wrong_day_is_detected(): void
    {
        ['e' => $e] = $this->scenario();
        $a = $this->snapshot($e);

        $issues = NarrativeValidator::check('On Day 1 (Aug 19, 2026), 6 participants attended.', $a);
        $this->assertSame(['wrong_day'], $this->types($issues));
        $this->assertStringContainsString('Day 2 (Aug 20, 2026), not Day 1 (Aug 19, 2026)', $issues[0]['message']);

        $issues = NarrativeValidator::check('On August 20, 7 Present records were made.', $a);
        $this->assertSame(['wrong_day'], $this->types($issues));

        $issues = NarrativeValidator::check('The Closing Workshop recorded 7 Present records.', $a);
        $this->assertSame(['wrong_session'], $this->types($issues), 'named sessions are checked against their own figures');
    }

    public function test_records_are_not_mistaken_for_unique_attendees(): void
    {
        ['e' => $e] = $this->scenario();
        $issues = NarrativeValidator::check('A total of 14 participants attended the workshop.', $this->snapshot($e));
        $this->assertSame(['records_as_people'], $this->types($issues));
        $this->assertStringContainsString('Distinct attendees: 8', $issues[0]['message']);
    }

    public function test_adding_sessions_together_is_not_accepted_as_unique_attendees(): void
    {
        // Pure: two sessions, 5 and 4 people, one Absent record each, 6 distinct people.
        $raw = ['event' => ['start_datetime' => '2026-08-19T08:00:00+08:00', 'end_datetime' => '2026-08-20T17:00:00+08:00',
                            'schedule' => ['session_dates' => ['2026-08-19', '2026-08-20'], 'session_days' => 2, 'outside_event_dates' => false]],
            'registration_enabled' => true, 'registered' => ['u1', 'u2', 'u3', 'u4', 'u5', 'u6'],
            'attendance_enabled' => true,
            'sessions' => [['session_id' => 1, 'session_name' => 'Day One', 'session_start' => '2026-08-19T09:00:00+08:00', 'date' => '2026-08-19'],
                           ['session_id' => 2, 'session_name' => 'Day Two', 'session_start' => '2026-08-20T09:00:00+08:00', 'date' => '2026-08-20']],
            'records' => array_merge(
                array_map(fn ($k) => ['session_id' => 1, 'key' => $k, 'status' => 'Present'], ['u1', 'u2', 'u3', 'u4', 'u5']),
                [['session_id' => 1, 'key' => 'u6', 'status' => 'Absent']],
                array_map(fn ($k) => ['session_id' => 2, 'key' => $k, 'status' => 'Present'], ['u3', 'u4', 'u5', 'u6']),
                [['session_id' => 2, 'key' => 'u1', 'status' => 'Absent']]),
            'surveys_enabled' => false, 'surveys' => []];
        $a = EventAnalyticsService::build($raw);
        $this->assertSame(6, $a['attendance']['attended']);
        $this->assertSame(11, $a['attendance']['record_count']);

        $issues = NarrativeValidator::check('In all, 9 participants attended the event.', $a);
        $this->assertSame(['summed_sessions'], $this->types($issues));
        $this->assertSame([], NarrativeValidator::check('In all, 6 participants attended the event.', $a));
    }

    public function test_day_and_event_totals_stay_distinct(): void
    {
        ['e' => $e] = $this->scenario();
        $a = $this->snapshot($e);
        $this->assertSame(['event_total_as_day'], $this->types(
            NarrativeValidator::check('On Day 2 (Aug 20, 2026), 14 attendance records were made.', $a)));
        $this->assertSame(['day_figure_as_event_total'], $this->types(
            NarrativeValidator::check('Overall, 7 Present records were made.', $a)));
        $this->assertSame([], NarrativeValidator::check('Overall, 12 Present records were made.', $a));
    }

    public function test_a_single_day_claim_and_an_undisclosed_schedule_mismatch_are_flagged(): void
    {
        // Recorded as one day (Aug 19); sessions ran on Aug 19 and Aug 20.
        ['e' => $e] = $this->scenario('Recorded One Day', '2026-08-19 17:00');
        $a = $this->snapshot($e);

        // Recorded as one day, it IS a single-day event; the stray Aug 20 session is a
        // data issue that must be disclosed, not an extra scheduled day.
        $issues = NarrativeValidator::check('The single-day workshop was held on Aug 19, 2026. All 8 registered participants attended.', $a);
        $this->assertNotContains('single_day_claim', $this->types($issues));
        $this->assertContains('schedule_mismatch_not_disclosed', $this->types($issues));
        // Recorded over two days, "single-day" is wrong.
        ['e' => $two] = $this->scenario('Recorded Two Days');
        $this->assertSame(['single_day_claim'], $this->types(
            NarrativeValidator::check('The single-day workshop was attended by all 8 registered participants.', $this->snapshot($two))));

        $disclosed = 'The event is recorded for Aug 19, 2026, but its attendance sessions were held on Aug 19 and Aug 20, 2026, '
            . 'outside the recorded date. Of the 8 registered participants, 8 attended at least one session.';
        $this->assertSame([], NarrativeValidator::check($disclosed, $a));
        // Naming both dates without saying they disagree with the record reconciles them silently.
        $this->assertSame(['schedule_mismatch_not_disclosed'], $this->types(
            NarrativeValidator::check('The workshop was held on Aug 19-20, 2026.', $a)));

        $this->assertSame(['unsupported_date'], $this->types(
            NarrativeValidator::check('Sessions ran on Aug 19 and Aug 20, 2026, outside the recorded date; a follow-up session was held on Aug 21, 2026.', $a)));
    }

    public function test_missing_survey_data_cannot_become_a_result(): void
    {
        ['e' => $e] = $this->scenario();
        $a = $this->snapshot($e);       // surveys not enabled
        $this->assertSame(['invented_survey_result'], $this->types(
            NarrativeValidator::check('Participants rated the workshop highly.', $a)));
        $this->assertSame(['invented_survey_result'], $this->types(
            NarrativeValidator::check('The average rating was 4.6 out of 5.', $a)));
        $this->assertSame([], NarrativeValidator::check('No survey findings are available because no survey was opened.', $a));

        // Opened, no responses.
        $e->forceFill(['enable_surveys' => true])->save();
        Survey::create(['event_id' => $e->event_id, 'title' => 'Eval', 'opening_datetime' => $this->at('2026-08-20 16:00'),
            'closing_datetime' => $this->at('2026-08-27 16:00'), 'anonymous_mode' => false, 'survey_status' => 'Closed']);
        $a = $this->snapshot($e);
        $this->assertSame(0, $a['survey']['response_count']);
        $this->assertSame(['invented_survey_result'], $this->types(
            NarrativeValidator::check('Feedback was overwhelmingly positive.', $a)));
        $this->assertSame(['invented_survey_result'], $this->types(
            NarrativeValidator::check('The survey received 5 responses.', $a)));
        $this->assertSame([], NarrativeValidator::check('The survey was opened but received no responses.', $a));
    }

    public function test_survey_counts_and_ratings_are_checked_when_there_are_responses(): void
    {
        ['e' => $e, 'p' => $p] = $this->scenario();
        $e->forceFill(['enable_surveys' => true])->save();
        $survey = Survey::create(['event_id' => $e->event_id, 'title' => 'Eval', 'opening_datetime' => $this->at('2026-08-20 16:00'),
            'closing_datetime' => $this->at('2026-12-27 16:00'), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        $q = SurveyQuestion::create(['survey_id' => $survey->survey_id, 'question_text' => 'Overall',
            'question_type' => 'Rating', 'rating_scale' => 5, 'display_order' => 1, 'is_required' => true]);
        $svc = app(SurveyService::class);
        foreach ([[$p[1], 4], [$p[2], 5]] as [$u, $r]) $svc->submitResponse($survey, $u->user_id, null, [['question_id' => $q->question_id, 'rating_value' => $r]]);
        $a = $this->snapshot($e);

        $this->assertSame([], NarrativeValidator::check('The survey received 2 responses, with an average rating of 4.5 out of 5.', $a));
        $this->assertSame(['figure_mismatch'], $this->types(NarrativeValidator::check('The survey received 3 responses.', $a)));
        $this->assertSame(['rating_mismatch'], $this->types(NarrativeValidator::check('The average rating was 4.8 out of 5.', $a)));

        // Gemini receives only this survey's computed figures, and free text only as a count.
        $f = GeminiNarrativeService::facts($a);
        $this->assertSame(2, $f['survey_summary']['submitted_responses']);
        $this->assertSame(2, $f['survey_summary']['overall_rating']['rating_answer_count']);
    }

    public function test_invalid_or_ungrounded_figures_are_flagged(): void
    {
        ['e' => $e] = $this->scenario();
        $a = $this->snapshot($e);
        $this->assertSame(['unsupported_percentage'], $this->types(NarrativeValidator::check('Attendance reached 85%.', $a)));
        $this->assertSame(['unsupported_percentage'], $this->types(
            NarrativeValidator::check('Day 2 attendance was 75 percent of registrants.', $a)));
        $this->assertSame(['figure_mismatch'], $this->types(NarrativeValidator::check('Of the 9 registered participants, 8 attended.', $a)));
        $this->assertSame(['ungrounded_number'], $this->types(NarrativeValidator::check('The program featured 3 guest speakers.', $a)));
        $this->assertSame(['unsupported_day'], $this->types(NarrativeValidator::check('On Day 3, the program closed.', $a)));
    }

    // ------------------------------------------------ E + F: the review gate

    public function test_wrong_model_figures_never_reach_the_draft_and_finalizing_needs_no_extra_confirmation(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        // The model puts Day 2's figure on Day 1 and calls records people.
        $wrong = 'The workshop brought colleagues together. On Day 1 (Aug 19, 2026), 6 participants attended. '
               . 'In total, 14 participants took part.';
        $this->fakeGemini($wrong);

        $gen = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);
        $draft = $gen->json('data.current.narrative');
        // Its figure sentences are left out; its prose stays; EUnify's figures are in.
        $this->assertStringStartsWith('The workshop brought colleagues together.', $draft);
        $this->assertStringNotContainsString('6 participants attended.', $draft);
        $this->assertStringNotContainsString('14 participants', $draft);
        $this->assertStringContainsString('On Day 1 (Aug 19, 2026), 8 participants attended', $draft);
        $this->assertStringContainsString('On Day 2 (Aug 20, 2026), 6 participants attended', $draft);
        $this->assertStringContainsString('8 distinct participants attended at least one', $draft);
        $this->assertSame(2, EventReport::find($id)->currentVersion->payload()['ai']['dropped_sentences']);
        // No diagnostics, no narrative-check panel, no confirmation step.
        $this->assertSame([], $gen->json('data.warnings'));
        $this->assertArrayNotHasKey('narrative_check', $gen->json('data'));

        $v = $gen->json('data.current.version_id');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => $draft, 'base_version_id' => $v])->assertStatus(201);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
        $this->assertSame($draft, EventReport::find($id)->currentVersion->narrative(), 'EUnify never rewrote the saved text');
    }

    public function test_a_corrected_narrative_finalizes_without_review_and_the_pdf_carries_it(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => self::CORRECT])->assertStatus(201);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();

        $this->actingAs($o, 'sanctum')->get("/api/v1/reports/{$id}/pdf")->assertOk();
        $v = EventReport::find($id)->currentVersion;
        $html = ReportPdfService::html(['analytics' => $v->payload()['analytics'], 'report_status' => 'Finalized',
            'had_ai_draft' => false, 'narrative' => $v->narrative(), 'version_number' => $v->version_number,
            'report_id' => $id, 'saved_by' => 'X', 'version_saved' => null, 'exported_at' => 'now']);
        $this->assertStringContainsString('On Day 2 (Aug 20, 2026), 6 participants attended', $html);
        $this->assertStringContainsString('14 attendance records across', $html);
    }

    // ------------------------------------------------------- F: the lifecycle

    public function test_attendance_changes_after_drafting_and_after_approval(): void
    {
        ['owner' => $o, 'e' => $e, 'd2' => $d2, 'p' => $p] = $this->scenario();
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $this->fakeGemini(self::CORRECT);
        $v1 = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->json('data.current.version_id');
        $v2 = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => self::CORRECT, 'base_version_id' => $v1])
            ->json('data.current.version_id');

        // After the draft: Day 2 gains a Late record.
        AttendanceRecord::create(['session_id' => $d2->session_id, 'user_id' => $p[7]->user_id,
            'attendance_status' => 'Late', 'attendance_method' => 'Manual', 'check_in_time' => $d2->session_start]);
        $draft = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->assertSame('live', $draft->json('data.analytics_basis'));
        $this->assertSame(15, $draft->json('data.analytics.attendance.record_count'));
        $this->assertContains('attendance.record_count', array_column($draft->json('data.stale_figures'), 'metric'));

        // Not approvable until saved against the current figures.
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")
            ->assertStatus(409)->assertJsonPath('error.code', 'FIGURES_CHANGED');
        // The organizer corrects the figures while saving against the current analytics.
        $this->assertContains('figure_mismatch', array_column(NarrativeValidator::check(self::CORRECT, $draft->json('data.analytics')), 'type'));
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => self::CORRECT, 'base_version_id' => $v2]);
        $fixed = str_replace(['14 attendance records: 12 Present and 2 Late', '6 participants attended, with 5 Present and 1 Late'],
                             ['15 attendance records: 12 Present and 3 Late', '7 participants attended, with 5 Present and 2 Late'], self::CORRECT);
        $cur = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->json('data.current.version_id');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => $fixed, 'base_version_id' => $cur])->assertStatus(201);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
        $approved = EventReport::find($id)->currentVersion;

        // After approval: more attendance changes nothing that was approved.
        AttendanceRecord::create(['session_id' => $d2->session_id, 'user_id' => $p[8]->user_id,
            'attendance_status' => 'Present', 'attendance_method' => 'Manual', 'check_in_time' => $d2->session_start]);
        $final = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->assertSame('saved_with_version', $final->json('data.analytics_basis'));
        $this->assertSame(15, $final->json('data.analytics.attendance.record_count'));
        $this->assertSame($fixed, $final->json('data.current.narrative'));

        // No regenerating over an approved report; reopening keeps the approved version intact.
        $this->fakeGemini('A new draft.');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(409)->assertJsonPath('error.code', 'REPORT_LOCKED');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/reopen")->assertOk();
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);
        $this->assertSame($fixed, $approved->fresh()->narrative(), 'the approved version is never edited');
        $this->assertSame(15, $approved->fresh()->payload()['analytics']['attendance']['record_count']);
        $this->assertSame(16, $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->json('data.analytics.attendance.record_count'));
    }

    // -------------------------------------------------- 5: isolation in Gemini

    public function test_gemini_input_versions_and_pdf_carry_only_their_own_event(): void
    {
        ['owner' => $o, 'e' => $A] = $this->scenario('Alpha Workshop');
        ['owner' => $o2, 'e' => $B] = $this->scenario('Bravo Forum');
        // Make B different: one extra Absent record.
        $bSession = AttendanceSession::where('event_id', $B->event_id)->first();
        AttendanceRecord::create(['session_id' => $bSession->session_id, 'user_id' => $this->user('bx')->user_id,
            'attendance_status' => 'Absent', 'attendance_method' => 'Manual', 'check_in_time' => $bSession->session_start]);

        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$A->event_id}/report")->json('data.report_id');
        $this->fakeGemini(self::CORRECT);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        Http::assertSent(function (HttpRequest $req) {
            $text = $req->data()['contents'][0]['parts'][0]['text'];
            return str_contains($text, 'Alpha Workshop') && ! str_contains($text, 'Bravo Forum')
                && str_contains($text, '"total_attendance_records": 14') && ! str_contains($text, '"total_attendance_records": 15');
        });
        $payload = EventReport::find($id)->currentVersion->payload();
        $this->assertSame($A->event_id, $payload['analytics']['event']['event_id']);
        $this->assertSame(14, $payload['analytics']['attendance']['record_count']);
        $this->assertSame(15, $this->snapshot($B)['attendance']['record_count']);
        $this->actingAs($o2, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertStatus(403);

        $html = ReportPdfService::html(['analytics' => $payload['analytics'], 'report_status' => 'Finalized',
            'had_ai_draft' => true, 'narrative' => $payload['narrative'], 'version_number' => 1, 'report_id' => $id,
            'saved_by' => 'X', 'version_saved' => null, 'exported_at' => 'now']);
        $this->assertStringContainsString('Alpha Workshop', $html);
        $this->assertStringNotContainsString('Bravo Forum', $html);
    }

    // --------------------------------------------- 6: the server says "ended"

    public function test_live_figures_say_whether_the_event_has_ended(): void
    {
        ['e' => $e, 'd1' => $d1] = $this->scenario();
        $svc = app(AttendanceService::class);
        $this->assertTrue($svc->liveStats($d1->fresh())['event_ended']);

        $e->forceFill(['event_status' => 'Ongoing', 'end_datetime' => now()->addHours(2)])->save();
        $this->assertFalse($svc->liveStats($d1->fresh())['event_ended']);
        $e->forceFill(['event_status' => 'Completed'])->save();
        $this->assertTrue($svc->liveStats($d1->fresh())['event_ended'], 'a declared finish counts before the end time');
    }
}
