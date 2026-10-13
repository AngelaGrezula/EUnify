<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Models\{Event, AttendanceSession, AttendanceRecord, AttendanceAdjustment, SessionQrToken, EventReport, User};
use App\Services\ActivityLogger;
use App\Services\Reporting\EventAnalyticsService;

/**
 * MOVE A ONE-DAY EVENT'S STRAY SESSION BACK ONTO THE EVENT'S DAY.
 *
 *     php artisan eunify:session-date-fix {event_id}                 # inspect only (default)
 *     php artisan eunify:session-date-fix {event_id} --apply         # correct, after a confirmation
 *
 * THE EVENT IS THE SOURCE OF TRUTH. Its saved start_datetime and end_datetime,
 * read in the application timezone, must fall on ONE local calendar date. A
 * session whose start or end is on any other date is the stray one. Nothing is
 * guessed: if the event itself spans several dates, if no session or more than
 * one session is stray (without --session), or if the corrected window would
 * not fit inside the event's own start and end times, the command reports the
 * conflict and changes nothing.
 *
 * WHAT CHANGES: exactly two columns of exactly one attendance_sessions row -
 * session_start and session_end - moved to the event's date with the SAME clock
 * times and the SAME duration (plus updated_at). The update is guarded by the
 * old values, inside one transaction, with the rows locked.
 *
 * WHAT DOES NOT CHANGE: the session_id, its records, their check-in/check-out
 * timestamps, statuses, methods and manual-correction flags, attendance
 * adjustments, QR tokens, the event, any other session, any report version.
 * Record counts are taken before and after inside the transaction; any
 * difference rolls the whole correction back.
 *
 * The correction is written to the audit trail as attendance.session_rescheduled
 * with the before and after values.
 */
class SessionDateFix extends Command
{
    protected $signature = 'eunify:session-date-fix
                            {event : the event_id of the one-day event}
                            {--session= : the session_id to move, when the stray session is not unique}
                            {--apply : perform the correction (asks for confirmation); without it nothing is written}
                            {--accept-record-times : apply even though some check-ins were recorded on the stray date}
                            {--actor= : user_id to record as the person making the correction in the audit trail}';

    protected $description = 'Inspect, and optionally correct, a session recorded outside its one-day event\'s date';

    private const F = 'Y-m-d H:i:s';

