<?php
namespace App\Services\Reporting;

use App\Events\ReportUpdated;
use App\Models\{Event, EventReport, ReportVersion, User};
use App\Services\{ActivityLogger, EventService};
use App\Support\Realtime;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\{Cache, DB, Log};

/**
 * THE EVENT REPORT LIFECYCLE — and where the organizer's authority is enforced.
 *
 *   open        create the event's report (one per event), status Draft
 *   generate    ask the Google Gemini API for a draft -> NEW AIGenerated version
 *   save        the organizer's wording            -> NEW HumanEdited version
 *   restore     bring back an earlier wording      -> NEW HumanEdited version
 *   finalize    the organizer approves             -> Finalized
 *   reopen      back to Draft for further changes  (explicit action)
 *   archive / unarchive                             Finalized <-> Archived
 *
 * WHAT THIS GUARANTEES, SERVER-SIDE:
 *   - Versions are append-only. Generating, saving and restoring each ADD a
 *     version; none edits or deletes one. Regenerating therefore can never
 *     destroy the organizer's saved text - it stays in the history and can be
 *     restored with one action.
 *   - A save names the version it was based on. If the report moved on since
 *     (a collaborator saved, or a new draft was generated), the save is refused
 *     with VERSION_CONFLICT instead of silently replacing the newer text.
 *   - Only a HumanEdited version can be finalized. Gemini output is never
 *     approved as is: the organizer must save it - edited or not - which is the
 *     explicit act of accepting that wording.
 *   - The version approved carries the figures it was written against. If the
 *     live figures moved since it was saved, finalizing is refused
 *     (FIGURES_CHANGED) until the narrative is saved again against them.
 *   - The organizer's own review is the approval step: there is no separate
 *     sentence-by-sentence confirmation. The AI draft is made accurate at its
 *     source (scoped facts, EventAnalyticsService) and checked when generated;
 *     the text is never changed by EUnify.
 *   - A Finalized or Archived report is locked: no generating, no saving, until
 *     the organizer explicitly reopens it.
 *   - Report status never follows the event's lifecycle. An event becoming Past
 *     neither approves nor archives anything.
 *   - A Gemini failure writes nothing: the exception leaves before any row.
 */
class EventReportService
{
    public function __construct(
        private EventAnalyticsService $analytics,
        private GeminiNarrativeService $gemini,
    ) {}

    /** The event's report, created on first use. */
    public function open(Event $event, User $user): EventReport
    {
        $this->assertEventIsDone($event);

        $report = EventReport::firstOrCreate(
            ['event_id' => $event->event_id],
            ['generated_by' => $user->user_id, 'report_status' => EventReport::DRAFT]
        );

        if ($report->wasRecentlyCreated) {
            ActivityLogger::log('report.created', 'Reporting',
                "Report started for \"{$event->title}\".", $user->user_id, 'EventReport', $report->report_id);
        }

        return $report;
    }

    /**
     * Request an AI draft from the Google Gemini API.
     *
     * The analytics are computed FIRST and sent as the only source of facts; the
     * same snapshot is stored with the draft so its figures can be audited.
     */
    public function generate(EventReport $report, User $user, ?string $requestId = null): array
    {
        $requestId = self::cleanRequestId($requestId);

        // THE SAME REQUEST, ASKED AGAIN (a lost response, a reconnect): the
        // draft it produced is returned as it is - no second Gemini call, no
        // second version.
        if ($requestId && ($done = $this->versionForRequest($report, $requestId))) {
            return ['version' => $done, 'warnings' => [], 'replayed' => true];
        }

        // ONE GENERATION AT A TIME PER REPORT. A double click, a second tab or
        // an impatient retry while the first call is still with Google gets a
        // clear "already in progress" instead of a second, competing draft.
        $lock = $this->generationLock($report);
        if ($lock && ! $lock->get()) {
            $this->fail(409, 'GENERATION_IN_PROGRESS',
                'A draft for this report is already being generated. Wait a moment; it will appear in the version history.');
        }

        try {
            if ($requestId && ($done = $this->versionForRequest($report, $requestId))) {
                return ['version' => $done, 'warnings' => [], 'replayed' => true];
            }
            $report->refresh();
            $this->assertDraft($report);
            // CHECKED AGAIN AT GENERATION, not just when the report was opened: an
            // event can be put back on hold or cancelled after the fact, and no
            // third-party call is made for an event that is not over.
            $this->assertEventIsDone($report->event);

            $snapshot = $this->analytics->snapshot($report->event);
            $draft    = $this->gemini->generate($snapshot);      // throws; nothing written yet

            $version = $this->addVersion($report, $user, ReportVersion::AI, $draft['narrative'], $snapshot, array_filter([
                'provider'           => 'Google Gemini API',
                'model'              => $draft['model'],
                'generated_at'       => now()->toIso8601String(),
                'warnings'           => $draft['warnings'],
                // Figures are written by EUnify (NarrativeComposer); this records
                // how many model sentences were left out for stating one anyway.
                'dropped_sentences'  => $draft['dropped_sentences'] ?? 0,
                'structured_output'  => $draft['structured_output'] ?? false,
                'request_id'         => $requestId,
            ], fn ($v) => $v !== null));
        } finally {
            $lock?->release();
        }

        // THE DRAFT IS SAVED. Nothing below may turn that into a failure: the
        // audit entry and the live-update broadcast are secondary, and a
        // problem with either is logged, not reported as a failed generation.
        try {
            ActivityLogger::log('report.ai_draft_generated', 'Reporting',
                "Google Gemini API draft created as version {$version->version_number}.",
                $user->user_id, 'EventReport', $report->report_id);
        } catch (\Throwable $e) {
            Log::warning('Report draft saved; audit entry failed', ['report_id' => $report->report_id,
                'version' => $version->version_number, 'error' => $e->getMessage()]);
        }
        $this->announce($report, 'generated', $version);
        Log::info('Gemini draft saved', ['report_id' => $report->report_id, 'version' => $version->version_number,
            'request_id' => $requestId, 'attempts' => $draft['attempts'] ?? 1]);

        return ['version' => $version, 'warnings' => $draft['warnings'], 'replayed' => false];
    }

