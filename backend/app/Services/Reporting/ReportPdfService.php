<?php
namespace App\Services\Reporting;

use App\Models\{EventReport, ReportExport, ReportVersion, User};
use App\Services\ActivityLogger;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\{Log, Storage};
use Throwable;

/**
 * PDF EXPORT OF THE FINAL EVENT REPORT.
 *
 * WHAT GOES IN THE PDF IS THE APPROVED VERSION, AND ONLY IT:
 *   - the narrative of the report's CURRENT version, which for a Finalized or
 *     Archived report is necessarily a HumanEdited version - the organizer's
 *     saved wording, never a raw Gemini response
 *   - the analytics snapshot stored WITH that version, so the figures are the
 *     ones the organizer approved the text against, not whatever the data says
 *     on the day someone downloads it
 *
 * Charts are drawn as simple HTML bars: dompdf runs no JavaScript, and a bar is
 * the most legible way to show four counts on paper anyway.
 *
 * html() is a pure function of its input so the document can be checked
 * without the PDF engine; export() adds the engine, storage and the audit row.
 */
class ReportPdfService
{
    /** @return array{bytes: string, filename: string, export: ReportExport} */
    public function export(EventReport $report, User $user): array
    {
        if (! in_array($report->report_status, [EventReport::FINALIZED, EventReport::ARCHIVED], true)) {
            $this->fail(422, 'REPORT_NOT_FINALIZED',
                'Finalize the report before exporting it, so the PDF contains the approved narrative.');
        }

        $version = $report->currentVersion;
        if (! $version) {
            $this->fail(422, 'NARRATIVE_REQUIRED', 'This report has no saved narrative to export.');
        }

        if (! class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
            $this->fail(503, 'PDF_ENGINE_UNAVAILABLE',
                'The PDF engine is not installed on this server. Run: composer require barryvdh/laravel-dompdf');
        }

        $report->loadMissing('event');
        $hadAiDraft = ReportVersion::where('report_id', $report->report_id)
            ->where('source', ReportVersion::AI)->exists();

        $html = self::html([
            'report_id'      => $report->report_id,
            'report_status'  => $report->report_status,
            'version_number' => $version->version_number,
            'version_source' => $version->source,
            'version_saved'  => $version->created_at?->format('M j, Y g:i A'),
            'saved_by'       => $version->author?->full_name,
            'had_ai_draft'   => $hadAiDraft,
            'narrative'      => $version->narrative(),
            'analytics'      => $version->payload()['analytics'] ?? [],
            'exported_at'    => now()->format('M j, Y g:i A'),
        ]);

        try {
            $bytes = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4', 'portrait')->output();
        } catch (Throwable $e) {
            Log::error('Report PDF rendering failed', ['report_id' => $report->report_id, 'error' => $e->getMessage()]);
            $this->fail(500, 'PDF_GENERATION_FAILED',
                'The PDF could not be generated. The report itself is unaffected; please try again.');
        }

        $filename = self::filename($report->event->title ?? 'event', $version->version_number);
        $path = sprintf('reports/event-%d/report-%d-v%d-%s.pdf',
            $report->event_id, $report->report_id, $version->version_number, now()->format('YmdHis'));

        // The download does not depend on keeping a copy: if storage fails the
        // user still gets their PDF, and the failure is logged.
        $export = null;
        try {
            Storage::disk('local')->put($path, $bytes);
            $export = ReportExport::create([
                'report_id'   => $report->report_id,
                'version_id'  => $version->version_id,
                'file_type'   => 'PDF',
                'stored_path' => $path,
                'exported_by' => $user->user_id,
            ]);
            ActivityLogger::log('report.exported', 'Reporting',
                "Report version {$version->version_number} exported as PDF.",
                $user->user_id, 'EventReport', $report->report_id);
        } catch (Throwable $e) {
            Log::warning('Report PDF produced but not archived', ['report_id' => $report->report_id, 'error' => $e->getMessage()]);
        }

        return ['bytes' => $bytes, 'filename' => $filename, 'export' => $export];
    }

