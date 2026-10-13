<?php
namespace App\Services\OnlineAttendance;

/**
 * Parser for a Zoom "Participants" CSV export.
 *
 * HEADERS ARE DETECTED, NOT HARDCODED. Zoom's export varies by account type,
 * report screen and locale - "User Email" vs "Email", "Join Time" vs
 * "Join time", and meeting-summary exports that put a metadata block above the
 * participant table. Pinning one exact spelling would break on the next export
 * a different organizer produces, so each column is found by matching a
 * normalised header against a list of known aliases.
 *
 * Only the EMAIL column is mandatory: it is the matching key, and a report
 * without it cannot be reconciled at all. Timing columns are recorded when
 * present and simply omitted when absent.
 *
 * ⚠ Verified against Zoom's documented export column names, NOT against a real
 * export from this project's Zoom account. If your export uses a header not in
 * the alias lists below, add it there - the parser will then work unchanged.
 */
class ZoomCsvParser implements OnlineAttendanceParser
{
    public function key(): string   { return 'zoom'; }
    public function label(): string { return 'Zoom'; }

    /** Accepted spellings, normalised (lowercased, non-alphanumerics stripped). */
    private const EMAIL_ALIASES = [
        'useremail', 'email', 'emailaddress', 'participantemail', 'attendeeemail',
    ];
    private const NAME_ALIASES = [
        'name', 'username', 'displayname', 'participantname', 'nameoriginalname', 'attendeename',
    ];
    /**
     * PARTICIPANT join/leave only.
     *
     * 'starttime'/'endtime' are deliberately ABSENT: those describe the
     * MEETING, and a metadata block carrying "Start Time"/"End Time" would
     * otherwise look like participant attendance columns.
     */
    private const JOIN_ALIASES = [
        'jointime', 'joined', 'joinedtime',
    ];
    private const LEAVE_ALIASES = [
        'leavetime', 'left', 'lefttime',
    ];
    private const DURATION_ALIASES = [
        'durationminutes', 'duration', 'timeinsessionminutes', 'totalduration', 'durationinminutes',
    ];

    public function parse(string $csvContents): array
    {
        $rows = $this->readRows($csvContents);
        if ($rows === []) {
            throw new \RuntimeException('The file appears to be empty.');
        }

        [$headerIndex, $map] = $this->locateHeader($rows);

        if ($map['email'] === null || $map['name'] === null) {
            throw new \RuntimeException(
                'No participant table found. A Zoom report must contain a row of column '
              . 'headings including a participant name and an email address, so attendees '
              . 'can be matched to EUnify participants.');
        }

        $byEmail = [];

        foreach (array_slice($rows, $headerIndex + 1) as $row) {
            $email = $this->cell($row, $map['email']);
            if ($email === null) continue;                 // blank or malformed row

            $email = strtolower(trim($email));
            if (! str_contains($email, '@')) continue;     // metadata/footer line

            $join     = $this->cell($row, $map['join']);
            $leave    = $this->cell($row, $map['leave']);
            $duration = $this->minutes($this->cell($row, $map['duration']));
            $name     = $this->cell($row, $map['name']);

            // AGGREGATE BY EMAIL. A reconnect appears as another row; it must
            // extend the participant's span and session count, never become a
            // second attendee.
            if (! isset($byEmail[$email])) {
                $byEmail[$email] = [
                    'name' => $name, 'join' => $join, 'leave' => $leave,
                    'duration' => $duration ?? 0, 'sessions' => 1,
                ];
                continue;
            }

            $existing = &$byEmail[$email];
            $existing['sessions']++;
            $existing['duration'] += ($duration ?? 0);
            $existing['name']    = $existing['name'] ?: $name;

            if ($join && (! $existing['join'] || strtotime($join) < strtotime($existing['join']))) {
                $existing['join'] = $join;                  // earliest join
            }
            if ($leave && (! $existing['leave'] || strtotime($leave) > strtotime($existing['leave']))) {
                $existing['leave'] = $leave;                // latest leave
            }
            unset($existing);
        }

        return array_map(
            fn ($email, $d) => new ParsedAttendee(
                email: $email,
                displayName: $d['name'],
                joinAt: $this->toDateTime($d['join']),
                leaveAt: $this->toDateTime($d['leave']),
                durationMinutes: $d['duration'] > 0 ? (int) $d['duration'] : null,
                sessionCount: $d['sessions'],
            ),
            array_keys($byEmail), array_values($byEmail)
        );
    }

