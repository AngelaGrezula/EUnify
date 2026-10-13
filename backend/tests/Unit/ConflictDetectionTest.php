<?php
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Carbon\Carbon;

/**
 * The overlap arithmetic, isolated from the database.
 *
 * Rule: new_start < existing_end AND new_end > existing_start
 * Note the STRICT inequalities - back-to-back bookings are legitimate and
 * must NOT be reported as a conflict.
 */
class ConflictDetectionTest extends TestCase
{
    private function overlaps(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
    {
        return Carbon::parse($aStart)->lt(Carbon::parse($bEnd))
            && Carbon::parse($aEnd)->gt(Carbon::parse($bStart));
    }

    public function test_fully_overlapping_events_conflict(): void
    {
        $this->assertTrue($this->overlaps('2026-09-01 09:00','2026-09-01 11:00',
                                          '2026-09-01 08:00','2026-09-01 12:00'));
    }

    public function test_partially_overlapping_events_conflict(): void
    {
        $this->assertTrue($this->overlaps('2026-09-01 09:00','2026-09-01 11:00',
                                          '2026-09-01 10:00','2026-09-01 12:00'));
    }

    /** THE EDGE CASE: one ends exactly when the other begins. NOT a conflict. */
    public function test_back_to_back_events_do_not_conflict(): void
    {
        $this->assertFalse($this->overlaps('2026-09-01 08:00','2026-09-01 10:00',
                                           '2026-09-01 10:00','2026-09-01 12:00'));
    }

    public function test_separate_events_do_not_conflict(): void
    {
        $this->assertFalse($this->overlaps('2026-09-01 08:00','2026-09-01 09:00',
                                           '2026-09-01 14:00','2026-09-01 16:00'));
    }

    public function test_one_event_entirely_inside_another_conflicts(): void
    {
        $this->assertTrue($this->overlaps('2026-09-01 10:00','2026-09-01 10:30',
                                          '2026-09-01 09:00','2026-09-01 12:00'));
    }
}