    /** A client-chosen idempotency key: letters, digits, '-' and '_' only, at most 64. */
    public static function cleanRequestId(?string $id): ?string
    {
        $id = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $id), 0, 64);
        return strlen($id) >= 8 ? $id : null;
    }

    /** The AI version a given request already produced, if any. */
    public function versionForRequest(EventReport $report, string $requestId): ?ReportVersion
    {
        return ReportVersion::where('report_id', $report->report_id)->where('source', ReportVersion::AI)
            ->orderByDesc('version_number')->get()
            ->first(fn ($v) => ($v->payload()['ai']['request_id'] ?? null) === $requestId);
    }

    /** Per-report generation lock; null (no locking) if the cache store cannot lock. */
    protected function generationLock(EventReport $report)
    {
        try {
            // Longer than the slowest generation (retries included), so it
            // cannot expire under a request that is still running.
            return Cache::lock('eunify:report-generate:' . $report->report_id, 180);
        } catch (\Throwable $e) {
            Log::warning('Report generation lock unavailable', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** Save the organizer's wording as a new version. */
    public function save(EventReport $report, User $user, string $narrative, ?int $baseVersionId,
                         ?int $restoredFrom = null): ReportVersion
    {
        $this->assertDraft($report);

        $narrative = trim(str_replace("\r\n", "\n", $narrative));
        if ($narrative === '') {
            $this->fail(422, 'NARRATIVE_REQUIRED', 'The narrative cannot be empty.');
        }

        $snapshot = $this->analytics->snapshot($report->event);

        $version = DB::transaction(function () use ($report, $user, $narrative, $baseVersionId, $snapshot, $restoredFrom) {
            // Lock the report row so two saves cannot both pass the check below.
            $locked = EventReport::whereKey($report->report_id)->lockForUpdate()->first();

            if ((int) $locked->current_version_id !== (int) $baseVersionId) {
                $this->fail(409, 'VERSION_CONFLICT',
                    'This report changed since you opened it (a newer version exists). '
                  . 'Your text was not saved - copy it, reload the report, and save again.');
            }

            return $this->addVersion($locked, $user, ReportVersion::HUMAN, $narrative, $snapshot, null,
                array_filter(['based_on_version_id' => $baseVersionId, 'restored_from_version_id' => $restoredFrom]));
        });

        ActivityLogger::log($restoredFrom ? 'report.version_restored' : 'report.narrative_saved', 'Reporting',
            "Organizer narrative saved as version {$version->version_number}.",
            $user->user_id, 'EventReport', $report->report_id);

        $report->refresh();
        $this->announce($report, 'saved', $version);

        return $version;
    }

    /** Make an earlier version's wording current again - as a new version. */
    public function restore(EventReport $report, ReportVersion $old, User $user, ?int $baseVersionId): ReportVersion
    {
        if ((int) $old->report_id !== (int) $report->report_id) {
            $this->fail(404, 'NOT_FOUND', 'That version does not belong to this report.');
        }

        return $this->save($report, $user, $old->narrative(), $baseVersionId, $old->version_id);
    }

    /**
     * The organizer approves the current version.
     *
     */
    public function finalize(EventReport $report, User $user): EventReport
    {
        $this->assertDraft($report);

        $current = $report->currentVersion;
        if (! $current || trim($current->narrative()) === '') {
            $this->fail(422, 'NARRATIVE_REQUIRED', 'Write or generate the narrative before finalizing.');
        }
        if ($current->source !== ReportVersion::HUMAN) {
            $this->fail(422, 'NARRATIVE_NOT_REVIEWED',
                'The current narrative is an unreviewed Google Gemini draft. Review it and save it '
              . '(with or without changes) before finalizing - AI output is never approved automatically.');
        }

        $saved = $current->payload()['analytics'] ?? null;

        // THE APPROVED VERSION MUST CARRY THE CURRENT FIGURES.
        $moved = EventAnalyticsService::changedFigures($saved, $this->analytics->snapshot($report->event));
        if ($moved) {
            $this->fail(409, 'FIGURES_CHANGED',
                'The event\'s figures changed after this narrative was saved. Review the narrative against the '
              . 'current figures and save it again before finalizing, so the approved version matches them.',
                ['figures' => $moved]);
        }

        return $this->transition($report, $user, EventReport::FINALIZED, 'finalized',
            "Report finalized (approved) at version {$current->version_number}.");
    }

    public function reopen(EventReport $report, User $user): EventReport
    {
        if ($report->report_status !== EventReport::FINALIZED) {
            $this->fail(409, 'REPORT_NOT_FINALIZED', 'Only a finalized report can be reopened for editing.');
        }
        return $this->transition($report, $user, EventReport::DRAFT, 'reopened', 'Report reopened for editing.');
    }

    public function archive(EventReport $report, User $user): EventReport
    {
        if ($report->report_status !== EventReport::FINALIZED) {
            $this->fail(409, 'REPORT_NOT_FINALIZED', 'Only a finalized report can be archived.');
        }
        return $this->transition($report, $user, EventReport::ARCHIVED, 'archived', 'Report archived.');
    }

    public function unarchive(EventReport $report, User $user): EventReport
    {
        if ($report->report_status !== EventReport::ARCHIVED) {
            $this->fail(409, 'REPORT_NOT_ARCHIVED', 'This report is not archived.');
        }
        return $this->transition($report, $user, EventReport::FINALIZED, 'unarchived',
            'Report restored from the archive.');
    }

    // ---------------------------------------------------------------- helpers

    protected function addVersion(EventReport $report, User $user, string $source, string $narrative,
                                  array $snapshot, ?array $ai = null, array $extra = []): ReportVersion
    {
        return DB::transaction(function () use ($report, $user, $source, $narrative, $snapshot, $ai, $extra) {
            $next = (int) ReportVersion::where('report_id', $report->report_id)->lockForUpdate()
                        ->max('version_number') + 1;

            $version = ReportVersion::create([
                'report_id'      => $report->report_id,
                'version_number' => $next,
                'source'         => $source,
                'created_by'     => $user->user_id,
                'content'        => json_encode(array_filter([
                    'narrative' => $narrative,
                    'analytics' => $snapshot,
                    'ai'        => $ai,
                ] + $extra, fn ($v) => $v !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);

            $report->forceFill(['current_version_id' => $version->version_id])->save();

            return $version;
        });
    }

    protected function transition(EventReport $report, User $user, string $to, string $action, string $log,
                                  ?array $changes = null): EventReport
    {
        $report->forceFill(['report_status' => $to])->save();

        ActivityLogger::log('report.' . $action, 'Reporting', $log,
            $user->user_id, 'EventReport', $report->report_id, $changes);

        $this->announce($report, $action, $report->currentVersion);

        return $report->refresh();
    }

    /**
     * A REPORT IS FOR AN EVENT THAT HAS HAPPENED.
     *
     * Enforced here, in the service every write path goes through, so a
     * disabled button is never the only thing standing in the way. The rule
     * itself is EventService's - the same lifecycle the rest of the system
     * reads.
     */
    protected function assertEventIsDone(Event $event): void
    {
        if ($reason = EventService::reportBlockReason($event)) {
            $this->fail(422, 'REPORT_EVENT_NOT_FINISHED', $reason);
        }
    }

    protected function assertDraft(EventReport $report): void
    {
        if ($report->report_status !== EventReport::DRAFT) {
            $this->fail(409, 'REPORT_LOCKED',
                "This report is {$report->report_status}. Reopen it before making changes, "
              . 'so the approved version is never replaced without your decision.');
        }
    }

    protected function announce(EventReport $report, string $action, ?ReportVersion $version): void
    {
        Realtime::dispatch(new ReportUpdated($report->report_id, $action,
            $version?->version_number, $report->report_status));
    }

    protected function fail(int $status, string $code, string $message, ?array $details = null): never
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => array_filter(['code' => $code, 'message' => $message, 'details' => $details]),
        ], $status));
    }
}
