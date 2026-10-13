<?php
namespace Database\Seeders;

use Database\Seeders\Demo\{DemoDataset, DemoRoster};
use Illuminate\Support\Carbon;

/**
 * PROFILE B - CAPSTONE DEFENSE.  RUN ON DEFENSE DAY ONLY.
 *
 * Nothing calls it automatically. Until defense day the database holds the
 * EvaluationSeeder data; running this replaces it.
 *
 *     $env:EUNIFY_DEMO_PASSWORD = '<your choice>'
 *     php artisan db:seed --class=DefenseSeeder
 *
 * A populated calendar for the defense: 56 events from August 2026 to
 * February 2027 (18 in October, 18 in November), 44 accounts.
 *
 * The DATES are fixed; the STATUSES are not. Each planned event is written as
 * Completed, Ongoing or Published according to the clock when the seeder runs
 * (DemoDataset::resolveStatus), and only events that have already happened
 * receive registrations-with-attendance and evaluations. Re-run it shortly
 * before the defense and the calendar is truthful on the day.
 *
 * It replaces whatever demo data is present (either profile); see DemoDataset.
 */
class DefenseSeeder extends DemoDataset
{
    public const PARTICIPANTS = 40;

    public function profile(): string { return 'defense'; }
    public function label(): string   { return 'Defense profile'; }

    public function accountSlugs(): array
    {
        return array_merge(['demo.admin', 'demo.organizer1', 'demo.organizer2', 'demo.organizer3'],
                           DemoRoster::participants(self::PARTICIPANTS));
    }

