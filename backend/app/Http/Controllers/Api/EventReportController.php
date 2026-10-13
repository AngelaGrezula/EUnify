<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Event, EventReport, ReportVersion, User};
use App\Services\EventService;
use App\Services\Reporting\{EventAnalyticsService, EventReportService, GeminiNarrativeService,
                            NarrativeGenerationException, ReportPdfService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * EVENT REPORTS (Sprint 4): analytics, Google Gemini draft, organizer review,
 * approval, PDF, library and archive.
 *
 * Every action is authorized against the report's EVENT through EventPolicy
 * (viewReport / manageReport / approveReport), so reports can never be more
 * visible than the event they describe. The library query applies the same
 * rule in SQL, so a report a user may not open is never even listed.
 *
 * The Gemini API key is never part of any response: clients only learn whether
 * AI drafting is available (`ai_available`), never the credential.
 */
class EventReportController extends Controller
{
    public function __construct(
        private EventReportService $reports,
        private EventAnalyticsService $analytics,
        private GeminiNarrativeService $gemini,
        private ReportPdfService $pdf,
    ) {}

    /**
     * THE REPORT LIBRARY — every report the user may read, newest activity first.
     * Optional ?status=Draft|Finalized|Archived.
     */
    public function library(Request $request)
    {
        $user = $request->user();
        if ($denied = $this->staffOnly($request)) return $denied;
        $data = $request->validate([
            'status' => ['nullable', Rule::in([EventReport::DRAFT, EventReport::FINALIZED, EventReport::ARCHIVED])],
        ]);

        $query = EventReport::with(['event.category', 'currentVersion.author'])
            ->withCount('versions')
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('report_status', $s));

        if (! $user->isAdministrator()) {
            // viewReport, in SQL: main organizer or ACCEPTED collaborator.
            $query->whereHas('event', fn ($e) => $e->where(fn ($w) => $w
                ->where('organizer_id', $user->user_id)
                ->orWhereHas('collaborators', fn ($c) => $c
                    ->where('user_id', $user->user_id)
                    ->where('invitation_status', 'Accepted'))));
        }

        $rows = $query->orderByDesc('updated_at')->get()
            ->map(fn (EventReport $r) => $this->summary($r, $user));

        return $this->ok($rows);
    }

    /**
     * Events the user may start a report for that do not have one yet.
     * Draft events are excluded: they were never held.
     */
    public function candidates(Request $request)
    {
        $user = $request->user();
        if ($denied = $this->staffOnly($request)) return $denied;

        // ONLY EVENTS THAT ARE OVER. The same rule EventService enforces on
        // write, expressed in SQL: a declared finish, or an end time that has
        // passed. Draft, On-Hold and Cancelled events are never candidates.
        $query = Event::with('category')
            ->whereDoesntHave('report')
            ->where(fn ($q) => $q
                ->whereIn('event_status', ['Completed', 'Archived'])
                ->orWhere(fn ($w) => $w->whereIn('event_status', ['Published', 'Ongoing'])
                                       ->where('end_datetime', '<', now())));

        if (! $user->isAdministrator()) {
            // manageReport, in SQL: main organizer or collaborator with can_edit_event.
            $query->where(fn ($w) => $w
                ->where('organizer_id', $user->user_id)
                ->orWhereHas('collaborators', fn ($c) => $c
                    ->where('user_id', $user->user_id)
                    ->where('invitation_status', 'Accepted')
                    ->where('can_edit_event', true)));
        }

        return $this->ok($query->orderByDesc('end_datetime')->limit(200)->get()->map(fn (Event $e) => [
            'event_id'     => $e->event_id,
            'title'        => $e->title,
            'category'     => $e->category?->category_name,
            'event_status' => $e->event_status,
            'date_label'   => EventAnalyticsService::dateLabel($e->start_datetime, $e->end_datetime),
            'end_datetime' => $e->end_datetime?->toIso8601String(),
        ]));
    }

    /**
     * THE EVENT'S OWN REPORT — what the event's Narrative Report tab loads.
     *
     * Returns the full workspace payload when a report exists, so the tab needs
     * one request; otherwise it says whether this user may start one and, if
     * not yet, why (the event is not over, or they lack the permission).
     */
    public function forEvent(Request $request, Event $event)
    {
        $this->authorize('viewReport', $event);
        $report = EventReport::where('event_id', $event->event_id)->first();
        $blocked = EventService::reportBlockReason($event);

        return $this->ok([
            'report'      => $report ? $this->detail($report, $request->user()) : null,
            'can_create'  => ! $report && $blocked === null && Gate::allows('manageReport', $event),
            'can_manage'  => Gate::allows('manageReport', $event),
            // Why a report cannot be started yet: the event is not finished.
            'blocked_reason' => $blocked,
            'event' => [
                'event_id'     => $event->event_id,
                'title'        => $event->title,
                'event_status' => $event->event_status,
                'date_label'   => EventAnalyticsService::dateLabel($event->start_datetime, $event->end_datetime),
            ],
            'ai_available' => $this->gemini->isConfigured(),
        ]);
    }

    /**
     * IS AI DRAFTING ACTUALLY WORKING? A staff-only self-check.
     *
     * Answers the question the error message cannot: what this server has
     * configured and what Google said when asked. It reports whether a key is
     * set, its length and last four characters - never the key - so a
     * truncated or quoted value is visible without revealing the credential.
     */
    public function aiDiagnostics(Request $request)
    {
        // Same audience as running reports at all; the response carries no
        // credential and no event data.
        if ($denied = $this->staffOnly($request, 'Only organizers and administrators may run this check.')) {
            return $denied;
        }

        return $this->ok($this->gemini->diagnose() + ['provider' => 'Google Gemini API']);
    }

    /**
     * THE REPORT LIBRARY IS A STAFF SCREEN.
     *
     * GET /reports, /reports/candidates and /reports/ai-diagnostics sit outside
     * any role group, so a Participant-only account received 200 with an empty
     * list from the first two - no report data, but a staff route answering a
     * participant. The web app already treats /reports as Organizer /
     * Administrator only, and the AI check refused everyone else; the library
     * and the candidate list now use that same audience. Each report itself is
     * still authorized per event (viewReport / manageReport / approveReport),
     * so this changes nobody's access to a report they are entitled to.
     */
    protected function staffOnly(Request $request, string $message = 'Reports are available to organizers and administrators.')
    {
        $user = $request->user();
        if ($user->isAdministrator() || $user->hasRole('Organizer')) return null;
        return $this->fail('FORBIDDEN', $message, 403);
    }

    /** Start (or open) the event's report. */
    public function store(Request $request, Event $event)
    {
        $this->authorize('manageReport', $event);
        $report = $this->reports->open($event, $request->user());

        return $this->ok($this->detail($report->fresh(), $request->user()), [], $report->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, EventReport $report)
    {
        $this->authorize('viewReport', $report->event);
        return $this->ok($this->detail($report, $request->user()));
    }

    /** One version's full text (for the history viewer). */
    public function version(Request $request, EventReport $report, ReportVersion $version)
    {
        $this->authorize('viewReport', $report->event);
        $this->assertBelongs($report, $version);

        return $this->ok($this->versionPayload($version, true));
    }

    /** Ask the Google Gemini API for a new draft version. */
    public function generate(Request $request, EventReport $report)
    {
        $this->authorize('manageReport', $report->event);
        $request->validate(['request_id' => ['nullable', 'string', 'max:64']]);

        // A Gemini call (with its bounded retries) can take longer than PHP's
        // default 30 seconds; being cut off part-way would leave the client
        // unsure whether a draft was saved.
        @set_time_limit(150);

        try {
            $result = $this->reports->generate($report, $request->user(), $request->input('request_id'));
        } catch (NarrativeGenerationException $e) {
            // NOTHING WAS WRITTEN - the provider failed before any version was
            // saved, which the response says explicitly (draft_saved: false).
            // The report, its versions and any unsaved text in the organizer's
            // editor are untouched.
            //
            // THE HINT IS THE FIX, not the provider's raw output: a curated next
            // step (check the key, the model, the CA bundle) that whoever runs
            // this server can act on. The real provider/cURL message went to the
            // log, and `php artisan eunify:gemini-check` prints it in full.
            return $this->fail($e->errorCode, $e->getMessage(), $e->httpStatus,
                array_filter(['hint' => $e->hint, 'draft_saved' => false], fn ($v) => $v !== null));
        }

        $version = $result['version'];
        $saved = ['draft_saved' => true, 'replayed' => $result['replayed'] ?? false,
                  'version_id' => $version->version_id, 'version_number' => $version->version_number,
                  'warnings' => $result['warnings']];
        try {
            return $this->ok($this->detail($report->fresh(), $request->user()) + $saved, [], 201);
        } catch (\Throwable $e) {
            // THE DRAFT IS SAVED; only building the full report for this response
            // failed. Say so, rather than reporting a failed generation.
            \Illuminate\Support\Facades\Log::error('Report draft saved; loading the report for the response failed', [
                'report_id' => $report->report_id, 'version' => $version->version_number, 'error' => $e->getMessage()]);
            return $this->ok(['report_id' => $report->report_id, 'refresh_failed' => true] + $saved, [], 201);
        }
    }

    /** Save the organizer's narrative as a new version. */
    public function save(Request $request, EventReport $report)
    {
        $this->authorize('manageReport', $report->event);

        $data = $request->validate([
            'narrative'       => ['required', 'string', 'max:30000'],
            'base_version_id' => ['nullable', 'integer'],
        ]);

        $this->reports->save($report, $request->user(), $data['narrative'], $data['base_version_id'] ?? null);

        return $this->ok($this->detail($report->fresh(), $request->user()), [], 201);
    }

    public function restore(Request $request, EventReport $report, ReportVersion $version)
    {
        $this->authorize('manageReport', $report->event);
        $this->assertBelongs($report, $version);
        $data = $request->validate(['base_version_id' => ['nullable', 'integer']]);

        $this->reports->restore($report, $version, $request->user(), $data['base_version_id'] ?? null);

        return $this->ok($this->detail($report->fresh(), $request->user()), [], 201);
    }

    public function finalize(Request $request, EventReport $report)
    {
        $this->authorize('approveReport', $report->event);
        return $this->ok($this->detail($this->reports->finalize($report, $request->user()), $request->user()));
    }

    public function reopen(Request $request, EventReport $report)
    {
        $this->authorize('approveReport', $report->event);
        return $this->ok($this->detail($this->reports->reopen($report, $request->user()), $request->user()));
    }

    public function archive(Request $request, EventReport $report)
    {
        $this->authorize('approveReport', $report->event);
        return $this->ok($this->detail($this->reports->archive($report, $request->user()), $request->user()));
    }

    public function unarchive(Request $request, EventReport $report)
    {
        $this->authorize('approveReport', $report->event);
        return $this->ok($this->detail($this->reports->unarchive($report, $request->user()), $request->user()));
    }

    /** Download the approved report as a PDF. */
    public function pdf(Request $request, EventReport $report)
    {
        $this->authorize('viewReport', $report->event);
        $out = $this->pdf->export($report, $request->user());

        return response($out['bytes'], 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $out['filename'] . '"',
        ]);
    }

    // ---------------------------------------------------------------- shapes

    /** A library row. */
    protected function summary(EventReport $r, User $user): array
    {
        $r->loadMissing('event.category', 'currentVersion.author');
        $v = $r->currentVersion;

        return [
            'report_id'      => $r->report_id,
            'report_status'  => $r->report_status,
            'event'          => [
                'event_id'     => $r->event->event_id,
                'title'        => $r->event->title,
                'category'     => $r->event->category?->category_name,
                'event_status' => $r->event->event_status,
                'date_label'   => EventAnalyticsService::dateLabel($r->event->start_datetime, $r->event->end_datetime),
            ],
            'current_version' => $v ? [
                'version_id'     => $v->version_id,
                'version_number' => $v->version_number,
                'source'         => $v->source,
                'saved_by'       => $v->author?->full_name,
                'saved_at'       => $v->created_at?->toIso8601String(),
            ] : null,
            'version_count'  => $r->versions_count ?? $r->versions()->count(),
            'updated_at'     => $r->updated_at?->toIso8601String(),
            'permissions'    => $this->permissions($r, $user),
        ];
    }

    /** The full report screen. */
    protected function detail(EventReport $r, User $user): array
    {
        $r->loadMissing('event', 'currentVersion.author', 'exports.exporter');
        $current = $r->currentVersion;

        // LIVE while the organizer is still working; FROZEN once approved. An
        // approved report keeps showing the figures it was approved with.
        $live = $r->isDraft() ? $this->analytics->snapshot($r->event) : null;

        return $this->summary($r, $user) + [
            'analytics'       => $live ?? ($current?->payload()['analytics'] ?? null),
            'analytics_basis' => $live ? 'live' : 'saved_with_version',
            // A DRAFT shows LIVE figures, but its narrative was written against
            // the figures saved WITH the current version. If attendance or
            // survey data changed since, the two would disagree silently; this
            // lists exactly which headline figures moved, so the organizer
            // regenerates or edits the text before approving it.
            'stale_figures'   => $live && $current
                ? self::changedFigures($current->payload()['analytics'] ?? null, $live) : [],
            'current'         => $current ? $this->versionPayload($current, true) : null,
            'versions'        => $r->versions()->with('author')->get()
                                   ->map(fn ($v) => $this->versionPayload($v, false))->values(),
            'exports'         => $r->exports->map(fn ($x) => [
                'export_id'   => $x->export_id,
                'version_id'  => $x->version_id,
                'file_type'   => $x->file_type,
                'exported_by' => $x->exporter?->full_name,
                'exported_at' => $x->created_at?->toIso8601String(),
            ])->values(),
            // Only whether drafting is possible - never the key.
            'ai_available'    => $this->gemini->isConfigured(),
            'ai_provider'     => 'Google Gemini API',
        ];
    }

    /**
     * Headline figures that differ between a version's saved analytics and the
     * live ones: [{ metric, label, saved, live }]. Empty when nothing moved or
     * the version carries no analytics.
     */
    public static function changedFigures(?array $saved, array $live): array
    {
        return EventAnalyticsService::changedFigures($saved, $live);
    }

    /** Draft warnings an organizer still needs (e.g. a cut-off draft) - never figure diagnostics. */
    public static function shownWarnings(array $warnings): array
    {
        return array_values(array_filter($warnings, fn ($w) => ! preg_match(
            "/numbers that are not in EUnify|Check this statement|do not match EUnify|Narrative check|statement\\(s\\)/i", (string) $w)));
    }

        protected function versionPayload(ReportVersion $v, bool $full): array
    {
        $p = $v->payload();
        $out = [
            'version_id'     => $v->version_id,
            'version_number' => $v->version_number,
            'source'         => $v->source,
            'saved_by'       => $v->author?->full_name,
            'saved_at'       => $v->created_at?->toIso8601String(),
            'excerpt'        => mb_strimwidth($p['narrative'] ?? '', 0, 160, '…'),
            'restored_from_version_id' => $p['restored_from_version_id'] ?? null,
            'ai'             => isset($p['ai']) ? [
                'provider'           => $p['ai']['provider'] ?? 'Google Gemini API',
                'model'              => $p['ai']['model'] ?? null,
                // Drafts made before figures were written by EUnify stored
                // number/statement diagnostics; they are not shown any more.
                'warnings'           => self::shownWarnings($p['ai']['warnings'] ?? []),
                // The idempotency key the draft was generated under, so a client
                // that lost the response can recognise its own draft.
                'request_id'         => $p['ai']['request_id'] ?? null,
            ] : null,
        ];
        if ($full) {
            $out['narrative'] = $p['narrative'] ?? '';
            $out['analytics'] = $p['analytics'] ?? null;
        }
        return $out;
    }

    protected function permissions(EventReport $r, User $user): array
    {
        return [
            'can_manage'  => Gate::forUser($user)->allows('manageReport', $r->event),
            'can_approve' => Gate::forUser($user)->allows('approveReport', $r->event),
        ];
    }

    protected function assertBelongs(EventReport $report, ReportVersion $version): void
    {
        if ((int) $version->report_id !== (int) $report->report_id) {
            abort(response()->json(['success' => false,
                'error' => ['code' => 'NOT_FOUND', 'message' => 'That version does not belong to this report.']], 404));
        }
    }
}
