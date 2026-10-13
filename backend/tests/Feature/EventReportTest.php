<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCollaborator, CollaboratorType, EventRegistration,
                AttendanceSession, AttendanceRecord, Survey, SurveyQuestion, EventReport, ReportVersion, ReportExport};
use App\Events\AttendanceUpdated;
use App\Services\{SurveyService, QrTokenService};
use App\Services\Reporting\{GeminiNarrativeService, ReportPdfService};
use Illuminate\Support\Facades\{Hash, Http, Event as EventBus};
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\ConnectionException;

/**
 * SPRINT 4 — event reports.
 *
 *   REPORT DATA      counted from registrations, attendance and survey records
 *   GEMINI           structured facts in, a DRAFT version out; failures write nothing
 *   ORGANIZER        edits saved as versions; only a saved version can be approved
 *   LIBRARY/ACCESS   owner, collaborator, unrelated organizer, participant
 *   PDF / ARCHIVE    the approved wording, retrievable, authorized
 *   REALTIME         attendance still works when broadcasting is broken
 *
 * The Google Gemini API is never called for real here: Http::fake stands in for
 * it, and the tests assert exactly what EUnify sent.
 */
class EventReportTest extends TestCase
{
    use UsesEunifySchema;

    private const GEMINI = 'generativelanguage.googleapis.com/*';

    protected function setUp(): void
    {
        parent::setUp();
        config(['eunify.gemini.api_key' => 'test-key-not-real', 'eunify.gemini.model' => 'gemini-test']);
        $this->useBroadcaster(['broadcasting.default' => 'null']);
    }