    /**
     * The plan: pure data, checked by DefenseSeederPlanTest without a database.
     *
     * [title, first date, from, to, days, category, venue, mode, intent, history, organizer index]
     *   intent   Scheduled (status from the clock) | Draft | On-Hold | Cancelled
     *   history  'full' registrations + attendance + evaluation, 'basic' without the
     *            evaluation. Applied only once the event has actually happened.
     */
    public static function plan(): array
    {
        $S = 'Scheduled';
        return [
            /* ---------------- AUGUST 2026 ---------------- */
            ['Faculty Research Colloquium 2026', '2026-08-04', '09:00', '12:00', 1, 'Seminar', 'University Auditorium', 'On-Ground', $S, 'full', 0],
            ['CCMS Web Development Bootcamp', '2026-08-10', '08:30', '16:30', 3, 'Workshop', 'CCMS Audio-Visual Room', 'On-Ground', $S, 'full', 1],
            ['Student Leadership Orientation', '2026-08-14', '13:00', '16:00', 1, 'Orientation', 'Multi-Purpose Hall', 'On-Ground', $S, 'basic', 2],
            ['Outcomes-Based Education Refresher', '2026-08-19', '09:00', '11:30', 1, 'Training', 'Seminar Room 1', 'On-Ground', $S, 'full', 0],
            ['Campus Sustainability Forum', '2026-08-25', '14:00', '16:30', 1, 'Seminar', 'Covered Court', 'On-Ground', $S, 'basic', 1],
            ['Regional Research Congress', '2026-08-27', '08:00', '17:00', 2, 'Conference', 'University Auditorium', 'On-Ground', $S, 'full', 0],

            /* --------------- SEPTEMBER 2026 -------------- */
            ['Data Privacy Act Compliance Seminar', '2026-09-02', '09:00', '11:00', 1, 'Seminar', 'Multi-Purpose Hall', 'On-Ground', $S, 'full', 0],
            ['Engineering Design Workshop Series', '2026-09-08', '13:00', '17:00', 3, 'Workshop', 'Seminar Room 1', 'On-Ground', $S, 'full', 1],
            ['Online Teaching Tools Webinar', '2026-09-11', '10:00', '11:30', 1, 'Webinar', null, 'Online', $S, 'full', 2],
            ['Accountancy Licensure Briefing', '2026-09-15', '08:00', '10:00', 1, 'Seminar', 'CCMS Audio-Visual Room', 'On-Ground', $S, 'basic', 0],
            ['Intramurals Opening Programme', '2026-09-17', '07:00', '10:00', 1, 'Institutional Celebration', 'Covered Court', 'On-Ground', $S, 'basic', 1],
            ['HR Benefits Information Session', '2026-09-17', '13:30', '15:00', 1, 'Department Gathering', 'Seminar Room 1', 'On-Ground', $S, 'basic', 2],
            ['Institutional Accreditation Visit', '2026-09-22', '08:00', '17:00', 3, 'Conference', 'University Auditorium', 'On-Ground', $S, 'full', 0],
            ['Senior High School Career Talk', '2026-09-29', '09:00', '11:30', 1, 'Seminar', 'Multi-Purpose Hall', 'On-Ground', $S, 'full', 1],

            /* ================ OCTOBER 2026 - 18 ================= */
            ['Faculty Development Seminar on Assessment Design', '2026-10-01', '09:00', '12:00', 1, 'Seminar', 'Seminar Room 1', 'On-Ground', $S, 'full', 0],
            ['CCMS Capstone Proposal Briefing', '2026-10-02', '13:00', '16:00', 1, 'Orientation', 'CCMS Audio-Visual Room', 'On-Ground', $S, 'basic', 1],
            // Multi-day, Monday-Wednesday 5-7 October. Exactly three sessions.
            ['Cybersecurity Awareness Week', '2026-10-05', '08:30', '16:00', 3, 'Workshop', 'Multi-Purpose Hall', 'On-Ground', $S, 'full', 1],
            ['Guidance and Counseling Forum', '2026-10-06', '13:00', '15:00', 1, 'Seminar', 'Seminar Room 1', 'On-Ground', $S, 'basic', 2],
            ['University Founding Anniversary Programme', '2026-10-08', '08:00', '11:00', 1, 'Institutional Celebration', 'Covered Court', 'On-Ground', $S, 'full', 0],
            ['Alumni Homecoming Planning Meeting', '2026-10-08', '14:00', '16:00', 1, 'Department Gathering', 'Seminar Room 1', 'On-Ground', $S, 'basic', 2],
            ['Research Ethics Webinar', '2026-10-09', '10:00', '11:30', 1, 'Webinar', null, 'Online', $S, 'full', 1],
            ['Engineering Faculty Consultation', '2026-10-09', '13:00', '14:30', 1, 'Department Gathering', 'Seminar Room 1', 'On-Ground', $S, 'basic', 0],
            ['Academic Integrity Workshop', '2026-10-12', '09:00', '12:00', 1, 'Workshop', 'CCMS Audio-Visual Room', 'On-Ground', $S, 'full', 1],
            ['Disaster Preparedness Drill Briefing', '2026-10-13', '08:00', '10:00', 1, 'Training', 'Multi-Purpose Hall', 'On-Ground', $S, 'basic', 2],
            ['ICT Skills Training Week', '2026-10-14', '13:00', '17:00', 3, 'Training', 'Seminar Room 1', 'On-Ground', $S, 'full', 0],
            ['Mental Health Awareness Seminar', '2026-10-19', '09:00', '11:00', 1, 'Seminar', 'University Auditorium', 'On-Ground', $S, 'full', 1],
            ['Community Extension Orientation', '2026-10-20', '13:00', '15:30', 1, 'Orientation', 'Multi-Purpose Hall', 'On-Ground', $S, 'basic', 2],
            ['Industry Partners Roundtable', '2026-10-21', '09:00', '12:00', 1, 'Conference', 'University Auditorium', 'On-Ground', $S, 'full', 0],
            ['Faculty Wellness Session', '2026-10-22', '15:00', '17:00', 1, 'Department Gathering', 'Seminar Room 1', 'On-Ground', $S, 'basic', 1],
            ['Student Organization Fair', '2026-10-23', '08:00', '16:00', 1, 'Institutional Celebration', 'Covered Court', 'On-Ground', $S, 'basic', 2],
            ['Thesis Writing Clinic', '2026-10-27', '13:00', '16:00', 1, 'Workshop', 'CCMS Audio-Visual Room', 'On-Ground', 'Draft', null, 1],
            ['Regional Sports Festival Send-Off', '2026-10-29', '09:00', '11:00', 1, 'Institutional Celebration', 'Covered Court', 'On-Ground', 'Cancelled', null, 0],

            /* =============== NOVEMBER 2026 - 18 ================= */
            ['Faculty Orientation for Second Semester', '2026-11-02', '08:00', '11:00', 1, 'Orientation', 'Multi-Purpose Hall', 'On-Ground', $S, 'full', 0],
            ['Research Proposal Colloquium', '2026-11-03', '09:00', '12:00', 1, 'Seminar', 'Seminar Room 1', 'On-Ground', $S, 'full', 1],
            ['Instructional Materials Development Workshop', '2026-11-04', '08:30', '16:30', 3, 'Workshop', 'CCMS Audio-Visual Room', 'On-Ground', $S, 'full', 2],
            ['Scholarship Briefing', '2026-11-05', '13:00', '15:00', 1, 'Orientation', 'Seminar Room 1', 'On-Ground', $S, 'basic', 0],
            ['Quality Assurance Review Meeting', '2026-11-09', '09:00', '11:00', 1, 'Department Gathering', 'Seminar Room 1', 'On-Ground', $S, 'basic', 1],
            ['Digital Literacy Webinar', '2026-11-10', '10:00', '11:30', 1, 'Webinar', null, 'Online', $S, 'full', 2],
            ['Engineering Licensure Review Kickoff', '2026-11-11', '13:00', '16:00', 1, 'Training', 'CCMS Audio-Visual Room', 'On-Ground', $S, 'basic', 0],
            // Conflict anchor: try a new event in this room and time during the demo.
            ['University Academic Awards Ceremony', '2026-11-12', '09:00', '12:00', 1, 'Institutional Celebration', 'University Auditorium', 'On-Ground', $S, 'full', 1],
            ['Intercollegiate Basketball Exhibition', '2026-11-12', '10:00', '11:30', 1, 'Institutional Celebration', 'Covered Court', 'On-Ground', $S, 'basic', 2],
            // Back-to-back in one venue, touching at 10:00: allowed.
            ['Faculty Grading System Briefing', '2026-11-13', '08:00', '10:00', 1, 'Training', 'Multi-Purpose Hall', 'On-Ground', $S, 'basic', 0],
            ['Student Handbook Review Session', '2026-11-13', '10:00', '12:00', 1, 'Department Gathering', 'Multi-Purpose Hall', 'On-Ground', $S, 'basic', 1],
            ['Accreditation Documentation Workshop', '2026-11-16', '08:00', '17:00', 3, 'Workshop', 'Seminar Room 1', 'On-Ground', $S, 'full', 2],
            ['Alumni Career Mentoring Session', '2026-11-17', '13:00', '15:00', 1, 'Seminar', 'CCMS Audio-Visual Room', 'On-Ground', $S, 'full', 0],
            ['Christmas Program Planning Meeting', '2026-11-19', '14:00', '16:00', 1, 'Department Gathering', 'Multi-Purpose Hall', 'On-Ground', 'On-Hold', null, 1],
            ['Institutional Planning Conference', '2026-11-20', '08:00', '17:00', 1, 'Conference', 'University Auditorium', 'On-Ground', $S, 'full', 2],
            ['Faculty Evaluation Orientation', '2026-11-24', '13:00', '16:00', 1, 'Orientation', 'University Auditorium', 'On-Ground', 'Draft', null, 0],
            ['Barangay Outreach Program', '2026-11-26', '09:00', '11:00', 1, 'Department Gathering', 'FREETEXT:Barangay Ibabang Dupay Covered Court', 'On-Ground', $S, 'basic', 1],
            ['Year-End Thanksgiving Mass', '2026-11-27', '15:00', '17:00', 1, 'Institutional Celebration', 'Covered Court', 'On-Ground', 'Cancelled', null, 2],

            /* ============ JANUARY - FEBRUARY 2027 ============ */
            ['New Year Faculty Assembly', '2027-01-11', '08:00', '11:00', 1, 'Department Gathering', 'University Auditorium', 'On-Ground', $S, 'full', 0],
            ['Research Grants Briefing', '2027-01-13', '13:00', '15:00', 1, 'Seminar', 'Seminar Room 1', 'On-Ground', $S, 'basic', 1],
            ['Campus Innovation Hackathon', '2027-01-20', '08:00', '17:00', 2, 'Workshop', 'CCMS Audio-Visual Room', 'On-Ground', $S, 'full', 2],
            ['Career Fair 2027', '2027-02-03', '08:00', '16:00', 1, 'Institutional Celebration', 'Covered Court', 'On-Ground', $S, 'basic', 0],
            ['Leadership Summit for Student Officers', '2027-02-10', '09:00', '16:00', 3, 'Conference', 'Multi-Purpose Hall', 'On-Ground', $S, 'full', 1],
            ['Board Exam Review Orientation', '2027-02-17', '13:00', '15:00', 1, 'Orientation', 'University Auditorium', 'On-Ground', 'Draft', null, 2],
        ];
    }