    /** Split into rows, tolerating BOM and CRLF. */
    private function readRows(string $contents): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        $contents = str_replace("\r\n", "\n", $contents);

        $rows = [];
        foreach (explode("\n", $contents) as $line) {
            $line = trim($line);
            if ($line === '') continue;

            // '#' lines are Zoom meeting metadata/comments, not participants.
            // "# Host Email: organizer@..." must never become an attendee.
            if (str_starts_with($line, '#')) continue;

            $rows[] = str_getcsv($line);
        }
        return $rows;
    }

    /**
     * Find the header row and map our fields onto its column positions.
     *
     * Scans the first few rows rather than assuming row 0, because a Zoom
     * meeting-summary export begins with a metadata block above the
     * participant table.
     */
    /**
     * Find the PARTICIPANT TABLE header by scoring every candidate row.
     *
     * THE BUG THIS REPLACES: the previous rule was "first row containing an
     * email-like column". A metadata line such as
     *
     *     User Email,organizer@mseuf.edu.ph
     *
     * satisfies that, so the metadata row was adopted as the header and the
     * line beneath it - the organizer's address - was read as the only
     * attendee. The real participant table, further down, was never reached.
     *
     * A participant header is recognised STRUCTURALLY: it must carry both an
     * email column AND a participant-identity column, and it scores higher for
     * each attendance column (join / leave / duration) it also carries. A
     * two-cell metadata pair cannot reach that shape, so the genuine table wins
     * no matter where it appears in the file.
     *
     * Nothing here knows about any particular address, and no row position is
     * assumed.
     */
    private function locateHeader(array $rows): array
    {
        $empty = ['email' => null, 'name' => null, 'join' => null, 'leave' => null, 'duration' => null];
        $best  = [0, $empty];
        $bestScore = 0;

        foreach ($rows as $i => $row) {
            $map = [
                'email'    => $this->findColumn($row, self::EMAIL_ALIASES),
                'name'     => $this->findColumn($row, self::NAME_ALIASES),
                'join'     => $this->findColumn($row, self::JOIN_ALIASES),
                'leave'    => $this->findColumn($row, self::LEAVE_ALIASES),
                'duration' => $this->findColumn($row, self::DURATION_ALIASES),
            ];

            // Both identity columns are mandatory for a participant table.
            if ($map['email'] === null || $map['name'] === null) continue;

            $score = 2
                   + ($map['join']     !== null ? 2 : 0)
                   + ($map['leave']    !== null ? 2 : 0)
                   + ($map['duration'] !== null ? 1 : 0);

            // Strictly greater: the FIRST strongest header wins, so a trailing
            // summary block cannot displace the real table.
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [$i, $map];
            }
        }

        return $best;
    }

    private function findColumn(array $row, array $aliases): ?int
    {
        foreach ($row as $i => $cell) {
            if (in_array($this->normalise((string) $cell), $aliases, true)) return $i;
        }
        return null;
    }

    private function normalise(string $header): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(trim($header)));
    }

    private function cell(array $row, ?int $index): ?string
    {
        if ($index === null || ! array_key_exists($index, $row)) return null;
        $value = trim((string) $row[$index]);
        return $value === '' ? null : $value;
    }

    /** "45", "45 min", "1:30" -> minutes. */
    private function minutes(?string $raw): ?int
    {
        if ($raw === null) return null;
        if (preg_match('/^(\d+):(\d{2})$/', $raw, $m)) {
            return ((int) $m[1]) * 60 + (int) $m[2];
        }
        return preg_match('/(\d+)/', $raw, $m) ? (int) $m[1] : null;
    }

    /** Zoom timestamps vary by locale; anything strtotime understands is accepted. */
    private function toDateTime(?string $raw): ?string
    {
        if ($raw === null) return null;
        $ts = strtotime($raw);
        return $ts === false ? null : date('Y-m-d H:i:s', $ts);
    }
}
