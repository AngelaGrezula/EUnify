<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Http\Controllers\Api\EventReportController;
use App\Services\Reporting\{EventAnalyticsService, ReportPdfService};

/**
 * NARRATIVE REPORT / VISUAL ANALYTICS COUNTING RULES, from raw facts.
 *
 * build() is the pure function every report figure comes from (cards, charts,
 * session table, the Gemini facts and the PDF), so the rules are pinned here
 * without a database. Keys are 'u<user_id>' / 'x<external_participant_id>'.
 */
class ReportMetricsTest extends TestCase
{
    use UsesEunifySchema;

    private function raw(array $registered, array $sessions, array $records, array $over = []): array
    {
        return array_merge([
            'registration_enabled' => true, 'attendance_enabled' => true,
            'registered' => $registered,
            'sessions' => array_map(fn ($id) => ['session_id' => $id, 'session_name' => "Day {$id}"], $sessions),
            'records' => array_map(fn ($r) => ['session_id' => $r[0], 'key' => $r[1], 'status' => $r[2]], $records),
            'surveys_enabled' => false,
        ], $over);
    }

    public function test_registered_participants_without_any_attendance_lower_the_rate(): void
    {
        $att = EventAnalyticsService::build($this->raw(['u1', 'u2', 'u3', 'u4'], [1],
            [[1, 'u1', 'Present'], [1, 'u2', 'Late']]))['attendance'];

        $this->assertSame(2, $att['attended']);
        $this->assertSame(2, $att['registered_attended']);
        $this->assertSame(2, $att['registered_without_record']);
        $this->assertSame(50.0, (float) $att['attendance_rate']);
        $this->assertSame(0, $att['attended_without_registration']);
    }

    public function test_the_same_person_at_several_sessions_is_one_attendee_but_several_records(): void
    {
        $att = EventAnalyticsService::build($this->raw(['u1', 'u2'], [1, 2, 3], [
            [1, 'u1', 'Present'], [2, 'u1', 'Late'], [3, 'u1', 'Present'],
            [1, 'u2', 'Absent'],  [2, 'u2', 'Present'],
        ]))['attendance'];

        $this->assertSame(2, $att['attended'], 'people, not records');
        $this->assertSame(5, $att['record_count']);
        $this->assertSame(['Present' => 3, 'Late' => 1, 'Absent' => 1, 'Excused' => 0], $att['records_by_status']);
        $this->assertSame(1, $att['attended_every_session'], 'u2 was absent from Day 1 and missing from Day 3');
        $this->assertSame([1, 2, 1], array_column($att['sessions'], 'attended'));
        $this->assertSame(100.0, (float) $att['attendance_rate']);
    }

    public function test_walk_ins_count_as_attended_but_not_in_the_rate(): void
    {
        $att = EventAnalyticsService::build($this->raw(['u1', 'u2'], [1],
            [[1, 'u1', 'Present'], [1, 'u9', 'Present'], [1, 'x4', 'Late']]))['attendance'];

        $this->assertSame(3, $att['attended']);
        $this->assertSame(1, $att['registered_attended']);
        $this->assertSame(2, $att['attended_without_registration']);
        $this->assertSame(50.0, (float) $att['attendance_rate'], 'the rate never exceeds 100% because of walk-ins');
    }

    public function test_excused_and_absent_are_records_not_attendance_and_no_registration_means_no_rate(): void
    {
        $att = EventAnalyticsService::build($this->raw([], [1],
            [[1, 'u1', 'Excused'], [1, 'u2', 'Absent'], [1, 'u3', 'Present']],
            ['registration_enabled' => false]))['attendance'];

        $this->assertSame(1, $att['attended']);
        $this->assertNull($att['attendance_rate']);
        $this->assertStringContainsString('Registration was not required', $att['attendance_rate_reason']);
        $this->assertSame(3, $att['record_count']);
    }

    public function test_the_pdf_carries_the_same_people_and_record_figures(): void
    {
        $analytics = EventAnalyticsService::build($this->raw(['u1', 'u2', 'u3'], [1, 2], [
            [1, 'u1', 'Present'], [1, 'u2', 'Late'], [2, 'u2', 'Present'], [2, 'u3', 'Present'], [2, 'u7', 'Present'],
        ]));
        $html = ReportPdfService::html(['analytics' => $analytics, 'report_status' => 'Finalized',
            'had_ai_draft' => false, 'narrative' => 'Text.', 'version_number' => 1, 'report_id' => 1,
            'saved_by' => 'X', 'version_saved' => now()->toIso8601String(), 'exported_at' => now()->toIso8601String()]);

        $this->assertStringContainsString('Attended (people)', $html);
        $this->assertStringContainsString('4 attended at least one session; 1 attended every session.', $html);
        $this->assertStringContainsString('1 of those attending had no active registration.', $html);
    }

    public function test_a_draft_lists_the_figures_that_moved_since_its_narrative_was_saved(): void
    {
        $saved = EventAnalyticsService::build($this->raw(['u1', 'u2'], [1], [[1, 'u1', 'Present']]));
        $live  = EventAnalyticsService::build($this->raw(['u1', 'u2'], [1], [[1, 'u1', 'Present'], [1, 'u2', 'Late']]));

        $changed = collect(EventReportController::changedFigures($saved, $live))->keyBy('metric');
        $this->assertSame(1, $changed['attendance.attended']['saved']);
        $this->assertSame(2, $changed['attendance.attended']['live']);
        $this->assertTrue($changed->has('attendance.attendance_rate'));
        $this->assertFalse($changed->has('registration.registered'), 'unchanged figures are not listed');

        $this->assertSame([], EventReportController::changedFigures($live, $live));
        $this->assertSame([], EventReportController::changedFigures(null, $live));
    }
}
