<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceSession, AttendanceRecord,
                EventReport, ReportVersion, Survey, SurveyQuestion};
use App\Services\SurveyService;
use App\Services\Reporting\{EventAnalyticsService, GeminiNarrativeService, NarrativeComposer, NarrativeValidator};
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Hash, Http};

/**
 * THE DRAFT'S FIGURES ARE EUNIFY'S, WRITTEN DETERMINISTICALLY.
 *
 * Scenario: Cybersecurity Awareness Week, recorded 5-7 Oct 2026 (three days),
 * 10 registered. Day 1: 7 Present + 1 Late; Day 2: 7 Present + 2 Late;
 * Day 3: 6 Present + 1 Absent; and a stray "Day 4" session on 8 Oct with
 * 7 Present - the seeded data issue. People 1-9 attended at least once.
 */
class NarrativeComposerTest extends TestCase
{
    use UsesEunifySchema;

    private const TZ = 'Asia/Manila';

    protected function setUp(): void
    {
        parent::setUp();
        config(['eunify.gemini.api_key' => 'test-key-not-real', 'eunify.gemini.model' => 'gemini-test',
                'broadcasting.default' => 'null']);
        \Illuminate\Support\Facades\Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    private function user(string $prefix, array $roles = ['Participant'], string $type = 'Student'): User
    {
        $email = $prefix . '.' . uniqid() . '@mseuf.edu.ph';
        $u = User::create(['first_name' => ucfirst($prefix), 'last_name' => 'Cmp', 'email' => $email,
            'employee_number' => 'C' . substr(md5($email), 0, 8), 'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active']);
        foreach ($roles as $r) $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    private function at(string $t): Carbon { return Carbon::parse($t, self::TZ); }

    private function scenario(bool $stray = true): array
    {
        $o = $this->user('own', ['Organizer'], 'Faculty');
        $e = Event::create(['organizer_id' => $o->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Workshop'])->category_id,
            'title' => 'Cybersecurity Awareness Week', 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Multi-Purpose Hall',
            'start_datetime' => $this->at('2026-10-05 08:30'), 'end_datetime' => $this->at('2026-10-07 16:00'),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => $this->at('2026-09-20 08:00'),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => true]);
        $p = [];
        for ($i = 1; $i <= 10; $i++) {
            $p[$i] = $this->user("p{$i}");
            EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $p[$i]->user_id, 'registration_status' => 'Registered']);
        }
        $mk = fn ($name, $date) => AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => $name,
            'session_start' => $this->at("{$date} 08:30"), 'session_end' => $this->at("{$date} 16:00"),
            'require_geofence' => false, 'qr_rotation_seconds' => 30, 'session_status' => 'Closed']);
        $mark = fn ($s, $u, $st) => AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $u->user_id,
            'attendance_status' => $st, 'attendance_method' => 'Manual', 'check_in_time' => $s->session_start]);
        [$d1, $d2, $d3] = [$mk('Day 1', '2026-10-05'), $mk('Day 2', '2026-10-06'), $mk('Day 3', '2026-10-07')];
        foreach (range(1, 8) as $i) $mark($d1, $p[$i], $i === 8 ? 'Late' : 'Present');
        foreach (range(1, 9) as $i) $mark($d2, $p[$i], $i >= 8 ? 'Late' : 'Present');
        foreach (range(2, 7) as $i) $mark($d3, $p[$i], 'Present');
        $mark($d3, $p[10], 'Absent');
        if ($stray) {
            $d4 = $mk('Day 4', '2026-10-08');
            foreach (range(1, 7) as $i) $mark($d4, $p[$i], 'Present');
        }
        return compact('o', 'e', 'p');
    }

    private function snap(Event $e): array
    {
        return app(EventAnalyticsService::class)->snapshot($e->fresh());
    }

    private function surveyWith(Event $e, array $p, int $responses): void
    {
        $sv = Survey::create(['event_id' => $e->event_id, 'title' => 'Week evaluation', 'opening_datetime' => $this->at('2026-10-07 16:00'),
            'closing_datetime' => now()->addMonth(), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        $q = SurveyQuestion::create(['survey_id' => $sv->survey_id, 'question_text' => 'Overall', 'question_type' => 'Rating',
            'rating_scale' => 5, 'display_order' => 1, 'is_required' => true]);
        $svc = app(SurveyService::class);
        foreach (array_slice([4, 5, 4, 5, 4, 5], 0, $responses) as $i => $r) {
            $svc->submitResponse($sv, $p[$i + 1]->user_id, null, [['question_id' => $q->question_id, 'rating_value' => $r]]);
        }
    }

    // ------------------------------------------------- the deterministic figures

    public function test_a_three_day_event_with_a_stray_session_stays_three_days_and_the_issue_is_stated(): void
    {
        ['e' => $e] = $this->scenario();
        $f = NarrativeComposer::factParagraphs($this->snap($e));

        $this->assertSame('Cybersecurity Awareness Week was a 3-day event, recorded from Oct 5, 2026 to Oct 7, 2026 at Multi-Purpose Hall. '
            . "Attendance was also recorded on Oct 8, 2026, outside the event's recorded dates; this is a data issue and is not "
            . 'counted as a scheduled day of the 3-day event.', $f['schedule']);
        $this->assertSame('On Day 1 (Oct 5, 2026), 8 participants attended, with 8 attendance records (7 Present and 1 Late). '
            . 'On Day 2 (Oct 6, 2026), 9 participants attended, with 9 attendance records (7 Present and 2 Late). '
            . 'On Day 3 (Oct 7, 2026), 6 participants attended, with 7 attendance records (6 Present and 1 Absent). '
            . 'On Oct 8, 2026, outside the recorded event dates, 7 participants attended, with 7 attendance records (7 Present).', $f['daily']);
        $all = implode(' ', $f);
        $this->assertStringNotContainsString('Day 4', $all);
        $this->assertStringNotContainsString('4-day', $all);
    }

    public function test_event_wide_figures_are_distinct_people_and_never_a_sum_of_days(): void
    {
        ['e' => $e] = $this->scenario(false);
        $a = $this->snap($e);
        $f = NarrativeComposer::factParagraphs($a);

        $this->assertSame('10 participants registered for the event. 9 distinct participants attended at least one of the event\'s '
            . '3 attendance sessions, and 9 of the 10 registered participants attended, an attendance rate of 90%. '
            . '6 participants attended every session. Across all sessions, EUnify recorded 24 attendance records '
            . '(20 Present, 3 Late and 1 Absent); a participant present at several sessions has a record for each.', $f['attendance']);
        // The days' attendees (8 + 9 + 6 = 23) never appear as the event's attendees.
        $this->assertStringNotContainsString('23', $f['attendance']);
        $this->assertSame([8, 9, 6], array_column($a['attendance']['daily'], 'attended'));
        // The same figures the Summary and the PDF read.
        $this->assertSame([9, 90.0, 24], [$a['attendance']['attended'], (float) $a['attendance']['attendance_rate'], $a['attendance']['record_count']]);
        // And EUnify's own sentences pass its own accuracy rules.
        $this->assertSame([], NarrativeValidator::check(implode("\n\n", array_filter($f)), $a));
    }

    public function test_survey_figures_are_submitted_responses_never_attendees(): void
    {
        ['e' => $e, 'p' => $p] = $this->scenario(false);
        $this->surveyWith($e, $p, 6);
        $f = NarrativeComposer::factParagraphs($this->snap($e));
        $this->assertSame('The evaluation survey received 6 submitted responses. The overall average rating was 4.5 / 5. '
            . '"Overall" averaged 4.5 out of 5 (6 responses).', $f['survey']);
        $this->assertStringNotContainsString('attend', $f['survey']);
    }

    public function test_missing_survey_data_never_becomes_a_rating(): void
    {
        ['e' => $e, 'p' => $p] = $this->scenario(false);
        $this->assertSame('No evaluation survey findings are available: no evaluation survey was opened for this event.',
            NarrativeComposer::factParagraphs($this->snap($e))['survey']);
        $this->surveyWith($e, $p, 0);
        $this->assertSame('The evaluation survey was opened but received no submitted responses, so no ratings or findings are available.',
            NarrativeComposer::factParagraphs($this->snap($e))['survey']);
        // And the model's survey prose is not used when there is nothing behind it.
        $draft = NarrativeComposer::compose(['overview' => 'An overview.', 'survey_commentary' => 'Participants loved it.',
                                             'closing' => 'Participants rated the week highly. The week closed.'], $this->snap($e));
        $this->assertStringNotContainsString('loved', $draft['narrative']);
        $this->assertStringNotContainsString('rated', $draft['narrative']);
        $this->assertStringEndsWith('The week closed.', $draft['narrative']);
    }

    // ------------------------------------------------------- the model's prose

    public function test_model_sentences_with_figures_dates_or_durations_are_left_out(): void
    {
        [$kept, $dropped] = NarrativeComposer::cleanProse(
            "The week raised awareness of safe computing. Twelve participants attended on the first day. It ran on Oct 8. "
          . "The four-day programme was busy. Attendance reached 85%.\n\nThe sessions were interactive.", false);
        $this->assertSame("The week raised awareness of safe computing.\n\nThe sessions were interactive.", $kept);
        $this->assertSame(4, $dropped);
    }

    public function test_the_model_answers_in_sections_or_plain_text(): void
    {
        $this->assertSame(['overview' => 'A.', 'attendance_commentary' => '', 'survey_commentary' => '', 'closing' => 'Z.'],
            GeminiNarrativeService::proseSections("```json\n{\"overview\": \"A.\", \"closing\": \"Z.\"}\n```"));
        $this->assertSame(['overview' => 'Just prose.'], GeminiNarrativeService::proseSections('Just prose.'));
    }

    public function test_a_generated_draft_carries_eunifys_figures_and_no_diagnostics(): void
    {
        ['o' => $o, 'e' => $e] = $this->scenario();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'overview'              => 'Cybersecurity Awareness Week promoted safe computing. It ran for four days.',
            'attendance_commentary' => 'Total attendance across all four days was 31 participants.',
            'survey_commentary'     => 'Respondents rated it 4.8.',
            'closing'               => 'The programme closed with a recap.',
        ])]]], 'finishReason' => 'STOP']]])]);

        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $res = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);
        $draft = $res->json('data.current.narrative');

        $this->assertStringStartsWith('Cybersecurity Awareness Week promoted safe computing.', $draft);
        foreach (['four days', '31 participants', '4.8'] as $bad) $this->assertStringNotContainsString($bad, $draft);
        $this->assertStringContainsString('was a 3-day event', $draft);
        $this->assertStringContainsString('9 distinct participants attended', $draft);
        $this->assertStringContainsString('outside the event\'s recorded dates', $draft);
        $this->assertStringEndsWith('The programme closed with a recap.', $draft);
        $this->assertSame([], $res->json('data.warnings'));

        Http::assertSent(fn (HttpRequest $r) => ($r->data()['generationConfig']['responseMimeType'] ?? null) === 'application/json'
            && ! isset($r->data()['generationConfig']['temperature']));
    }

    public function test_a_model_that_refuses_the_schema_is_retried_once_without_it(): void
    {
        ['o' => $o, 'e' => $e] = $this->scenario(false);
        $calls = 0;
        Http::fake(['generativelanguage.googleapis.com/*' => function () use (&$calls) {
            return ++$calls === 1
                ? Http::response(['error' => ['message' => 'Invalid JSON payload: unknown field "response_schema"', 'status' => 'INVALID_ARGUMENT']], 400)
                : Http::response(['candidates' => [['content' => ['parts' => [['text' => 'A plain overview.']]], 'finishReason' => 'STOP']]]);
        }]);
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $draft = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201)->json('data.current.narrative');
        $this->assertSame(2, $calls);
        $this->assertStringStartsWith('A plain overview.', $draft);
        $this->assertStringContainsString('9 distinct participants attended', $draft);
    }

    public function test_diagnostics_stored_with_older_drafts_are_not_shown(): void
    {
        ['o' => $o, 'e' => $e] = $this->scenario(false);
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $v = ReportVersion::create(['report_id' => $id, 'version_number' => 1, 'source' => ReportVersion::AI, 'created_by' => $o->user_id,
            'content' => json_encode(['narrative' => 'Old draft.', 'analytics' => $this->snap($e), 'ai' => ['provider' => 'Google Gemini API',
                'warnings' => ["The draft contains numbers that are not in EUnify's data: 58, 59, 60, 61. Check them before saving.",
                               'Check this statement: 0 registered participants.',
                               'The draft reached the length limit and may end mid-sentence. Review the ending.'],
                'ungrounded_numbers' => ['58', '59', '60', '61']]])]);
        EventReport::whereKey($id)->update(['current_version_id' => $v->version_id]);

        $ai = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk()->json('data.current.ai');
        $this->assertSame(['The draft reached the length limit and may end mid-sentence. Review the ending.'], $ai['warnings']);
        $this->assertArrayNotHasKey('ungrounded_numbers', $ai);
    }
}
