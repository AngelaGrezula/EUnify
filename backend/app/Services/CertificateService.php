<?php
namespace App\Services;

use App\Models\{Event, EventCertificate, User, AttendanceRecord};
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Certificates of Participation.
 *
 * DESIGN, and why it is this simple:
 *
 * The organizer uploads a background image with an empty band where a name
 * belongs. The system centres the participant's verified name horizontally and
 * places it at a configurable vertical offset. That is the whole layout model -
 * no drag-and-drop editor, no coordinate pairs, no font uploads. One number
 * ("how far down") covers every sensible certificate design, and it is the one
 * thing a drag editor would have produced anyway.
 *
 * NOTHING IS STORED. The PDF is generated on demand from the template plus the
 * participant's name off their user record. There is no saved artifact to
 * tamper with, nothing goes stale when the organizer changes the template, and
 * a participant can never influence the name that is printed.
 *
 * ELIGIBILITY IS ATTENDANCE, NOT REGISTRATION. Present and Late qualify;
 * Absent and Excused do not. Registering for an event you did not attend earns
 * no certificate.
 */
class CertificateService
{
    /** Attendance statuses that satisfy the attendance requirement. */
    public const ELIGIBLE_STATUSES = ['Present', 'Late'];

    /**
     * THE SINGLE SOURCE OF TRUTH for certificate eligibility.
     *
     * Web, mobile, university participants and guests all resolve through this
     * one method. Duplicating the rules per client is how they drift, and a
     * client-side copy would be advisory anyway - the server decides.
     *
     * The organizer selects which of the three prerequisites apply. Selected
     * requirements are combined with AND: an enabled requirement MUST be
     * satisfied, and a disabled one MUST NOT block eligibility. That is why
     * each requirement is evaluated independently and only then filtered by
     * whether it was enabled - rather than short-circuiting on a fixed order,
     * which would make "attendance only" silently depend on registration.
     *
     * Accepts EITHER an institutional user or an external/guest participant,
     * because the same certificate rules apply to both. Exactly one should be
     * supplied, mirroring the user_id XOR external_participant_id rule the
     * attendance and survey tables already enforce.
     *
     * @return array{eligible: bool, requirements: array, satisfied: array, missing: array}
     */
    public function evaluate(Event $event, ?int $userId = null, ?int $externalId = null): array
    {
        $config = $this->configFor($event);

        $requirements = [
            'registration' => (bool) $config->require_registration,
            'attendance'   => (bool) $config->require_attendance,
            'survey'       => (bool) $config->require_survey,
        ];

        // NO PARTICIPANT MEANS NOTHING IS SATISFIED.
        //
        // Each helper below narrows its query with when($id, ...), so calling
        // evaluate() with neither identifier left every clause unapplied and
        // asked "does ANY registration / attendance / submission exist for this
        // event" - which is true as soon as one other person took part. A guest
        // with no participation row would have been reported eligible off the
        // back of somebody else's attendance. The requirements are still
        // reported in full, so a caller can show what is outstanding.
        $satisfied = ($userId || $externalId)
            ? [
                'registration' => $this->hasRegistration($event, $userId, $externalId),
                'attendance'   => $this->hasQualifyingAttendance($event, $userId, $externalId),
                'survey'       => $this->hasCompletedSurvey($event, $userId, $externalId),
            ]
            : ['registration' => false, 'attendance' => false, 'survey' => false];

        // Only ENABLED requirements can withhold a certificate.
        $missing = [];
        foreach ($requirements as $key => $required) {
            if ($required && ! $satisfied[$key]) $missing[] = $key;
        }

        return [
            'enabled'      => (bool) $event->enable_certificates,
            'eligible'     => $event->enable_certificates && $missing === [],
            'requirements' => $requirements,
            'satisfied'    => $satisfied,
            'missing'      => $missing,
        ];
    }

    /** Convenience wrapper for the common yes/no question. */
    public function isEligible(Event $event, ?int $userId = null, ?int $externalId = null): bool
    {
        return $this->evaluate($event, $userId, $externalId)['eligible'];
    }

    /** An active registration for this event. */
    protected function hasRegistration(Event $event, ?int $userId, ?int $externalId): bool
    {
        return $event->registrations()
            ->where('registration_status', 'Registered')
            ->when($userId,     fn ($q) => $q->where('user_id', $userId))
            ->when($externalId, fn ($q) => $q->where('external_participant_id', $externalId))
            ->exists();
    }

    /**
     * A Present or Late attendance record for any session of this event.
     * Absent and Excused do not qualify.
     */
    protected function hasQualifyingAttendance(Event $event, ?int $userId, ?int $externalId): bool
    {
        return AttendanceRecord::query()
            ->whereIn('attendance_status', self::ELIGIBLE_STATUSES)
            ->when($userId,     fn ($q) => $q->where('user_id', $userId))
            ->when($externalId, fn ($q) => $q->where('external_participant_id', $externalId))
            ->whereHas('session', fn ($q) => $q->where('event_id', $event->event_id))
            ->exists();
    }

    /**
     * A submitted response to one of the event's surveys.
     *
     * Reads survey_submissions, which records WHO submitted purely to prevent
     * duplicates. Anonymity is unaffected: this asks whether a submission
     * exists, never which answers it contained, so no response is attributable.
     */
    protected function hasCompletedSurvey(Event $event, ?int $userId, ?int $externalId): bool
    {
        $surveyIds = $event->surveys()->pluck('survey_id');
        if ($surveyIds->isEmpty()) return false;

        return \App\Models\SurveySubmission::whereIn('survey_id', $surveyIds)
            ->when($userId,     fn ($q) => $q->where('user_id', $userId))
            ->when($externalId, fn ($q) => $q->where('external_participant_id', $externalId))
            ->exists();
    }

