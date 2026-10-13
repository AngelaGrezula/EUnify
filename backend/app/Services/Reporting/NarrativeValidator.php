<?php
namespace App\Services\Reporting;

/**
 * CHECKS WHAT A NARRATIVE CLAIMS AGAINST THE FIGURES IT WAS WRITTEN FROM.
 *
 * ungroundedNumbers() only asks "does this number exist somewhere in the
 * facts?". That passes a correct figure attached to the wrong day, a record
 * total presented as people, and the sum of two sessions presented as unique
 * attendees - because every one of those numbers does exist in the facts.
 *
 * This reads each sentence for WHAT a number is said to be (Present records,
 * attendees, a percentage, survey responses ...) and WHICH scope it is said to
 * belong to (one session, one day, or the whole event), and compares it with
 * EUnify's figure for exactly that scope. It also checks what the text says
 * about the schedule (single-day, dates outside the schedule, an undisclosed
 * event/session date mismatch) and about surveys that produced no data.
 *
 * IT NEVER CHANGES THE TEXT. It returns findings - each naming the sentence -
 * for the organizer to correct or knowingly accept; finalization waits for
 * that decision. It is deterministic and pure, so it runs the same way on a
 * Gemini draft, an organizer's edit and an approved version.
 *
 * It is deliberately conservative: a number it cannot classify is left to the
 * ungrounded-number check rather than guessed at.
 */
