<?php
namespace Database\Seeders;

/**
 * SUPERSEDED - kept so existing commands and documents keep working.
 *
 * IT RUNS THE DEFENSE PROFILE. Use it (or DefenseSeeder) on defense day only;
 * for the current testing and evaluation use EvaluationSeeder.
 *
 *     php artisan db:seed --class=DemoScenarioSeeder
 *
 * now runs the Defense profile exactly as
 *
 *     php artisan db:seed --class=DefenseSeeder
 *
 * WHY IT WAS REPLACED. The previous implementation found existing demo
 * records by title and left them "unchanged". A database seeded before the
 * calendar-day fix therefore kept the extra "Day 4" session on 8 October for
 * the 5-7 October "Cybersecurity Awareness Week", and re-running the corrected
 * seeder could never repair it. Both profiles now REPLACE the demo dataset in
 * one transaction (see Database\Seeders\Demo\DemoDataset).
 */
class DemoScenarioSeeder extends DefenseSeeder
{
}
