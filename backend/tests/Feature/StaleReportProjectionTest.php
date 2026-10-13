<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceSession, AttendanceRecord,
                EventReport, Survey, SurveyQuestion, SurveyAnswer};
use App\Services\SurveyService;
use App\Services\Reporting\{EventAnalyticsService, NarrativeValidator, ReportPdfService};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * A NARRATIVE IS STALE WHEN ANY FIGURE IT CAN STATE HAS MOVED - not only the
 * event-wide totals.
 *
 * Scenario: 8 registered; Day 1 (Aug 19) "Morning Plenary" 7 Present + 1 Late;
 * Day 2 (Aug 20) "Closing Workshop" 5 Present + 1 Late. Event-wide: 8 attended,
 * 12 Present, 2 Late, 14 records. Survey: two Rating questions, two
 * respondents, overall 4.5 / 5.
 */
class StaleReportProjectionTest extends TestCase
{
    use UsesEunifySchema;

    private const TZ = 'Asia/Manila';

    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'null']);
        \Illuminate\Support\Facades\Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    private function user(string $prefix, array $roles = ['Participant'], string $type = 'Student'): User
    {
        $email = $prefix . '.' . uniqid() . '@mseuf.edu.ph';
        $u = User::create(['first_name' => ucfirst($prefix), 'last_name' => 'Stl', 'email' => $email,
            'employee_number' => 'T' . substr(md5($email), 0, 8), 'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active']);
        foreach ($roles as $r) $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    private function at(string $t): Carbon { return Carbon::parse($t, self::TZ); }

    private function scenario(): array
    {
        $owner = $this->user('own', ['Organizer'], 'Faculty');
        $e = Event::create(['organizer_id' => $owner->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Assessment Workshop', 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => $this->at('2026-08-19 08:00'), 'end_datetime' => $this->at('2026-08-20 17:00'),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => $this->at('2026-08-01 08:00'),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => true]);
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
        $rec = [];
        $mark = function ($s, $u, $st) use (&$rec) {
            $rec[$s->session_id][$u->user_id] = AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $u->user_id,
                'attendance_status' => $st, 'attendance_method' => 'QR', 'check_in_time' => $s->session_start]);
        };
        for ($i = 1; $i <= 7; $i++) $mark($d1, $p[$i], 'Present');
        $mark($d1, $p[8], 'Late');
        for ($i = 1; $i <= 5; $i++) $mark($d2, $p[$i], 'Present');
        $mark($d2, $p[6], 'Late');

        $survey = Survey::create(['event_id' => $e->event_id, 'title' => 'Workshop evaluation',
            'opening_datetime' => $this->at('2026-08-20 16:00'), 'closing_datetime' => now()->addMonth(),
            'anonymous_mode' => false, 'survey_status' => 'Open']);
        $q1 = SurveyQuestion::create(['survey_id' => $survey->survey_id, 'question_text' => 'Content', 'question_type' => 'Rating',
            'rating_scale' => 5, 'display_order' => 1, 'is_required' => true]);
        $q2 = SurveyQuestion::create(['survey_id' => $survey->survey_id, 'question_text' => 'Delivery', 'question_type' => 'Rating',
            'rating_scale' => 5, 'display_order' => 2, 'is_required' => true]);
        $svc = app(SurveyService::class);
        foreach ([[$p[1], 4, 5], [$p[2], 5, 4]] as [$u, $a, $b]) {
            $svc->submitResponse($survey, $u->user_id, null, [['question_id' => $q1->question_id, 'rating_value' => $a],
                                                              ['question_id' => $q2->question_id, 'rating_value' => $b]]);
        }
        return compact('owner', 'e', 'd1', 'd2', 'p', 'rec', 'survey', 'q1', 'q2');
    }

    private function snap(Event $e): array
    {
        return app(EventAnalyticsService::class)->snapshot($e->fresh());
    }

    private function metrics(array $changes): array
    {
        return array_column($changes, 'metric');
    }

    // ------------------------------------------------------------ the projection

    public function test_an_unchanged_report_is_never_stale(): void
    {
        ['e' => $e] = $this->scenario();
        $first = $this->snap($e);
        sleep(1);                                      // generated_at moves; the facts do not
        $second = $this->snap($e);
        $this->assertNotSame($first['generated_at'], $second['generated_at']);
        $this->assertSame([], EventAnalyticsService::changedFigures($first, $second));
        $this->assertSame([], EventAnalyticsService::changedFigures(null, $second));
    }

    public function test_a_shift_between_days_with_unchanged_totals_is_stale_and_named(): void
    {
        ['e' => $e, 'd1' => $d1, 'd2' => $d2, 'p' => $p, 'rec' => $rec] = $this->scenario();
        $saved = $this->snap($e);

        // Day 1's Late becomes Present; a Day 2 Present becomes Late.
        $rec[$d1->session_id][$p[8]->user_id]->update(['attendance_status' => 'Present']);
        $rec[$d2->session_id][$p[1]->user_id]->update(['attendance_status' => 'Late']);
        $live = $this->snap($e);
        $this->assertSame([$saved['attendance']['records_by_status'], $saved['attendance']['attended'], $saved['attendance']['record_count']],
                          [$live['attendance']['records_by_status'], $live['attendance']['attended'], $live['attendance']['record_count']],
                          'the event-wide totals did not move');

        $changes = collect(EventAnalyticsService::changedFigures($saved, $live))->keyBy('metric');
        $this->assertSame(['day', 'session'], $changes->pluck('scope')->unique()->sort()->values()->all(), 'no event-wide finding');
        $day1 = $changes['day:2026-08-19.d.records_by_status.Present'];
        $this->assertSame('Day 1 (Aug 19, 2026) — Present records', $day1['label']);
        $this->assertSame([7, 8], [$day1['saved'], $day1['live']]);
        $this->assertSame([1, 2], [$changes['day:2026-08-20.d.records_by_status.Late']['saved'], $changes['day:2026-08-20.d.records_by_status.Late']['live']]);
        $s2 = $changes["session:{$d2->session_id}.s.Present"];
        $this->assertSame('Session "Closing Workshop" (Aug 20, 2026) — Present records', $s2['label']);
        $this->assertSame([5, 4], [$s2['saved'], $s2['live']]);
        $this->assertCount(8, $changes, 'Present and Late for each day and each session - nothing else');
    }

    public function test_a_question_average_change_under_unchanged_counts_and_overall_rating_is_stale(): void
    {
        ['e' => $e, 'q1' => $q1, 'q2' => $q2] = $this->scenario();
        $saved = $this->snap($e);
        $this->assertEquals(4.5, $saved['survey']['overall_rating']['average']);

        // Content 4,5 -> 5,5 and Delivery 5,4 -> 4,4: overall 4.5 / 5 over 4 answers either way.
        SurveyAnswer::where('question_id', $q1->question_id)->update(['rating_value' => 5]);
        SurveyAnswer::where('question_id', $q2->question_id)->update(['rating_value' => 4]);
        $live = $this->snap($e);
        $this->assertSame([$saved['survey']['response_count'], $saved['survey']['overall_rating']['label']],
                          [$live['survey']['response_count'], $live['survey']['overall_rating']['label']]);

        $changes = collect(EventAnalyticsService::changedFigures($saved, $live))->keyBy('metric');
        $this->assertSame(['question'], $changes->pluck('scope')->unique()->values()->all());
        $avg = $changes["question:{$q1->question_id}.q.average"];
        $this->assertSame('Question "Content" (survey "Workshop evaluation") — Average', $avg['label']);
        $this->assertSame([4.5, 5], [$avg['saved'], $avg['live']]);
        $this->assertSame([4.5, 4], [$changes["question:{$q2->question_id}.q.average"]['saved'], $changes["question:{$q2->question_id}.q.average"]['live']]);
        $this->assertTrue($changes->has("question:{$q1->question_id}.q.dist_4"), 'the distribution is compared too');
    }

    public function test_an_added_session_is_one_finding_not_one_per_field(): void
    {
        ['e' => $e] = $this->scenario();
        $saved = $this->snap($e);
        $extra = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Evening Q&A',
            'session_start' => $this->at('2026-08-20 17:00'), 'session_end' => $this->at('2026-08-20 17:00')->addMinutes(30),
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
        $changes = collect(EventAnalyticsService::changedFigures($saved, $this->snap($e)))->keyBy('metric');
        $added = $changes["session:{$extra->session_id}"];
        $this->assertSame(['Session "Evening Q&A" (Aug 20, 2026)', 'added'], [$added['label'], $added['live']]);
        $this->assertFalse($changes->keys()->contains(fn ($k) => str_starts_with($k, "session:{$extra->session_id}.")));
        $this->assertSame([2, 3], [$changes['attendance.session_count']['saved'], $changes['attendance.session_count']['live']]);
        $this->assertSame([1, 2], [$changes['day:2026-08-20.d.session_count']['saved'], $changes['day:2026-08-20.d.session_count']['live']]);
    }

    public function test_versions_saved_before_schema_2_are_compared_without_false_alarms(): void
    {
        ['e' => $e, 'd2' => $d2, 'p' => $p, 'rec' => $rec] = $this->scenario();
        $live = $this->snap($e);
        // What an older version stored: no ids, no per-day figures, no survey list.
        $old = $live;
        $old['schema'] = 1;
        unset($old['attendance']['daily'], $old['survey']['surveys']);
        $old['attendance']['sessions'] = array_map(fn ($s) => array_diff_key($s, ['session_id' => 1, 'date' => 1, 'start_time' => 1, 'end_time' => 1]),
                                                   $old['attendance']['sessions']);
        $old['survey']['questions'] = array_map(fn ($q) => array_diff_key($q, ['question_id' => 1, 'survey_id' => 1, 'survey' => 1]),
                                                $old['survey']['questions']);
        $this->assertSame([], EventAnalyticsService::changedFigures($old, $live));

        $rec[$d2->session_id][$p[1]->user_id]->update(['attendance_status' => 'Late']);
        $changes = collect(EventAnalyticsService::changedFigures($old, $this->snap($e)))->keyBy('metric');
        $this->assertTrue($changes->has('session:Closing Workshop.s.Present'), 'older versions are still compared, by session name');
    }

    // --------------------------------------------------- the draft and the gate

    public function test_the_draft_shows_the_day_change_and_finalizing_waits_for_a_save(): void
    {
        ['owner' => $o, 'e' => $e, 'd1' => $d1, 'd2' => $d2, 'p' => $p, 'rec' => $rec] = $this->scenario();
        $narrative = 'On Day 1 (Aug 19, 2026), the Morning Plenary recorded 7 Present and 1 Late records. '
            . 'On Day 2 (Aug 20, 2026), the Closing Workshop recorded 5 Present and 1 Late records.';
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $v = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => $narrative])
            ->assertStatus(201)->json('data.current.version_id');
        $this->assertSame([], $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->json('data.stale_figures'));

        $rec[$d1->session_id][$p[8]->user_id]->update(['attendance_status' => 'Present']);
        $rec[$d2->session_id][$p[1]->user_id]->update(['attendance_status' => 'Late']);

        $draft = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $labels = array_column($draft->json('data.stale_figures'), 'label');
        $this->assertContains('Day 1 (Aug 19, 2026) — Present records', $labels);
        $this->assertContains('Session "Morning Plenary" (Aug 19, 2026) — Late records', $labels);

        $refused = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")
            ->assertStatus(409)->assertJsonPath('error.code', 'FIGURES_CHANGED');
        $this->assertContains('day:2026-08-19.d.records_by_status.Present', array_column($refused->json('error.details.figures'), 'metric'));
        $this->assertSame('Draft', EventReport::find($id)->report_status);

        // Saved again against the current figures: the old day claims are now exposed ...
        $v2 = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => $narrative, 'base_version_id' => $v])
            ->json('data.current.version_id');
        $check = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->assertSame([], $check->json('data.stale_figures'));
        $this->assertNotSame([], NarrativeValidator::check($narrative, $check->json('data.analytics')), 'the old day claims are now wrong');
        // ... and once corrected and saved against current figures, it can be approved.
        $fixed = str_replace(['7 Present and 1 Late', '5 Present and 1 Late'], ['8 Present and 0 Late', '4 Present and 2 Late'], $narrative);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => $fixed, 'base_version_id' => $v2])->assertStatus(201);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
    }

    public function test_a_question_change_blocks_finalizing_until_saved(): void
    {
        ['owner' => $o, 'e' => $e, 'q1' => $q1] = $this->scenario();
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $v = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'The workshop was evaluated.'])
            ->json('data.current.version_id');
        SurveyAnswer::where('question_id', $q1->question_id)->update(['rating_value' => 5]);
        SurveyAnswer::where('question_id', $q1->question_id + 1)->update(['rating_value' => 4]);

        $draft = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}");
        $this->assertContains('Question "Content" (survey "Workshop evaluation") — Average', array_column($draft->json('data.stale_figures'), 'label'));
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertStatus(409)->assertJsonPath('error.code', 'FIGURES_CHANGED');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'The workshop was evaluated.', 'base_version_id' => $v]);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
    }

    public function test_an_approved_report_and_its_pdf_are_never_rewritten(): void
    {
        ['owner' => $o, 'e' => $e, 'd1' => $d1, 'd2' => $d2, 'p' => $p, 'rec' => $rec, 'q1' => $q1] = $this->scenario();
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->json('data.report_id');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Approved text.'])->assertStatus(201);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
        $version = EventReport::find($id)->currentVersion;
        $content = $version->getRawOriginal('content');

        $rec[$d1->session_id][$p[8]->user_id]->update(['attendance_status' => 'Present']);
        $rec[$d2->session_id][$p[1]->user_id]->update(['attendance_status' => 'Late']);
        SurveyAnswer::where('question_id', $q1->question_id)->update(['rating_value' => 5]);

        $final = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->assertSame('saved_with_version', $final->json('data.analytics_basis'));
        $this->assertSame([], $final->json('data.stale_figures'), 'an approved report shows the figures it was approved with');
        $this->assertSame(7, $final->json('data.analytics.attendance.daily.0.records_by_status.Present'));
        $this->assertSame('Finalized', EventReport::find($id)->report_status);
        $this->assertSame($content, $version->fresh()->getRawOriginal('content'), 'the approved version is untouched');

        $this->actingAs($o, 'sanctum')->get("/api/v1/reports/{$id}/pdf")->assertOk();
        $html = ReportPdfService::html(['analytics' => $version->fresh()->payload()['analytics'], 'report_status' => 'Finalized',
            'had_ai_draft' => false, 'narrative' => 'Approved text.', 'version_number' => 1, 'report_id' => $id,
            'saved_by' => 'X', 'version_saved' => null, 'exported_at' => 'now']);
        $this->assertStringContainsString('<td>Day 1</td><td>Aug 19, 2026</td><td>7</td><td>1</td>', $html);
    }
}
