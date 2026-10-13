<?php
namespace App\Services\Reporting;

/**
 * THE AI DRAFT, ASSEMBLED: VERIFIED FIGURES FROM EUNIFY, PROSE FROM GEMINI.
 *
 * Every date, count, percentage, daily total and rating in a generated draft
 * is written HERE, from the same analytics snapshot the Summary, the Visual
 * Analytics and the PDF read - so the draft cannot disagree with them. Gemini
 * contributes only the connecting prose (overview, commentary, closing).
 *
 * Gemini's prose is cleaned deterministically before it is used: a sentence
 * that carries a figure, a date or a duration (anything this class is
 * responsible for), or a survey claim when there is no survey data, is left
 * out. Nothing is rephrased; a sentence is kept as written or not used.
 *
 *   overview                 (Gemini)
 *   schedule                 (EUnify)  recorded dates; sessions outside them, as a data issue
 *   registration/attendance  (EUnify)  registered, distinct attendees, rate, records by status
 *   day by day               (EUnify)  each scheduled day's own figures (multi-day only)
 *   attendance commentary    (Gemini)
 *   survey                   (EUnify)  applicability, submitted responses, ratings
 *   survey commentary        (Gemini)  only when there are submitted responses
 *   closing                  (Gemini)
 *
 * The result is an ordinary editable draft; the organizer reviews and saves it.
 */
class NarrativeComposer
{
    public const PROSE_FIELDS = ['overview', 'attendance_commentary', 'survey_commentary', 'closing'];

    private const NUMBER_WORDS = 'two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|'
        . 'sixteen|seventeen|eighteen|nineteen|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|hundreds|'
        . 'thousand|thousands|dozen|dozens|half|majority|minority|percent|per cent|single-day|one-day|multi-day|'
        . 'first|second|third|fourth|fifth|sixth|seventh';
    private const MONTHS = 'january|february|march|april|may|june|july|august|september|october|november|december|'
        . 'jan|feb|mar|apr|jun|jul|aug|sep|sept|oct|nov|dec';