class NarrativeValidator
{
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7,
        'aug' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    private const MONTH_RE = '(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\.?';
    private const WORDS = ['two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7,
        'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13,
        'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18,
        'nineteen' => 19, 'twenty' => 20];
    private const ORDINALS = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5,
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5];
    private const METRIC_LABEL = ['present' => 'Present records', 'late' => 'Late records',
        'absent' => 'Absent records', 'excused' => 'Excused records', 'records' => 'attendance records',
        'people' => 'attendees', 'registered' => 'registered participants', 'responses' => 'survey responses',
        'sessions' => 'sessions', 'percent' => 'percentage'];

    /**
     * @return list<array{type:string, claim:string, message:string}>
     */
    public static function check(string $narrative, array $analytics): array
    {
        $ctx = self::context($analytics);
        $issues = [];

        $carry = null;      // the scope "this session" / "that day" refers back to
        foreach (self::sentences($narrative) as $sentence) {
            foreach (self::checkSentence($sentence, $ctx, $carry) as $i) $issues[] = $i;
        }
        foreach (self::checkSchedule($narrative, $ctx) as $i) $issues[] = $i;

        $flagged = array_column($issues, 'claim');
        foreach (GeminiNarrativeService::ungroundedNumbers($narrative, GeminiNarrativeService::facts($analytics)) as $n) {
            $claim = self::sentenceWith($narrative, $n);
            if ($claim !== '' && in_array($claim, $flagged, true)) continue;
            $issues[] = ['type' => 'ungrounded_number', 'claim' => $claim,
                'message' => "The number {$n} does not appear in EUnify's figures for this event."];
        }

        // One finding per sentence and kind.
        $seen = [];
        return array_values(array_filter($issues, function ($i) use (&$seen) {
            $k = $i['type'] . '|' . $i['claim'] . '|' . $i['message'];
            if (isset($seen[$k])) return false;
            return $seen[$k] = true;
        }));
    }

    // ------------------------------------------------------------------ context

    private static function context(array $a): array
    {
        $event = $a['event'] ?? [];
        $att   = $a['attendance'] ?? [];
        $daily = ($att['applicable'] ?? false) ? ($att['daily'] ?? []) : [];
        $start = $event['start_datetime'] ?? null;
        $end   = $event['end_datetime'] ?? null;

        $recorded = [];
        if ($start && $end) {
            $d = new \DateTimeImmutable(substr($start, 0, 10));
            $last = new \DateTimeImmutable(substr($end, 0, 10));
            for ($i = 0; $d <= $last && $i < 400; $d = $d->modify('+1 day'), $i++) $recorded[] = $d->format('Y-m-d');
        }

        return [
            'year'      => $start ? (int) substr($start, 0, 4) : (int) date('Y'),
            'recorded'  => $recorded,
            'schedule'  => $event['schedule'] ?? null,
            'reg'       => $a['registration'] ?? [],
            'att'       => $att,
            'daily'     => $daily,
            'byDate'    => array_column($daily, null, 'date'),
            // Only scheduled days are numbered; a date outside the recorded
            // event dates is never "Day n" (see EventAnalyticsService).
            'byDay'     => array_column(array_filter($daily, fn ($d) => ($d['day'] ?? null) !== null), null, 'day'),
            'sessions'  => ($att['applicable'] ?? false) ? ($att['sessions'] ?? []) : [],
            'survey'    => $a['survey'] ?? [],
        ];
    }

    // ---------------------------------------------------------------- sentences

    /** Sentences and semicolon clauses; a decimal point never ends a sentence. */
    public static function sentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"(])|;\s+|\n+/', trim($text)) ?: [];
        return array_values(array_filter(array_map('trim', $parts), fn ($s) => $s !== ''));
    }

    private static function checkSentence(string $s, array $ctx, ?array &$carry): array
    {
        $issues = [];
        $work = ' ' . $s . ' ';
        $refs = [];                       // token => ['session' => row] | ['day' => row]
        $tok = function (array $ref) use (&$refs) {
            $t = "\x01" . self::letters(count($refs)) . "\x01";
            $refs[$t] = $ref;
            return ' ' . $t . ' ';
        };

        // 1. Sessions named, dates and day ordinals become reference tokens, so
        //    their own digits are never read as counts.
        foreach ($ctx['sessions'] as $row) {
            $name = trim((string) ($row['session_name'] ?? ''));
            $re = '/(?<![\w])' . preg_quote($name, '/') . '(?![\w])/u';
            if (mb_strlen($name) >= 3 && preg_match($re, $work)) {
                $work = preg_replace_callback($re, fn () => $tok(['session' => $row]), $work);
            }
        }
        $work = self::tokenizeDates($work, $ctx['year'], function (string $date) use ($ctx, $tok) {
            return isset($ctx['byDate'][$date]) ? $tok(['day' => $ctx['byDate'][$date]]) : ' ';
        });
        $work = preg_replace_callback('/\bday\s+(\d+|one|two|three|four|five)\b|\b(first|second|third|fourth|fifth|final|last)\s+day\b/i',
            function ($hit) use ($ctx, $tok, &$issues, $s) {
                $raw = strtolower(($hit[1] ?? '') !== '' ? $hit[1] : $hit[2]);
                $n = is_numeric($raw) ? (int) $raw
                   : (in_array($raw, ['final', 'last'], true) ? count($ctx['byDay']) : (self::ORDINALS[$raw] ?? null));
                if ($n !== null && isset($ctx['byDay'][$n])) return $tok(['day' => $ctx['byDay'][$n]]);
                if ($n !== null && $ctx['daily']) {
                    $issues[] = self::issue('unsupported_day', $s, 'The event is scheduled for ' . count($ctx['byDay'])
                        . " day(s); there is no Day {$n} in EUnify's schedule"
                        . (count($ctx['byDay']) < count($ctx['daily']) ? ' (a session outside the recorded event dates is not a scheduled day).' : '.'));
                }
                return ' ';
            }, $work);

        // A session recorded OUTSIDE the event's dates (e.g. a stray "Day 4"
        // after a three-day event) may be mentioned only as what it is.
        foreach ($refs as $ref) {
            $row = $ref['session'] ?? null;
            if ($row && ! empty($row['outside_event_dates'])
                && ! preg_match('/\b(outside|beyond|not (part of|within|scheduled)|unscheduled|data issue|recorded dates|discrepan\w*|mismatch\w*)\b/i', $s)) {
                $issues[] = self::issue('outside_session_as_scheduled', $s, "The session \"{$row['session_name']}\" was recorded on "
                    . self::label($row['date']) . ", outside the event's recorded dates. It is a data issue, not a scheduled day; "
                    . 'say so rather than presenting it as part of the programme.');
            }
        }

        // 2. Ratings ("4.5 out of 5", "4.5/5") are checked, then removed.
        if (preg_match_all('/(\d+(?:\.\d+)?)\s*(?:out of|\/)\s*(\d+)/i', $work, $rm, PREG_SET_ORDER)) {
            foreach ($rm as $hit) $issues = array_merge($issues, self::checkRating($s, (float) $hit[1], (int) $hit[2], $ctx));
            $work = preg_replace('/(\d+(?:\.\d+)?)\s*(?:out of|\/)\s*(\d+)/i', ' ', $work);
        }

        // 3. Clock times and years are not counts.
        $work = preg_replace('/\b\d{1,2}:\d{2}\s*(?:[ap]\.?\s?m\.?)?|\b\d{1,2}\s*[ap]\.?\s?m\.?(?![a-z])|\b(?:19|20)\d{2}\b/i', ' ', $work);

        // 4. Clause by clause: a figure belongs to the day or session named in
        //    its own clause; a clause naming none continues the one before it
        //    ("On Day 1, 8 attended, with 7 Present"), and "this session" or
        //    "that day" continues the previous sentence.
        $sentenceScope = preg_match('/\b(this|that|the same|the) (session|day)\b|\bit (recorded|had|drew|saw)\b/i', $s) ? $carry : null;
        $scope = $sentenceScope;
        $last = null;
        foreach (preg_split('/[,;:()]|\s(?:and|while|whereas|but)\s/i', $work) as $clause) {
            $sessions = []; $days = [];
            foreach ($refs as $t => $ref) {
                if (! str_contains($clause, $t)) continue;
                // A date that only describes the SCHEDULE ("began on Oct 5",
                // "from Oct 5 to Oct 7") does not make the clause's figures
                // that day's: "The workshop, which began on Oct 5, drew 10
                // attendees" is an event-wide statement.
                $q = preg_quote($t, '/');
                if (isset($ref['day']) && preg_match('/\b(began|begins|started|starts|opened|commenced|from|held|ran|runs|running|scheduled|took place|until|through|to)\s+(on\s+)?(the\s+)?' . $q
                        . '|' . $q . '\s*(to|-|–|—|through|until)\s/iu', $clause)) {
                    continue;
                }
                if (isset($ref['session'])) $sessions[$ref['session']['session_name']] = $ref['session'];
                else $days[$ref['day']['date']] = $ref['day'];
            }
            $overall = (bool) preg_match('/\b(overall|across (all|both|the two|the three|every)\b|event-wide|throughout the event|altogether|combined|in all|over the (two|three|\d+) days|for the (whole|entire) event)\b/i', $clause);
            if ($overall) {
                $scope = ['kind' => 'event'];
            } elseif (count($sessions) === 1) {
                $scope = ['kind' => 'session', 'row' => reset($sessions)];
            } elseif ($sessions || count($days) > 1) {
                $scope = ['kind' => 'multi', 'rows' => array_values($days), 'sessions' => array_values($sessions)];
            } elseif (count($days) === 1) {
                $scope = ['kind' => 'day', 'row' => reset($days)];
            }
            $effective = $scope ?? ['kind' => 'event'];
            foreach (self::counts(str_replace(array_keys($refs), ' ', $clause)) as [$value, $metric]) {
                if ($metric === null) continue;
                if ($msg = self::compare($value, $metric, $effective, $ctx, $s)) $issues[] = $msg;
            }
            if ($scope !== null) $last = $scope;
        }
        $carry = $last ?? $sentenceScope;

        // 5. Survey results where there are none.
        $issues = array_merge($issues, self::checkSurveyLanguage($s, $ctx));

        return $issues;
    }

    private static function letters(int $n): string
    {
        $out = '';
        do { $out = chr(65 + $n % 26) . $out; $n = intdiv($n, 26) - 1; } while ($n >= 0);
        return $out;
    }

    /**
     * [value, metric] for each number in the text. The metric comes from the
     * words that follow it (up to the next number or clause break), or failing
     * that from the words just before it.
     */
    private static function counts(string $text): array
    {
        $words = implode('|', array_keys(self::WORDS));
        preg_match_all('/(?<![\w.])\d+(?:\.\d+)?(?!\w)|\b(?:' . $words . ')\b/i', $text, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        $hits = $m[0];
        foreach ($hits as $idx => [$raw, $pos]) {
            $value = is_numeric($raw) ? (float) $raw : (float) self::WORDS[strtolower($raw)];
            $after = substr($text, $pos + strlen($raw));
            $nextPos = isset($hits[$idx + 1]) ? $hits[$idx + 1][1] - ($pos + strlen($raw)) : strlen($after);
            $window = substr($after, 0, max(0, $nextPos));
            $window = preg_split('/[,;:()]/', $window)[0];
            $window = implode(' ', array_slice(preg_split('/\s+/', trim($window)) ?: [], 0, 5));
            $before = substr($text, max(0, $pos - 40), min(40, $pos));
            $parts  = preg_split('/[,;:()]|\d/', $before);
            $before = implode(' ', array_slice(preg_split('/\s+/', trim((string) end($parts))) ?: [], -3));

            $metric = self::classify($window, true) ?? self::classify($before, false);
            // "8 participants" with no other noun, where the sentence is not
            // about attending, is read as the registered group by compare().
            // "6 of the 8 registered participants": the 6 are people among them -
            // unless the clause is about the survey ("6 of the 10 attendees
            // responded"), where the 6 is a response count, never an attendee count.
            if ($metric === null && preg_match('/^(\s*)of\s+(the\s+)?$/i', substr($after, 0, max(0, $nextPos)))
                && isset($hits[$idx + 1])) {
                $metric = preg_match('/\b(respond\w*|responses?|survey|evaluation|answered)\b/i', $text) ? 'responses' : 'people';
            }
            // The total in "6 of the 10 attendees responded" stays an attendee count.
            $out[] = [$value, $metric];
        }
        return $out;
    }

    private static function classify(string $w, bool $following): ?string
    {
        $w = strtolower($w);
        if ($following && preg_match('/^\s*(%|percent|per cent)/', $w)) return 'percent';
        $people = '/\b(participants?|attendees?|people|persons|individuals|students|employees|guests|members)\b/';
        if (preg_match('/\b(present|late|absent|excused)\b/', $w, $st, PREG_OFFSET_CAPTURE)) {
            $status = $st[1][0];
            // "12 Present records", "12 records marked Present": records by status.
            if (preg_match('/\b(records?|check-?ins?|entries)\b/', $w)) return $status;
            // "8 participants were present": people who attended. "2 participants
            // were late": the Late figure.
            if (preg_match($people, $w, $pp, PREG_OFFSET_CAPTURE) && $pp[0][1] < $st[1][1]) {
                return $status === 'present' ? 'people' : $status;
            }
            return $status;
        }
        // Otherwise the noun NEAREST the number decides: "8 attended at least
        // one session" is 8 people, "2 sessions with 14 records" is sessions.
        $best = null; $at = PHP_INT_MAX;
        foreach (['registered' => '/\bregist/', 'responses' => '/\b(responses?|submissions?|respondents?)\b/',
                  'records' => '/\b(records?|check-?ins?|entries)\b/', 'sessions' => '/\bsessions?\b/',
                  'people' => '/\b(participants?|attendees?|people|persons|individuals|students|employees|guests|members|attended)\b/'] as $metric => $re) {
            if (preg_match($re, $w, $hit, PREG_OFFSET_CAPTURE) && $hit[0][1] < $at) { $best = $metric; $at = $hit[0][1]; }
        }
        if ($best === null) return null;
        // "8 registered participants" / "8 participants who registered": registered.
        if ($best === 'people' && preg_match('/\bregist/', $w)) return 'registered';
        return $best;
    }

    // --------------------------------------------------------------- comparison

    private static function compare(float $value, string $metric, array $scope, array $ctx, string $s): ?array
    {
        $att = $ctx['att'];
        $reg = $ctx['reg'];
        $label = self::METRIC_LABEL[$metric];

        if ($metric === 'registered') {
            $ok = ($reg['applicable'] ?? false) ? [(int) $reg['registered']] : [];
            return self::in($value, $ok) ? null : self::issue('figure_mismatch', $s, ($reg['applicable'] ?? false)
                ? "The narrative gives " . self::fmt($value) . " registered participants; EUnify records {$reg['registered']}."
                : 'Registration was not required for this event, so there is no registered total.');
        }
        if ($metric === 'responses') {
            $sv = $ctx['survey'];
            if (! ($sv['applicable'] ?? false)) {
                return self::issue('invented_survey_result', $s, 'No survey data applies to this event ('
                    . ($sv['reason'] ?? 'not applicable') . '), so no response count can be stated.');
            }
            if ((int) ($sv['response_count'] ?? 0) === 0 && $value > 0) {
                return self::issue('invented_survey_result', $s, 'The survey received no responses, so '
                    . self::fmt($value) . ' responses has no supporting data.');
            }
            $ok = [(int) ($sv['response_count'] ?? 0)];
            foreach ($sv['questions'] ?? [] as $q) $ok[] = (int) ($q['response_count'] ?? 0);
            return self::in($value, $ok) ? null : self::issue('figure_mismatch', $s,
                "The narrative gives " . self::fmt($value) . " survey responses; EUnify recorded {$sv['response_count']}.");
        }
        if (! ($att['applicable'] ?? false)) {
            return in_array($metric, ['present', 'late', 'absent', 'excused', 'records', 'percent'], true)
                ? self::issue('figure_mismatch', $s, 'Attendance does not apply to this event ('
                    . ($att['reason'] ?? 'not applicable') . '), so no attendance figure can be stated.')
                : null;
        }
        if ($metric === 'percent') {
            $rate = $att['attendance_rate'] ?? null;
            if ($rate !== null && (abs((float) $rate - $value) < 0.051 || abs(round((float) $rate) - $value) < 0.001)) return null;
            return self::issue('unsupported_percentage', $s, $rate === null
                ? 'There is no attendance rate for this event (' . ($att['attendance_rate_reason'] ?? 'no denominator') . '); the percentage is not from EUnify.'
                : "The percentage " . self::fmt($value) . "% is not EUnify's figure; the only rate is the attendance rate, "
                  . self::fmt((float) $rate) . "% (registered attendees out of {$reg['registered']} registered).");
        }

        $eventVals = self::values($metric, null, $att);
        if ($scope['kind'] === 'event') {
            if (self::in($value, $eventVals)) return null;
            if ($metric === 'people' && self::in($value, [(int) $att['record_count']])) {
                return self::issue('records_as_people', $s, self::fmt($value) . " is the number of attendance RECORDS across all sessions, "
                    . "not people. Distinct attendees: {$att['attended']}.");
            }
            if ($metric === 'people') {
                $sum = array_sum(array_map(fn ($r) => (int) ($r['attended'] ?? 0), $ctx['sessions']));
                if (count($ctx['sessions']) > 1 && self::in($value, [$sum])) {
                    return self::issue('summed_sessions', $s, self::fmt($value) . " adds the sessions' attendees together; a person at "
                        . "several sessions is counted once. Distinct attendees: {$att['attended']}.");
                }
            }
            // "Of the 10 participants, ..." - the registered group, where the
            // sentence does not say they attended.
            if ($metric === 'people' && ($reg['applicable'] ?? false) && self::in($value, [(int) $reg['registered']])
                && ! preg_match('/attend|present|check|showed|took part/i', $s)) {
                return null;
            }
            foreach ($ctx['daily'] as $d) {
                if (self::in($value, self::values($metric, $d, $att)) && count($ctx['daily']) > 1) {
                    return self::issue('day_figure_as_event_total', $s, self::fmt($value) . " {$label} is the figure for " . self::dayName($d) . " only; for the whole event EUnify records " . self::fmt((float) ($eventVals[0] ?? 0)) . '.');
                }
            }
            return self::issue('figure_mismatch', $s, "The narrative gives " . self::fmt($value) . " {$label} for the event; "
                . ($metric === 'people'
                    ? "EUnify records {$att['attended']} distinct attendees" . (isset($att['registered_attended'])
                        ? " ({$att['registered_attended']} of them registered)" : '') . '.'
                    : 'EUnify records ' . self::list($eventVals) . '.'));
        }

        if ($scope['kind'] === 'session') {
            $row = $scope['row'];
            $ok = self::sessionValues($metric, $row);
            if (self::in($value, $ok)) return null;
            $name = $row['session_name'];
            foreach ($ctx['sessions'] as $other) {
                if ($other['session_name'] !== $name && self::in($value, self::sessionValues($metric, $other))) {
                    return self::issue('wrong_session', $s, self::fmt($value) . " {$label} belongs to the session \"{$other['session_name']}\", "
                        . "not \"{$name}\" (" . self::list($ok) . ').');
                }
            }
            if (self::in($value, $eventVals)) {
                return self::issue('event_total_as_session', $s, self::fmt($value) . " {$label} is the event-wide figure, not the figure "
                    . "for \"{$name}\" (" . self::list($ok) . ').');
            }
            return self::issue('figure_mismatch', $s, "The narrative gives " . self::fmt($value) . " {$label} for \"{$name}\"; "
                . 'EUnify records ' . self::list($ok) . '.');
        }

        if ($scope['kind'] === 'day') {
            $d = $scope['row'];
            $ok = self::values($metric, $d, $att);
            foreach ($ctx['sessions'] as $row) if (($row['date'] ?? null) === $d['date']) $ok = array_merge($ok, self::sessionValues($metric, $row));
            if (self::in($value, $ok)) return null;
            foreach ($ctx['daily'] as $other) {
                if ($other['date'] !== $d['date'] && self::in($value, self::values($metric, $other, $att))) {
                    return self::issue('wrong_day', $s, self::fmt($value) . " {$label} is the figure for " . self::dayName($other) . ", "
                        . "not " . self::dayName($d) . ", which has " . self::list(self::values($metric, $d, $att)) . '.');
                }
            }
            if (self::in($value, $eventVals)) {
                return self::issue('event_total_as_day', $s, self::fmt($value) . " {$label} is the event-wide figure, not the figure for "
                    . self::dayName($d) . ", which has " . self::list(self::values($metric, $d, $att)) . '.');
            }
            if ($metric === 'people' && self::in($value, [(int) $d['record_count']]) && $d['record_count'] != $d['attended']) {
                return self::issue('records_as_people', $s, self::fmt($value) . " is the number of attendance RECORDS on {$d['date_label']}, "
                    . "not people. Distinct attendees that day: {$d['attended']}.");
            }
            return self::issue('figure_mismatch', $s, "The narrative gives " . self::fmt($value) . " {$label} for " . self::dayName($d) . "; EUnify records " . self::list(self::values($metric, $d, $att)) . '.');
        }

        // Several days or sessions in one clause: the value must belong to one of them or to the event.
        $ok = $eventVals;
        foreach ($scope['rows'] as $d) $ok = array_merge($ok, self::values($metric, $d, $att));
        foreach ($scope['sessions'] as $row) $ok = array_merge($ok, self::sessionValues($metric, $row));
        return self::in($value, $ok) ? null : self::issue('figure_mismatch', $s,
            "The narrative gives " . self::fmt($value) . " {$label}, which matches none of the days or sessions it names.");
    }

    /** EUnify's figures for a metric: event-wide ($day null) or one day. */
    private static function values(string $metric, ?array $day, array $att): array
    {
        if ($day !== null) {
            return match ($metric) {
                'present' => [(int) $day['records_by_status']['Present']],
                'late'    => [(int) $day['records_by_status']['Late']],
                'absent'  => [(int) $day['records_by_status']['Absent']],
                'excused' => [(int) $day['records_by_status']['Excused']],
                'records' => [(int) $day['record_count']],
                'people'  => [(int) $day['attended']],
                'sessions'=> [(int) $day['session_count']],
                default   => [],
            };
        }
        return match ($metric) {
            'present' => [(int) $att['records_by_status']['Present']],
            'late'    => [(int) $att['records_by_status']['Late']],
            'absent'  => [(int) $att['records_by_status']['Absent']],
            'excused' => [(int) $att['records_by_status']['Excused']],
            'records' => [(int) $att['record_count']],
            'people'  => array_values(array_filter([
                (int) $att['attended'], $att['registered_attended'] ?? null, $att['attended_every_session'] ?? null,
                $att['attended_without_registration'] ?? null, $att['registered_without_record'] ?? null,
            ], fn ($v) => $v !== null)),
            'sessions'=> [(int) $att['session_count']],
            default   => [],
        };
    }

    private static function sessionValues(string $metric, array $row): array
    {
        return match ($metric) {
            'present' => [(int) $row['Present']], 'late' => [(int) $row['Late']],
            'absent'  => [(int) $row['Absent']],  'excused' => [(int) $row['Excused']],
            'records' => [(int) $row['total']],   'people' => [(int) ($row['attended'] ?? 0)],
            'sessions'=> [1],
            default   => [],
        };
    }

    // ----------------------------------------------------------------- schedule

    private static function checkSchedule(string $text, array $ctx): array
    {
        $issues = [];
        $sched = $ctx['schedule'];
        $recordedDays = count($ctx['recorded']);
        // SCHEDULED days: session dates inside the recorded event dates. A
        // session stored outside them is a data issue, not an extra day.
        $sessionDays = $ctx['daily'] ? count($ctx['byDay']) : (int) ($sched['session_days'] ?? 0);
        $strays = $ctx['daily'] ? count($ctx['daily']) - count($ctx['byDay']) : 0;

        foreach (self::sentences($text) as $s) {
            if (max($sessionDays, $recordedDays) > 1 && preg_match('/\b(single[- ]day|one[- ]day|day-long|(held|took place|conducted|ran)\s+(on|in|over)\s+(a|one)\s+(single\s+)?day)\b/i', $s)) {
                $issues[] = self::issue('single_day_claim', $s, 'The event is scheduled over ' . max($sessionDays, $recordedDays)
                    . ' days; the narrative must not describe it as single-day.');
            }
            if (preg_match_all('/\b(\d+|two|three|four|five)[- ]day\b|\bover\s+(\d+|two|three|four|five)\s+days\b/i', $s, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    $raw = strtolower($hit[1] !== '' ? $hit[1] : $hit[2]);
                    $n = is_numeric($raw) ? (int) $raw : (self::ORDINALS[$raw] ?? null);
                    if ($n !== null && $n !== $sessionDays && $n !== $recordedDays) {
                        $issues[] = self::issue('duration_mismatch', $s, "The narrative describes {$n} days; the event is recorded as "
                            . "{$recordedDays} day(s) with sessions on {$sessionDays} of them"
                            . ($strays ? "; {$strays} session date(s) outside the recorded dates are a data issue, not scheduled days." : '.'));
                    }
                }
            }
            [$dates] = self::extractDates($s, $ctx['year']);
            $allowed = array_merge($ctx['recorded'], $sched['session_dates'] ?? []);
            foreach ($dates as $d) {
                if (! in_array($d, $allowed, true)) {
                    $issues[] = self::issue('unsupported_date', $s, 'The date ' . self::label($d)
                        . " is neither one of the event's recorded dates nor a date on which a session was held.");
                }
            }
        }

        // A mismatch between the event record and its sessions must be stated, not smoothed over.
        if (($sched['outside_event_dates'] ?? false)) {
            [$mentioned] = self::extractDates($text, $ctx['year']);
            $outside = array_values(array_diff($sched['session_dates'] ?? [], $ctx['recorded']));
            $missing = array_values(array_diff($outside, $mentioned));
            // Naming the date is not enough: "held on Aug 19-20" silently
            // reconciles. The text must say the dates differ from the record.
            $said = preg_match('/\b(outside|beyond|not (covered|included|within)|differ\w*|mismatch\w*|discrepan\w*|inconsisten\w*|although|however|whereas)\b/i', $text);
            if ($missing || ! $said) {
                $issues[] = self::issue('schedule_mismatch_not_disclosed', '',
                    'Attendance sessions were held on ' . implode(', ', array_map([self::class, 'label'], $outside))
                    . ", outside the event's recorded date(s) (" . implode(', ', array_map([self::class, 'label'], $ctx['recorded']))
                    . '). The narrative does not state this; it must disclose the mismatch rather than reconcile it.');
            }
        }
        return $issues;
    }

    /**
     * Local dates a text mentions, and the text with those mentions removed.
     * Reads "August 19", "Aug. 19-20, 2026", "19 August", "2026-08-19".
     *
     * @return array{0: list<string>, 1: string}
     */
    public static function extractDates(string $text, int $year): array
    {
        $dates = [];
        $text = self::tokenizeDates($text, $year, function (string $d) use (&$dates) { $dates[] = $d; return ' '; });
        return [array_values(array_unique($dates)), $text];
    }

    /** Replace each date mention with $replace(Y-m-d); a range calls it per day. */
    private static function tokenizeDates(string $text, int $year, callable $replace): string
    {
        $text = preg_replace_callback('/\b(\d{4})-(\d{2})-(\d{2})\b/', fn ($m) => $replace("{$m[1]}-{$m[2]}-{$m[3]}"), $text);
        $text = preg_replace_callback('/\b' . self::MONTH_RE . '\s+(\d{1,2})(?:st|nd|rd|th)?(?:\s*(?:-|–|—|to|and|&|through)\s*(\d{1,2})(?:st|nd|rd|th)?)?(?:,?\s*((?:19|20)\d{2}))?\b/i',
            function ($m) use ($year, $replace) {
                $mon = self::MONTHS[substr(strtolower($m[1]), 0, 3)] ?? null;
                if (! $mon) return $m[0];
                $y = ! empty($m[4]) ? (int) $m[4] : $year;
                $from = (int) $m[2];
                $to = ! empty($m[3]) ? (int) $m[3] : $from;
                $rest = '';
                if ($to < $from) { $rest = ' ' . $m[3] . ' '; $to = $from; }   // "Aug 19 and 2 sessions"
                $out = '';
                for ($d = $from; $d <= $to && $d - $from < 31; $d++) {
                    if (checkdate($mon, $d, $y)) $out .= $replace(sprintf('%04d-%02d-%02d', $y, $mon, $d));
                }
                return $out . $rest;
            }, $text);
        return preg_replace_callback('/\b(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?' . self::MONTH_RE . '(?:,?\s*((?:19|20)\d{2}))?\b/i',
            function ($m) use ($year, $replace) {
                $mon = self::MONTHS[substr(strtolower($m[2]), 0, 3)] ?? null;
                $y = ! empty($m[3]) ? (int) $m[3] : $year;
                return ($mon && checkdate($mon, (int) $m[1], $y)) ? $replace(sprintf('%04d-%02d-%02d', $y, $mon, (int) $m[1])) : $m[0];
            }, $text);
    }

    // ------------------------------------------------------------------- survey

    private static function checkSurveyLanguage(string $s, array $ctx): array
    {
        $sv = $ctx['survey'];
        $noData = ! ($sv['applicable'] ?? false) || (int) ($sv['response_count'] ?? 0) === 0;
        if (! $noData) return [];
        $claims = '/\b(rated|rating|ratings|satisf\w*|feedback (was|showed|indicated)|respondents? (rated|said|reported|indicated|found)|participants (found|felt|reported|appreciated|praised|expressed|enjoyed)|well[- ]received|positively|highly (rated|regarded))\b/i';
        $negated = '/\b(no|not|none|without|unavailable|zero|neither|nor)\b|n\'t\b/i';
        if (preg_match($claims, $s) && ! preg_match($negated, $s)) {
            return [self::issue('invented_survey_result', $s, ! ($sv['applicable'] ?? false)
                ? 'No survey results apply to this event (' . ($sv['reason'] ?? 'not applicable') . '); this statement has no supporting data.'
                : 'The survey received no responses; this statement has no supporting data.')];
        }
        return [];
    }

    private static function checkRating(string $s, float $value, int $scale, array $ctx): array
    {
        $sv = $ctx['survey'];
        if (! ($sv['applicable'] ?? false) || (int) ($sv['response_count'] ?? 0) === 0) {
            return [self::issue('invented_survey_result', $s, 'There are no survey ratings for this event; the rating '
                . self::fmt($value) . "/{$scale} has no supporting data.")];
        }
        $ok = [];
        if ($r = $sv['overall_rating'] ?? null) $ok[] = [(float) $r['average'], (int) $r['scale']];
        foreach ($sv['questions'] ?? [] as $q) if (($q['average'] ?? null) !== null) $ok[] = [(float) $q['average'], (int) ($q['scale'] ?? 5)];
        foreach ($ok as [$avg, $sc]) {
            if ($sc === $scale && (abs($avg - $value) < 0.051 || abs(round($avg, 1) - $value) < 0.001)) return [];
        }
        return [self::issue('rating_mismatch', $s, 'The rating ' . self::fmt($value) . "/{$scale} is not one of EUnify's survey "
            . 'averages (' . implode(', ', array_map(fn ($x) => self::fmt($x[0]) . '/' . $x[1], $ok)) . ').')];
    }

    // ------------------------------------------------------------------ helpers

    private static function in(float $v, array $ok): bool
    {
        foreach ($ok as $o) if ($o !== null && abs((float) $o - $v) < 0.001) return true;
        return false;
    }

    private static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private static function list(array $vals): string
    {
        $vals = array_values(array_unique(array_map(fn ($v) => self::fmt((float) $v), $vals)));
        return $vals ? implode(' / ', $vals) : 'no figure';
    }

    /** "Day 2 (Aug 20, 2026)", or the date alone for a session date outside the recorded event dates. */
    private static function dayName(array $d): string
    {
        return ($d['day'] ?? null) !== null ? "Day {$d['day']} ({$d['date_label']})"
                                            : "{$d['date_label']} (outside the recorded event dates)";
    }

    public static function label(string $date): string
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $date)->format('M j, Y');
    }

    private static function issue(string $type, string $claim, string $message): array
    {
        return ['type' => $type, 'claim' => mb_strimwidth($claim, 0, 300, '…'), 'message' => $message];
    }

    private static function sentenceWith(string $text, string $needle): string
    {
        foreach (self::sentences($text) as $s) if (str_contains($s, $needle)) return mb_strimwidth($s, 0, 300, '…');
        return '';
    }
}