    public static function filename(string $title, int $version): string
    {
        $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $title), '-') ?: 'Event';
        return "Event-Report-{$slug}-v{$version}.pdf";
    }

    // ------------------------------------------------------------------ pure

    public static function html(array $d): string
    {
        $a     = $d['analytics'] ?? [];
        $e     = $a['event'] ?? [];
        $reg   = $a['registration'] ?? ['applicable' => false];
        $att   = $a['attendance'] ?? ['applicable' => false];
        $srv   = $a['survey'] ?? ['applicable' => false];
        $h     = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $na    = fn ($block) => '<span class="na">Not applicable' .
                 (! empty($block['reason']) ? ' — ' . $h($block['reason']) : '') . '</span>';

        $statusLabel = $d['report_status'] === 'Finalized' ? 'Finalized (Approved)' : $d['report_status'];
        $provenance  = $d['had_ai_draft']
            ? 'Narrative: initial draft generated with the Google Gemini API (third-party AI), then reviewed, edited and approved by the organizer.'
            : 'Narrative: written and approved by the organizer.';

        // ---- summary cards
        $card = fn ($label, $value) => '<td class="card"><div class="cv">' . $value . '</div><div class="cl">' . $h($label) . '</div></td>';
        $registered = $reg['applicable'] ? $h($reg['registered']) : '<span class="na">N/A</span>';
        $attended   = ($att['applicable'] ?? false) ? $h($att['attended']) : '<span class="na">N/A</span>';
        $rate       = (($att['applicable'] ?? false) && isset($att['attendance_rate']) && $att['attendance_rate'] !== null)
                        ? $h($att['attendance_rate']) . '%' : '<span class="na">N/A</span>';
        $responses  = ($srv['applicable'] ?? false) ? $h($srv['response_count']) : '<span class="na">N/A</span>';

        $cards = '<table class="cards"><tr>'
            . $card('Registered participants', $registered)
            . $card('Attended', $attended)
            . $card('Attendance rate', $rate)
            . $card('Survey responses', $responses)
            . '</tr></table>';

        // ---- bars
        // Rows are [label, value] or [label, value, fullScale]. Counts are drawn
        // against the largest count; a rating is drawn against ITS OWN scale, so
        // 3.0 / 5 is a 60% bar however the other questions scored.
        $bars = function (array $rows, string $color) use ($h) {
            $max = max(1, ...array_map(fn ($r) => (float) $r[1], $rows));
            $out = '<table class="bars">';
            foreach ($rows as $row) {
                [$label, $value] = $row;
                $full = isset($row[2]) && $row[2] > 0 ? (float) $row[2] : $max;
                $w = round(min(1, (float) $value / $full) * 100, 1);
                $out .= '<tr><td class="bl">' . $h($label) . '</td><td class="bt"><div class="bar" style="width:'
                      . $w . '%;background:' . $color . '"></div></td><td class="bv">' . $h($value) . '</td></tr>';
            }
            return $out . '</table>';
        };

        $attendanceChart = ($att['applicable'] ?? false)
            ? $bars(array_map(fn ($k) => [$k, (int) ($att['records_by_status'][$k] ?? 0)],
                              ['Present', 'Late', 'Absent', 'Excused']), '#7a1f2b')
              . '<p class="note">' . (isset($att['record_count']) ? $h($att['record_count']) . ' attendance records' : 'Attendance records')
              . ' across ' . $h($att['session_count']) . ' session(s). '
              . 'A person present at several sessions has several records; "Attended" above counts people '
              . 'present or late in at least one session.'
              . (($att['session_count'] ?? 0) > 1 && isset($att['attended_every_session'])
                    ? ' ' . $h($att['attended']) . ' attended at least one session; '
                      . $h($att['attended_every_session']) . ' attended every session.' : '')
              . (! empty($att['attended_without_registration'])
                    ? ' ' . $h($att['attended_without_registration']) . ' of those attending had no active registration.' : '')
              . '</p>'
            : '<p>' . $na($att) . '</p>';

        $regVsAtt = ($reg['applicable'] && ($att['applicable'] ?? false))
            ? $bars([['Registered', (int) $reg['registered']],
                     ['Registered and attended', (int) ($att['registered_attended'] ?? 0)]], '#c9a227')
              . (isset($att['attendance_rate_basis'])
                    ? '<p class="note">Attendance rate: ' . $h($att['attendance_rate_basis']) . '.</p>' : '')
            : '<p>' . $na(! $reg['applicable'] ? $reg : $att) . '</p>';

        // ---- per-session table (only when there is more than one session)
        $sessionTable = '';
        // ---- day by day (only when sessions ran on more than one date)
        if (($att['applicable'] ?? false) && count($att['daily'] ?? []) > 1) {
            $sessionTable .= '<table class="grid"><tr><th>Day</th><th>Date</th><th>Present</th><th>Late</th><th>Absent</th><th>Excused</th><th>Records</th><th>Attended (people)</th></tr>';
            foreach ($att['daily'] as $day) {
                $sessionTable .= '<tr><td>' . (($day['day'] ?? null) !== null ? 'Day ' . $h($day['day']) : 'Outside recorded dates') . '</td><td>' . $h($day['date_label']) . '</td><td>'
                    . $h($day['records_by_status']['Present']) . '</td><td>' . $h($day['records_by_status']['Late']) . '</td><td>'
                    . $h($day['records_by_status']['Absent']) . '</td><td>' . $h($day['records_by_status']['Excused']) . '</td><td>'
                    . $h($day['record_count']) . '</td><td>' . $h($day['attended']) . '</td></tr>';
            }
            $sessionTable .= '</table>';
        }
        if (($att['applicable'] ?? false) && count($att['sessions'] ?? []) > 1) {
            $dated = (bool) array_filter(array_column($att['sessions'], 'date'));
            $sessionTable .= '<table class="grid"><tr><th>Session</th>' . ($dated ? '<th>Date</th>' : '')
                . '<th>Present</th><th>Late</th><th>Absent</th><th>Excused</th><th>Attended (people)</th></tr>';
            foreach ($att['sessions'] as $s) {
                // Saved versions from before the field existed: Present + Late,
                // which is the same number (one record per person per session).
                $people = $s['attended'] ?? ((int) $s['Present'] + (int) $s['Late']);
                $sessionTable .= '<tr><td>' . $h($s['session_name']) . '</td>'
                    . ($dated ? '<td>' . $h(! empty($s['date']) ? NarrativeValidator::label($s['date']) : '') . '</td>' : '')
                    . '<td>' . $h($s['Present']) . '</td><td>'
                    . $h($s['Late']) . '</td><td>' . $h($s['Absent']) . '</td><td>' . $h($s['Excused']) . '</td><td>'
                    . $h($people) . '</td></tr>';
            }
            $sessionTable .= '</table>';
        }

        // ---- survey summary
        if ($srv['applicable'] ?? false) {
            $survey = '<p>' . $h($srv['response_count']) . ' response(s) to ' . $h($srv['survey_count']) . ' survey(s).'
                . (! empty($srv['overall_rating']['label']) ? ' Overall average rating: <b>' . $h($srv['overall_rating']['label']) . '</b>'
                    . (! empty($srv['overall_rating']['normalised']) ? ' (mixed 1-5 and 1-10 scales, normalised to 5)' : '') . '.' : '')
                . (! empty($srv['note']) ? ' ' . $h($srv['note']) : '') . '</p>';
            $ratingRows = [];
            foreach ($srv['questions'] ?? [] as $q) {
                if ($q['type'] === 'Rating' && $q['average'] !== null) {
                    $ratingRows[] = [$q['question'] . ' (out of ' . $q['scale'] . ')', $q['average'], $q['scale']];
                }
            }
            if ($ratingRows) $survey .= $bars($ratingRows, '#2f6f4f');
            foreach ($srv['questions'] ?? [] as $q) {
                if ($q['type'] === 'MultipleChoice') {
                    $survey .= '<p class="q">' . $h($q['question']) . '</p>'
                             . $bars(array_map(fn ($o) => [$o['option'], $o['count']], $q['options'] ?? []), '#2f6f4f');
                } elseif (! in_array($q['type'], ['Rating', 'MultipleChoice'], true)) {
                    $survey .= '<p class="note">' . $h($q['question']) . ': ' . $h($q['text_response_count'] ?? 0)
                             . ' written response(s) (not reproduced in this report).</p>';
                }
            }
        } else {
            $survey = '<p>' . $na($srv) . '</p>';
        }

        // ---- narrative: paragraphs, escaped
        $narrative = implode('', array_map(fn ($p) => '<p>' . nl2br($h(trim($p))) . '</p>',
            array_filter(preg_split("/\n\s*\n/", (string) $d['narrative']), fn ($p) => trim($p) !== '')));

        $info = [
            ['Event', $e['title'] ?? ''],
            ['Date', $e['date_label'] ?? ''],
            ...(! empty($e['schedule']) && ($e['schedule']['session_date_label'] ?? null) !== ($e['date_label'] ?? null)
                ? [['Attendance sessions held', ($e['schedule']['session_date_label'] ?? '')
                    . (! empty($e['schedule']['outside_event_dates']) ? ' (outside the event\'s recorded dates)' : '')]]
                : []),
            ['Category', $e['category'] ?? '—'],
            ['Mode', $e['event_mode'] ?? '—'],
            ['Venue', ($e['event_mode'] ?? '') === 'Online'
                        ? 'Online' . (! empty($e['has_meeting_link']) ? ' (meeting link provided)' : '')
                        : ($e['venue'] ?? '—')],
            ['Organizer', $e['organizer'] ?? '—'],
        ];
        $infoRows = implode('', array_map(fn ($r) => '<tr><th>' . $h($r[0]) . '</th><td>' . $h($r[1]) . '</td></tr>', $info));

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #222; }
            h1 { color: #7a1f2b; font-size: 18px; margin: 0 0 2px; }
            h2 { color: #7a1f2b; font-size: 12px; border-bottom: 1px solid #ddd; padding-bottom: 3px; margin: 16px 0 6px; text-transform: uppercase; letter-spacing: .5px; }
            .meta { color: #666; font-size: 9px; margin-bottom: 10px; }
            table.info th { text-align: left; width: 90px; color: #666; font-weight: normal; padding: 2px 6px 2px 0; }
            table.info td { padding: 2px 0; }
            table.cards { width: 100%; border-collapse: separate; border-spacing: 6px 0; }
            td.card { border: 1px solid #e3dcd5; border-radius: 6px; padding: 8px; text-align: center; width: 25%; }
            .cv { font-size: 18px; font-weight: bold; color: #7a1f2b; }
            .cl { font-size: 9px; color: #666; }
            table.bars { width: 100%; border-collapse: collapse; margin: 4px 0; }
            td.bl { width: 38%; padding: 2px 6px 2px 0; }
            td.bt { width: 52%; background: #f3efeb; }
            td.bv { width: 10%; text-align: right; padding-left: 6px; font-weight: bold; }
            div.bar { height: 11px; }
            table.grid { width: 100%; border-collapse: collapse; margin-top: 6px; }
            table.grid th, table.grid td { border: 1px solid #e3dcd5; padding: 3px 5px; text-align: left; }
            .na { color: #888; font-style: italic; }
            .note { color: #666; font-size: 9px; }
            .q { font-weight: bold; margin: 8px 0 2px; }
            .narrative p { line-height: 1.5; text-align: justify; margin: 0 0 8px; }
            .foot { margin-top: 18px; font-size: 8.5px; color: #777; border-top: 1px solid #ddd; padding-top: 5px; }
          </style></head><body>'
          . '<h1>Event Report</h1>'
          . '<div class="meta">EUnify · Manuel S. Enverga University Foundation · Report #' . $h($d['report_id'])
          . ' · Version ' . $h($d['version_number']) . ' · ' . $h($statusLabel) . '</div>'
          . '<h2>Event information</h2><table class="info">' . $infoRows . '</table>'
          . '<h2>Summary</h2>' . $cards
          . '<h2>Attendance</h2>' . $attendanceChart . $sessionTable
          . '<h2>Registration vs attendance</h2>' . $regVsAtt
          . '<h2>Survey summary</h2>' . $survey
          . '<h2>Narrative</h2><div class="narrative">' . $narrative . '</div>'
          . '<div class="foot">' . $h($provenance) . '<br>Version ' . $h($d['version_number'])
          . ($d['version_saved'] ? ' saved ' . $h($d['version_saved']) : '')
          . (! empty($d['saved_by']) ? ' by ' . $h($d['saved_by']) : '')
          . ' · Figures as recorded in EUnify when this version was saved'
          . (! empty($a['generated_at']) ? ' (' . $h(substr($a['generated_at'], 0, 16)) . ')' : '')
          . ' · Exported ' . $h($d['exported_at']) . '</div>'
          . '</body></html>';
    }

    protected function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
