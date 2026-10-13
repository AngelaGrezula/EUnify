<?php
namespace Database\Seeders;

use Database\Seeders\Demo\{DemoDataset, DemoRoster};
use Illuminate\Support\Carbon;

/**
 * PROFILE A - TESTING AND EVALUATION.  THE PROFILE TO USE NOW.
 *
 *     $env:EUNIFY_DEMO_PASSWORD = '<your choice>'
 *     php artisan db:seed --class=EvaluationSeeder
 *
 * A small, controlled dataset for the formal system test and the software
 * quality evaluation: 15 events, 15 accounts. Every date is RELATIVE TO THE
 * MOMENT THE SEEDER RUNS, so "upcoming" and "ongoing" are true on the day the
 * evaluators use it. Re-run it on the morning of the evaluation.
 *
 * It replaces whatever demo data is present (either profile); see DemoDataset.
 *
 * THE REFERENCE EVENT (docs/EUNIFY_DEMO_SEEDER.md lists every figure):
 * "Data Privacy Awareness Seminar", 14 days ago -
 *   10 registered (+1 cancelled), 8 attended (7 Present, 1 Late) = 80.00%,
 *   6 survey responses, 6 participants eligible for a certificate.
 * Evaluators can check every one of these figures against the Reports page.
 */
class EvaluationSeeder extends DemoDataset
{
    /** The reference event, whose figures are fixed and documented. */
    public const REFERENCE_EVENT = 'Data Privacy Awareness Seminar';

    public function profile(): string { return 'evaluation'; }
    public function label(): string   { return 'Testing and Evaluation profile'; }

    public function accountSlugs(): array
    {
        return array_merge(['demo.admin', 'demo.organizer1', 'demo.organizer2'], DemoRoster::participants(12));
    }

