<?php
namespace App\Support\DemoData;

use App\Models\{Event, User};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema, Storage};

/**
 * WHAT IS DEMO DATA, AND WHAT MAY BE DONE TO IT.
 *
 * The single definition used by EvaluationSeeder, DefenseSeeder and
 * `php artisan eunify:demo-clean`.
 *
 * A DEMO EVENT must satisfy BOTH:
 *   - its description ENDS WITH the marker "[EUNIFY-DEMO]" (the seeders write
 *     it as the last line), and
 *   - its organizer is a demo account (below).
 * An event a person created, or one whose organizer was reassigned to a real
 * account, is therefore never treated as demo data even if the marker text was
 * pasted into it. Editing the marker away turns a demo event into a kept one -
 * the safe direction.
 *
 * A DEMO ACCOUNT must satisfy BOTH:
 *   - the address is demo.<x>@mseuf.edu.ph, and
 *   - the employee or student number starts with DEMO-.
 *
 * MATCHING THE PATTERN DOES NOT MAKE AN ACCOUNT DISPOSABLE. Every demo account
 * is classified against EVERY foreign key that references users.user_id, read
 * from the live schema (information_schema), so a table added later is covered
 * without a code change:
 *
 *   clean      nothing outside the demo dataset refers to it
 *              -> may be updated (profile reuse) or deleted (profile switch)
 *   audit      only activity_logs entries refer to it
 *              -> may be updated, never deleted (deleting would erase the
 *                 actor from the audit trail - activity_logs is SET NULL)
 *   entangled  a record that is NOT part of the demo dataset refers to it -
 *              an event it organizes, a registration, attendance, a survey
 *              answer, a collaboration, an invitation, a template, a report,
 *              an accepted domain it created, a role it assigned to a real
 *              user, ...
 *              -> NEVER modified and NEVER deleted. A profile may only reuse
 *                 it exactly as it is, or the run is aborted before writing.
 *
 * "Part of the demo dataset" means: the row belongs to a demo event, directly
 * (event_id) or through its session, survey or report.
 *
 * Nothing here truncates a table, deletes without an id list, or runs
 * migrate:fresh / db:wipe.
 */
class DemoDataCleaner
{
    public const MARKER = '[EUNIFY-DEMO]';

    /** Rows that are the account's own state, not a reference from other data. */
    private const OWN_STATE = [
        'account_credentials.user_id', 'refresh_tokens.user_id', 'notifications.user_id',
        'user_classifications.user_id', 'user_roles.user_id',
    ];

    /** Audit trail: blocks deletion, not reuse. */
    private const AUDIT = ['activity_logs.user_id'];

    /** References that live on ANOTHER user's own-state row. */
    private const ON_USER_ROWS = ['user_roles.assigned_by', 'account_credentials.created_by'];

    private ?array $fks = null;
    private ?array $scope = null;
    private array $orphanFiles = [];

    /* ------------------------------------------------------------ identity */

    public static function isDemoAccount(User $u): bool
    {
        return (bool) preg_match('/^demo\.[a-z0-9.]+@mseuf\.edu\.ph$/', (string) $u->email)
            && (str_starts_with((string) $u->employee_number, 'DEMO-')
                || str_starts_with((string) $u->student_number, 'DEMO-'));
    }

    /** @return Collection<int, User> every demo account, soft-deleted ones included */
    public function demoAccounts(): Collection
    {
        return User::withTrashed()
            ->where('email', 'like', 'demo.%@mseuf.edu.ph')
            ->where(fn ($q) => $q->where('employee_number', 'like', 'DEMO-%')
                                 ->orWhere('student_number', 'like', 'DEMO-%'))
            ->orderBy('user_id')->get()
            ->filter(fn (User $u) => self::isDemoAccount($u))->values();
    }

    /** @return Collection<int, Event> every demo event, soft-deleted ones included */
    public function demoEvents(): Collection
    {
        $accounts = $this->demoAccounts()->pluck('user_id')->all();
        if ($accounts === []) return collect();

        return Event::withTrashed()
            ->whereIn('organizer_id', $accounts)
            ->where('description', 'like', '%'.self::MARKER)
            ->orderBy('start_datetime')->get()
            ->filter(fn (Event $e) => str_ends_with(rtrim((string) $e->description), self::MARKER))
            ->values();
    }

