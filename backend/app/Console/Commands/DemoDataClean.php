<?php
namespace App\Console\Commands;

use App\Support\DemoData\DemoDataCleaner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * REMOVE THE DEMO DATASET (EITHER PROFILE), AND NOTHING ELSE.
 *
 *     php artisan eunify:demo-clean            # lists what it would do - writes nothing
 *     php artisan eunify:demo-clean --force    # does it
 *
 * NOT NEEDED FOR SWITCHING PROFILES - EvaluationSeeder and DefenseSeeder each
 * replace the demo dataset themselves. Use this only to leave no demo data.
 *
 * Ownership rules live in App\Support\DemoData\DemoDataCleaner:
 *   - demo events (marker at the end of the description AND a demo organizer)
 *     and everything under them are removed;
 *   - a demo account is removed only when nothing outside the demo dataset
 *     refers to it - not even an activity-log entry. Any other demo account is
 *     left exactly as it is and listed with the reason.
 */
class DemoDataClean extends Command
{
    protected $signature = 'eunify:demo-clean
                            {--force : actually delete, instead of only listing}';

    protected $description = 'List or remove the demo dataset created by EvaluationSeeder / DefenseSeeder';

    public function handle(DemoDataCleaner $cleaner): int
    {
        $events   = $cleaner->demoEvents();
        $accounts = $cleaner->demoAccounts();

        $this->newLine();
        $this->line('Database: '.\Database\Seeders\Demo\DemoDataset::target());
        $this->line('Demo events found: '.$events->count());
        foreach ($events as $event) {
            $this->line(sprintf('  #%-5d %-52s %s  %s', $event->event_id, substr($event->title, 0, 52),
                $event->start_datetime->format('Y-m-d'), $event->event_status));
        }
        foreach ($cleaner->foreignActivityOnDemoEvents() as $what => $n) {
            $this->line("  NOTE: {$n} {$what} on these events were made by non-demo accounts; they go with the events.");
        }

        $this->newLine();
        $this->line('Demo accounts found: '.$accounts->count());
        $removable = [];
        foreach ($accounts as $user) {
            $refs = $cleaner->references($user);
            $verdict = $refs['external'] ? 'KEEP UNTOUCHED - referenced by non-demo data: '.DemoDataCleaner::describeReferences($refs['external'])
                     : ($refs['audit'] ? "KEEP UNTOUCHED - named in {$refs['audit']} activity-log entries" : 'remove');
            if ($verdict === 'remove') $removable[] = $user;
            $this->line(sprintf('  #%-5d %-38s %s', $user->user_id, $user->email, $verdict));
        }

        if ($events->isEmpty() && $removable === []) {
            $this->newLine();
            $this->info('Nothing to remove.');
            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            $this->newLine();
            $this->warn('Nothing was deleted. Re-run with --force to remove the records marked above.');
            return self::SUCCESS;
        }

        $removed = 0;
        DB::transaction(function () use ($cleaner, $removable, &$removed) {
            $cleaner->purgeEvents();
            foreach ($removable as $user) {
                // Re-checked after the events are gone; still only if clean.
                if ($cleaner->removeAccount($user->fresh() ?? $user)) $removed++;
            }
        });
        $files = $cleaner->deleteOrphanFiles();

        $this->newLine();
        $this->info("Removed {$events->count()} demo event(s) and {$removed} demo account(s)"
            .($files ? " and {$files} uploaded file(s)" : '').'. Kept accounts were not modified.');
        return self::SUCCESS;
    }
}