    public function events(Carbon $now): array
    {
        $day = fn (int $offset, string $time) => $now->copy()->startOfDay()->addDays($offset)->setTimeFromTimeString($time);
        $p = fn (int ...$n) => array_map([DemoRoster::class, 'participant'], $n);
        $liveStart = $now->copy()->subMinutes(60 + $now->minute % 15)->startOfMinute();

        return [
            /* ------------------------------------------------------------ completed */
            [
                'title' => self::REFERENCE_EVENT,
                'start' => $day(-14, '09:00'), 'end' => $day(-14, '12:00'),
                'category' => 'Seminar', 'venue' => 'Seminar Room 1', 'organizer' => 'demo.organizer1',
                'speakers' => 'Atty. Rowena Dalisay (synthetic)',
                'registrants' => $p(1, 2, 3, 4, 5, 6, 7, 8, 9, 10), 'cancelled' => $p(11),
                'outcomes' => array_combine($p(1, 2, 3, 4, 5, 6, 7, 8, 9, 10),
                    ['Present', 'Present', 'Present', 'Present', 'Present', 'Present', 'Present', 'Late', 'Absent', 'Absent']),
                'survey' => ['responders' => $p(1, 2, 3, 4, 5, 6), 'ratings' => array_combine($p(1, 2, 3, 4, 5, 6),
                    [[5, 5, 4, 5], [4, 5, 4, 4], [5, 4, 3, 4], [4, 4, 4, 5], [3, 4, 5, 4], [5, 5, 5, 4]])],
                'certificate' => ['registration' => false, 'attendance' => true, 'survey' => true],
                'description' => 'REFERENCE EVENT for verifying report figures. Registered 10, attended 8 (80%), '
                               . '6 evaluation responses, 6 certificate-eligible participants.',
            ],
            [
                'title' => 'Web Accessibility Workshop',
                'start' => $day(-10, '08:30'), 'end' => $day(-8, '16:30'),
                'category' => 'Workshop', 'venue' => 'CCMS Audio-Visual Room', 'organizer' => 'demo.organizer1',
                'registrants' => $p(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12),
                'survey' => ['responders' => null],
                'description' => 'A three-day workshop. Attendance was taken once per day - three sessions, one on each event day.',
            ],
            [
                'title' => 'Research Ethics Forum',
                'start' => $day(-2, '13:00'), 'end' => $day(-2, '16:00'),
                'category' => 'Seminar', 'venue' => 'Multi-Purpose Hall', 'organizer' => 'demo.organizer2',
                'registrants' => $p(1, 2, 3, 4, 5, 6, 7, 8, 9),
                'outcomes' => array_combine($p(1, 2, 3, 4, 5, 6, 7, 8, 9),
                    ['Present', 'Present', 'Present', 'Present', 'Present', 'Present', 'Late', 'Absent', 'Absent']),
                'survey' => ['responders' => $p(2, 3, 4)],
                'certificate' => ['registration' => true, 'attendance' => true, 'survey' => false],
                'access_requests' => [[DemoRoster::participant(8),
                    'I attended the forum but arrived after attendance was closed.', 'Pending']],
                'description' => 'Recently completed. Its evaluation is still OPEN: participant01 attended and has not answered yet.',
            ],
            [
                'title' => 'Online Teaching Tools Webinar',
                'start' => $day(-5, '10:00'), 'end' => $day(-5, '11:30'),
                'category' => 'Webinar', 'venue' => null, 'mode' => 'Online', 'organizer' => 'demo.organizer1',
                'registrants' => $p(1, 2, 3, 4, 5, 6, 7, 8), 'sessions' => 'none',
                'description' => 'Online event with NO attendance yet. Import the Zoom report the seeder writes to '
                               . 'storage/app/private/'.self::ZOOM_SAMPLE.' to test the online attendance import.',
            ],

            /* -------------------------------------------------------------- ongoing */
            [
                'title' => 'Campus Safety Orientation',
                'start' => $liveStart, 'end' => $liveStart->copy()->addHours(4),
                'category' => 'Orientation', 'venue' => 'University Auditorium', 'organizer' => 'demo.organizer1',
                'registrants' => $p(1, 2, 3, 4, 5, 6, 7, 8, 9, 10), 'sessions' => 'single', 'live_share' => 0.4,
                'outcomes' => array_combine($p(1, 2, 3, 4), ['Present', 'Present', 'Present', 'Late']),
                'survey' => ['responders' => null],
                'collaborators' => [['demo.organizer2', 'Facilitator', ['attendance'], 'Accepted']],
                'description' => 'Happening now. Its attendance session is OPEN: participants 01-04 have checked in, '
                               . '05-10 have not. Scanning again as participant01 tests duplicate check-in protection.',
            ],
            [
                'title' => 'Faculty Development Week',
                'start' => $day(-1, '08:00'), 'end' => $day(1, '17:00'),
                'category' => 'Training', 'venue' => 'Multi-Purpose Hall', 'organizer' => 'demo.organizer2',
                'registrants' => $p(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12),
                'description' => 'A three-day event in progress: yesterday\'s session is closed with records, today\'s '
                               . 'follows the clock, tomorrow\'s is scheduled. No session exists outside these three days.',
            ],

            /* ------------------------------------------------------------- upcoming */
            [
                'title' => 'Introduction to Data Analytics',
                'start' => $day(3, '09:00'), 'end' => $day(3, '12:00'),
                'category' => 'Seminar', 'venue' => 'Seminar Room 1', 'organizer' => 'demo.organizer1', 'limit' => 30,
                'registrants' => $p(1, 2, 3, 4, 5), 'cancelled' => $p(6),
                'survey' => ['responders' => null],
                'collaborators' => [['demo.organizer2', 'Moderator', ['survey'], 'Pending']],
                'description' => 'Registration is open. participant06 registered and cancelled; participants 07-12 can register.',
            ],
            [
                'title' => 'Hands-on Spreadsheet Clinic',
                'start' => $day(5, '13:00'), 'end' => $day(5, '16:00'),
                'category' => 'Workshop', 'venue' => 'CCMS Audio-Visual Room', 'organizer' => 'demo.organizer2', 'limit' => 6,
                'registrants' => $p(1, 2, 3, 4, 5, 6),
                'description' => 'FULL: 6 of 6 places taken. A seventh registration must be refused.',
            ],
            [
                'title' => 'Instructional Design Bootcamp',
                'start' => $day(7, '09:00'), 'end' => $day(9, '16:00'),
                'category' => 'Workshop', 'venue' => 'University Auditorium', 'organizer' => 'demo.organizer1',
                'registrants' => $p(1, 2, 3, 4),
                'description' => 'Upcoming three-day event with one scheduled attendance session per event day.',
            ],
            [
                'title' => 'Community Partners Open Forum',
                'start' => $day(10, '09:00'), 'end' => $day(10, '11:30'),
                'category' => 'Conference', 'venue' => 'Covered Court', 'organizer' => 'demo.organizer2',
                'visibility' => 'Public', 'external' => true, 'registrants' => $p(1, 2, 3),
                'description' => 'Public and open to external participants - use it to test guest access with your own email.',
            ],

            /* ---------------------------------------------- draft, on hold, cancelled */
            [
                'title' => 'Study Skills Talk (conflict check)',
                'start' => $day(3, '10:00'), 'end' => $day(3, '11:00'),
                'category' => 'Seminar', 'venue' => 'Seminar Room 1', 'organizer' => 'demo.organizer1', 'intent' => 'Draft',
                'description' => 'DRAFT in the same room and time as "Introduction to Data Analytics". A draft holds no '
                               . 'reservation; PUBLISHING it must be refused with a schedule conflict.',
            ],
            [
                'title' => 'Thesis Writing Clinic',
                'start' => $day(14, '13:00'), 'end' => $day(14, '15:00'),
                'category' => 'Workshop', 'venue' => 'CCMS Audio-Visual Room', 'organizer' => 'demo.organizer1', 'intent' => 'Draft',
                'description' => 'DRAFT with no conflicts - publishing it should succeed.',
            ],
            [
                'title' => 'Alumni Mentoring Session',
                'start' => $day(20, '14:00'), 'end' => $day(20, '16:00'),
                'category' => 'Department Gathering', 'venue' => 'Seminar Room 1', 'organizer' => 'demo.organizer2', 'intent' => 'On-Hold',
            ],
            [
                'title' => 'Sports Fest Send-Off',
                'start' => $day(12, '08:00'), 'end' => $day(12, '10:00'),
                'category' => 'Institutional Celebration', 'venue' => 'Covered Court', 'organizer' => 'demo.organizer2', 'intent' => 'Cancelled',
            ],
            [
                'title' => 'Library Orientation for New Staff',
                'start' => $day(6, '15:00'), 'end' => $day(6, '16:30'),
                'category' => 'Orientation', 'venue' => 'Multi-Purpose Hall', 'organizer' => 'demo.organizer2',
                'registration' => false, 'sessions' => 'daily',
                'description' => 'Upcoming event WITHOUT registration: anyone in the audience may attend.',
            ],
        ];
    }