    public function handle(): int
    {
        $tz    = config('app.timezone');
        $event = Event::find((int) $this->argument('event'));
        if (! $event) {
            $this->error('No event with that event_id.');
            return self::FAILURE;
        }

        $evStart = $event->start_datetime->copy()->setTimezone($tz);
        $evEnd   = $event->end_datetime->copy()->setTimezone($tz);
        $day     = $evStart->toDateString();

        $this->line("Event #{$event->event_id}  \"{$event->title}\"  ({$event->event_status})");
        $this->line("  start_datetime: {$evStart->format(self::F)}");
        $this->line("  end_datetime:   {$evEnd->format(self::F)}   (timezone {$tz})");

        if ($evEnd->toDateString() !== $day) {
            return $this->multiDayFinding($event, $evStart, $evEnd);
        }
        $this->line("  Event day (source of truth): {$day}");

        $sessions = $event->attendanceSessions()->orderBy('session_start')->get();
        $this->newLine();
        $this->table(['session_id', 'name', 'session_start', 'session_end', 'records', 'on event day'],
            $sessions->map(fn ($s) => [
                $s->session_id, $s->session_name,
                $this->local($s->session_start), $this->local($s->session_end),
                $s->records()->count(), $this->onDay($s, $day) ? 'yes' : 'NO',
            ])->all());

        $stray = $sessions->reject(fn ($s) => $this->onDay($s, $day))->values();

        if ($wanted = $this->option('session')) {
            $target = $sessions->firstWhere('session_id', (int) $wanted);
            if (! $target) {
                $this->error("Session {$wanted} does not belong to event #{$event->event_id}.");
                return self::FAILURE;
            }
            if ($this->onDay($target, $day)) {
                $this->info("Session {$wanted} is already on {$day}. Nothing to change.");
                return self::SUCCESS;
            }
        } elseif ($stray->isEmpty()) {
            $this->info("Every session is on {$day}. Nothing to change.");
            return self::SUCCESS;
        } elseif ($stray->count() > 1) {
            $this->error('CONFLICT: ' . $stray->count() . ' sessions are off the event day ('
                . $stray->pluck('session_id')->implode(', ') . '). Re-run with --session=<id> for each one you have verified.');
            return self::FAILURE;
        } else {
            $target = $stray->first();
        }

        // Same clock time, same duration, on the event's day. No new times are invented.
        $oldStart = $target->session_start->copy()->setTimezone($tz);
        $oldEnd   = $target->session_end->copy()->setTimezone($tz);
        $newStart = $oldStart->copy()->setDateFrom(Carbon::parse($day, $tz));
        $newEnd   = $newStart->copy()->addSeconds($oldStart->diffInSeconds($oldEnd));

        $this->newLine();
        $this->line("Stray session: #{$target->session_id} \"{$target->session_name}\" is on {$oldStart->toDateString()}"
            . ($oldEnd->toDateString() !== $oldStart->toDateString() ? " to {$oldEnd->toDateString()}" : '')
            . ", not the event day {$day}.");
        $this->line("  session_start  {$oldStart->format(self::F)}  ->  {$newStart->format(self::F)}");
        $this->line("  session_end    {$oldEnd->format(self::F)}  ->  {$newEnd->format(self::F)}");

        if ($newEnd->toDateString() !== $day || $newStart->lt($evStart) || $newEnd->gt($evEnd)) {
            $this->error("CONFLICT: moved to {$day} with its own clock times, the session would run "
                . "{$newStart->format('H:i')}-{$newEnd->format('Y-m-d H:i')}, which is outside the event's "
                . "{$evStart->format('H:i')}-{$evEnd->format('H:i')}. No times were invented and nothing was changed; "
                . 'decide the intended session times first.');
            return self::FAILURE;
        }

        foreach ($sessions as $other) {
            if ($other->session_id !== $target->session_id
                && $newStart->lt($other->session_end) && $newEnd->gt($other->session_start)) {
                $this->warn("Note: the corrected window overlaps session #{$other->session_id} \"{$other->session_name}\" "
                    . "({$this->local($other->session_start)} - {$this->local($other->session_end)}). Overlap is allowed; reported for review.");
            }
        }

        $before = $this->counts($target->session_id);
        $this->newLine();
        $this->line('Preserved as they are: ' . $this->describeCounts($before));

        // Evidence check: the stored check-in times themselves are never changed.
        $onStray = AttendanceRecord::where('session_id', $target->session_id)->get(['check_in_time'])
            ->filter(fn ($r) => $r->check_in_time && $r->check_in_time->copy()->setTimezone($tz)->toDateString() !== $day)
            ->count();
        if ($onStray > 0) {
            $this->warn("{$onStray} check-in(s) in this session carry a timestamp that is not on {$day}. "
                . 'They are kept exactly as recorded, and would then sit outside the corrected session window.');
        }

        $reports = EventReport::where('event_id', $event->event_id)->get();
        foreach ($reports as $r) {
            $this->line("Report #{$r->report_id}: " . ($r->isDraft()
                ? 'draft - the report page and narrative facts read the live (corrected) session dates.'
                : 'FINALIZED - it keeps the figures and dates it was approved with; reopen it to rebuild from the corrected data.'));
        }

        if (! $this->option('apply')) {
            $this->newLine();
            $this->info('Inspection only. Nothing was written. Re-run with --apply to make this correction.');
            return self::SUCCESS;
        }

        if ($onStray > 0 && ! $this->option('accept-record-times')) {
            $this->error('Not applied: check-ins were recorded on a date other than the event day (see above). '
                . 'Confirm the event really was one day, then re-run with --accept-record-times.');
            return self::FAILURE;
        }

        $actor = null;
        if ($this->option('actor') !== null) {
            $actor = User::find((int) $this->option('actor'));
            if (! $actor) {
                $this->error('No user with that --actor user_id.');
                return self::FAILURE;
            }
        }

        if (! $this->confirm("Move session #{$target->session_id} to {$day} as shown above?", false)) {
            $this->line('Cancelled. Nothing was written.');
            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($event, $target, $oldStart, $oldEnd, $newStart, $newEnd, $before, $actor, $day) {
                Event::whereKey($event->event_id)->lockForUpdate()->first();
                AttendanceSession::whereKey($target->session_id)->lockForUpdate()->first();

                if ($this->counts($target->session_id) != $before) {
                    throw new \RuntimeException('Attendance data changed while the correction was being prepared.');
                }

                // Guarded by the old values: if anyone changed the session meanwhile, nothing matches.
                $affected = DB::table('attendance_sessions')
                    ->where('session_id', $target->session_id)
                    ->where('event_id', $event->event_id)
                    ->where('session_start', $oldStart->format(self::F))
                    ->where('session_end', $oldEnd->format(self::F))
                    ->update([
                        'session_start' => $newStart->format(self::F),
                        'session_end'   => $newEnd->format(self::F),
                        'updated_at'    => now(),
                    ]);
                if ($affected !== 1) {
                    throw new \RuntimeException("Expected to update exactly one session row, updated {$affected}.");
                }

                $after = $this->counts($target->session_id);
                if ($after != $before) {
                    throw new \RuntimeException('Attendance data counts changed during the correction.');
                }

                ActivityLogger::log('attendance.session_rescheduled', 'Attendance',
                    "Moved session {$target->session_name} onto the event day {$day} (data correction)",
                    $actor?->user_id, 'AttendanceSession', $target->session_id, [
                        'event_id' => $event->event_id,
                        'before'   => ['session_start' => $oldStart->format(self::F), 'session_end' => $oldEnd->format(self::F)],
                        'after'    => ['session_start' => $newStart->format(self::F), 'session_end' => $newEnd->format(self::F)],
                        'preserved_counts' => $before,
                    ]);
            });
        } catch (\Throwable $e) {
            $this->error('Rolled back, nothing was changed: ' . $e->getMessage());
            return self::FAILURE;
        }