    /**
     * Ids of everything that belongs to the demo dataset, computed once.
     *
     * @return array{accounts:int[], events:int[], sessions:int[], surveys:int[], reports:int[]}
     */
    public function scope(bool $refresh = false): array
    {
        if ($this->scope !== null && ! $refresh) return $this->scope;
        $events = $this->demoEvents()->pluck('event_id')->all();
        return $this->scope = [
            'accounts' => $this->demoAccounts()->pluck('user_id')->all(),
            'events'   => $events,
            'sessions' => $events ? DB::table('attendance_sessions')->whereIn('event_id', $events)->pluck('session_id')->all() : [],
            'surveys'  => $events ? DB::table('surveys')->whereIn('event_id', $events)->pluck('survey_id')->all() : [],
            'reports'  => $events ? DB::table('event_reports')->whereIn('event_id', $events)->pluck('report_id')->all() : [],
        ];
    }

    /* -------------------------------------------------------- references */

    /** Every column that references users.user_id, from the live schema. */
    public function userForeignKeys(): array
    {
        if ($this->fks !== null) return $this->fks;
        $rows = DB::select(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?
              ORDER BY TABLE_NAME, COLUMN_NAME', ['users', 'user_id']);
        $out = [];
        foreach ($rows as $r) {
            $cols = Schema::getColumnListing($r->t);
            $out[] = ['table' => $r->t, 'column' => $r->c, 'key' => "{$r->t}.{$r->c}",
                      'path' => match (true) {
                          $r->t === 'events'                  => 'event',
                          in_array('event_id', $cols, true)   => 'event',
                          in_array('session_id', $cols, true) => 'session',
                          in_array('survey_id', $cols, true)  => 'survey',
                          in_array('report_id', $cols, true)  => 'report',
                          default                             => null,
                      }];
        }
        return $this->fks = $out;
    }

    /**
     * What, outside the demo dataset, refers to this account.
     *
     * @return array{external: array<string,int>, audit: int}
     */
    public function references(User $user): array
    {
        $scope = $this->scope();
        $external = [];
        $audit = 0;

        foreach ($this->userForeignKeys() as $fk) {
            if (in_array($fk['key'], self::OWN_STATE, true)) continue;

            $q = DB::table($fk['table'])->where($fk['column'], $user->user_id);

            if (in_array($fk['key'], self::AUDIT, true)) { $audit += $q->count(); continue; }

            if (in_array($fk['key'], self::ON_USER_ROWS, true)) {
                // Another account's role or credential row: only a REAL
                // account's row is an outside reference.
                $q->whereNotIn('user_id', $scope['accounts']);
            } else {
                match ($fk['path']) {
                    'event'   => $q->whereNotIn('event_id', $scope['events']),
                    'session' => $q->whereNotIn('session_id', $scope['sessions']),
                    'survey'  => $q->whereNotIn('survey_id', $scope['surveys']),
                    'report'  => $q->whereNotIn('report_id', $scope['reports']),
                    default   => null,          // no route to an event: always outside
                };
            }
            if (($n = $q->count()) > 0) $external[$fk['key']] = $n;
        }
        return ['external' => $external, 'audit' => $audit];
    }

    /** 'clean' | 'audit' | 'entangled' */
    public function classify(User $user): string
    {
        $r = $this->references($user);
        return $r['external'] ? 'entangled' : ($r['audit'] > 0 ? 'audit' : 'clean');
    }

    /** Records INSIDE demo events that were made by non-demo accounts (removed with the events). */
    public function foreignActivityOnDemoEvents(): array
    {
        $s = $this->scope();
        if ($s['events'] === []) return [];
        $out = [
            'registrations'      => DB::table('event_registrations')->whereIn('event_id', $s['events'])
                                      ->whereNotNull('user_id')->whereNotIn('user_id', $s['accounts'])->count(),
            'attendance records' => DB::table('attendance_records')->whereIn('session_id', $s['sessions'])
                                      ->whereNotNull('user_id')->whereNotIn('user_id', $s['accounts'])->count(),
            'survey responses'   => DB::table('survey_submissions')->whereIn('survey_id', $s['surveys'])
                                      ->whereNotNull('user_id')->whereNotIn('user_id', $s['accounts'])->count(),
            'guest participants' => DB::table('event_external_participants')->whereIn('event_id', $s['events'])->count(),
        ];
        return array_filter($out);
    }

    /** Demo sessions that lie outside their own event's dates (left by older seeders). */
    public function staleDemoSessions(): Collection
    {
        $s = $this->scope();
        if ($s['events'] === []) return collect();
        return DB::table('attendance_sessions as s')->join('events as e', 'e.event_id', '=', 's.event_id')
            ->whereIn('s.event_id', $s['events'])
            ->where(fn ($q) => $q->whereColumn('s.session_start', '<', 'e.start_datetime')
                                 ->orWhereColumn('s.session_end', '>', 'e.end_datetime'))
            ->get(['e.title', 's.session_name', 's.session_start', 's.session_end']);
    }

    /* ------------------------------------------------------------ removal */

    /**
     * Remove every demo event and everything under it. Run inside the
     * caller's transaction. Files are deleted later (deleteOrphanFiles).
     */
    public function purgeEvents(): int
    {
        $s = $this->scope(true);
        $ids = $s['events'];
        if ($ids === []) return 0;

        $this->orphanFiles = array_merge($this->orphanFiles,
            DB::table('event_attachments')->whereIn('event_id', $ids)->pluck('stored_path')->filter()->all(),
            DB::table('event_certificates')->whereIn('event_id', $ids)->pluck('template_path')->filter()->all());

        if ($s['surveys']) {
            DB::table('survey_answers')->whereIn('survey_id', $s['surveys'])->delete();
            DB::table('survey_submissions')->whereIn('survey_id', $s['surveys'])->delete();
            DB::table('survey_access_requests')->whereIn('survey_id', $s['surveys'])->delete();
            DB::table('survey_questions')->whereIn('survey_id', $s['surveys'])->delete();   // options cascade
            DB::table('surveys')->whereIn('survey_id', $s['surveys'])->delete();
        }
        if ($s['sessions']) {
            DB::table('attendance_adjustments')->whereIn('session_id', $s['sessions'])->delete();
            DB::table('attendance_records')->whereIn('session_id', $s['sessions'])->delete();
            DB::table('online_attendance_imports')->whereIn('session_id', $s['sessions'])->update(['session_id' => null]);
            DB::table('session_qr_tokens')->whereIn('session_id', $s['sessions'])->delete();
            DB::table('attendance_sessions')->whereIn('session_id', $s['sessions'])->delete();
        }
        if ($s['reports']) {
            DB::table('report_exports')->whereIn('report_id', $s['reports'])->delete();
            DB::table('event_reports')->whereIn('report_id', $s['reports'])->update(['current_version_id' => null]);
            DB::table('report_versions')->whereIn('report_id', $s['reports'])->delete();
            DB::table('event_reports')->whereIn('report_id', $s['reports'])->delete();
        }
        // Everything else under an event cascades (registrations, collaborators,
        // invitations, attachments, certificate, programme, guests, imports).
        Event::withTrashed()->whereIn('event_id', $ids)->get()->each->forceDelete();

        $this->scope(true);
        return count($ids);
    }

    /**
     * Delete a demo account - ONLY when it is clean. Anything else is left
     * exactly as it is and false is returned.
     */
    public function removeAccount(User $user): bool
    {
        if (! self::isDemoAccount($user) || $this->classify($user) !== 'clean') return false;

        DB::transaction(function () use ($user) {
            $this->clearAccountState($user);
            DB::table('user_roles')->where('user_id', $user->user_id)->delete();
            $user->forceDelete();
        });
        $this->scope(true);
        return true;
    }

    /** Sessions, tokens, notifications and classifications of a CLEAN demo account. */
    public function clearAccountState(User $user): void
    {
        $user->tokens()->delete();
        DB::table('refresh_tokens')->where('user_id', $user->user_id)->delete();
        DB::table('account_credentials')->where('user_id', $user->user_id)->delete();
        DB::table('notifications')->where('user_id', $user->user_id)->delete();
        DB::table('user_classifications')->where('user_id', $user->user_id)->delete();
    }

    /** Stored files of removed demo events. Call after the transaction committed. */
    public function deleteOrphanFiles(): int
    {
        $n = 0;
        foreach (array_unique($this->orphanFiles) as $path) {
            try {
                if (Storage::disk('local')->exists($path)) { Storage::disk('local')->delete($path); $n++; }
            } catch (\Throwable) { /* a missing file is not an error */ }
        }
        $this->orphanFiles = [];
        return $n;
    }

    /** Human-readable list of outside references, e.g. "events.organizer_id x2". */
    public static function describeReferences(array $external): string
    {
        return implode(', ', array_map(fn ($k, $n) => "{$k} x{$n}", array_keys($external), $external));
    }
}
