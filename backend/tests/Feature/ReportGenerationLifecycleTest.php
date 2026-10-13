<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceSession, AttendanceRecord, EventReport, ReportVersion};
use App\Services\SurveyService;
use App\Services\Reporting\{EventAnalyticsService, GeminiNarrativeService, NarrativeComposer};
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{Cache, Hash, Http};

/**
 * GENERATE A DRAFT: what happened is what the response says.
 *
 *  - success: the saved version, marked current, draft_saved: true
 *  - provider failure: an error that says no draft was created, and none was
 *  - a temporary provider failure (429/5xx): a small bounded retry first
 *  - a permanent failure (400/401/403, no connection): no retry
 *  - saved, then the response could not be built: still a success
 *  - the same request again (a lost response): the saved draft, not a second
 *  - two at once: the second is told one is in progress; nothing duplicated
 *  - earlier saved and approved versions: never touched
 *
 * Google is never called for real: Http::fake stands in for it.
 */
class ReportGenerationLifecycleTest extends TestCase
{
    use UsesEunifySchema;

    private const GEMINI = 'generativelanguage.googleapis.com/*';
    private array $slept = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['eunify.gemini.api_key' => 'test-key-not-real', 'eunify.gemini.model' => 'gemini-3.8-flash',
                'broadcasting.default' => 'null']);
        \Illuminate\Support\Facades\Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
        $this->slept = [];
        GeminiNarrativeService::$sleeper = function (int $ms) { $this->slept[] = $ms; };
    }

    protected function tearDown(): void
    {
        GeminiNarrativeService::$sleeper = null;
        parent::tearDown();
    }

    private function scenario(): array
    {
        $email = 'own.' . uniqid() . '@mseuf.edu.ph';
        $o = User::create(['first_name' => 'Own', 'last_name' => 'Gen', 'email' => $email, 'employee_number' => 'G' . substr(md5($email), 0, 8),
            'password_hash' => Hash::make('Password123'), 'account_type' => 'Faculty', 'account_status' => 'Active']);
        $o->roles()->attach(Role::firstOrCreate(['role_name' => 'Organizer'])->role_id, ['assigned_at' => now()]);
        $e = Event::create(['organizer_id' => $o->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Research Colloquium', 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->subDays(3)->setTime(8, 0), 'end_datetime' => now()->subDays(3)->setTime(17, 0),
            'visibility_type' => 'Public', 'event_status' => 'Completed', 'published_at' => now()->subWeek(),
            'enable_registration' => true, 'enable_attendance' => true, 'enable_surveys' => false]);
        $s = AttendanceSession::create(['event_id' => $e->event_id, 'session_name' => 'Main',
            'session_start' => now()->subDays(3)->setTime(9, 0), 'session_end' => now()->subDays(3)->setTime(12, 0),
            'require_geofence' => false, 'qr_rotation_seconds' => 60, 'session_status' => 'Closed']);
        foreach (range(1, 4) as $i) {
            $em = "p{$i}." . uniqid() . '@mseuf.edu.ph';
            $p = User::create(['first_name' => "P{$i}", 'last_name' => 'Gen', 'email' => $em, 'employee_number' => 'H' . substr(md5($em), 0, 8),
                'password_hash' => Hash::make('Password123'), 'account_type' => 'Student', 'account_status' => 'Active']);
            EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $p->user_id, 'registration_status' => 'Registered']);
            if ($i <= 3) AttendanceRecord::create(['session_id' => $s->session_id, 'user_id' => $p->user_id,
                'attendance_status' => $i === 3 ? 'Late' : 'Present', 'attendance_method' => 'QR', 'check_in_time' => $s->session_start]);
        }
        $id = $this->actingAs($o, 'sanctum')->postJson("/api/v1/events/{$e->event_id}/report")->assertStatus(201)->json('data.report_id');
        return [$o, $e, $id];
    }

    private function ok(): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'overview' => 'The colloquium brought researchers together.', 'closing' => 'It closed as planned.'])]]], 'finishReason' => 'STOP']]];
    }

    private function busy(int $status = 503): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['error' => ['code' => $status, 'message' => 'The model is overloaded. Please try again later.',
            'status' => $status === 429 ? 'RESOURCE_EXHAUSTED' : 'UNAVAILABLE']], $status);
    }

    /** A fresh fake: later Http::fake() calls in one test would otherwise sit behind the first. */
    private function fake($response): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake([self::GEMINI => $response]);
    }

    /** generateContent calls only (a 404 also lists models). */
    private function generateCalls(): int
    {
        return Http::recorded()->filter(fn ($p) => str_contains($p[0]->url(), ':generateContent'))->count();
    }

    // ------------------------------------------------------------------ 1, 9

    public function test_success_returns_the_saved_current_draft(): void
    {
        [$o, , $id] = $this->scenario();
        $this->fake(Http::response($this->ok()));

        $res = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate", ['request_id' => 'req-aaaaaaaa-0001'])
            ->assertStatus(201)->assertJsonPath('data.draft_saved', true)->assertJsonPath('data.replayed', false);
        $v = ReportVersion::where('report_id', $id)->sole();
        $this->assertSame($v->version_id, $res->json('data.version_id'));
        $this->assertSame($v->version_id, $res->json('data.current.version_id'));
        $this->assertSame($v->version_id, EventReport::find($id)->current_version_id);
        $res->assertJsonPath('data.current.source', 'AIGenerated')->assertJsonPath('data.report_status', 'Draft')
            ->assertJsonPath('data.current.ai.request_id', 'req-aaaaaaaa-0001');
        $this->assertSame(1, $this->generateCalls());
    }

    // ------------------------------------------------------------------ 2, 6

    public function test_a_provider_failure_creates_no_draft_and_says_so(): void
    {
        [$o, , $id] = $this->scenario();
        $this->fake($this->busy(503));

        $res = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate", ['request_id' => 'req-bbbbbbbb-0001'])
            ->assertStatus(503)->assertJsonPath('error.code', 'AI_UNAVAILABLE')->assertJsonPath('error.details.draft_saved', false);
        $this->assertStringContainsString('No draft was created', $res->json('error.message'));
        $this->assertStringNotContainsString('overloaded', $res->getContent(), 'the provider payload stays in the log');
        $this->assertStringNotContainsString('test-key-not-real', $res->getContent());
        $this->assertSame(0, ReportVersion::where('report_id', $id)->count());
        // One call plus a bounded number of retries, with growing waits.
        $this->assertSame(1 + GeminiNarrativeService::TRANSIENT_RETRIES, $this->generateCalls());
        $this->assertCount(2, $this->slept);
        $this->assertTrue($this->slept[0] >= 500 && $this->slept[0] <= 1500 && $this->slept[1] >= 1000 && $this->slept[1] <= 3000);
    }

    public function test_each_temporary_status_is_retried_and_mapped(): void
    {
        foreach ([429 => ['AI_QUOTA_EXCEEDED', 429], 500 => ['AI_UNAVAILABLE', 503], 502 => ['AI_UNAVAILABLE', 503],
                  503 => ['AI_UNAVAILABLE', 503], 504 => ['AI_UNAVAILABLE', 503]] as $provider => [$code, $status]) {
            [$o, , $id] = $this->scenario();
            $this->fake($this->busy($provider));
            $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")
                ->assertStatus($status)->assertJsonPath('error.code', $code)->assertJsonPath('error.details.draft_saved', false);
            $this->assertSame(3, $this->generateCalls(), "HTTP {$provider} is retried, boundedly");
            $this->assertSame(0, ReportVersion::where('report_id', $id)->count());
        }
    }

    public function test_a_temporary_failure_then_success_saves_one_draft(): void
    {
        [$o, , $id] = $this->scenario();
        $n = 0;
        $this->fake(function () use (&$n) { return ++$n === 1 ? $this->busy(503) : Http::response($this->ok()); });
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201)->assertJsonPath('data.draft_saved', true);
        $this->assertSame(2, $n);
        $this->assertSame(1, ReportVersion::where('report_id', $id)->count());
    }

    // ------------------------------------------------------------------ 7

    public function test_permanent_failures_are_not_retried(): void
    {
        foreach ([400 => 'AI_REQUEST_REJECTED', 401 => 'AI_NOT_AUTHORIZED', 403 => 'AI_NOT_AUTHORIZED', 404 => 'AI_MODEL_UNAVAILABLE'] as $provider => $code) {
            [$o, , $id] = $this->scenario();
            $this->fake(Http::response(['error' => ['message' => 'API key not valid', 'status' => 'INVALID_ARGUMENT']], $provider));
            $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertJsonPath('error.code', $code)
                ->assertJsonPath('error.details.draft_saved', false);
            $this->assertSame(1, $this->generateCalls(), "HTTP {$provider} is not retried");
        }
        // No connection at all is not retried either.
        [$o, , $id] = $this->scenario();
        $this->fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host'));
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertJsonPath('error.code', 'AI_DNS_ERROR');
        $this->assertSame([], $this->slept);
        $this->assertSame(0, ReportVersion::where('report_id', $id)->count());
    }

    // ------------------------------------------------------------------ 3

    public function test_a_failure_after_saving_is_not_reported_as_a_failed_generation(): void
    {
        [$o, , $id] = $this->scenario();
        $this->fake(Http::response($this->ok()));
        // Generation reads the analytics once; building the response reads them again - and fails.
        $this->app->instance(EventAnalyticsService::class, new class(app(SurveyService::class)) extends EventAnalyticsService {
            public int $n = 0;
            public function snapshot(\App\Models\Event $event): array
            {
                if (++$this->n > 1) throw new \RuntimeException('read failed');
                return parent::snapshot($event);
            }
        });

        $res = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate", ['request_id' => 'req-cccccccc-0001'])
            ->assertStatus(201)->assertJsonPath('data.draft_saved', true)->assertJsonPath('data.refresh_failed', true);
        $v = ReportVersion::where('report_id', $id)->sole();
        $this->assertSame([$v->version_id, $v->version_number], [$res->json('data.version_id'), $res->json('data.version_number')]);
        $this->assertSame($v->version_id, EventReport::find($id)->current_version_id);
    }

    // ------------------------------------------------------------------ 4, 5

    public function test_the_same_request_again_returns_the_saved_draft_without_a_second_one(): void
    {
        [$o, , $id] = $this->scenario();
        $this->fake(Http::response($this->ok()));
        $first = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate", ['request_id' => 'req-dddddddd-0001'])
            ->assertStatus(201)->json('data.version_id');
        // The response was lost; the client asks again with the same key.
        $again = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate", ['request_id' => 'req-dddddddd-0001'])
            ->assertStatus(201)->assertJsonPath('data.replayed', true)->assertJsonPath('data.draft_saved', true);
        $this->assertSame($first, $again->json('data.version_id'));
        $this->assertSame(1, ReportVersion::where('report_id', $id)->count());
        $this->assertSame(1, $this->generateCalls(), 'Gemini was not asked again');
    }

    public function test_a_second_generation_while_one_is_running_is_refused(): void
    {
        [$o, , $id] = $this->scenario();
        $this->fake(Http::response($this->ok()));
        $held = Cache::lock('eunify:report-generate:' . $id, 180);
        $this->assertTrue($held->get(), 'the first generation holds the lock');

        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate", ['request_id' => 'req-eeeeeeee-0002'])
            ->assertStatus(409)->assertJsonPath('error.code', 'GENERATION_IN_PROGRESS');
        $this->assertSame(0, $this->generateCalls());
        $this->assertSame(0, ReportVersion::where('report_id', $id)->count());

        $held->release();
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate", ['request_id' => 'req-eeeeeeee-0003'])->assertStatus(201);
        $this->assertSame(1, ReportVersion::where('report_id', $id)->count());
    }

    // ------------------------------------------------------------------ 8, 10

    public function test_saved_and_approved_versions_and_figures_are_unchanged(): void
    {
        [$o, $e, $id] = $this->scenario();
        $mine = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'My words.'])
            ->assertStatus(201)->json('data.current.version_id');
        $before = ReportVersion::find($mine)->getRawOriginal('content');

        // A failed attempt and a successful one leave the organizer's version as it was.
        $this->fake($this->busy(503));
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(503);
        $this->assertSame($mine, EventReport::find($id)->current_version_id, 'a failure does not move the current version');
        $this->fake(Http::response($this->ok()));
        $draft = $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(201)->json('data.current.narrative');
        $this->assertSame($before, ReportVersion::find($mine)->getRawOriginal('content'));

        // EUnify's figures in the draft are exactly the analytics' figures.
        $facts = NarrativeComposer::factParagraphs(app(EventAnalyticsService::class)->snapshot($e->fresh()));
        $this->assertStringContainsString($facts['attendance'], $draft);
        $this->assertStringContainsString('an attendance rate of 75%', $draft);

        // An approved report cannot be regenerated over; its version stays as approved.
        $cur = EventReport::find($id)->current_version_id;
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/versions", ['narrative' => 'Approved words.', 'base_version_id' => $cur]);
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/finalize")->assertOk();
        $approved = EventReport::find($id)->currentVersion;
        $raw = $approved->getRawOriginal('content');
        $this->actingAs($o, 'sanctum')->postJson("/api/v1/reports/{$id}/generate")->assertStatus(409)->assertJsonPath('error.code', 'REPORT_LOCKED');
        $this->assertSame($raw, $approved->fresh()->getRawOriginal('content'));
        $this->assertSame('Finalized', EventReport::find($id)->report_status);
    }
}