    /**
     * @param array $prose     Gemini's sections (PROSE_FIELDS), any of them possibly empty
     * @param array $analytics the snapshot the draft is saved with
     * @return array{narrative: string, dropped_sentences: int}
     */
    public static function compose(array $prose, array $analytics): array
    {
        $dropped = 0;
        $clean = [];
        $surveyHasData = ($analytics['survey']['applicable'] ?? false) && (int) ($analytics['survey']['response_count'] ?? 0) > 0;
        foreach (self::PROSE_FIELDS as $f) {
            $text = trim((string) ($prose[$f] ?? ''));
            if ($f === 'survey_commentary' && ! $surveyHasData) { $text = ''; }
            [$clean[$f], $n] = self::cleanProse($text, $surveyHasData);
            $dropped += $n;
        }

        $facts = self::factParagraphs($analytics);
        $parts = [$clean['overview'], $facts['schedule'], $facts['attendance'], $facts['daily'],
                  $clean['attendance_commentary'], $facts['survey'], $clean['survey_commentary'], $clean['closing']];

        return [
            'narrative'         => implode("\n\n", array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''))),
            'dropped_sentences' => $dropped,
        ];
    }

    /**
     * A Gemini section with every sentence that states a figure, a date, a
     * duration or - without survey data - a survey result left out.
     *
     * @return array{0: string, 1: int} the kept text and how many sentences were left out
     */
    public static function cleanProse(string $text, bool $surveyHasData): array
    {
        if ($text === '') return ['', 0];
        $kept = [];
        $dropped = 0;
        foreach (preg_split("/\n\s*\n/", $text) as $paragraph) {
            $sentences = preg_split('/(?<=[.!?])\s+/', trim($paragraph)) ?: [];
            $ok = [];
            foreach ($sentences as $s) {
                if ($s === '') continue;
                $figure = preg_match('/\d|%/', $s)
                       || preg_match('/\b(' . self::NUMBER_WORDS . ')\b/i', $s)
                       || preg_match('/\b(' . self::MONTHS . ')\.?\s+\d/i', $s);
                $survey = ! $surveyHasData
                       && preg_match('/\b(survey|surveys|rating|ratings|rated|feedback|satisf\w*|evaluation|evaluations|respond\w*|responses?)\b/i', $s);
                if ($figure || $survey) { $dropped++; continue; }
                $ok[] = $s;
            }
            if ($ok) $kept[] = implode(' ', $ok);
        }
        return [implode("\n\n", $kept), $dropped];
    }

    /**
     * The factual paragraphs, from the snapshot alone.
     *
     * @return array{schedule: string, attendance: string, daily: string, survey: string}
     */
    public static function factParagraphs(array $a): array
    {
        return [
            'schedule'   => self::schedule($a),
            'attendance' => self::attendance($a),
            'daily'      => self::daily($a),
            'survey'     => self::survey($a),
        ];
    }

    // ------------------------------------------------------------- paragraphs

    private static function schedule(array $a): string
    {
        $e = $a['event'] ?? [];
        if (empty($e['title'])) return '';
        $days = self::recordedDays($e);
        $where = ($e['event_mode'] ?? null) === 'Online' ? ', held online'
               : (! empty($e['venue']) ? ' at ' . $e['venue'] : '');
        $span = $days > 1 ? "a {$days}-day event, recorded from " . self::range($e) : 'recorded as a one-day event on ' . ($e['date_label'] ?? '');
        $out = "{$e['title']} was {$span}{$where}.";

        $outside = array_values(array_filter($a['attendance']['daily'] ?? [], fn ($d) => ! empty($d['outside_event_dates'])));
        if ($outside) {
            $labels = self::join(array_map(fn ($d) => $d['date_label'], $outside));
            $out .= ' Attendance was also recorded on ' . $labels . ', outside the event\'s recorded dates; '
                  . ($days > 1 ? "this is a data issue and is not counted as a scheduled day of the {$days}-day event." : 'this is a data issue to be corrected in the event record.');
        }
        return $out;
    }

    private static function attendance(array $a): string
    {
        $reg = $a['registration'] ?? [];
        $att = $a['attendance'] ?? [];
        $s = [];

        if ($reg['applicable'] ?? false) {
            $s[] = self::count((int) $reg['registered'], 'participant') . ' registered for the event.';
        } elseif (! empty($reg['reason'])) {
            $s[] = rtrim($reg['reason'], '.') . '.';
        }

        if (! ($att['applicable'] ?? false)) {
            if (! empty($att['reason'])) $s[] = rtrim($att['reason'], '.') . '.';
            return implode(' ', $s);
        }

        $sessions = (int) ($att['session_count'] ?? 0);
        $line = self::count((int) $att['attended'], 'distinct participant') . ' attended at least one of the event\'s '
              . self::count($sessions, 'attendance session');
        if (($att['attendance_rate'] ?? null) !== null) {
            $line .= ', and ' . (int) ($att['registered_attended'] ?? 0) . ' of the ' . (int) $reg['registered']
                   . ' registered participants attended, an attendance rate of ' . self::num((float) $att['attendance_rate']) . '%';
        }
        $s[] = $line . '.';
        if (($att['attended_without_registration'] ?? 0) > 0) {
            $s[] = self::count((int) $att['attended_without_registration'], 'attendee') . ' had no active registration and '
                 . ((int) $att['attended_without_registration'] === 1 ? 'is' : 'are') . ' not counted in the attendance rate.';
        }
        if ($sessions > 1 && isset($att['attended_every_session'])) {
            $s[] = self::count((int) $att['attended_every_session'], 'participant') . ' attended every session.';
        }
        $s[] = 'Across all sessions, EUnify recorded ' . self::count((int) $att['record_count'], 'attendance record')
             . self::statusList($att['records_by_status'] ?? []) . '; a participant present at several sessions has a record for each.';
        return implode(' ', $s);
    }

    private static function daily(array $a): string
    {
        $att = $a['attendance'] ?? [];
        $daily = ($att['applicable'] ?? false) ? ($att['daily'] ?? []) : [];
        if (count($daily) < 2) return '';
        $s = [];
        foreach ($daily as $d) {
            $who = self::count((int) $d['attended'], 'participant') . ' attended, with '
                 . self::count((int) $d['record_count'], 'attendance record') . self::statusList($d['records_by_status'] ?? []);
            $s[] = ($d['day'] ?? null) !== null
                ? "On Day {$d['day']} ({$d['date_label']}), {$who}."
                : "On {$d['date_label']}, outside the recorded event dates, {$who}.";
        }
        return implode(' ', $s);
    }

    private static function survey(array $a): string
    {
        $sv = $a['survey'] ?? [];
        if (! ($sv['applicable'] ?? false)) {
            return 'No evaluation survey findings are available: ' . lcfirst(rtrim($sv['reason'] ?? 'no survey applies to this event', '.')) . '.';
        }
        $n = (int) ($sv['response_count'] ?? 0);
        if ($n === 0) {
            return 'The evaluation survey was opened but received no submitted responses, so no ratings or findings are available.';
        }
        $s = ['The evaluation survey received ' . self::count($n, 'submitted response') . '.'];
        if (! empty($sv['overall_rating']['label'])) {
            $s[] = 'The overall average rating was ' . $sv['overall_rating']['label']
                 . (! empty($sv['overall_rating']['normalised']) ? ' (scales normalised to 5)' : '') . '.';
        }
        foreach ($sv['questions'] ?? [] as $q) {
            if (($q['type'] ?? '') === 'Rating' && ($q['average'] ?? null) !== null) {
                $s[] = '"' . $q['question'] . '" averaged ' . self::num((float) $q['average']) . ' out of ' . (int) $q['scale']
                     . ' (' . self::count((int) $q['response_count'], 'response') . ').';
            } elseif (($q['type'] ?? '') === 'MultipleChoice' && ! empty($q['options'])) {
                $top = array_reduce($q['options'], fn ($c, $o) => ($c === null || $o['count'] > $c['count']) ? $o : $c);
                if ($top && $top['count'] > 0) {
                    $s[] = 'For "' . $q['question'] . '", the most selected option was "' . $top['option'] . '" ('
                         . (int) $top['count'] . ' of ' . self::count((int) $q['response_count'], 'response') . ').';
                }
            } elseif (($q['text_response_count'] ?? 0) > 0) {
                $s[] = self::count((int) $q['text_response_count'], 'written answer') . ' were received for "' . $q['question']
                     . '"; they are not reproduced in this report.';
            }
        }
        return implode(' ', $s);
    }

    // ---------------------------------------------------------------- helpers

    private static function statusList(array $by): string
    {
        $parts = [];
        foreach (['Present', 'Late', 'Absent', 'Excused'] as $k) {
            if ((int) ($by[$k] ?? 0) > 0) $parts[] = (int) $by[$k] . ' ' . $k;
        }
        return $parts ? ' (' . self::join($parts) . ')' : '';
    }

    private static function recordedDays(array $e): int
    {
        if (empty($e['start_datetime']) || empty($e['end_datetime'])) return 1;
        $from = new \DateTimeImmutable(substr($e['start_datetime'], 0, 10));
        $to   = new \DateTimeImmutable(substr($e['end_datetime'], 0, 10));
        return (int) $from->diff($to)->days + 1;
    }

    private static function range(array $e): string
    {
        $f = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($e['start_datetime'], 0, 10));
        $t = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($e['end_datetime'], 0, 10));
        return $f->format('M j, Y') . ' to ' . $t->format('M j, Y');
    }

    private static function count(int $n, string $noun): string
    {
        return $n . ' ' . ($n === 1 ? $noun : $noun . 's');
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private static function join(array $items): string
    {
        if (count($items) <= 1) return implode('', $items);
        $last = array_pop($items);
        return implode(', ', $items) . ' and ' . $last;
    }
}
