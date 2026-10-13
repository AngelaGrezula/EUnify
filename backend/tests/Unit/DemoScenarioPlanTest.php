<?php
namespace Tests\Unit;

use Database\Seeders\{DefenseSeeder, DemoScenarioSeeder, EvaluationSeeder};
use Database\Seeders\Demo\{DemoDataset, DemoRoster};
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * THE DEMO PLANS AND THEIR DATE RULES, CHECKED WITHOUT A DATABASE.
 *
 * The application is booted (for config('app.timezone')) but no table is read
 * or written. DemoSeederProfilesTest seeds both profiles for real.
 */
class DemoScenarioPlanTest extends TestCase
{
    private const TZ = 'Asia/Manila';

    private function at(string $t): Carbon { return Carbon::parse($t, self::TZ); }

    /** Clock positions the plans must survive: before, during and after the defense window. */
    private function clocks(): array
    {
        return ['2026-08-01 07:00', '2026-10-05 10:00', '2026-10-14 23:50', '2026-11-12 10:15',
                '2026-11-30 18:00', '2027-02-11 12:00', '2027-06-01 09:00'];
    }

    // ------------------------------------------------------- the date helpers

    public function test_calendar_days_counts_dates_not_fractional_days(): void
    {
        // Carbon 3: 08:30 on the 5th to 16:00 on the 7th is 2.31 days; "+1" was
        // 3.31 and produced a fourth session. Counting dates gives 3.
        $this->assertSame(3, DemoDataset::calendarDays($this->at('2026-10-05 08:30'), $this->at('2026-10-07 16:00')));
        $this->assertSame(1, DemoDataset::calendarDays($this->at('2026-10-06 13:00'), $this->at('2026-10-06 15:00')));
        $this->assertSame(2, DemoDataset::calendarDays($this->at('2026-10-06 22:00'), $this->at('2026-10-07 02:00')));
        $this->assertSame(5, DemoDataset::calendarDays($this->at('2026-10-12 08:00'), $this->at('2026-10-16 17:00')));
    }

    public function test_the_reported_event_gets_exactly_three_sessions_on_its_own_dates(): void
    {
        $start = $this->at('2026-10-05 08:30');
        $end   = $this->at('2026-10-07 16:00');
        $w = DemoDataset::sessionWindows($start, $end);

        $this->assertSame(['Day 1', 'Day 2', 'Day 3'], array_column($w, 'name'));
        $this->assertSame(['2026-10-05', '2026-10-06', '2026-10-07'], array_map(fn ($x) => $x['start']->toDateString(), $w));
        foreach ($w as $x) {
            $this->assertTrue($x['start']->gte($start) && $x['end']->lte($end));
            $this->assertSame('08:30', $x['start']->format('H:i'));
            $this->assertSame('16:00', $x['end']->format('H:i'));
        }
    }

    public function test_session_windows_never_leave_the_event_for_any_planned_event(): void
    {
        foreach (DefenseSeeder::plan() as [$title, $date, $from, $to, $days]) {
            $start = $this->at("{$date} {$from}");
            $end   = $this->at($date)->addDays($days - 1)->setTimeFromTimeString($to);
            $w = DemoDataset::sessionWindows($start, $end);
            $this->assertCount($days, $w, $title);
            $this->assertSame($end->toDateString(), end($w)['end']->toDateString(), "{$title}: last session is on the last day");
            foreach ($w as $x) $this->assertTrue($x['start']->gte($start) && $x['end']->lte($end), $title);
        }
    }