    public function events(Carbon $now): array
    {
        $tz = config('app.timezone');
        $organizers = ['demo.organizer1', 'demo.organizer2', 'demo.organizer3'];
        $out = [];

        foreach (self::plan() as [$title, $date, $from, $to, $days, $cat, $venue, $mode, $intent, $history, $org]) {
            $start = Carbon::parse("{$date} {$from}", $tz);
            $end   = Carbon::parse($date, $tz)->addDays($days - 1)->setTimeFromTimeString($to);
            $h     = crc32($title);
            $owner = $organizers[$org % 3];

            $spec = [
                'title' => $title, 'start' => $start, 'end' => $end, 'category' => $cat,
                'venue' => $venue, 'mode' => $mode, 'intent' => $intent, 'organizer' => $owner,
                'sessions' => $mode === 'Online' ? 'single' : 'daily',
                'external' => in_array($cat, ['Conference', 'Institutional Celebration'], true),
                'visibility' => $cat === 'Institutional Celebration' ? 'Public' : 'Internal',
            ];

            // Who took part - a deterministic slice of the 40 participants, so a
            // re-run produces the same people. Fewer have registered so far for
            // an event that has not happened yet.
            if ($intent === 'Scheduled') {
                $future = $start->gt($now);
                $count  = 12 + $h % 19;                                         // 12-30
                if ($future) $count = max(3, intdiv($count, 3));
                $group  = self::slice($h, $count + 2);
                $spec['registrants'] = array_slice($group, 0, $count);
                $spec['cancelled']   = $h % 4 === 0 ? [$group[$count]] : [];
                $spec['walkins']     = (! $future && $h % 5 === 0) ? [$group[$count + 1]] : [];
                if ($history === 'full') {
                    $spec['survey'] = ['responders' => null];
                    $spec['certificate'] = ['registration' => false, 'attendance' => true, 'survey' => $h % 2 === 0];
                }
                if ($h % 5 === 1) {
                    $spec['collaborators'] = [[$organizers[($org + 1) % 3], $h % 2 ? 'Facilitator' : 'Documentation',
                                               ['attendance'], 'Accepted']];
                }
            }
            $out[] = $spec;
        }
        return $out;
    }

    /** $n distinct participant slugs starting at a position chosen by $h. */
    private static function slice(int $h, int $n): array
    {
        $all = DemoRoster::participants(self::PARTICIPANTS);
        $from = $h % self::PARTICIPANTS;
        $out = [];
        for ($i = 0; $i < min($n, self::PARTICIPANTS); $i++) $out[] = $all[($from + $i * 7) % self::PARTICIPANTS];
        return array_values(array_unique($out));
    }

    public function notifications(Carbon $now): array
    {
        $next = collect($this->events($now))->first(fn ($s) => $s['intent'] === 'Scheduled' && $s['start']->gt($now)
            && in_array('demo.participant01', $s['registrants'] ?? [], true));
        $out = [['demo.participant01', 'Welcome to EUnify', 'Your demo account is ready.', 'System', null, true]];
        if ($next) {
            $out[] = ['demo.participant01', 'Reminder: '.$next['title'],
                      $next['title'].' is on '.$next['start']->format('M j, Y g:i A').'.', 'Reminder', $next['title'], false];
        }
        return $out;
    }
}
