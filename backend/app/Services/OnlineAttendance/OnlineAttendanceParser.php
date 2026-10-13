<?php
namespace App\Services\OnlineAttendance;

/**
 * Contract every online-platform report parser implements.
 *
 * The adapter seam. Adding Google Meet or Teams later means a new class here
 * and a line in the registry - no change to matching, attendance creation or
 * reconciliation.
 */
interface OnlineAttendanceParser
{
    /** Machine key, e.g. 'zoom'. */
    public function key(): string;

    /** Human label for the UI. */
    public function label(): string;

    /**
     * @return ParsedAttendee[] one entry per participant, already aggregated
     * @throws \RuntimeException when the file cannot be understood
     */
    public function parse(string $csvContents): array;
}