        // Verification, read back from the database.
        $fresh    = AttendanceSession::find($target->session_id);
        $after    = $this->counts($target->session_id);
        $schedule = EventAnalyticsService::schedule($event->fresh(),
            $event->attendanceSessions()->get(['session_start', 'session_end']));

        $this->newLine();
        $this->info('Applied.');
        $this->line("  session #{$fresh->session_id}: {$this->local($fresh->session_start)} - {$this->local($fresh->session_end)}");
        $this->line('  before: ' . $this->describeCounts($before));
        $this->line('  after:  ' . $this->describeCounts($after));
        $this->line('  session dates now: ' . implode(', ', $schedule['session_dates'] ?? [])
            . '; outside the event dates: ' . (($schedule['outside_event_dates'] ?? false) ? 'YES' : 'no'));

        return ($after == $before && ! ($schedule['outside_event_dates'] ?? true)) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * A MULTI-DAY EVENT: a read-only finding, never a correction.
     *
     * Lists every session that starts or ends outside the event's saved dates,
     * with everything that depends on it. Which date such a session should have
     * had is a human decision (it may be a stray extra day, as the demo seeder
     * used to create, or a mistyped date), so --apply is refused here.
     */
    private function multiDayFinding(Event $event, Carbon $evStart, Carbon $evEnd): int
    {
        $first = $evStart->toDateString();
        $last  = $evEnd->toDateString();
        $this->line("  Recorded event dates: {$first} to {$last} (" . \App\Services\Reporting\EventAnalyticsService::dateLabel($evStart, $evEnd) . ')');

        $outside = $event->attendanceSessions()->orderBy('session_start')->get()->filter(function ($s) use ($evStart, $evEnd) {
            return $s->session_start->lt($evStart) || $s->session_end->gt($evEnd);
        })->values();

        $this->newLine();
        if ($outside->isEmpty()) {
            $this->info('Every session is within the event\'s recorded dates. Nothing to report.');
        } else {
            $this->warn('DATA ISSUE: ' . $outside->count() . " session(s) fall outside the event's recorded dates:");
            $this->table(['session_id', 'name', 'session_start', 'session_end', 'records', 'Present', 'Late', 'adjustments', 'QR tokens'],
                $outside->map(function ($s) {
                    $c = $this->counts($s->session_id);
                    return [$s->session_id, $s->session_name, $this->local($s->session_start), $this->local($s->session_end),
                            $c['records'], $c['present'], $c['late'], $c['adjustments'], $c['qr_tokens']];
                })->all());
            $this->line('Nothing was changed. The report flags these sessions as held outside the recorded dates.');
        }

        if ($this->option('apply')) {
            $this->error("CONFLICT: the event's saved dates run from {$first} to {$last}, so it is not "
                . 'stored as a one-day event. This command corrects only one-day events; decide the intended dates for '
                . 'the sessions above and correct them deliberately. No session was changed.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    private function onDay(AttendanceSession $s, string $day): bool
    {
        $tz = config('app.timezone');
        return $s->session_start->copy()->setTimezone($tz)->toDateString() === $day
            && $s->session_end->copy()->setTimezone($tz)->toDateString() === $day;
    }

    private function local($at): string
    {
        return $at->copy()->setTimezone(config('app.timezone'))->format(self::F);
    }

    /** What must be identical before and after. */
    private function counts(int $sessionId): array
    {
        $records = AttendanceRecord::where('session_id', $sessionId);
        return [
            'records'             => (clone $records)->count(),
            'present'             => (clone $records)->where('attendance_status', 'Present')->count(),
            'late'                => (clone $records)->where('attendance_status', 'Late')->count(),
            'with_check_out'      => (clone $records)->whereNotNull('check_out_time')->count(),
            'adjustments'         => AttendanceAdjustment::where('session_id', $sessionId)->count(),
            'qr_tokens'           => SessionQrToken::where('session_id', $sessionId)->count(),
            // Every column of every dependent row, so a change to any timestamp,
            // status, method, flag or token is caught, not just a count.
            'fingerprint'         => md5(json_encode([
                DB::table('attendance_records')->where('session_id', $sessionId)->orderBy('attendance_id')->get(),
                DB::table('attendance_adjustments')->where('session_id', $sessionId)->orderBy('adjustment_id')->get(),
                DB::table('session_qr_tokens')->where('session_id', $sessionId)->orderBy('qr_token_id')->get(),
            ])),
        ];
    }

    private function describeCounts(array $c): string
    {
        return "{$c['records']} records ({$c['present']} Present, {$c['late']} Late, {$c['with_check_out']} with check-out), "
            . "{$c['adjustments']} adjustments, {$c['qr_tokens']} QR tokens";
    }
}