    /**
     * Render the certificate as a PDF string.
     *
     * The background is inlined as a data URI rather than referenced by path,
     * because the PDF renderer runs without the application's storage context
     * and a private path would either fail to resolve or, worse, force us to
     * expose the file publicly.
     */
    /**
     * Render for an explicit name.
     *
     * Shared by university participants and guests so there is ONE generator.
     * The name always comes from the EUnify identity - a university profile or
     * guest_participants.full_name - never from an attendance report, where a
     * Zoom display name might read "Juan D."
     */
    public function renderForName(Event $event, string $name): string
    {
        $config = $this->configFor($event);

        if (! $config->template_path) {
            $this->fail(422, 'NO_CERTIFICATE_TEMPLATE',
                'This event has no certificate template configured yet.');
        }

        return $this->pdfFromHtml($this->buildHtml($config, $name));
    }

    public function render(Event $event, User $participant): string
    {
        $config = $this->configFor($event);

        if (! $config->template_path) {
            $this->fail(422, 'NO_CERTIFICATE_TEMPLATE',
                'This event has no certificate template configured yet.');
        }

        return $this->pdfFromHtml(
            $this->buildHtml($config, $participant->full_name ?? trim($participant->first_name.' '.$participant->last_name))
        );
    }

    /** Preview with an organizer-supplied sample name. Same renderer, no eligibility. */
    public function preview(Event $event, string $sampleName): string
    {
        $config = $this->configFor($event);

        if (! $config->template_path) {
            $this->fail(422, 'NO_CERTIFICATE_TEMPLATE',
                'Upload a certificate background before previewing.');
        }

        return $this->pdfFromHtml($this->buildHtml($config, $sampleName));
    }

    /**
     * The event's certificate configuration, creating it on first use.
     *
     * THE REFRESH IS LOAD-BEARING. firstOrCreate() inserts only the attributes
     * it is handed; columns that rely on a database DEFAULT are never read back
     * into the in-memory model. The row on disk correctly had
     * require_attendance = 1 while the object returned here had NULL, so
     * evaluate() saw no requirements at all, found nothing missing, and
     * declared everyone eligible - including Absent participants.
     *
     * refresh() re-reads the row, so the DEFAULTS DECLARED IN THE SCHEMA remain
     * the single source of truth. The alternative - repeating
     * require_attendance = true here - would duplicate the default in two
     * places and let them drift.
     */
    public function configFor(Event $event): EventCertificate
    {
        $config = EventCertificate::firstOrCreate(
            ['event_id' => $event->event_id],
            ['name_y' => 400, 'name_font_size' => 36, 'name_color' => '#000000']
        );

        if ($config->wasRecentlyCreated) {
            $config->refresh();
        }

        return $config;
    }

    /**
     * The certificate as a single full-bleed page.
     *
     * Landscape A4 at 96dpi is roughly 1123x794px, which is the coordinate
     * space name_y is expressed in, so the number the organizer types in the
     * preview is the number that positions the name in the final PDF.
     */
    protected function buildHtml(EventCertificate $config, string $name): string
    {
        $background = $this->templateDataUri($config);
        $safeName   = e($name);
        $y          = (int) $config->name_y;
        $size       = (int) $config->name_font_size;
        $color      = preg_match('/^#[0-9a-fA-F]{6}$/', $config->name_color) ? $config->name_color : '#000000';

        return <<<HTML
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
  @page { margin: 0; size: A4 landscape; }
  body  { margin: 0; padding: 0; width: 1123px; height: 794px; position: relative; }
  .bg   { position: absolute; top: 0; left: 0; width: 1123px; height: 794px; }
  .name { position: absolute; left: 0; width: 1123px; top: {$y}px;
          text-align: center; font-family: DejaVu Serif, serif;
          font-size: {$size}px; color: {$color}; }
</style></head>
<body>
  <img class="bg" src="{$background}">
  <div class="name">{$safeName}</div>
</body></html>
HTML;
    }

    /** The stored template as a base64 data URI. */
    protected function templateDataUri(EventCertificate $config): string
    {
        $bytes = Storage::disk('local')->get($config->template_path);
        $mime  = $config->template_mime ?: 'image/png';

        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }

    /**
     * HTML to PDF.
     *
     * Kept behind one method so the renderer is a single, replaceable seam. It
     * requires barryvdh/laravel-dompdf; if the package is absent the failure is
     * explicit rather than a fatal class-not-found deep inside a download.
     */
    protected function pdfFromHtml(string $html): string
    {
        if (! class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
            $this->fail(503, 'PDF_ENGINE_UNAVAILABLE',
                'The PDF engine is not installed on this server. '
              . 'Run: composer require barryvdh/laravel-dompdf');
        }

        return \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)
            ->setPaper('a4', 'landscape')
            ->output();
    }

    /** "Surname, Firstname - Event.pdf", safe for a Content-Disposition header. */
    public function filenameFor(Event $event, string $name): string
    {
        $slug = preg_replace('/[^A-Za-z0-9]+/', '-', $name . '-' . $event->title);
        return trim($slug, '-') . '.pdf';
    }

    protected function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
