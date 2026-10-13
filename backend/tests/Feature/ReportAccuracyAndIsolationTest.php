<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceSession, AttendanceRecord,
                Survey, SurveyQuestion, SurveyQuestionOption, SurveyAnswer};
use App\Services\SurveyService;
use App\Services\Reporting\EventAnalyticsService;
use Illuminate\Support\Facades\Hash;

/**
 * REPORT FIGURES: multi-session attendance, survey N/A / no-response /
 * responses, and two events that must never see each other's data.
 * Everything goes through the same snapshot() the report, the PDF and the
 * Gemini facts are built from.
 */
class ReportAccuracyAndIsolationTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $prefix, array $roles = ['Participant'], string $type = 'Student'): User
    {
        $email = $prefix.'.'.uniqid().'@mseuf.edu.ph';
        $u = User::create([
            'first_name' => ucfirst($prefix), 'last_name' => 'Acc', 'email' => $email,
            'employee_number' => 'K'.substr(md5($email), 0, 8),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, string $title, array $over = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => $title, 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->subDays(3)->setTime(8, 0), 'end_datetime' => now()->subDays(2)->setTime(17, 0),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => now()->subWeek(),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => true,
        ], $over));
    }

    private function makeSession(Event $e, string $name, int $daysAgo): AttendanceSession
    {
        return AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => $name,
            'session_start' => now()->subDays($daysAgo)->setTime(9, 0), 'session_end' => now()->subDays($daysAgo)->setTime(12, 0),
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
    }

    private function mark(AttendanceSession $s, User $u, string $status): void
    {
        AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $u->user_id,
            'attendance_status' => $status, 'attendance_method' => 'QR', 'check_in_time' => $s->session_start]);
    }

    private function register(Event $e, User $u): void
    {
        EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $u->user_id, 'registration_status' => 'Registered']);
    }

    private function snapshot(Event $e): array
    {
        return app(EventAnalyticsService::class)->snapshot($e->fresh());
    }

    /**
     * The reported scenario: 8 registered, two sessions each 6 Present + 1 Late.
     * Day 1 is persons 1-7, Day 2 persons 2-8, so everyone attended at least once.
     */
    public function test_two_sessions_of_six_present_and_one_late_give_eight_attendees_and_fourteen_records(): void
    {
        $owner = $this->user('own', ['Organizer'], 'Faculty');
        $e = $this->event($owner, 'Two-day seminar');
        $p = []; for ($i = 1; $i <= 8; $i++) { $p[$i] = $this->user("p{$i}"); $this->register($e, $p[$i]); }
        $d1 = $this->makeSession($e, 'Day 1', 3); $d2 = $this->makeSession($e, 'Day 2', 2);
        for ($i = 1; $i <= 7; $i++) $this->mark($d1, $p[$i], $i === 7 ? 'Late' : 'Present');
        for ($i = 2; $i <= 8; $i++) $this->mark($d2, $p[$i], $i === 8 ? 'Late' : 'Present');

        $a = $this->snapshot($e);
        $this->assertSame(8, $a['registration']['registered']);
        $this->assertSame(8, $a['attendance']['attended'], 'unique attendees');
        $this->assertSame(100.0, (float) $a['attendance']['attendance_rate']);
        $this->assertSame(12, $a['attendance']['records_by_status']['Present']);
        $this->assertSame(2, $a['attendance']['records_by_status']['Late']);
        $this->assertSame(14, $a['attendance']['record_count']);
        $this->assertSame(6, $a['attendance']['attended_every_session']);
        // Session figures stay per session.
        $this->assertSame([[6, 1, 7], [6, 1, 7]],
            array_map(fn ($s) => [$s['Present'], $s['Late'], $s['attended']], $a['attendance']['sessions']));
    }

    /** One session, both sessions, none - the rate counts people, never records. */
    public function test_one_session_both_sessions_and_no_session(): void
    {
        $owner = $this->user('own2', ['Organizer'], 'Faculty');
        $e = $this->event($owner, 'Mixed attendance');
        [$both, $one, $none] = [$this->user('both'), $this->user('one'), $this->user('none')];
        foreach ([$both, $one, $none] as $u) $this->register($e, $u);
        $d1 = $this->makeSession($e, 'Day 1', 3); $d2 = $this->makeSession($e, 'Day 2', 2);
        $this->mark($d1, $both, 'Present'); $this->mark($d2, $both, 'Present'); $this->mark($d1, $one, 'Late');

        $a = $this->snapshot($e)['attendance'];
        $this->assertSame(2, $a['attended']);
        $this->assertSame(3, $a['record_count']);
        $this->assertSame(1, $a['registered_without_record']);
        $this->assertSame(66.7, (float) $a['attendance_rate']);
        $this->assertSame(1, $a['attended_every_session']);
    }

    // ------------------------------------------------------------ surveys

    public function test_survey_is_not_applicable_when_none_was_opened(): void
    {
        $owner = $this->user('own3', ['Organizer'], 'Faculty');
        $e = $this->event($owner, 'No survey');
        $this->assertFalse($this->snapshot($e)['survey']['applicable']);

        // A Draft survey was never shown to anyone: still N/A.
        Survey::create(['event_id' => $e->event_id, 'title' => 'Draft', 'opening_datetime' => now()->subDay(),
            'closing_datetime' => now()->addDay(), 'anonymous_mode' => false, 'survey_status' => 'Draft']);
        $s = $this->snapshot($e)['survey'];
        $this->assertFalse($s['applicable']);
        $this->assertStringContainsString('No evaluation survey was opened', $s['reason']);
    }

    public function test_an_opened_survey_with_no_submissions_reports_no_ratings(): void
    {
        $owner = $this->user('own4', ['Organizer'], 'Faculty');
        $e = $this->event($owner, 'Silent survey');
        $survey = Survey::create(['event_id' => $e->event_id, 'title' => 'Eval', 'opening_datetime' => now()->subDay(),
            'closing_datetime' => now()->addDay(), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        SurveyQuestion::create(['survey_id' => $survey->survey_id, 'question_text' => 'Overall',
            'question_type' => 'Rating', 'rating_scale' => 5, 'display_order' => 1]);

        $s = $this->snapshot($e)['survey'];
        $this->assertTrue($s['applicable']);
        $this->assertSame(0, $s['response_count']);
        $this->assertNull($s['overall_rating'], 'no rating is computed from nothing');
        $this->assertNull($s['questions'][0]['average']);
        $this->assertSame(0, $s['questions'][0]['response_count']);
        $this->assertStringContainsString('received no responses', $s['note']);
    }

    public function test_submitted_responses_are_counted_and_blank_optional_answers_are_not(): void
    {
        $owner = $this->user('own5', ['Organizer'], 'Faculty');
        $e = $this->event($owner, 'Answered survey', ['enable_registration' => false, 'enable_attendance' => false]);
        $survey = Survey::create(['event_id' => $e->event_id, 'title' => 'Eval', 'opening_datetime' => now()->subDay(),
            'closing_datetime' => now()->addDay(), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        $rating = SurveyQuestion::create(['survey_id' => $survey->survey_id, 'question_text' => 'Overall',
            'question_type' => 'Rating', 'rating_scale' => 5, 'display_order' => 1, 'is_required' => true]);
        $comment = SurveyQuestion::create(['survey_id' => $survey->survey_id, 'question_text' => 'Comments',
            'question_type' => 'ShortText', 'display_order' => 2, 'is_required' => false]);
        $svc = app(SurveyService::class);
        $a = $this->user('ra'); $b = $this->user('rb');
        foreach ([[$a, 4, 'Good'], [$b, 5, '']] as [$u, $r, $t]) {
            $answers = [['question_id' => $rating->question_id, 'rating_value' => $r],
                        ['question_id' => $comment->question_id, 'answer_text' => $t]];
            $svc->assertAnswersAcceptable($survey, $answers);
            $svc->submitResponse($survey, $u->user_id, null, $answers);
        }

        $s = $this->snapshot($e)['survey'];
        $this->assertSame(2, $s['response_count']);
        $this->assertSame(4.5, (float) $s['overall_rating']['average']);
        $byQ = collect($s['questions'])->keyBy('question');
        $this->assertSame(2, $byQ['Overall']['response_count']);
        $this->assertSame(1, $byQ['Comments']['response_count'], 'the blank comment is not a response');
        $this->assertSame(1, $byQ['Comments']['text_response_count']);
    }

    public function test_a_required_question_answered_blank_is_refused(): void
    {
        $owner = $this->user('own6', ['Organizer'], 'Faculty');
        $e = $this->event($owner, 'Required');
        $survey = Survey::create(['event_id' => $e->event_id, 'title' => 'Eval', 'opening_datetime' => now()->subDay(),
            'closing_datetime' => now()->addDay(), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        $q = SurveyQuestion::create(['survey_id' => $survey->survey_id, 'question_text' => 'Overall',
            'question_type' => 'Rating', 'rating_scale' => 5, 'display_order' => 1, 'is_required' => true]);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);
        app(SurveyService::class)->assertAnswersAcceptable($survey, [['question_id' => $q->question_id, 'rating_value' => null]]);
    }

    // ------------------------------------------------------------ isolation

    public function test_two_events_never_share_attendance_survey_or_report_figures(): void
    {
        $owner = $this->user('own7', ['Organizer'], 'Faculty');
        $A = $this->event($owner, 'Event A');
        $B = $this->event($owner, 'Event B', ['start_datetime' => now()->subDays(6)->setTime(8, 0),
                                               'end_datetime' => now()->subDays(6)->setTime(17, 0)]);
        $pa = [$this->user('a1'), $this->user('a2'), $this->user('a3')];
        $pb = [$this->user('b1')];
        foreach ($pa as $u) $this->register($A, $u);
        foreach ($pb as $u) $this->register($B, $u);
        $sa = $this->makeSession($A, 'A1', 3); $sb = $this->makeSession($B, 'B1', 6);
        foreach ($pa as $u) $this->mark($sa, $u, 'Present');
        $this->mark($sb, $pb[0], 'Late');

        $svA = Survey::create(['event_id' => $A->event_id, 'title' => 'A eval', 'opening_datetime' => now()->subDays(3),
            'closing_datetime' => now()->addDay(), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        $qA = SurveyQuestion::create(['survey_id' => $svA->survey_id, 'question_text' => 'A overall',
            'question_type' => 'Rating', 'rating_scale' => 5, 'display_order' => 1]);
        $svB = Survey::create(['event_id' => $B->event_id, 'title' => 'B eval', 'opening_datetime' => now()->subDays(6),
            'closing_datetime' => now()->addDay(), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        $qB = SurveyQuestion::create(['survey_id' => $svB->survey_id, 'question_text' => 'B overall',
            'question_type' => 'Rating', 'rating_scale' => 5, 'display_order' => 1]);
        $svc = app(SurveyService::class);
        $svc->submitResponse($svA, $pa[0]->user_id, null, [['question_id' => $qA->question_id, 'rating_value' => 2]]);
        $svc->submitResponse($svB, $pb[0]->user_id, null, [['question_id' => $qB->question_id, 'rating_value' => 5]]);

        // An answer to B naming A's question is refused, so it can never land in A's results.
        try {
            $svc->assertAnswersAcceptable($svB, [['question_id' => $qA->question_id, 'rating_value' => 1]]);
            $this->fail('A foreign question must be refused.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $ex) {
            $this->assertSame('QUESTION_NOT_IN_SURVEY', json_decode($ex->getResponse()->getContent(), true)['error']['code']);
        }
        // Even a stray row is scoped out of the other survey's results.
        SurveyAnswer::create(['survey_id' => $svB->survey_id, 'question_id' => $qA->question_id, 'rating_value' => 1,
            'answer_group' => 'stray', 'created_at' => now()]);

        $a = $this->snapshot($A); $b = $this->snapshot($B);
        $this->assertSame(['Event A', 3, 3, 3, 1], [$a['event']['title'], $a['registration']['registered'],
            $a['attendance']['attended'], $a['attendance']['record_count'], $a['survey']['response_count']]);
        $this->assertSame(['Event B', 1, 1, 1, 1], [$b['event']['title'], $b['registration']['registered'],
            $b['attendance']['attended'], $b['attendance']['record_count'], $b['survey']['response_count']]);
        $this->assertSame(['A1'], array_column($a['attendance']['sessions'], 'session_name'));
        $this->assertSame(['B1'], array_column($b['attendance']['sessions'], 'session_name'));
        $this->assertSame(2.0, (float) $a['survey']['questions'][0]['average'], 'A\'s question ignores the stray row filed under B');
        $this->assertSame(1, $a['survey']['questions'][0]['response_count']);
        $this->assertSame(5.0, (float) $b['survey']['questions'][0]['average']);

        // Through the HTTP report endpoints too.
        foreach ([[$A, 'Event A', 3], [$B, 'Event B', 1]] as [$ev, $title, $attended]) {
            $id = $this->actingAs($owner, 'sanctum')->postJson("/api/v1/events/{$ev->event_id}/report")
                ->assertStatus(201)->json('data.report_id');
            $this->actingAs($owner, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk()
                ->assertJsonPath('data.analytics.event.title', $title)
                ->assertJsonPath('data.analytics.attendance.attended', $attended);
        }
    }
}
