<?php
namespace App\Services\OnlineAttendance;

/**
 * One participant as reported by an online meeting platform, after the
 * platform-specific parser has normalised it.
 *
 * Platform-neutral on purpose: everything downstream (matching, attendance
 * creation, reconciliation) works with this shape, so supporting another
 * platform later means adding one parser and nothing else.
 */
class ParsedAttendee
{
    public function __construct(
        public readonly ?string $email,
        public readonly ?string $displayName,
        public readonly ?string $joinAt,
        public readonly ?string $leaveAt,
        public readonly ?int $durationMinutes,
        public readonly int $sessionCount = 1,
    ) {}
}
