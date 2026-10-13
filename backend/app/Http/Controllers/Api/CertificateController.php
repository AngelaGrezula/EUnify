<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Event, EventCertificate};
use App\Services\{CertificateService, FileStorageService};
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    public function __construct(
        private CertificateService $certificates,
        private FileStorageService $files,
    ) {}

    protected function eventHasSurvey(\App\Models\Event $event): bool
    {
        return $event->enable_surveys && $event->surveys()->exists();
    }

    public function show(Request $request, Event $event)
    {
        $this->authorize('manageCertificate', $event);

        return $this->ok([
            'enabled' => (bool) $event->enable_certificates,
            'config'  => $this->certificates->configFor($event),

            'event_status' => $event->event_status,
            'has_survey'   => $this->eventHasSurvey($event),
        ]);
    }

    public function toggle(Request $request, Event $event)
    {
        $this->authorize('manageCertificate', $event);

        $data = $request->validate(['enabled' => ['required','boolean']]);
        $event->update(['enable_certificates' => $data['enabled']]);

        return $this->ok(['enabled' => (bool) $event->fresh()->enable_certificates]);
    }

    public function update(Request $request, Event $event)
    {
        $this->authorize('manageCertificate', $event);

        $data = $request->validate([
            'require_registration' => ['sometimes','boolean'],
            'require_attendance'   => ['sometimes','boolean'],
            'require_survey'       => ['sometimes','boolean'],

            'name_y'         => ['sometimes','integer','min:0','max:794'],
            'name_font_size' => ['sometimes','integer','min:10','max:96'],
            'name_color'     => ['sometimes','string','regex:/^#[0-9a-fA-F]{6}$/'],
            'issued_title'   => ['sometimes','string','max:200'],
        ]);

        $config = $this->certificates->configFor($event);

        $next = [
            'registration' => $data['require_registration'] ?? $config->require_registration,
            'attendance'   => $data['require_attendance']   ?? $config->require_attendance,
            'survey'       => $data['require_survey']       ?? $config->require_survey,
        ];

        if (! $next['registration'] && ! $next['attendance'] && ! $next['survey']) {
            return $this->fail('NO_CERTIFICATE_REQUIREMENT',
                'Select at least one requirement participants must satisfy before a '
              . 'certificate becomes available.', 422);
        }

        if ($next['survey'] && ! $this->eventHasSurvey($event) && $event->event_status !== 'Draft') {
            return $this->fail('SURVEY_REQUIREMENT_UNAVAILABLE',
                'This event has no survey, so survey completion cannot be required. '
              . 'Enable and create the event survey first.', 422);
        }

        $config->update($data + ['configured_by' => $request->user()->user_id]);

        return $this->ok($config->fresh());
    }

    public function uploadTemplate(Request $request, Event $event)
    {
        $this->authorize('manageCertificate', $event);
        $request->validate(['file' => ['required','file']]);

        $attachment = $this->files->store(
            $event, $request->file('file'), 'certificate_template', $request->user()->user_id);

        $config = $this->certificates->configFor($event);
        $config->update([
            'template_path' => $attachment->stored_path,
            'template_mime' => $attachment->mime_type,
            'configured_by' => $request->user()->user_id,
        ]);

        return $this->ok($config->fresh());
    }

    public function preview(Request $request, Event $event)
    {
        $this->authorize('manageCertificate', $event);

        $data = $request->validate([
            'sample_name' => ['nullable','string','max:150'],
        ]);

        $pdf = $this->certificates->preview($event, $data['sample_name'] ?? 'Juan Dela Cruz');

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="certificate-preview.pdf"',
        ]);
    }

    public function myEligibility(Request $request, Event $event)
    {
        $userId = $request->user()->user_id;

        return $this->ok($this->certificates->evaluate($event, $userId));
    }

    public function download(Request $request, Event $event)
    {
        $user = $request->user();

        if (! $event->enable_certificates) {
            return $this->fail('CERTIFICATES_DISABLED',
                'Certificates are not enabled for this event.', 404);
        }

        $evaluation = $this->certificates->evaluate($event, $user->user_id);

        if (! $evaluation['eligible']) {
            return $this->fail('NOT_ELIGIBLE',
                'You have not yet satisfied this event\'s certificate requirements.', 403,
                ['missing' => $evaluation['missing']]);
        }

        $name = trim($user->first_name . ' ' . $user->last_name);
        $pdf  = $this->certificates->render($event, $user);

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'
                                   . $this->certificates->filenameFor($event, $name) . '"',
        ]);
    }
}