    /**
     * Switch the broadcaster FOR THIS TEST, and register routes/channels.php on it.
     *
     * The application registers its channel callbacks once, at boot, on the
     * driver BROADCAST_CONNECTION named then (e.g. Reverb, from a developer's
     * .env). Changing broadcasting.default or the Reverb credentials afterwards
     * makes the manager resolve a different (or a cached, stale) broadcaster:
     * one with no channels registered, or one still signing with the .env key.
     * Forgetting the cached drivers and re-registering the SAME channels.php
     * gives the test the configuration it declares, whatever .env says. Nothing
     * here adds or widens a channel.
     */
    private function useBroadcaster(array $config): void
    {
        config($config);
        \Illuminate\Support\Facades\Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    // ---------------------------------------------------------------- fixtures

    private function user(string $email, array $roles, string $type = 'Faculty'): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => ucfirst(strtok($email, '@')), 'email' => $email,
            $type === 'Student' ? 'student_number' : 'employee_number' => 'N' . substr(md5($email), 0, 7),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, array $over = []): Event
    {
        // A data provider cannot build Carbon instances, so relative strings
        // like '+2 days' are resolved here.
        foreach (['start_datetime', 'end_datetime'] as $k) {
            if (isset($over[$k]) && is_string($over[$k]) && str_contains($over[$k], ' ')) {
                $over[$k] = now()->modify($over[$k]);
            }
        }

        return Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Research Colloquium', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'University Auditorium',
            'start_datetime' => now()->subDays(2), 'end_datetime' => now()->subDays(2)->addHours(6),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => now()->subDays(5),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => true,
        ], $over));
    }

    private function makeAttendanceSession(Event $e, string $name, int $hourOffset = 0): AttendanceSession
    {
        return AttendanceSession::create([
            'event_id' => $e->event_id, 'session_name' => $name,
            'session_start' => $e->start_datetime->copy()->addHours($hourOffset),
            'session_end'   => $e->start_datetime->copy()->addHours($hourOffset + 2),
            'grace_minutes' => 15, 'require_geofence' => false, 'qr_rotation_seconds' => 60,
            'session_status' => 'Closed',
        ]);
    }

    private function register(Event $e, User $u): void
    {
        EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $u->user_id,
            'registration_status' => 'Registered', 'registered_at' => now()->subDays(3)]);
    }

    private function mark(AttendanceSession $s, User $u, string $status): void
    {
        AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $u->user_id,
            'attendance_method' => 'Manual', 'attendance_status' => $status, 'check_in_time' => $s->session_start]);
    }

    private function collaborate(Event $e, User $u, string $status = 'Accepted', bool $canEdit = false): void
    {
        EventCollaborator::create([
            'event_id' => $e->event_id, 'user_id' => $u->user_id,
            'collaborator_type_id' => CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer'])->collaborator_type_id,
            'invitation_status' => $status, 'invited_by' => $e->organizer_id, 'can_edit_event' => $canEdit,
        ]);
    }

    /**
     * 5 registered; Morning: A Present, B Late, C Absent; Afternoon: A Absent,
     * D Excused, W (walk-in, not registered) Present. E registered, no record.
     * Survey: 2 responses, ratings 4 and 5 on a 1-5 question.
     */
    private function scenario(): array
    {
        $owner = $this->user('owner.rpt@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($owner);
        [$a, $b, $c, $d, $x, $w] = array_map(fn ($n) => $this->user("p{$n}.rpt@mseuf.edu.ph", ['Participant'], 'Student'),
                                              ['a', 'b', 'c', 'd', 'e', 'w']);
        foreach ([$a, $b, $c, $d, $x] as $u) $this->register($e, $u);

        $am = $this->makeAttendanceSession($e, 'Morning', 0);
        $pm = $this->makeAttendanceSession($e, 'Afternoon', 3);
        $this->mark($am, $a, 'Present'); $this->mark($am, $b, 'Late'); $this->mark($am, $c, 'Absent');
        $this->mark($pm, $a, 'Absent');  $this->mark($pm, $d, 'Excused'); $this->mark($pm, $w, 'Present');

        $survey = Survey::create(['event_id' => $e->event_id, 'title' => 'Evaluation',
            'opening_datetime' => now()->subDays(2), 'closing_datetime' => now()->addDay(),
            'anonymous_mode' => true, 'survey_status' => 'Open']);
        $q = SurveyQuestion::create(['survey_id' => $survey->survey_id, 'question_text' => 'Overall',
            'question_type' => 'Rating', 'rating_scale' => 5, 'display_order' => 1]);
        $svc = app(SurveyService::class);
        $svc->submitResponse($survey, $a->user_id, null, [['question_id' => $q->question_id, 'rating_value' => 4]]);
        $svc->submitResponse($survey, $b->user_id, null, [['question_id' => $q->question_id, 'rating_value' => 5]]);

        return compact('owner', 'e', 'a');
    }

    private function fakeGemini(string $text = 'Of the 5 registered participants, 3 attended.'): void
    {
        Http::fake([self::GEMINI => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
        ])]);
    }

    private function startReport(User $u, Event $e): int
    {
        return $this->actingAs($u, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")
            ->assertStatus(201)->json('data.report_id');
    }

    // ---------------------------------------------------------------- report data

    public function test_the_report_counts_registration_attendance_and_survey_from_the_records(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);

        $a = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk()->json('data.analytics');

        $this->assertSame(5, $a['registration']['registered']);
        $this->assertSame(['Present' => 2, 'Late' => 1, 'Absent' => 2, 'Excused' => 1], $a['attendance']['records_by_status']);
        // Distinct people Present/Late: A (multi-session: Present then Absent), B, W.
        $this->assertSame(3, $a['attendance']['attended']);
        // Rate is over REGISTERED people: A and B of 5 = 40.0 (the walk-in is not counted).
        $this->assertSame(2, $a['attendance']['registered_attended']);
        $this->assertEquals(40.0, $a['attendance']['attendance_rate']);
        $this->assertSame(2, $a['attendance']['session_count']);
        $this->assertSame(2, $a['survey']['response_count']);
        $this->assertEquals(4.5, $a['survey']['questions'][0]['average']);
        $this->assertSame('4.5 / 5', $a['survey']['overall_rating']['label']);
    }

    public function test_metrics_that_do_not_apply_are_marked_not_applicable_not_zero(): void
    {
        $o = $this->user('owner2.rpt@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, ['enable_registration' => false, 'enable_attendance' => false, 'enable_surveys' => false]);
        $id = $this->startReport($o, $e);

        $a = $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->json('data.analytics');
        $this->assertFalse($a['registration']['applicable']);
        $this->assertNull($a['registration']['registered']);
        $this->assertFalse($a['attendance']['applicable']);
        $this->assertFalse($a['survey']['applicable']);
    }

    // ------------------------------------------------ a report is for a FINISHED event

    /**
     * @dataProvider unfinishedEvents
     *
     * A report summarises what happened, so it cannot be started - or drafted -
     * before the event is over. Enforced on the SERVER: the request is refused
     * whatever the client offers, and no Gemini call is made.
     */
    public function test_an_unfinished_event_cannot_have_a_report(array $over, string $why): void
    {
        $o = $this->user('own.' . md5($why) . '@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, $over);
        Http::fake();

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")
            ->assertStatus(422)->assertJsonPath('error.code', 'REPORT_EVENT_NOT_FINISHED');

        $this->assertDatabaseMissing('event_reports', ['event_id' => $e->event_id]);
        Http::assertNothingSent();

        // The event's own Narrative Report tab says why, and offers nothing.
        $this->actingAs($o, 'sanctum')->getJson("/api/v1/events/{$e->event_id}/report")->assertOk()
            ->assertJsonPath('data.can_create', false)
            ->assertJsonPath('data.report', null);
        $this->assertNotNull($this->actingAs($o, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/report")->json('data.blocked_reason'));
    }

    public static function unfinishedEvents(): array
    {
        return [
            'upcoming'  => [['event_status' => 'Published', 'start_datetime' => '+2 days', 'end_datetime' => '+3 days'], 'upcoming'],
            'ongoing'   => [['event_status' => 'Ongoing', 'start_datetime' => '-1 hours', 'end_datetime' => '+3 hours'], 'ongoing'],
            'on hold'   => [['event_status' => 'On-Hold'], 'onhold'],
            'cancelled' => [['event_status' => 'Cancelled'], 'cancelled'],
            'draft'     => [['event_status' => 'Draft', 'published_at' => null], 'draftevent'],
        ];
    }

    public function test_a_finished_event_can_have_a_report_even_if_its_status_lags(): void
    {
        $o = $this->user('owner3.rpt@mseuf.edu.ph', ['Organizer']);
        // Still stored as Ongoing, but it ended an hour ago - the same
        // end_datetime rule the rest of EUnify reads.
        $e = $this->event($o, ['event_status' => 'Ongoing',
            'start_datetime' => now()->subHours(5), 'end_datetime' => now()->subHour()]);

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->assertStatus(201);

        // A Completed event is not blocked - asked by ITS OWN organizer. The
        // test used to ask as $o, who does not own it, and viewReport rightly
        // refused (403); that refusal is now asserted explicitly.
        $owner3b = $this->user('owner3b.rpt@mseuf.edu.ph', ['Organizer']);
        $completed = $this->event($owner3b, ['event_status' => 'Completed']);
        $this->actingAs($owner3b, 'sanctum')->getJson("/api/v1/events/{$completed->event_id}/report")
            ->assertOk()->assertJsonPath('data.blocked_reason', null);
        $this->actingAs($o, 'sanctum')->getJson("/api/v1/events/{$completed->event_id}/report")
            ->assertForbidden();
    }

    public function test_an_event_cancelled_after_the_report_started_cannot_be_drafted_for(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $e->forceFill(['event_status' => 'Cancelled'])->save();
        Http::fake();

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
            ->assertStatus(422)->assertJsonPath('error.code', 'REPORT_EVENT_NOT_FINISHED');
        Http::assertNothingSent();
    }

    /** The event's tab carries the whole workspace payload in one request. */
    public function test_the_event_endpoint_returns_that_events_report(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Text.']);

        $this->actingAs($o, 'sanctum')->getJson("/api/v1/events/{$e->event_id}/report")->assertOk()
            ->assertJsonPath('data.report.report_id', $id)
            ->assertJsonPath('data.report.event.event_id', $e->event_id)
            ->assertJsonPath('data.report.current.narrative', 'Text.')
            ->assertJsonPath('data.can_create', false)
            ->assertJsonStructure(['data' => ['report' => ['analytics', 'versions', 'permissions']]]);
    }

    // ---------------------------------------------------------------- gemini

    public function test_gemini_receives_the_structured_facts_and_the_key_only_in_a_header(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->fakeGemini();

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        Http::assertSent(function (HttpRequest $req) {
            $body = $req->data();
            $facts = $body['contents'][0]['parts'][0]['text'];
            return str_contains($req->url(), '/models/gemini-test:generateContent')
                && ! str_contains($req->url(), 'test-key-not-real')                 // not in the URL
                && $req->header('x-goog-api-key') === ['test-key-not-real']
                && str_contains($facts, '"registered": 5')
                && str_contains($facts, '"attendance_rate": 40')
                && ! str_contains($facts, 'owner.rpt')                              // no personal data
                && isset($body['systemInstruction']);
        });
    }

    /**
     * THE REQUEST SHAPE FOR GEMINI 3.x.
     *
     * EUnify's own system instruction on every call; the model's default
     * sampling left alone; a low thinking level for factual summarisation; and
     * a high output ceiling so a complete narrative is never cut off by our own
     * limit. None of this comes from the client.
     */
    public function test_the_request_uses_gemini_3x_settings_and_eunifys_instruction(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->fakeGemini();

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        Http::assertSent(function (HttpRequest $req) {
            $body = $req->data();
            $cfg  = $body['generationConfig'];
            $instruction = $body['systemInstruction']['parts'][0]['text'];

            return str_contains($instruction, "EUnify's AI-assisted narrative reporting assistant")
                && str_contains($instruction, 'Do not invent or estimate numbers')
                // Figures are EUnify's: the model writes prose sections, as JSON.
                && str_contains($instruction, 'Write NO digits')
                && $cfg['responseMimeType'] === 'application/json'
                && isset($cfg['responseSchema']['properties']['overview'])
                // The model's own defaults: nothing forced.
                && ! array_key_exists('temperature', $cfg)
                && ! array_key_exists('topP', $cfg) && ! array_key_exists('topK', $cfg)
                && ! array_key_exists('top_p', $cfg) && ! array_key_exists('top_k', $cfg)
                // No thinking configuration by default: the model's own default.
                && ! array_key_exists('thinkingLevel', $cfg)
                && ! array_key_exists('thinking_level', $cfg)
                && ! array_key_exists('thinkingConfig', $cfg)
                && ! array_key_exists('thinkingBudget', $cfg)
                && $cfg['maxOutputTokens'] === 8000;
        });
    }

    /**
     * THE EXACT generationConfig SENT, by default and with a thinking level.
     *
     * Google's GenerateContent REST schema has no generationConfig.thinkingLevel;
     * a thinking level belongs in generationConfig.thinkingConfig.thinkingLevel.
     * By default none is sent, so the configured model uses its own default.
     */
    public function test_the_outgoing_generation_config_is_exactly_the_documented_shape(): void
    {
        config(['eunify.gemini.model' => 'gemini-3.8-flash', 'eunify.gemini.thinking_level' => '']);
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->fakeGemini();
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        $sent = [];
        Http::assertSent(function (HttpRequest $req) use (&$sent) { $sent[] = $req; return true; });
        $this->assertCount(1, $sent, 'one request - nothing rejected, nothing retried');
        $this->assertStringContainsString('/v1beta/models/gemini-3.8-flash:generateContent', $sent[0]->url(), 'the configured model is used');
        $this->assertSame(['systemInstruction', 'contents', 'generationConfig'], array_keys($sent[0]->data()));
        $this->assertSame([
            'maxOutputTokens'  => 8000,
            'responseMimeType' => 'application/json',
            'responseSchema'   => GeminiNarrativeService::PROSE_SCHEMA,
        ], $sent[0]->data()['generationConfig']);
        $raw = $sent[0]->body();
        foreach (['thinkingLevel', 'thinking_level', 'thinkingConfig', 'temperature', 'topP', 'topK'] as $absent) {
            $this->assertStringNotContainsString('"' . $absent . '"', $raw);
        }

        // With a level configured, it is nested where the schema puts it.
        $body = GeminiNarrativeService::requestBody(['x' => 1], 'low', 8000);
        $this->assertSame([
            'maxOutputTokens'  => 8000,
            'thinkingConfig'   => ['thinkingLevel' => 'low'],
            'responseMimeType' => 'application/json',
            'responseSchema'   => GeminiNarrativeService::PROSE_SCHEMA,
        ], $body['generationConfig']);
        $this->assertArrayNotHasKey('thinkingLevel', $body['generationConfig']);
        $this->assertStringContainsString('"generationConfig":{"maxOutputTokens":8000,"thinkingConfig":{"thinkingLevel":"low"}',
            json_encode($body));
        // 'none' / 'default' / '' all mean: send nothing.
        foreach (['none', 'default', '', '  '] as $off) $this->assertNull(GeminiNarrativeService::cleanLevel($off));
    }

    /** A full-length draft is stored whole, with no truncation warning. */
    public function test_a_long_narrative_is_not_truncated_by_our_own_ceiling(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);

        $long = implode("\n\n", array_fill(0, 5,
            str_repeat('The colloquium proceeded as recorded in EUnify. ', 14)));
        $this->fakeGemini($long);

        $res = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        $stored = ReportVersion::where('report_id', $id)->first()->narrative();
        // The model's prose is kept whole, followed by EUnify's figure paragraphs.
        $this->assertSame(70, substr_count($stored, 'The colloquium proceeded as recorded in EUnify.'));
        $this->assertStringStartsWith('The colloquium proceeded as recorded in EUnify.', $stored);
        $this->assertGreaterThan(400, str_word_count($stored));
        $this->assertGreaterThanOrEqual(5, count(preg_split("/\n\s*\n/", $stored)));
        // The warnings ride inside the standard success envelope, as data.warnings
        // - which is where both web clients read them.
        $this->assertSame([], $res->json('data.warnings'));
    }

    /** A model that does not accept thinking_level still produces a draft. */
    public function test_a_model_without_thinking_level_is_retried_once_without_it(): void
    {
        config(['eunify.gemini.thinking_level' => 'low']);       // only sent when configured
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);

        $calls = 0;
        Http::fake([self::GEMINI => function () use (&$calls) {
            return ++$calls === 1
                ? Http::response(['error' => ['message' => 'Invalid JSON payload received. Unknown name "thinking_config" at \'generation_config\'',
                                              'status' => 'INVALID_ARGUMENT']], 400)
                : Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Draft without thinking level.']]],
                                                    'finishReason' => 'STOP']]]);
        }]);

        $draft = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201)
            ->json('data.current.narrative');
        $this->assertStringStartsWith('Draft without thinking level.', $draft);

        $this->assertSame(2, $calls);
        $sent = [];
        Http::assertSent(function (HttpRequest $req) use (&$sent) { $sent[] = $req->data(); return true; });
        $this->assertSame(['thinkingLevel' => 'low'], $sent[0]['generationConfig']['thinkingConfig']);
        $this->assertArrayNotHasKey('thinkingLevel', $sent[0]['generationConfig']);
        $this->assertArrayNotHasKey('thinkingConfig', $sent[1]['generationConfig']);
        $this->assertArrayNotHasKey('thinkingLevel', $sent[1]['generationConfig']);
        $this->assertSame('application/json', $sent[1]['generationConfig']['responseMimeType'], 'the schema is kept');
        $this->assertSame(8000, $sent[1]['generationConfig']['maxOutputTokens']);
    }

    /** Any other 400 is NOT retried - it is reported. */
    public function test_an_unrelated_rejection_is_not_retried(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);

        $calls = 0;
        Http::fake([self::GEMINI => function () use (&$calls) {
            $calls++;
            return Http::response(['error' => ['message' => 'API key not valid', 'status' => 'INVALID_ARGUMENT']], 400);
        }]);

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
            ->assertJsonPath('error.code', 'AI_REQUEST_REJECTED');
        $this->assertSame(1, $calls);
        $this->assertSame(0, ReportVersion::where('report_id', $id)->count());
    }

    public function test_the_generated_narrative_is_stored_as_an_unreviewed_draft_version(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->fakeGemini('Attendance reached 85%.');

        $res = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        $res->assertJsonPath('data.report_status', 'Draft')
            ->assertJsonPath('data.current.source', 'AIGenerated');
        // The model's unsupported figure never reaches the draft; EUnify's does.
        $draft = $res->json('data.current.narrative');
        $this->assertStringNotContainsString('85', $draft);
        $this->assertStringContainsString('an attendance rate of 40%', $draft);
        $this->assertSame([], $res->json('data.warnings'), 'no figure diagnostics are shown');
        $this->assertArrayNotHasKey('ungrounded_numbers', $res->json('data.current.ai'));
        // The key is never in a response.
        $this->assertStringNotContainsString('test-key-not-real', $res->getContent());
        $res->assertJsonPath('data.ai_available', true);
    }

    public function test_an_ai_draft_can_never_be_finalized_as_is(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->fakeGemini();
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")
            ->assertStatus(422)->assertJsonPath('error.code', 'NARRATIVE_NOT_REVIEWED');
        $this->assertSame('Draft', EventReport::find($id)->report_status);
    }

    public function test_organizer_edit_is_saved_and_is_what_gets_approved(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->fakeGemini('AI wording.');
        $aiVersion = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->json('data.current.version_id');

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'My corrected wording.', 'base_version_id' => $aiVersion])
            ->assertStatus(201)
            ->assertJsonPath('data.current.source', 'HumanEdited')
            ->assertJsonPath('data.current.narrative', 'My corrected wording.');

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")
            ->assertOk()->assertJsonPath('data.report_status', 'Finalized')
            ->assertJsonPath('data.current.narrative', 'My corrected wording.');

        // The AI draft still exists, untouched, in the history.
        $this->assertStringStartsWith('AI wording.', ReportVersion::find($aiVersion)->narrative());
    }

    public function test_regenerating_never_destroys_the_saved_organizer_version(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $saved = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'Written by hand.', 'base_version_id' => null])->json('data.current.version_id');

        $this->fakeGemini('A new AI draft.');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
            ->assertStatus(201)->assertJsonPath('data.current.version_number', 2);

        $this->assertSame('Written by hand.', ReportVersion::find($saved)->narrative());

        // And it can be brought back, as a new version.
        $current = EventReport::find($id)->current_version_id;
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions/{$saved}/restore",
            ['base_version_id' => $current])
            ->assertStatus(201)->assertJsonPath('data.current.narrative', 'Written by hand.')
            ->assertJsonPath('data.current.version_number', 3);
    }

    public function test_an_approved_report_is_locked_until_explicitly_reopened(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Final.']);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();

        $this->fakeGemini();
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
            ->assertStatus(409)->assertJsonPath('error.code', 'REPORT_LOCKED');
        Http::assertNothingSent();
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'Sneaky edit.', 'base_version_id' => EventReport::find($id)->current_version_id])
            ->assertStatus(409);

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/reopen")
            ->assertOk()->assertJsonPath('data.report_status', 'Draft');
    }

    public function test_a_save_over_a_newer_version_is_refused_not_merged(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $v1 = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'One.'])
            ->json('data.current.version_id');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'Two.', 'base_version_id' => $v1])->assertStatus(201);

        // A stale editor still based on v1.
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'Stale.', 'base_version_id' => $v1])
            ->assertStatus(409)->assertJsonPath('error.code', 'VERSION_CONFLICT');
        $this->assertSame('Two.', EventReport::find($id)->currentVersion->narrative());
    }

    /** @dataProvider geminiFailures */
    public function test_a_gemini_failure_writes_nothing_and_keeps_existing_text(int $status, array $body, string $code): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Keep me.']);

        Http::fake([self::GEMINI => Http::response($body, $status)]);

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
            ->assertJsonPath('success', false)->assertJsonPath('error.code', $code);

        $this->assertSame(1, ReportVersion::where('report_id', $id)->count());
        $this->assertSame('Keep me.', EventReport::find($id)->currentVersion->narrative());
    }

    public static function geminiFailures(): array
    {
        return [
            'quota'     => [429, ['error' => ['message' => 'quota']], 'AI_QUOTA_EXCEEDED'],
            'down'      => [503, ['error' => ['message' => 'down']], 'AI_UNAVAILABLE'],
            'bad key'   => [403, ['error' => ['message' => 'key']], 'AI_NOT_AUTHORIZED'],
            'blocked'   => [200, ['promptFeedback' => ['blockReason' => 'OTHER']], 'AI_BLOCKED'],
            'malformed' => [200, ['candidates' => []], 'AI_MALFORMED_RESPONSE'],
        ];
    }

    public function test_without_a_key_reporting_still_works_by_hand(): void
    {
        config(['eunify.gemini.api_key' => null]);
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        Http::fake();

        $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertJsonPath('data.ai_available', false);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
            ->assertStatus(503)->assertJsonPath('error.code', 'AI_NOT_CONFIGURED');
        Http::assertNothingSent();

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Hand-written.'])
            ->assertStatus(201);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
    }

    // ---------------------------------------------------------------- library / access

    public function test_the_library_lists_reports_with_their_event_version_and_status(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'v1']);

        $row = collect($this->actingAs($o, 'sanctum')->getJson('/api/v1/reports')->assertOk()->json('data'))
            ->firstWhere('report_id', $id);
        $this->assertSame($e->event_id, $row['event']['event_id']);
        $this->assertSame('Draft', $row['report_status']);
        $this->assertSame(1, $row['current_version']['version_number']);
        $this->assertNotNull($row['updated_at']);

        // The event no longer appears among events awaiting a report.
        $this->assertNotContains($e->event_id,
            array_column($this->actingAs($o, 'sanctum')->getJson('/api/v1/reports/candidates')->json('data'), 'event_id'));
    }

    public function test_collaborators_follow_their_permissions(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Owner text.']);

        $viewer = $this->user('viewer.rpt@mseuf.edu.ph', ['Organizer']);
        $editor = $this->user('editor.rpt@mseuf.edu.ph', ['Organizer']);
        $pending = $this->user('pending.rpt@mseuf.edu.ph', ['Organizer']);
        $this->collaborate($e, $viewer, 'Accepted', false);
        $this->collaborate($e, $editor, 'Accepted', true);
        $this->collaborate($e, $pending, 'Pending', true);

        // Accepted collaborator (no edit right): reads, cannot write.
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk()
            ->assertJsonPath('data.permissions.can_manage', false);
        $this->actingAs($viewer, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'x'])->assertStatus(403);

        // Collaborator with can_edit_event: writes, but cannot approve - the organizer has the final say.
        $current = EventReport::find($id)->current_version_id;
        $this->actingAs($editor, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'Collaborator edit.', 'base_version_id' => $current])->assertStatus(201);
        $this->actingAs($editor, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertStatus(403);

        // A pending invitation grants nothing here.
        $this->actingAs($pending, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertStatus(403);
        $this->assertNotContains($id, array_column(
            $this->actingAs($pending, 'sanctum')->getJson('/api/v1/reports')->json('data'), 'report_id'));
    }

    /**
     * The report LIBRARY is a staff screen; per-event reports stay per-event.
     *
     * A Participant-only account is refused the library and the candidate list
     * (they used to get 200 with an empty list). An organizer with no reports
     * still gets an empty library, and an accepted collaborator who holds only
     * the Participant role still opens the report of the event they help run -
     * that access is decided by viewReport, not by the library's audience.
     */
    public function test_the_report_library_is_staff_only_but_event_reports_stay_per_event(): void
    {
        ['owner' => $o, 'e' => $e, 'a' => $participant] = $this->scenario();
        $id = $this->startReport($o, $e);

        foreach (['/api/v1/reports', '/api/v1/reports/candidates', '/api/v1/reports/ai-diagnostics'] as $url) {
            $this->actingAs($participant, 'sanctum')->getJson($url)
                ->assertForbidden()->assertJsonMissingPath('data');
        }

        $newOrganizer = $this->user('fresh.rpt@mseuf.edu.ph', ['Organizer']);
        $this->actingAs($newOrganizer, 'sanctum')->getJson('/api/v1/reports')->assertOk()->assertJsonPath('data', []);

        $helper = $this->user('helper.rpt@mseuf.edu.ph', ['Participant'], 'Student');
        EventCollaborator::create(['event_id' => $e->event_id, 'user_id' => $helper->user_id,
            'collaborator_type_id' => CollaboratorType::firstOrCreate(['type_name' => 'Co-Organizer'])->collaborator_type_id,
            'invitation_status' => 'Accepted', 'invited_by' => $o->user_id]);
        $this->actingAs($helper, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk();
        $this->actingAs($helper, 'sanctum')->getJson('/api/v1/reports')->assertForbidden();
    }

    public function test_unrelated_organizers_and_participants_cannot_reach_a_report(): void
    {
        ['owner' => $o, 'e' => $e, 'a' => $participant] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Private.']);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize");

        $stranger = $this->user('stranger.rpt@mseuf.edu.ph', ['Organizer']);
        foreach (["/api/v1/reports/{$id}", "/api/v1/reports/{$id}/pdf", "/api/v1/events/{$e->event_id}/report"] as $url) {
            $this->actingAs($stranger, 'sanctum')->getJson($url)->assertStatus(403);
        }
        $this->actingAs($stranger, 'sanctum')->postJson("/api/v1/reports/{$id}/archive")->assertStatus(403);
        $this->assertNotContains($id, array_column(
            $this->actingAs($stranger, 'sanctum')->getJson('/api/v1/reports')->json('data'), 'report_id'));

        // A participant never reaches the staff reporting routes at all.
        $this->actingAs($participant, 'sanctum')->getJson('/api/v1/reports')->assertStatus(403);
        $this->actingAs($participant, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertStatus(403);
    }

    // ---------------------------------------------------------------- pdf / archive

    public function test_pdf_is_only_for_an_approved_report_and_uses_the_organizer_wording(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->fakeGemini('RAW GEMINI TEXT.');
        $ai = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->json('data.current.version_id');

        $this->actingAs($o, 'sanctum')->get("/api/v1/reports/{$id}/pdf")
            ->assertStatus(422)->assertJsonPath('error.code', 'REPORT_NOT_FINALIZED');

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions",
            ['narrative' => 'THE ORGANIZER WORDING.', 'base_version_id' => $ai]);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();

        $res = $this->actingAs($o, 'sanctum')->get("/api/v1/reports/{$id}/pdf")->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertSame(1, ReportExport::where('report_id', $id)->where('file_type', 'PDF')->count());

        // What the PDF is built from: the approved version and its figures.
        $report  = EventReport::find($id);
        $version = $report->currentVersion;
        $html = ReportPdfService::html([
            'report_id' => $id, 'report_status' => $report->report_status,
            'version_number' => $version->version_number, 'version_source' => $version->source,
            'version_saved' => null, 'saved_by' => null, 'had_ai_draft' => true,
            'narrative' => $version->narrative(), 'analytics' => $version->payload()['analytics'],
            'exported_at' => 'now',
        ]);
        $this->assertStringContainsString('THE ORGANIZER WORDING.', $html);
        $this->assertStringNotContainsString('RAW GEMINI TEXT.', $html);
        $this->assertStringContainsString('Research Colloquium', $html);
        $this->assertStringContainsString('Registered participants', $html);
        $this->assertStringContainsString('40%', $html);
    }

    public function test_archived_reports_stay_retrievable_and_protected(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Archived text.']);

        // Only a finalized report can be archived; a past event alone archives nothing.
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/archive")->assertStatus(409);
        $this->assertSame('Draft', EventReport::find($id)->report_status);

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/archive")
            ->assertOk()->assertJsonPath('data.report_status', 'Archived');

        $this->actingAs($o, 'sanctum')->getJson('/api/v1/reports?status=Archived')->assertOk()
            ->assertJsonPath('data.0.report_id', $id);
        $this->actingAs($o, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertOk()
            ->assertJsonPath('data.current.narrative', 'Archived text.')
            ->assertJsonPath('data.analytics_basis', 'saved_with_version');
        $this->actingAs($o, 'sanctum')->get("/api/v1/reports/{$id}/pdf")->assertOk();

        $stranger = $this->user('stranger2.rpt@mseuf.edu.ph', ['Organizer']);
        $this->actingAs($stranger, 'sanctum')->getJson("/api/v1/reports/{$id}")->assertStatus(403);

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/unarchive")
            ->assertOk()->assertJsonPath('data.report_status', 'Finalized');
    }

    // ---------------------------------------------------------------- gemini diagnosis

    /**
     * A CONNECTION THAT NEVER HAPPENED IS NAMED, NOT SWALLOWED.
     *
     * The generic "could not be reached" hid the actual cause - most often a
     * local PHP with no CA bundle. Each cause now has its own code and a next
     * step, and the key never appears in either.
     */
    /** @dataProvider connectionFailures */
    public function test_connection_failures_are_diagnosed(string $curlMessage, string $code, string $hintNeedle): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        Http::fake(fn () => throw new ConnectionException($curlMessage));

        $res = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
            ->assertJsonPath('error.code', $code);

        $this->assertStringContainsStringIgnoringCase($hintNeedle, $res->json('error.details.hint') ?? '');
        $this->assertStringNotContainsString('test-key-not-real', $res->getContent());
        $this->assertSame(0, ReportVersion::where('report_id', $id)->count());
    }

    public static function connectionFailures(): array
    {
        return [
            'missing CA bundle' => ['cURL error 60: SSL certificate problem: unable to get local issuer certificate',
                                    'AI_TLS_ERROR', 'cacert.pem'],
            'dns'               => ['cURL error 6: Could not resolve host: generativelanguage.googleapis.com',
                                    'AI_DNS_ERROR', 'DNS'],
            'timeout'           => ['cURL error 28: Operation timed out after 30000 milliseconds',
                                    'AI_TIMEOUT', 'GEMINI_TIMEOUT'],
            'blocked'           => ['cURL error 56: CONNECT tunnel failed, connection refused by proxy',
                                    'AI_NETWORK_BLOCKED', 'firewall'],
        ];
    }

    public function test_a_retired_model_names_the_models_the_key_can_use(): void
    {
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => [
                ['name' => 'models/gemini-3.5-flash', 'supportedGenerationMethods' => ['generateContent']],
                ['name' => 'models/gemini-3.5-pro',   'supportedGenerationMethods' => ['generateContent']],
            ]]),
            'generativelanguage.googleapis.com/v1beta/models/*' => Http::response([
                'error' => ['message' => 'models/gemini-test is not found', 'status' => 'NOT_FOUND']], 404),
        ]);

        $res = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
            ->assertJsonPath('error.code', 'AI_MODEL_UNAVAILABLE');
        $this->assertStringContainsString('gemini-3.5-flash', $res->json('error.details.hint'));
    }

    public function test_auto_model_asks_google_which_model_to_use(): void
    {
        config(['eunify.gemini.model' => 'auto']);
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => [
                ['name' => 'models/gemini-3.5-pro',        'supportedGenerationMethods' => ['generateContent']],
                ['name' => 'models/gemini-3.5-flash-lite', 'supportedGenerationMethods' => ['generateContent']],
                ['name' => 'models/text-embedding-004',    'supportedGenerationMethods' => ['embedContent']],
            ]]),
            'generativelanguage.googleapis.com/v1beta/models/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Draft.']]], 'finishReason' => 'STOP']]]),
        ]);

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201)
            ->assertJsonPath('data.current.ai.model', 'gemini-3.5-flash-lite');   // preferred, and it supports generateContent
    }

    public function test_the_diagnostics_endpoint_helps_without_revealing_the_key(): void
    {
        ['owner' => $o, 'a' => $participant] = $this->scenario();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [
            ['name' => 'models/gemini-3.5-flash', 'supportedGenerationMethods' => ['generateContent']]]])]);

        $res = $this->actingAs($o, 'sanctum')->getJson('/api/v1/reports/ai-diagnostics')->assertOk()
            ->assertJsonPath('data.key_configured', true)
            ->assertJsonPath('data.reachable', true)
            ->assertJsonPath('data.model', 'gemini-test');

        // Enough to spot a truncated or quoted key; never the key itself.
        $this->assertSame('real', $res->json('data.key_last4'));
        $this->assertStringNotContainsString('test-key-not-real', $res->getContent());

        $this->actingAs($participant, 'sanctum')->getJson('/api/v1/reports/ai-diagnostics')->assertStatus(403);
    }

    public function test_diagnostics_names_a_missing_key_and_a_cached_config(): void
    {
        config(['eunify.gemini.api_key' => null]);
        ['owner' => $o] = $this->scenario();

        $this->actingAs($o, 'sanctum')->getJson('/api/v1/reports/ai-diagnostics')->assertOk()
            ->assertJsonPath('data.key_configured', false)
            ->assertJsonPath('data.reachable', false)
            ->assertJsonPath('data.error', 'GEMINI_API_KEY is not set in backend/.env.');
    }

    public function test_a_key_with_stray_quotes_or_spaces_is_still_sent_correctly(): void
    {
        config(['eunify.gemini.api_key' => '  "test-key-not-real"  ']);
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $id = $this->startReport($o, $e);
        $this->fakeGemini();

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201);
        Http::assertSent(fn (HttpRequest $r) => $r->header('x-goog-api-key') === ['test-key-not-real']);
    }

    // ---------------------------------------------------------------- realtime

    public function test_attendance_is_announced_when_broadcasting_is_on(): void
    {
        config(['broadcasting.default' => 'log']);
        EventBus::fake([AttendanceUpdated::class]);

        $o = $this->user('owner9.rpt@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, ['event_status' => 'Ongoing', 'start_datetime' => now()->subHour(), 'end_datetime' => now()->addHours(3),
                               'enable_registration' => false]);
        $s = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Live',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2), 'grace_minutes' => 15,
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Open']);
        $p = $this->user('live.rpt@mseuf.edu.ph', ['Participant'], 'Student');
        $token = app(QrTokenService::class)->currentToken($s);

        $this->actingAs($p, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $s->session_id, 'token_value' => $token->token_value])->assertCreated();

        EventBus::assertDispatched(AttendanceUpdated::class,
            fn ($ev) => $ev->sessionId === $s->session_id && $ev->eventId === $e->event_id);
    }

    /**
     * WHY THE ROSTER NEVER UPDATED, EVEN WITH REVERB WORKING.
     *
     * AttendanceRecordObserver was registered in AppServiceProvider::boot(),
     * and bootstrap/providers.php did not exist. RegisterProviders treats a
     * missing file as "no providers" without complaint, so the provider never
     * loaded and the observer was never attached: NOTHING was dispatched on any
     * check-in. The policies in the same boot() kept working because Laravel
     * discovers App\Policies\EventPolicy for App\Models\Event by naming
     * convention - which is exactly why channel authorization produced a valid
     * signature while the broadcast behind it silently never happened.
     *
     * This asserts the REGISTRATION itself, not a side effect of it, so the
     * wiring cannot go missing again without a test saying so.
     */
    public function test_the_attendance_record_observer_is_actually_attached(): void
    {
        // NOTHING TOUCHES THE MODEL BEFORE THE ASSERTION, deliberately.
        //
        // This is what makes the test meaningful. #[ObservedBy] is read through
        // HasEvents::bootHasEvents() -> whenBooted(), which only runs from
        // Model::bootIfNotBooted(), which Model calls from its CONSTRUCTOR. So
        // an attribute-registered observer is absent from the dispatcher until
        // something first instantiates or queries the model, and a direct check
        // answers false:
        //
        //     AttendanceRecord::getEventDispatcher()
        //         ->hasListeners('eloquent.saved: App\Models\AttendanceRecord')   // false
        //
        // because getEventDispatcher() is a plain accessor that boots nothing.
        // AppServiceProvider::boot() calls AttendanceRecord::observe(), and
        // observe() does `$instance = new static`, so the listener exists from
        // application boot onwards. Asserting it HERE, with no prior query,
        // pins that eager registration - the version this test would fail on is
        // precisely the one a tinker session could not verify.
        $this->assertTrue(
            AttendanceRecord::getEventDispatcher()
                ->hasListeners('eloquent.saved: '.AttendanceRecord::class),
            'No listener for eloquent.saved on AttendanceRecord at application boot, '
            .'so no attendance change can be broadcast - and no tinker check could confirm it.'
        );
    }

    /** Exactly one listener, so one save cannot announce twice. */
    public function test_the_observer_is_registered_only_once(): void
    {
        $listeners = AttendanceRecord::getEventDispatcher()
            ->getListeners('eloquent.saved: '.AttendanceRecord::class);

        $this->assertCount(1, $listeners,
            'The observer is attached more than once - a model and a provider registration '
            .'together would broadcast twice for one save.');
    }

    /**
     * A REFUSED CHECK-OUT MUST NOT ANNOUNCE ANYTHING.
     *
     * checkOut() announces explicitly, because its atomic claim bypasses model
     * events. That announcement sits AFTER the claim, so a duplicate attempt -
     * which is refused with ALREADY_CHECKED_OUT and changes no row - must
     * produce no event at all. A false broadcast would make an open roster
     * refetch for nothing, and would say a departure happened twice.
     */
    public function test_a_refused_duplicate_check_out_announces_nothing(): void
    {
        config(['broadcasting.default' => 'log']);

        $o = $this->user('owner12.rpt@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, ['event_status' => 'Ongoing', 'start_datetime' => now()->subHour(),
                               'end_datetime' => now()->addHours(3), 'enable_registration' => false]);
        $s = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Live',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2), 'grace_minutes' => 15,
            'require_checkout' => true, 'require_geofence' => false, 'qr_rotation_seconds' => 60,
            'session_status' => 'Open']);
        $p = $this->user('live4.rpt@mseuf.edu.ph', ['Participant'], 'Student');
        $token = app(QrTokenService::class)->currentToken($s);

        $this->actingAs($p, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $s->session_id, 'token_value' => $token->token_value])->assertCreated();
        $this->actingAs($p, 'sanctum')->postJson('/api/v1/attendance/check-out',
            ['session_id' => $s->session_id])->assertOk();

        $firstCheckOut = AttendanceRecord::where('session_id', $s->session_id)
            ->where('user_id', $p->user_id)->firstOrFail()->check_out_time;

        // Only the SECOND, refused attempt from here on.
        \App\Support\Realtime::flush();
        EventBus::fake([AttendanceUpdated::class]);

        $this->actingAs($p, 'sanctum')->postJson('/api/v1/attendance/check-out',
            ['session_id' => $s->session_id])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ALREADY_CHECKED_OUT');
        \App\Support\Realtime::flush();

        EventBus::assertNotDispatched(AttendanceUpdated::class);

        // And the original departure time still stands.
        $this->assertTrue($firstCheckOut->equalTo(
            AttendanceRecord::where('session_id', $s->session_id)
                ->where('user_id', $p->user_id)->firstOrFail()->check_out_time),
            'The recorded check-out time must not be overwritten.');
    }

    /**
     * CHECK-OUT BROADCASTS TOO.
     *
     * checkOut() claims the departure with an atomic conditional query -
     * AttendanceRecord::whereKey(...)->whereNull('check_out_time')->update(...) -
     * which is what makes checking out a one-time transition. Query-builder
     * updates bypass Eloquent model events, so the observer never saw a
     * check-out and the organizer only learned of it by refreshing. The service
     * now raises the SAME event explicitly after a successful claim.
     */
    public function test_checking_out_announces_the_change_as_well(): void
    {
        config(['broadcasting.default' => 'log']);
        EventBus::fake([AttendanceUpdated::class]);

        $o = $this->user('owner11.rpt@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, ['event_status' => 'Ongoing', 'start_datetime' => now()->subHour(),
                               'end_datetime' => now()->addHours(3), 'enable_registration' => false]);
        $s = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Live',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2), 'grace_minutes' => 15,
            'require_checkout' => true, 'require_geofence' => false, 'qr_rotation_seconds' => 60,
            'session_status' => 'Open']);
        $p = $this->user('live3.rpt@mseuf.edu.ph', ['Participant'], 'Student');
        $token = app(QrTokenService::class)->currentToken($s);

        $this->actingAs($p, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $s->session_id, 'token_value' => $token->token_value])->assertCreated();

        // Only the check-out from here on, so the assertion cannot pass on the
        // check-in's announcement.
        EventBus::fake([AttendanceUpdated::class]);
        \App\Support\Realtime::flush();

        $this->actingAs($p, 'sanctum')->postJson('/api/v1/attendance/check-out',
            ['session_id' => $s->session_id])->assertOk();
        \App\Support\Realtime::flush();

        EventBus::assertDispatched(AttendanceUpdated::class,
            fn ($ev) => $ev->sessionId === $s->session_id && $ev->eventId === $e->event_id);
    }

    public function test_a_broken_websocket_server_never_breaks_check_in(): void
    {
        // Broadcasting switched on but pointed at nothing usable.
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'k', 'secret' => 's', 'app_id' => 'a',
            'options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false],
        ]]);

        $o = $this->user('owner10.rpt@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, ['event_status' => 'Ongoing', 'start_datetime' => now()->subHour(), 'end_datetime' => now()->addHours(3),
                               'enable_registration' => false]);
        $s = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Live',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(2), 'grace_minutes' => 15,
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Open']);
        $p = $this->user('live2.rpt@mseuf.edu.ph', ['Participant'], 'Student');
        $token = app(QrTokenService::class)->currentToken($s);

        $this->actingAs($p, 'sanctum')->postJson('/api/v1/attendance/check-in',
            ['session_id' => $s->session_id, 'token_value' => $token->token_value])->assertCreated();

        $this->assertTrue(AttendanceRecord::where('session_id', $s->session_id)
            ->where('user_id', $p->user_id)->exists());
    }

    /**
     * CHANNEL AUTHORIZATION uses the same EventPolicy abilities as the HTTP API.
     *
     * Tested on the registered channel callbacks themselves: the auth endpoint
     * only evaluates them under a real socket driver (Reverb), which is an
     * optional install, whereas these rules must hold regardless.
     */
    public function test_channels_admit_only_users_the_policies_admit(): void
    {
        ['owner' => $o, 'e' => $e, 'a' => $participant] = $this->scenario();
        $id = $this->startReport($o, $e);
        $session = AttendanceSession::where('event_id', $e->event_id)->first();
        $stranger = $this->user('stranger3.rpt@mseuf.edu.ph', ['Organizer']);
        $guest = new \App\Models\GuestParticipant();

        $channels = \Illuminate\Support\Facades\Broadcast::getChannels();
        $event   = $channels['event.{eventId}'];
        $sess    = $channels['session.{sessionId}'];
        $report  = $channels['report.{reportId}'];

        $this->assertTrue((bool) $event($o, $e->event_id));
        $this->assertTrue((bool) $sess($o, $session->session_id));
        $this->assertTrue((bool) $report($o, $id));

        foreach ([$stranger, $participant] as $u) {
            $this->assertFalse((bool) $event($u, $e->event_id));
            $this->assertFalse((bool) $sess($u, $session->session_id));
            $this->assertFalse((bool) $report($u, $id));
        }
        // A guest token is refused, not an error.
        $this->assertFalse((bool) $event($guest, $e->event_id));
        $this->assertFalse((bool) $report($guest, $id));
    }

    // ------------------------------------------- broadcast auth endpoint
    //
    // WHY REVERB SAID "Connection is unauthorized".
    //
    // The socket itself was fine. A subscription is authorized over HTTP, at
    // POST /api/broadcasting/auth, which must answer a permitted channel with a
    // SIGNATURE: {"auth":"<app key>:<hmac of socket_id:channel>"}. Reverb
    // verifies that HMAC before letting anyone in.
    //
    // With BROADCAST_CONNECTION=null, Laravel's NullBroadcaster::auth() is an
    // empty method - it returns null, the controller returns null, and the
    // framework renders HTTP 200 WITH AN EMPTY BODY. The browser treated that
    // as success and subscribed with `auth: undefined`, which JSON.stringify
    // drops, so Reverb received {"channel":"private-session.2"} with nothing to
    // verify and closed the connection.
    //
    // BroadcastAuthGuard authorizes nothing - channels.php still decides - it
    // only refuses to return 200 without a signature.

    private function reverbConfig(): void
    {
        $this->useBroadcaster(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'test-key', 'secret' => 'test-secret', 'app_id' => 'test-app',
            'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
        ]]);
    }

    /** An authorized organizer gets a signature Reverb can verify. */
    public function test_an_authorized_organizer_receives_a_channel_signature(): void
    {
        $this->reverbConfig();
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $session = AttendanceSession::where('event_id', $e->event_id)->first();

        $res = $this->actingAs($o, 'sanctum')->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-session.'.$session->session_id,
        ])->assertOk();

        $auth = $res->json('auth');
        $this->assertIsString($auth, 'The response must carry an auth signature.');
        $this->assertStringStartsWith('test-key:', $auth);
        $this->assertSame(
            'test-key:'.hash_hmac('sha256', '1234.5678:private-session.'.$session->session_id, 'test-secret'),
            $auth,
            'The signature must be the HMAC Reverb recomputes.'
        );
    }

    /** The channel callback still decides: a stranger gets nothing to subscribe with. */
    public function test_an_unauthorized_user_is_refused_a_signature(): void
    {
        $this->reverbConfig();
        ['e' => $e, 'a' => $participant] = $this->scenario();
        $session  = AttendanceSession::where('event_id', $e->event_id)->first();
        $stranger = $this->user('stranger.ws@mseuf.edu.ph', ['Organizer']);

        foreach ([$participant, $stranger] as $u) {
            $res = $this->actingAs($u, 'sanctum')->postJson('/api/broadcasting/auth', [
                'socket_id'    => '1234.5678',
                'channel_name' => 'private-session.'.$session->session_id,
            ]);
            $this->assertSame(403, $res->getStatusCode());
            $this->assertNull($res->json('auth'));
        }
    }

    /** No token, no subscription - and no configuration hint leaked either. */
    public function test_an_unauthenticated_request_is_refused(): void
    {
        $this->reverbConfig();
        ['e' => $e] = $this->scenario();
        $session = AttendanceSession::where('event_id', $e->event_id)->first();

        $this->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-session.'.$session->session_id,
        ])->assertStatus(401);
    }

    /**
     * THE REPORTED BUG. With the null driver the endpoint used to answer 200
     * with an empty body; it must now refuse, and say what to set.
     */
    public function test_the_null_broadcast_driver_refuses_instead_of_returning_an_unusable_200(): void
    {
        config(['broadcasting.default' => 'null']);
        ['owner' => $o, 'e' => $e] = $this->scenario();
        $session = AttendanceSession::where('event_id', $e->event_id)->first();

        $res = $this->actingAs($o, 'sanctum')->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-session.'.$session->session_id,
        ]);

        $this->assertNotSame(200, $res->getStatusCode(),
            'A 200 without a signature is what made the browser subscribe unauthorized.');
        $res->assertStatus(503)->assertJsonPath('error.code', 'REALTIME_DISABLED');
        $this->assertStringContainsString('BROADCAST_CONNECTION', $res->json('error.details.hint'));
        $this->assertNull($res->json('auth'));
    }

    /** The guard's own rule, in isolation: what counts as a usable response. */
    public function test_only_a_real_signature_counts_as_a_usable_response(): void
    {
        $make = fn (string $body) => new \Illuminate\Http\Response($body, 200);
        $guard = \App\Http\Middleware\BroadcastAuthGuard::class;

        $this->assertTrue($guard::carriesSignature($make('{"auth":"key:abc123"}')));

        // Every shape the broken path produced or could produce.
        foreach (['', '   ', 'null', '{}', '{"auth":""}', '{"auth":null}',
                  '{"success":true,"data":{"auth":"key:abc"}}', '<!doctype html><html></html>'] as $body) {
            $this->assertFalse($guard::carriesSignature($make($body)),
                'Must not be treated as a signature: '.var_export($body, true));
        }
    }
}