    /** Where the sample Zoom report for the webinar is written (local disk). */
    public const ZOOM_SAMPLE = 'demo-samples/evaluation_zoom_attendance.csv';

    /**
     * A Zoom participant report for "Online Teaching Tools Webinar", with join
     * and leave times INSIDE that webinar. It is generated, not shipped,
     * because the webinar's date is relative to the seeding day: a fixed file
     * would carry check-ins outside the event - the very inconsistency this
     * dataset exists to avoid. Six rows match registered demo participants;
     * one is an unknown address, to show how unmatched rows are reported.
     */
    public static function zoomSample(Carbon $start, Carbon $end): string
    {
        $f = fn (Carbon $t) => $t->format('m/d/Y h:i:s A');
        $rows = ["Name (Original Name),User Email,Join Time,Leave Time,Duration (Minutes),Guest"];
        $roster = DemoRoster::all();
        foreach ([1 => [2, 3], 2 => [0, 0], 3 => [5, 10], 4 => [12, 2], 5 => [1, 30], 6 => [4, 1]] as $n => [$late, $early]) {
            $a = $roster[DemoRoster::participant($n)];
            $join = $start->copy()->addMinutes($late)->addSeconds(7 * $n);
            $leave = $end->copy()->subMinutes($early);
            $rows[] = "{$a['first']} {$a['last']},".DemoRoster::email(DemoRoster::participant($n)).','
                    .$f($join).','.$f($leave).','.(int) $join->diffInMinutes($leave).',No';
        }
        $rows[] = 'Visiting Lecturer,visiting.lecturer@example.org,'.$f($start->copy()->addMinutes(3)).','
                . $f($end->copy()->subMinutes(5)).','.(int) $start->copy()->addMinutes(3)->diffInMinutes($end->copy()->subMinutes(5)).',Yes';
        return implode("\r\n", $rows)."\r\n";
    }

    protected function afterCommit(): void
    {
        parent::afterCommit();
        $webinar = $this->made['Online Teaching Tools Webinar'] ?? null;
        if (! $webinar) return;
        \Illuminate\Support\Facades\Storage::disk('local')->put(self::ZOOM_SAMPLE,
            self::zoomSample($webinar->start_datetime, $webinar->end_datetime));
        $this->line('  Sample Zoom report for the webinar: '.storage_path('app/private/'.self::ZOOM_SAMPLE));
    }

    public function notifications(Carbon $now): array
    {
        return [
            ['demo.participant01', 'Reminder: Introduction to Data Analytics',
             'Introduction to Data Analytics starts in 3 days. See you there.', 'Reminder', 'Introduction to Data Analytics', false],
            ['demo.participant01', 'Evaluation open: Research Ethics Forum',
             'Please answer the evaluation for Research Ethics Forum.', 'Survey', 'Research Ethics Forum', false],
            ['demo.participant01', 'Attendance recorded',
             'Your attendance for Data Privacy Awareness Seminar was recorded.', 'Attendance', self::REFERENCE_EVENT, true],
            ['demo.organizer2', 'Collaboration invitation',
             'You were invited as Moderator for Introduction to Data Analytics.', 'Invitation', 'Introduction to Data Analytics', false],
        ];
    }
}