    public function test_an_impossible_schedule_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        DemoDataset::sessionWindows($this->at('2026-10-07 16:00'), $this->at('2026-10-05 08:30'));
    }

    public function test_status_follows_the_clock(): void
    {
        $s = $this->at('2026-11-12 09:00'); $e = $this->at('2026-11-12 12:00');
        $this->assertSame(['Published', 'future'], DemoDataset::resolveStatus('Scheduled', $s, $e, $this->at('2026-11-12 08:59')));
        $this->assertSame(['Ongoing', 'live'],     DemoDataset::resolveStatus('Scheduled', $s, $e, $this->at('2026-11-12 09:00')));
        $this->assertSame(['Ongoing', 'live'],     DemoDataset::resolveStatus('Scheduled', $s, $e, $this->at('2026-11-12 11:59')));
        $this->assertSame(['Completed', 'past'],   DemoDataset::resolveStatus('Scheduled', $s, $e, $this->at('2026-11-12 12:00')));
        $this->assertSame(['Draft', 'none'],       DemoDataset::resolveStatus('Draft', $s, $e, $this->at('2026-12-01 00:00')));
        $this->assertSame(['Cancelled', 'none'],   DemoDataset::resolveStatus('Cancelled', $s, $e, $this->at('2026-01-01 00:00')));
    }

    // -------------------------------------------------------------- the plans

    public function test_both_plans_obey_their_rules_at_every_clock_position(): void
    {
        foreach ($this->clocks() as $at) {
            foreach ([new EvaluationSeeder(), new DefenseSeeder()] as $seeder) {
                $this->assertSame([], $seeder->planProblems($this->at($at)), class_basename($seeder)." at {$at}");
            }
        }
    }

    public function test_defense_dates_span_august_to_the_following_year(): void
    {
        $months = [];
        foreach (DefenseSeeder::plan() as $row) $months[substr($row[1], 0, 7)] = ($months[substr($row[1], 0, 7)] ?? 0) + 1;
        ksort($months);
        $this->assertSame(['2026-08' => 6, '2026-09' => 8, '2026-10' => 18, '2026-11' => 18, '2027-01' => 3, '2027-02' => 3], $months);
    }

    public function test_no_defense_event_falls_on_a_weekend_on_any_of_its_days(): void
    {
        foreach (DefenseSeeder::plan() as [$title, $date, , , $days]) {
            for ($d = 0; $d < $days; $d++) {
                $this->assertLessThan(6, (int) $this->at($date)->addDays($d)->format('N'), "{$title} day ".($d + 1));
            }
        }
    }

    public function test_defense_plan_keeps_the_demonstration_variety(): void
    {
        $rows = DefenseSeeder::plan();
        $intents = array_count_values(array_column($rows, 8));
        foreach (['Scheduled', 'Draft', 'On-Hold', 'Cancelled'] as $i) $this->assertArrayHasKey($i, $intents);
        $this->assertGreaterThanOrEqual(6, count(array_filter($rows, fn ($r) => $r[4] > 1)), 'multi-day events');
        $this->assertGreaterThanOrEqual(20, count(array_filter($rows, fn ($r) => $r[9] === 'full')), 'events with evaluations');
        $this->assertContains('Online', array_column($rows, 7));

        $titles = array_column($rows, 0);
        $this->assertSame(array_values(array_unique($titles)), $titles);
    }

    public function test_evaluation_plan_covers_each_testing_scenario(): void
    {
        $now = $this->at('2026-10-14 10:00');
        $specs = array_map([DemoDataset::class, 'spec'], (new EvaluationSeeder())->events($now));
        $status = fn ($s) => DemoDataset::resolveStatus($s['intent'], $s['start'], $s['end'], $now)[0];
        $count = array_count_values(array_map($status, $specs));

        $this->assertSame(2, $count['Ongoing']);
        $this->assertGreaterThanOrEqual(2, $count['Published']);
        $this->assertGreaterThanOrEqual(3, $count['Completed']);
        $this->assertSame(2, $count['Draft']);
        $this->assertLessThanOrEqual(20, count($specs), 'small enough to navigate');

        $multi = array_filter($specs, fn ($s) => DemoDataset::calendarDays($s['start'], $s['end']) > 1 && $s['sessions'] === 'daily');
        $this->assertGreaterThanOrEqual(2, count($multi));
        $this->assertNotEmpty(array_filter($specs, fn ($s) => $s['cancelled']), 'a cancelled registration');
        $this->assertNotEmpty(array_filter($specs, fn ($s) => $s['limit'] !== null && count($s['registrants']) === $s['limit']), 'a full event');
        $this->assertNotEmpty(array_filter($specs, fn ($s) => $s['external'] && $s['visibility'] === 'Public'), 'a guest-ready event');
        $this->assertNotEmpty(array_filter($specs, fn ($s) => $s['access_requests']), 'a survey access request');
        $this->assertNotEmpty(array_filter($specs, fn ($s) => $s['mode'] === 'Online' && $s['sessions'] === 'none'), 'an import target');
    }

    // ------------------------------------------------------------ the accounts

    public function test_roster_accounts_are_recognisable_and_stable(): void
    {
        $all = DemoRoster::all();
        $this->assertCount(4 + DemoRoster::MAX_PARTICIPANTS, $all);
        $ids = array_column($all, 'id_number');
        $this->assertSame(array_unique($ids), $ids);
        foreach ($all as $slug => $a) {
            $this->assertTrue(DemoRoster::isDemoAccount(DemoRoster::email($slug),
                $a['type'] === 'Student' ? null : $a['id_number'], $a['type'] === 'Student' ? $a['id_number'] : null));
        }
        $this->assertFalse(DemoRoster::isDemoAccount('demo.x@mseuf.edu.ph', 'EMP-1', null), 'address alone is not enough');
        $this->assertFalse(DemoRoster::isDemoAccount('maria@mseuf.edu.ph', 'DEMO-P001', null), 'number alone is not enough');

        foreach ([new EvaluationSeeder(), new DefenseSeeder()] as $s) {
            $roles = array_merge(...array_map(fn ($slug) => $all[$slug]['roles'], $s->accountSlugs()));
            foreach (['Administrator', 'Organizer', 'Participant'] as $r) $this->assertContains($r, $roles);
        }
    }

    public function test_the_old_entry_point_runs_the_defense_profile(): void
    {
        $this->assertInstanceOf(DefenseSeeder::class, new DemoScenarioSeeder());
    }

    // ------------------------------------------------------------ the password

    public function test_password_rule(): void
    {
        foreach ([null, '', '   ', 'short1A', 'alllowercase1', 'ALLUPPERCASE1', 'NoDigitsHere', ' Leading1a',
                  'Password123', 'DemoPass2026', 'password', 'Password12345', 'Password123456'] as $bad) {
            $this->assertNotNull(DemoDataset::passwordProblem($bad), var_export($bad, true));
        }
        $this->assertNull(DemoDataset::passwordProblem('Ev'.bin2hex(random_bytes(5)).'7x'));
    }

    public function test_the_seeder_never_prints_the_password(): void
    {
        $source = file_get_contents((new \ReflectionClass(DemoDataset::class))->getFileName());
        $this->assertDoesNotMatchRegularExpression('/line\([^)]*\$password/', $source);
    }
}
