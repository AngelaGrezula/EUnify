<?php
namespace Database\Seeders\Demo;

use App\Models\{AttendanceRecord, AttendanceSession, CollaboratorType, Department, Event, EventCategory,
                EventCertificate, EventCollaborator, EventProgramItem, EventRegistration, Notification, Role,
                Survey, SurveyAccessRequest, SurveyAnswer, SurveyQuestion, SurveyQuestionOption,
                SurveySubmission, User, Venue};
use App\Services\ConflictDetectionService;
use App\Services\SurveyService;
use App\Services\Reporting\EventAnalyticsService;
use App\Support\DemoData\DemoDataCleaner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;

/**
 * THE SHARED ENGINE BEHIND BOTH DEMO PROFILES.
 *
 *   EvaluationSeeder - small, relative-dated dataset for formal testing
 *   DefenseSeeder    - large August-November (+ early next year) dataset
 *
 * A profile only DESCRIBES its accounts and events. Everything below - the
 * clean replacement, the status a date allows, the sessions a schedule allows,
 * who may answer a survey - is decided here, once, for both.
 *
 * ONE RUN = ONE TRANSACTION
 *   1. every existing demo event and everything under it is removed
 *      (DemoDataCleaner - marker-scoped, never a table-wide delete);
 *   2. demo accounts the selected profile does not use are removed (kept and
 *      reported if real data still references them);
 *   3. the profile's accounts are created or updated in place;
 *   4. the profile's events and their history are written;
 *   5. the result is VERIFIED against the application's own rules;
 *   6. only then is it committed. Any failure, including a failed check in
 *      step 5, rolls everything back: the previous demo dataset stays intact.
 *
 * STATUS COMES FROM THE CLOCK, NOT FROM THE PLAN
 *   A profile plans an event as 'Scheduled' (or explicitly Draft, On-Hold or
 *   Cancelled - states the application allows at any date). A Scheduled event
 *   is written as
 *     Completed  when it ended before the seeder ran (with history),
 *     Ongoing    when the seeder ran between its start and end,
 *     Published  when it has not started.
 *   So "Ongoing" is never a label on an event that has not begun, and no
 *   attendance is ever written for something that has not happened.
 *
 * SESSIONS COME FROM THE EVENT'S OWN DATES
 *   One session per calendar day the event covers (sessionWindows()), each
 *   clamped inside the event's start and end - the rule AttendanceController
 *   enforces for organizers (SESSION_OUTSIDE_EVENT). Days are counted from
 *   dates, never from Carbon's fractional diffInDays(), which is what once
 *   produced a "Day 4" session on 8 October for a 5-7 October event.
 *
 * SURVEY ANSWERS COME ONLY FROM ELIGIBLE PARTICIPANTS
 *   A respondent must hold an active registration (when registration is on)
 *   and a Present/Late attendance record - SurveyService::isEligible(), which
 *   verify() calls for every seeded submission.
 *
 * NO MAIL, NO GEMINI, NO AUDIT TRAIL. Accounts are written Active with a
 * hashed password, so no activation mail is sent. No report or report version
 * is fabricated, and no activity_logs row is forged.
 */
abstract class DemoDataset extends Seeder
{
    /** Kept for callers of the old seeder; the cleaner owns the value. */
    public const MARKER = DemoDataCleaner::MARKER;
    public const ACCOUNT_PREFIX = DemoRoster::PREFIX;

    public const PASSWORD_RULE = 'at least 8 characters, including an upper-case letter, '
                               . 'a lower-case letter and a digit';

    /**
     * The columns this engine writes, per table. Checked against the LIVE
     * schema before anything is written, so a database built from an older
     * EUnify_Final_Database.sql fails with a clear message instead of a
     * half-explained SQL error.
     */
    public const WRITES = [
        'users' => ['first_name', 'middle_name', 'last_name', 'email', 'employee_number', 'student_number',
                    'account_type', 'account_status', 'department_id', 'job_title', 'contact_number',
                    'is_super_admin', 'password_hash', 'deleted_at'],
        'user_roles' => ['user_id', 'role_id', 'assigned_at'],
        'events' => ['organizer_id', 'category_id', 'venue_id', 'venue_text', 'title', 'description', 'speakers',
                     'event_mode', 'meeting_link', 'start_datetime', 'end_datetime', 'enable_registration',
                     'registration_start', 'registration_end', 'participant_limit', 'allow_external_participants',
                     'enable_attendance', 'enable_surveys', 'enable_ai_reports', 'enable_certificates',
                     'visibility_type', 'event_status', 'published_at'],
        'event_program_items' => ['event_id', 'event_day', 'start_time', 'end_time', 'activity_name', 'speaker_name', 'display_order'],
        'event_collaborators' => ['event_id', 'user_id', 'collaborator_type_id', 'can_edit_event', 'can_manage_attendance',
                                  'can_manage_survey', 'invitation_status', 'invited_by', 'responded_at'],
        'event_certificates' => ['event_id', 'require_registration', 'require_attendance', 'require_survey', 'configured_by'],
        'event_registrations' => ['event_id', 'user_id', 'registration_status', 'registered_at', 'cancelled_at'],
        'attendance_sessions' => ['event_id', 'session_name', 'session_start', 'session_end', 'grace_minutes',
                                  'require_checkout', 'require_geofence', 'qr_rotation_seconds', 'session_status'],
        'attendance_records' => ['session_id', 'user_id', 'attendance_method', 'attendance_status', 'check_in_time',
                                 'recorded_by', 'online_join_at', 'online_leave_at', 'online_duration_minutes', 'online_session_count'],
        'surveys' => ['event_id', 'title', 'description', 'opening_datetime', 'closing_datetime', 'anonymous_mode', 'survey_status'],
        'survey_questions' => ['survey_id', 'question_text', 'question_type', 'category', 'category_order',
                               'rating_scale', 'is_required', 'display_order'],
        'survey_question_options' => ['question_id', 'option_text', 'display_order'],
        'survey_access_requests' => ['survey_id', 'user_id', 'reason', 'request_status', 'resolved_by', 'resolved_at'],
        'survey_submissions' => ['survey_id', 'user_id', 'submitted_at'],
        'survey_answers' => ['survey_id', 'question_id', 'submission_id', 'answer_text', 'rating_value',
                             'selected_option_id', 'answer_group', 'created_at'],
        'notifications' => ['user_id', 'title', 'message', 'notification_type', 'related_event_id', 'read_at',
                            'sent_at', 'delivery_status', 'created_at'],
    ];

    /**
     * Columns written only when the database has them. Each has a database
     * default that is exactly what the seeder would write, so a database
     * without the column loses nothing:
     *   users.must_change_password  NOT NULL DEFAULT FALSE - added to the schema
     *   with the administrator temporary-password feature; older databases lack it.
     */
    public const OPTIONAL = ['users' => ['must_change_password']];

    /** @return string[] "table.column" this engine needs and the database lacks */
    public static function schemaProblems(): array
    {
        $missing = [];
        foreach (static::WRITES as $table => $columns) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)) { $missing[] = "{$table} (table)"; continue; }
            $have = array_flip(\Illuminate\Support\Facades\Schema::getColumnListing($table));
            foreach ($columns as $c) if (! isset($have[$c])) $missing[] = "{$table}.{$c}";
        }
        return $missing;
    }

    public static function hasColumn(string $table, string $column): bool
    {
        static $cache = [];
        $key = DB::connection()->getDatabaseName().".{$table}";
        $cache[$key] ??= array_flip(\Illuminate\Support\Facades\Schema::getColumnListing($table));
        return isset($cache[$key][$column]);
    }

    /** 'evaluation' or 'defense'. */
    abstract public function profile(): string;

    /** Human title printed by the seeder. */
    abstract public function label(): string;

    /** @return string[] roster slugs this profile uses */
    abstract public function accountSlugs(): array;

    /** @return array<int, array> event specs (see spec() for the keys) */
    abstract public function events(Carbon $now): array;

    /** @return array<int, array{0:string,1:string,2:string,3:string,4:?string,5:bool}> notifications */
    public function notifications(Carbon $now): array { return []; }

    protected ?string $password = null;
    protected Carbon $now;
    protected array $users = [];          // slug => User
    protected array $made = [];           // title => Event
    protected array $log = [];
    protected int $removedEvents = 0;
    protected array $keptAccounts = [];
    protected int $removedAccounts = 0;
    protected array $skipped = [];
    protected array $sheet = [];           // the accounts evaluators use (no passwords)
    protected array $protected = [];       // user_id => fingerprint that must not change

    /** For tests: supply the password without the environment. */
    public function withPassword(string $password): static
    {
        $this->password = $password;
        return $this;
    }

    /* =====================================================================
     | Pure helpers (static, so tests can use them without a database)
     ===================================================================== */

    /** WHOLE CALENDAR DAYS from start to end, inclusive: 5-7 October is 3. */
    public static function calendarDays(\DateTimeInterface $start, \DateTimeInterface $end): int
    {
        $from = Carbon::instance($start)->startOfDay();
        $to   = Carbon::instance($end)->startOfDay();
        return (int) round($from->diffInDays($to)) + 1;
    }

    /**
     * The attendance sessions an event's schedule allows: one per calendar day,
     * from the event's start time to its end time on that day, clamped inside
     * the event window. A day whose window would be empty is a planning error.
     *
     * @return array<int, array{name:string, start:Carbon, end:Carbon}>
     */
    public static function sessionWindows(Carbon $start, Carbon $end): array
    {
        if (! $end->gt($start)) {
            throw new \LogicException("An event must end after it starts ({$start} - {$end}).");
        }
        $days = self::calendarDays($start, $end);
        $out = [];
        for ($d = 0; $d < $days; $d++) {
            $date = $start->copy()->startOfDay()->addDays($d);
            $s = $date->copy()->setTimeFrom($start);
            $e = $date->copy()->setTimeFrom($end);
            if ($s->lt($start)) $s = $start->copy();
            if ($e->gt($end))   $e = $end->copy();
            if (! $e->gt($s)) {
                throw new \LogicException("Day ".($d + 1)." of an event from {$start} to {$end} has no valid session window.");
            }
            $out[] = ['name' => $days > 1 ? 'Day '.($d + 1) : 'Main Session', 'start' => $s, 'end' => $e];
        }
        return $out;
    }

    /**
     * The status an event may truthfully carry at $now.
     *
     * @return array{0:string,1:string} [event_status, phase] phase: past|live|future|none
     */
    public static function resolveStatus(string $intent, Carbon $start, Carbon $end, Carbon $now): array
    {
        if ($intent !== 'Scheduled') return [$intent, 'none'];
        if ($end->lte($now))   return ['Completed', 'past'];
        if ($start->lte($now)) return ['Ongoing', 'live'];
        return ['Published', 'future'];
    }

    /** The application's own password rule, plus refusal of published values. */
    public static function passwordProblem(?string $password): ?string
    {
        if ($password === null || trim($password) === '') {
            return 'EUNIFY_DEMO_PASSWORD is not set.';
        }
        if ($password !== trim($password)) {
            return 'EUNIFY_DEMO_PASSWORD begins or ends with a space, which is almost always a quoting mistake.';
        }
        if (strlen($password) < 8)               return 'It is shorter than 8 characters.';
        if (! preg_match('/[A-Z]/', $password))  return 'It has no upper-case letter.';
        if (! preg_match('/[a-z]/', $password))  return 'It has no lower-case letter.';
        if (! preg_match('/[0-9]/', $password))  return 'It has no digit.';
        foreach (['DemoPass2026', 'Password123', 'password', 'DemoPass123', 'Password12345', 'Password123456', 'Rehearse2026x'] as $known) {
            if (strcasecmp($password, $known) === 0) {
                return 'That password appears in this project\'s documentation, so it is public. Choose one that does not.';
            }
        }
        return null;
    }

    /** Fill in a spec's defaults. */
    public static function spec(array $s): array
    {
        return $s + [
            'mode'          => 'On-Ground',
            'intent'        => 'Scheduled',
            'visibility'    => 'Internal',
            'external'      => false,
            'speakers'      => null,
            'registration'  => true,
            'registrants'   => [],
            'cancelled'     => [],
            'walkins'       => [],
            'limit'         => null,
            'attendance'    => true,
            'sessions'      => 'daily',      // daily | single | none
            'outcomes'      => [],           // slug => Present|Late|Absent (every day)
            'live_share'    => 0.5,          // share of registrants already checked in to an open session
            'survey'        => null,         // ['responders' => int|string[], 'ratings' => [slug => int[]]]
            'certificate'   => null,         // ['registration'=>bool,'attendance'=>bool,'survey'=>bool]
            'collaborators' => [],           // [slug, type, string[] perms, status]
            'access_requests' => [],         // [slug, reason, status]
            'description'   => null,
        ];
    }

    /**
     * Problems with a profile's plan that can be found without a database.
     * Run by the seeder before writing anything, and by the tests.
     *
     * @return string[]
     */
    public function planProblems(Carbon $now): array
    {
        $problems = [];
        $specs = array_map([self::class, 'spec'], $this->events($now));
        $roster = DemoRoster::all();
        $slugs = array_flip($this->accountSlugs());

        $titles = array_column($specs, 'title');
        if (count($titles) !== count(array_unique($titles))) $problems[] = 'Two events share a title.';

        foreach ($specs as $s) {
            $t = $s['title'];
            if (! $s['end']->gt($s['start'])) { $problems[] = "{$t}: ends before it starts."; continue; }
            if (! in_array($s['intent'], ['Scheduled', 'Draft', 'On-Hold', 'Cancelled'], true)) $problems[] = "{$t}: unknown intent {$s['intent']}.";
            if (! in_array($s['mode'], ['On-Ground', 'Online', 'Hybrid'], true)) $problems[] = "{$t}: invalid mode.";
            if ($s['mode'] === 'Online' && $s['venue'] !== null) $problems[] = "{$t}: online but names a venue.";
            if ($s['mode'] !== 'Online' && $s['venue'] === null) $problems[] = "{$t}: {$s['mode']} without a venue.";
            if (! isset($slugs[$s['organizer']])) $problems[] = "{$t}: organizer {$s['organizer']} is not in the profile.";
            elseif (! in_array('Organizer', $roster[$s['organizer']]['roles'], true)) $problems[] = "{$t}: {$s['organizer']} is not an organizer.";

            $people = array_merge($s['registrants'], $s['cancelled'], $s['walkins'], array_keys($s['outcomes']));
            foreach ($people as $p) {
                if (! isset($slugs[$p])) $problems[] = "{$t}: {$p} is not in the profile.";
            }
            if (array_intersect($s['registrants'], $s['cancelled'])) $problems[] = "{$t}: someone is both registered and cancelled.";
            if ($s['limit'] !== null && count($s['registrants']) > $s['limit']) $problems[] = "{$t}: more registrants than its limit.";
            if (! $s['registration'] && ($s['registrants'] || $s['cancelled'])) $problems[] = "{$t}: registrants without registration.";

            if ($s['sessions'] === 'daily') {
                try { self::sessionWindows($s['start'], $s['end']); }
                catch (\LogicException $e) { $problems[] = "{$t}: ".$e->getMessage(); }
            }
            if ($s['survey'] && ! $s['attendance']) $problems[] = "{$t}: a survey needs attendance to decide eligibility in this dataset.";
        }

        // No two demo events that could be active at the same time may book one
        // preset venue at overlapping times - the application refuses that
        // state at publish. Draft / On-Hold / Cancelled hold no reservation.
        $booking = array_values(array_filter($specs, fn ($s) =>
            $s['intent'] === 'Scheduled' && $s['venue'] !== null && ! str_starts_with($s['venue'], 'FREETEXT:')));
        for ($i = 0; $i < count($booking); $i++) {
            for ($j = $i + 1; $j < count($booking); $j++) {
                $a = $booking[$i]; $b = $booking[$j];
                if ($a['venue'] === $b['venue'] && $a['start']->lt($b['end']) && $a['end']->gt($b['start'])) {
                    $problems[] = "\"{$a['title']}\" and \"{$b['title']}\" book {$a['venue']} at overlapping times.";
                }
            }
        }
        return $problems;
    }

    /* =====================================================================
     | Run
     ===================================================================== */

    public function run(): void
    {
        $this->now = now()->startOfMinute();
        $dry = (bool) env('EUNIFY_DEMO_DRY_RUN', false);

        $this->line('');
        $this->line('EUnify demo data - '.$this->label().($dry ? '  (DRY RUN - nothing will be written)' : ''));
        $this->line(str_repeat('=', 72));
        $this->line('  Target database: '.self::target());
        $this->line('  Clock:           '.$this->now->format('D, M j, Y g:i A').' ('.config('app.timezone').')');

        $problems = $this->planProblems($this->now);
        if ($problems) {
            $this->line('  ABORTED: the plan breaks its own rules - nothing was written:');
            foreach ($problems as $p) $this->line('    - '.$p);
            throw new \RuntimeException('Demo plan is invalid.');
        }

        foreach (['venues' => Venue::count(), 'event categories' => EventCategory::count(), 'roles' => Role::count(),
                  'collaborator types' => CollaboratorType::count()] as $what => $n) {
            if ($n === 0) {
                $this->line("  ABORTED: there are no {$what}. Import the approved schema or run `php artisan db:seed` first.");
                throw new \RuntimeException("Reference data missing: {$what}.");
            }
        }

        if ($missing = static::schemaProblems()) {
            $this->line('  ABORTED: this database is missing column(s) the seeder writes - nothing was written:');
            foreach ($missing as $m) $this->line('    - '.$m);
            $this->line('  The database was built from an older EUnify_Final_Database.sql. See docs/EUNIFY_DEMO_SEEDER.md §7.');
            throw new \RuntimeException('Database schema is older than the seeder expects: '.implode(', ', $missing));
        }

        // READ-ONLY. Decides every action before anything is written.
        $plan = $this->analyse();
        $this->printAnalysis($plan);

        if ($dry) {
            $this->line('');
            $this->line($plan['aborts'] ? '  DRY RUN: a real run would ABORT for the reason(s) above. Nothing was written.'
                                        : '  DRY RUN: nothing was written. Remove EUNIFY_DEMO_DRY_RUN to apply.');
            return;
        }

        if ($plan['aborts']) {
            $this->line('  ABORTED before any change. Nothing was written.');
            throw new \RuntimeException('Demo seeding aborted: '.$plan['aborts'][0]);
        }

        $password = $this->password ?? env('EUNIFY_DEMO_PASSWORD');
        if ($problem = self::passwordProblem($password)) {
            $this->passwordHelp($problem);
            throw new \RuntimeException('EUNIFY_DEMO_PASSWORD is missing or too weak. Nothing was written.');
        }

        $this->confirmTarget($plan);

        $cleaner = new DemoDataCleaner();
        DB::transaction(function () use ($cleaner, $password, $plan) {
            // Re-decide inside the transaction: if anything changed since the
            // preview (someone registered a demo account for a real event a
            // second ago), stop rather than act on a stale decision.
            $again = $this->analyse();
            if ($again['signature'] !== $plan['signature'] || $again['aborts']) {
                throw new \RuntimeException('The data changed while preparing the run; nothing was written. Run it again.');
            }
            $this->protected = $this->fingerprints($plan);

            $this->removedEvents = $cleaner->purgeEvents();
            $this->pruneAccounts($cleaner, $plan);
            $this->seedAccounts($cleaner, $password, $plan);
            foreach ($this->events($this->now) as $spec) $this->seedEvent(self::spec($spec));
            $this->seedNotifications();
            $this->verify($password);
        });
        $files = $cleaner->deleteOrphanFiles();
        $this->afterCommit();

        $this->summary($files);
    }

    /** Where the account sheet of the last run is written (local disk; no passwords). */
    public function accountSheetPath(): string
    {
        return 'demo-accounts/'.$this->profile().'_accounts.csv';
    }

    /** Runs once the dataset is committed (files, which cannot be rolled back). */
    protected function afterCommit(): void
    {
        $rows = ['account_to_use,name,roles,type,password,note'];
        $csv = fn ($v) => '"'.str_replace('"', '""', (string) $v).'"';
        foreach ($this->sheet as $r) {
            $rows[] = implode(',', array_map($csv, [$r['email'], $r['name'], $r['roles'], $r['type'],
                'the EUNIFY_DEMO_PASSWORD you supplied', $r['note']]));
        }
        foreach ($this->keptAccounts as $k) {
            [$email, $why] = array_pad(explode(' - ', $k, 2), 2, '');
            $rows[] = implode(',', array_map($csv, [$email, '', '', '', 'UNCHANGED (previous password) - not for evaluators', $why]));
        }
        \Illuminate\Support\Facades\Storage::disk('local')->put($this->accountSheetPath(), implode("\r\n", $rows)."\r\n");
    }

    public static function target(): string
    {
        $c = config('database.default');
        $cfg = config("database.connections.{$c}");
        return "{$c} \"".($cfg['database'] ?? '?').'" on '.($cfg['host'] ?? 'local').(isset($cfg['port']) ? ':'.$cfg['port'] : '');
    }

    /**
     * When run from the terminal, show the target and ask before writing.
     * EUNIFY_DEMO_CONFIRM=yes answers in advance (for scripted runs); a
     * non-interactive run without it stops here, before any write.
     */
    protected function confirmTarget(array $plan): void
    {
        if (! isset($this->command) || env('EUNIFY_DEMO_CONFIRM') === 'yes') return;

        $question = 'Replace the demo dataset in '.self::target().' with the '.$this->label().'?';
        if ($this->command->option('no-interaction')) {
            $this->line('  ABORTED: not interactive. Answer in advance with  $env:EUNIFY_DEMO_CONFIRM = \'yes\'');
            throw new \RuntimeException('Not confirmed. Nothing was written.');
        }
        if (! $this->command->confirm($question, false)) {
            $this->line('  Cancelled. Nothing was written.');
            throw new \RuntimeException('Not confirmed. Nothing was written.');
        }
    }

    /* =====================================================================
     | Accounts
     ===================================================================== */

    /** How many substitute identities to try (demo.e1.x ... demo.eN.x) before giving up. */
    public const MAX_SUBSTITUTES = 3;

    /**
     * The identities tried, in order, for one roster account: the roster's own
     * (demo.organizer1 / DEMO-O001), then fresh substitutes
     * (demo.e1.organizer1 / DEMO-O001-E1, demo.e2... ).
     *
     * @return array<int, array{email:string, id_number:string, generation:int}>
     */
    public static function identities(string $slug): array
    {
        $a = DemoRoster::all()[$slug];
        $out = [['email' => DemoRoster::email($slug), 'id_number' => $a['id_number'], 'generation' => 0]];
        for ($g = 1; $g <= self::MAX_SUBSTITUTES; $g++) {
            $out[] = ['email' => DemoRoster::email('demo.e'.$g.'.'.substr($slug, 5)),
                      'id_number' => $a['id_number'].'-E'.$g, 'generation' => $g];
        }
        return $out;
    }

    /**
     * Decide, WITHOUT WRITING, which account each roster entry will be.
     *
     * For each roster account the identities() are tried in order. The first
     * that is SAFE is used:
     *   create   nobody holds that address or number          -> new account
     *   update   exactly one CLEAN (or audit-only) demo account -> set from the
     *            roster, including the shared password
     * An identity is NOT safe - and is left completely untouched - when a real
     * account holds it, when it is split over two accounts, or when it is a
     * demo account that non-demo data refers to. The next identity is then
     * tried, so evaluators always get a fresh account with the shared password
     * and the original keeps its previous password.
     *
     * Only if every identity is unsafe does the run abort (before any write).
     * Demo accounts the run does not use are removed when clean, kept
     * untouched otherwise.
     */
    public function analyse(): array
    {
        $cleaner = new DemoDataCleaner();
        $out = ['accounts' => [], 'retained' => [], 'prune' => [], 'aborts' => [], 'target' => self::target()];

        foreach ($this->accountSlugs() as $slug) {
            $skipped = [];
            foreach (self::identities($slug) as $id) {
                $holders = User::withTrashed()
                    ->where(fn ($q) => $q->where('email', $id['email'])
                        ->orWhere('employee_number', $id['id_number'])
                        ->orWhere('student_number', $id['id_number']))
                    ->get();

                $decision = null;
                if ($holders->isEmpty()) {
                    $decision = ['action' => 'create'];
                } elseif ($holders->count() > 1) {
                    $why = 'its address and number belong to different accounts (#'.$holders->pluck('user_id')->implode(', #').')';
                } elseif (! DemoDataCleaner::isDemoAccount($holders->first())) {
                    $why = 'it is a real (non-demo) account';
                } else {
                    $refs = $cleaner->references($holders->first());
                    if (! $refs['external']) {
                        $decision = ['action' => 'update', 'user_id' => $holders->first()->user_id];
                    } else {
                        $why = 'non-demo data refers to it ('.DemoDataCleaner::describeReferences($refs['external']).')';
                    }
                }

                if ($decision) {
                    $out['accounts'][$slug] = $decision + ['email' => $id['email'], 'id_number' => $id['id_number'],
                        'generation' => $id['generation'], 'replaces' => $skipped];
                    break;
                }
                foreach ($holders as $h) {
                    $skipped[] = $h->email;
                    $out['retained'][$h->email] = ['user_id' => $h->user_id, 'why' => $why,
                                                   'demo' => DemoDataCleaner::isDemoAccount($h)];
                }
            }
            if (! isset($out['accounts'][$slug])) {
                $out['aborts'][] = "No safe account is available for {$slug}: the roster address and "
                    .self::MAX_SUBSTITUTES.' substitutes are all taken by accounts that must not be modified.';
                $out['accounts'][$slug] = ['action' => 'abort'];
            }
        }

        $chosen = array_flip(array_column(array_filter($out['accounts'], fn ($x) => isset($x['email'])), 'email'));
        foreach ($cleaner->demoAccounts() as $user) {
            if (isset($chosen[$user->email]) || isset($out['retained'][$user->email])) continue;
            $refs = $cleaner->references($user);
            $out['prune'][$user->email] = $refs['external']
                ? ['action' => 'keep', 'why' => 'non-demo data refers to it ('.DemoDataCleaner::describeReferences($refs['external']).')']
                : ($refs['audit'] ? ['action' => 'keep', 'why' => "named in {$refs['audit']} activity-log entries"]
                                  : ['action' => 'remove']);
        }

        $out['events']  = count($cleaner->scope()['events']);
        $out['stale']   = $cleaner->staleDemoSessions()->all();
        $out['foreign'] = $cleaner->foreignActivityOnDemoEvents();
        $out['signature'] = md5(json_encode([$out['accounts'], $out['retained'], $out['prune'], $out['aborts']]));
        return $out;
    }

    protected function printAnalysis(array $plan): void
    {
        $count = fn ($action) => count(array_filter($plan['accounts'], fn ($x) => $x['action'] === $action));
        $this->line("  Demo events to replace: {$plan['events']}"
            .($plan['stale'] ? '  (including '.count($plan['stale']).' session(s) outside their event\'s dates)' : ''));
        foreach ($plan['stale'] as $s) $this->line("    stale session: {$s->title} / {$s->session_name} ({$s->session_start})");
        foreach ($plan['foreign'] as $what => $n) {
            $this->line("    NOTE: {$n} {$what} on demo events were made by non-demo accounts; they go with those events.");
        }
        $subs = array_filter($plan['accounts'], fn ($x) => ($x['generation'] ?? 0) > 0);
        $this->line('  Accounts in this profile: '.count($plan['accounts']).' ('.$count('create').' create, '
            .$count('update').' update'.($subs ? ', of which '.count($subs).' are fresh substitutes' : '')
            .', '.$count('abort').' blocked)');
        foreach ($subs as $x) {
            $this->line("    SUBSTITUTE {$x['email']} replaces ".implode(', ', $x['replaces']));
        }
        foreach ($plan['retained'] as $email => $x) {
            $this->line("    NOT MODIFIED {$email} - {$x['why']}; keeps its previous password");
        }
        foreach ($plan['prune'] as $email => $x) {
            $this->line($x['action'] === 'remove' ? "    remove {$email} (not used by this profile)"
                                                 : "    NOT MODIFIED {$email} - {$x['why']}");
        }
        foreach ($plan['aborts'] as $a) $this->line('  BLOCKED: '.$a);
    }

    /** Demo accounts the selected profile does not use - per the analysed decisions. */
    protected function pruneAccounts(DemoDataCleaner $cleaner, array $plan): void
    {
        foreach ($plan['prune'] as $email => $x) {
            $user = User::withTrashed()->where('email', $email)->first();
            if ($x['action'] === 'remove' && $user && $cleaner->removeAccount($user)) $this->removedAccounts++;
            else $this->keptAccounts[] = $email.(isset($x['why']) ? " - {$x['why']}" : '');
        }
        foreach ($plan['retained'] as $email => $x) $this->keptAccounts[] = "{$email} - {$x['why']}";
    }

    protected function seedAccounts(DemoDataCleaner $cleaner, string $password, array $plan): void
    {
        $hash  = Hash::make($password);
        $roles = Role::pluck('role_id', 'role_name');
        $depts = Department::pluck('department_id', 'department_code');
        $roster = DemoRoster::all();

        foreach ($this->accountSlugs() as $i => $slug) {
            $decision = $plan['accounts'][$slug];
            $a = $roster[$slug];
            $user = $decision['action'] === 'update' ? User::withTrashed()->findOrFail($decision['user_id']) : new User();
            $user->forceFill([
                'first_name'      => $a['first'],
                'middle_name'     => null,
                'last_name'       => $a['last'],
                'email'           => $decision['email'],
                'employee_number' => $a['type'] === 'Student' ? null : $decision['id_number'],
                'student_number'  => $a['type'] === 'Student' ? $decision['id_number'] : null,
                'account_type'    => $a['type'],
                'account_status'  => 'Active',
                'department_id'   => $depts[$a['dept']] ?? null,
                'job_title'       => $a['job_title'],
                'contact_number'  => '0917'.str_pad((string) (2000000 + $i), 7, '0', STR_PAD_LEFT),
                'is_super_admin'  => false,
                'password_hash'   => $hash,
                'deleted_at'      => null,
            ]);
            // A clean demo account must not stay locked behind a forced password
            // change - but only a database that has the column can hold one.
            if (self::hasColumn('users', 'must_change_password')) $user->forceFill(['must_change_password' => false]);
            $user->save();

            if ($decision['action'] === 'update') $cleaner->clearAccountState($user);

            $user->roles()->sync(collect($a['roles'])
                ->mapWithKeys(fn ($r) => [$roles[$r] => ['assigned_at' => $this->now]])->all());

            $this->users[$slug] = $user;
            $this->sheet[] = ['email' => $decision['email'], 'name' => "{$a['first']} {$a['last']}",
                              'roles' => implode(', ', $a['roles']), 'type' => $a['type'],
                              'note' => $decision['replaces'] ? 'substitute for '.implode(', ', $decision['replaces']) : ''];
        }
    }

    /**
     * Everything about an account that must not change: its row, its roles,
     * and its own-state rows. Taken for every account this run leaves alone.
     */
    protected function fingerprints(array $plan): array
    {
        $ids = array_column($plan['retained'], 'user_id');
        foreach ($plan['prune'] as $email => $x) {
            if ($x['action'] === 'keep') $ids[] = User::withTrashed()->where('email', $email)->value('user_id');
        }
        $out = [];
        foreach (array_filter($ids) as $id) $out[$id] = self::accountFingerprint($id);
        return $out;
    }

    public static function accountFingerprint(int $id): string
    {
        return md5(json_encode([
            DB::table('users')->where('user_id', $id)->first(),
            DB::table('user_roles')->where('user_id', $id)->orderBy('role_id')->get(),
            DB::table('refresh_tokens')->where('user_id', $id)->count(),
            DB::table('account_credentials')->where('user_id', $id)->count(),
            DB::table('user_classifications')->where('user_id', $id)->orderBy('classification_id')->get(),
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $id)->count(),
            DB::table('notifications')->where('user_id', $id)->count(),
        ]));
    }

    /* =====================================================================
     | Events
     ===================================================================== */

    protected function seedEvent(array $s): void
    {
        [$status, $phase] = self::resolveStatus($s['intent'], $s['start'], $s['end'], $this->now);
        $organizer = $this->users[$s['organizer']];

        $venueId = null; $venueText = null;
        if ($s['venue'] !== null && str_starts_with($s['venue'], 'FREETEXT:')) {
            $venueText = substr($s['venue'], 9);
        } elseif ($s['venue'] !== null) {
            $venueId = Venue::where('venue_name', $s['venue'])->value('venue_id');
            if (! $venueId) {
                $this->skipped[] = "{$s['title']} - venue \"{$s['venue']}\" is not in this database";
                return;
            }
        }

        // A Published or Ongoing event reserves its venue. The application's
        // own conflict check decides; a clash with another DEMO event is a plan
        // error, a clash with a real event moves the demo event to a free venue
        // (or leaves it out) rather than double-booking a real one.
        if ($venueId && in_array($status, ['Published', 'Ongoing'], true)) {
            $venueId = $this->freeVenue($venueId, $s);
            if ($venueId === null) return;
        }

        $published = in_array($status, ['Published', 'Ongoing', 'Completed', 'On-Hold'], true);
        $publishedAt = $published ? $this->min($s['start']->copy()->subDays(14), $this->now->copy()->subDays(3)) : null;

        // The registration period the organizer would have configured.
        [$regStart, $regEnd] = [null, null];
        if ($s['registration'] && $published) {
            $regStart = $publishedAt->copy();
            $regEnd   = $s['start']->copy()->subHour();
            if ($phase === 'future' && $regEnd->lte($this->now)) $regEnd = $s['start']->copy();
            if ($regEnd->lt($regStart)) $regEnd = $regStart->copy();
        }

        $event = Event::create([
            'organizer_id'   => $organizer->user_id,
            'category_id'    => EventCategory::where('category_name', $s['category'])->value('category_id')
                                ?? EventCategory::value('category_id'),
            'venue_id'       => $venueId,
            'venue_text'     => $venueText,
            'title'          => $s['title'],
            'description'    => ($s['description'] ?? $this->defaultDescription($s))
                                ."\n\nSynthetic record created for demonstration and testing ({$this->profile()} profile).\n\n"
                                .DemoDataCleaner::MARKER,
            'speakers'       => $s['speakers'],
            'event_mode'     => $s['mode'],
            'meeting_link'   => $s['mode'] === 'On-Ground' ? null
                                : 'https://meet.example.edu/'.substr(md5($s['title']), 0, 10),
            'start_datetime' => $s['start'],
            'end_datetime'   => $s['end'],
            'enable_registration' => (bool) $s['registration'],
            'registration_start'  => $regStart,
            'registration_end'    => $regEnd,
            'participant_limit'   => $s['limit'],
            'allow_external_participants' => (bool) $s['external'],
            'enable_attendance'   => (bool) $s['attendance'],
            'enable_surveys'      => true,
            'enable_ai_reports'   => true,
            'enable_certificates' => $s['certificate'] !== null,
            'visibility_type'     => $s['visibility'],
            'event_status'        => $status,
            'published_at'        => $publishedAt,
        ]);
        $this->made[$s['title']] = $event;

        $this->seedProgramme($event, $s);
        $this->seedCollaborators($event, $s);
        if ($s['certificate']) {
            EventCertificate::create([
                'event_id' => $event->event_id,
                'require_registration' => (bool) ($s['certificate']['registration'] ?? false),
                'require_attendance'   => (bool) ($s['certificate']['attendance'] ?? true),
                'require_survey'       => (bool) ($s['certificate']['survey'] ?? false),
                'configured_by'        => $organizer->user_id,
            ]);
        }

        if (in_array($status, ['Published', 'Ongoing', 'Completed'], true)) {
            $this->seedRegistrations($event, $s, $phase, $regStart);
            $attendees = $s['attendance'] ? $this->seedAttendance($event, $s, $phase) : [];
            if ($s['survey']) $this->seedSurvey($event, $s, $phase, $attendees);
        }

        $span = self::calendarDays($s['start'], $s['end']) > 1
            ? $s['start']->format('M j').'-'.$s['end']->format('M j') : $s['start']->format('M j');
        $this->log[] = sprintf('  %-50s %-14s %s', Str::limit($s['title'], 50, ''), $span, $status);
    }

    /** The planned venue, or another free preset venue when a REAL event holds it. */
    protected function freeVenue(int $venueId, array $s): ?int
    {
        $conflicts = app(ConflictDetectionService::class);
        $candidates = array_merge([$venueId], Venue::where('venue_id', '!=', $venueId)
            ->orderByDesc('capacity')->pluck('venue_id')->all());

        foreach ($candidates as $i => $id) {
            $hit = $conflicts->check($id, $s['start'], $s['end']);
            if (! $hit['has_conflict']) {
                if ($i > 0) $this->skipped[] = "{$s['title']} - moved from {$s['venue']} because a non-demo event booked it";
                return $id;
            }
            $ids = array_column($hit['conflicts'], 'event_id');
            $demo = Event::whereIn('event_id', $ids)->where('description', 'like', '%'.DemoDataCleaner::MARKER.'%')->exists();
            if ($i === 0 && $demo) {
                throw new \LogicException("Plan error: \"{$s['title']}\" clashes with another demo event in {$s['venue']}.");
            }
        }
        $this->skipped[] = "{$s['title']} - every preset venue is booked by non-demo events at that time";
        return null;
    }

    protected function seedProgramme(Event $event, array $s): void
    {
        $days = self::calendarDays($s['start'], $s['end']);
        if ($s['sessions'] !== 'daily') $days = 1;
        for ($d = 0; $d < $days; $d++) {
            EventProgramItem::create([
                'event_id'      => $event->event_id,
                'event_day'     => $s['start']->copy()->addDays($d)->toDateString(),
                'start_time'    => $s['start']->format('H:i:s'),
                'end_time'      => $s['end']->format('H:i:s'),
                'activity_name' => $days > 1 ? 'Day '.($d + 1).' programme' : 'Main programme',
                'speaker_name'  => $s['speakers'],
                'display_order' => $d + 1,
            ]);
        }
    }

    protected function seedCollaborators(Event $event, array $s): void
    {
        foreach ($s['collaborators'] as [$slug, $type, $perms, $state]) {
            EventCollaborator::create([
                'event_id' => $event->event_id,
                'user_id'  => $this->users[$slug]->user_id,
                'collaborator_type_id' => CollaboratorType::where('type_name', $type)->value('collaborator_type_id')
                                          ?? CollaboratorType::value('collaborator_type_id'),
                'can_edit_event'        => in_array('edit', $perms, true),
                'can_manage_attendance' => in_array('attendance', $perms, true),
                'can_manage_survey'     => in_array('survey', $perms, true),
                'invitation_status'     => $state,
                'invited_by'            => $event->organizer_id,
                'responded_at'          => $state === 'Pending' ? null : $this->now->copy()->subDays(2),
            ]);
        }
    }

    protected function seedRegistrations(Event $event, array $s, string $phase, ?Carbon $regStart): void
    {
        if (! $s['registration']) return;
        $base = $phase === 'future' ? $this->now->copy()->subDays(2) : $s['start']->copy()->subDays(5);
        if ($regStart && $base->lt($regStart)) $base = $regStart->copy();

        foreach (array_values(array_merge($s['registrants'], $s['cancelled'])) as $i => $slug) {
            $at = $this->min($base->copy()->addMinutes(17 * $i), $this->now->copy()->subMinute());
            $cancelled = in_array($slug, $s['cancelled'], true);
            EventRegistration::create([
                'event_id' => $event->event_id,
                'user_id'  => $this->users[$slug]->user_id,
                'registration_status' => $cancelled ? 'Cancelled' : 'Registered',
                'registered_at' => $at,
                'cancelled_at'  => $cancelled ? $this->min($at->copy()->addHours(20), $this->now->copy()->subMinute()) : null,
            ]);
        }
    }

    /**
     * Sessions and attendance records.
     *
     * @return string[] slugs with at least one Present/Late record
     */
    protected function seedAttendance(Event $event, array $s, string $phase): array
    {
        if ($s['sessions'] === 'none') return [];

        $online  = $s['mode'] === 'Online';
        $windows = $s['sessions'] === 'single'
            ? [['name' => $online ? 'Online Attendance' : 'Main Session', 'start' => $s['start']->copy(), 'end' => $s['end']->copy()]]
            : self::sessionWindows($s['start'], $s['end']);
        $people  = array_values(array_merge($s['registrants'], $s['walkins']));
        $present = [];

        foreach ($windows as $d => $w) {
            $state = $w['end']->lte($this->now) ? 'Closed' : ($w['start']->lte($this->now) ? 'Open' : 'Scheduled');
            if ($phase === 'future') $state = 'Scheduled';

            $session = AttendanceSession::create([
                'event_id' => $event->event_id, 'session_name' => $w['name'],
                'session_start' => $w['start'], 'session_end' => $w['end'],
                'grace_minutes' => 15, 'require_checkout' => false, 'require_geofence' => false,
                'qr_rotation_seconds' => 30, 'session_status' => $state,
            ]);
            if ($state === 'Scheduled') continue;

            $minutes = (int) $w['start']->diffInMinutes($w['end']);
            $liveCount = (int) floor(count($s['registrants']) * $s['live_share']);

            // Observers broadcast roster changes; seeding is not a change anyone is watching.
            AttendanceRecord::withoutEvents(function () use ($s, $people, $w, $d, $state, $session, $online,
                                                              $minutes, $liveCount, $event, &$present) {
                foreach ($people as $i => $slug) {
                    if ($state === 'Open' && $i >= $liveCount) break;     // not yet arrived
                    $outcome = $s['outcomes'][$slug] ?? self::outcome($s['title'], $slug, $d);
                    if ($state === 'Open' && $outcome === 'Absent') continue;
                    if ($outcome === 'Absent') continue;                  // an absence is the lack of a check-in

                    $h = crc32($s['title'].'|'.$slug.'|t'.$d);
                    $offset = $outcome === 'Late' ? 20 + $h % 21 : $h % 11;
                    $offset = min($offset, max($minutes - 1, 0));
                    $checkIn = $w['start']->copy()->addMinutes($offset);
                    if ($checkIn->gt($this->now)) continue;               // cannot have happened yet

                    AttendanceRecord::create([
                        'session_id' => $session->session_id,
                        'user_id'    => $this->users[$slug]->user_id,
                        'attendance_method' => $online ? 'Online Report' : 'Manual',
                        'attendance_status' => $outcome,
                        'check_in_time' => $checkIn,
                        'recorded_by'   => $online ? null : $event->organizer_id,
                        'online_join_at'  => $online ? $checkIn : null,
                        'online_leave_at' => $online ? $w['end']->copy()->subMinutes($h % 6) : null,
                        'online_duration_minutes' => $online ? max(1, (int) $checkIn->diffInMinutes($w['end']->copy()->subMinutes($h % 6))) : null,
                        'online_session_count' => $online ? 1 : null,
                    ]);
                    $present[$slug] = true;
                }
            });
        }
        return array_keys($present);
    }

    /** Deterministic: about 80% Present, 10% Late, 10% Absent. */
    public static function outcome(string $title, string $slug, int $day): string
    {
        $roll = crc32($title.'|'.$slug.'|'.$day) % 10;
        return $roll === 0 ? 'Absent' : ($roll === 1 ? 'Late' : 'Present');
    }

    protected function seedSurvey(Event $event, array $s, string $phase, array $attendees): void
    {
        $closing = $s['end']->copy()->addDays(7);
        $status = $phase === 'past' ? ($closing->lte($this->now) ? 'Closed' : 'Open') : 'Draft';

        $survey = Survey::create([
            'event_id' => $event->event_id,
            'title' => 'Post-Event Evaluation',
            'description' => 'Evaluation of '.$s['title'].'.',
            'opening_datetime' => $s['end'], 'closing_datetime' => $closing,
            'anonymous_mode' => true, 'survey_status' => $status,
        ]);

        $cats = config('eunify.survey_categories');
        $order = fn ($c) => (int) array_search($c, $cats, true) + 1;
        $questions = [];
        foreach ([
            ['The objectives of the activity were clearly presented.', 'Rating', 'Program / Content'],
            ['The speaker or facilitator demonstrated mastery of the subject.', 'Rating', 'Speaker'],
            [$s['mode'] === 'Online' ? 'The online platform worked well for this activity.' : 'The venue was suitable for the activity.',
                'Rating', $s['mode'] === 'Online' ? 'Facilities' : 'Venue'],
            ['Overall, the event was well organized.', 'Rating', 'Organization'],
            ['How did you learn about this event?', 'MultipleChoice', 'Overall Event'],
            ['What part of the activity was most useful to you?', 'ShortText', 'Overall Event'],
        ] as $i => [$text, $type, $cat]) {
            $q = SurveyQuestion::create([
                'survey_id' => $survey->survey_id, 'question_text' => $text, 'question_type' => $type,
                'category' => $cat, 'category_order' => $order($cat),
                'rating_scale' => $type === 'Rating' ? 5 : null,
                'is_required' => $type !== 'ShortText', 'display_order' => $i + 1,
            ]);
            if ($type === 'MultipleChoice') {
                foreach (['Email', 'Social media', 'Department announcement', 'Colleague'] as $k => $opt) {
                    SurveyQuestionOption::create(['question_id' => $q->question_id, 'option_text' => $opt, 'display_order' => $k + 1]);
                }
            }
            $questions[] = $q->fresh('options');
        }

        foreach ($s['access_requests'] as [$slug, $reason, $state]) {
            SurveyAccessRequest::create([
                'survey_id' => $survey->survey_id, 'user_id' => $this->users[$slug]->user_id,
                'reason' => $reason, 'request_status' => $state,
                'resolved_by' => $state === 'Pending' ? null : $event->organizer_id,
                'resolved_at' => $state === 'Pending' ? null : $this->now->copy()->subHour(),
            ]);
        }

        if ($status === 'Draft') return;

        // Only people the application would let answer: registered (when
        // registration is on) and recorded Present/Late.
        $eligible = array_values(array_filter($s['registrants'], fn ($p) => in_array($p, $attendees, true)));
        if (! $s['registration']) $eligible = $attendees;
        $want = $s['survey']['responders'] ?? (int) ceil(count($eligible) * 0.7);
        $responders = is_array($want) ? $want : array_slice($eligible, 0, $want);

        $remarks = ['The hands-on portion was the most useful part.', 'Clear discussion, though it could have been longer.',
                    'The open forum answered questions I had for a while.', 'Good handouts; more local examples would help.',
                    'Well organized and it started on time.', ''];

        foreach (array_values($responders) as $i => $slug) {
            $submittedAt = $this->min($s['end']->copy()->addMinutes(45 + 53 * $i), $this->now->copy()->subMinute());
            if ($submittedAt->lt($s['end'])) $submittedAt = $s['end']->copy();
            $submission = SurveySubmission::create([
                'survey_id' => $survey->survey_id, 'user_id' => $this->users[$slug]->user_id,
                'submitted_at' => $submittedAt,
            ]);
            $group = (string) Str::uuid();
            $ratings = $s['survey']['ratings'][$slug] ?? null;
            $h = crc32($s['title'].'|'.$slug);
            $r = 0;
            foreach ($questions as $q) {
                $value = ['answer_text' => null, 'rating_value' => null, 'selected_option_id' => null];
                if ($q->question_type === 'Rating') {
                    $value['rating_value'] = $ratings[$r] ?? 3 + (($h >> $r) % 3);
                    $r++;
                } elseif ($q->question_type === 'MultipleChoice') {
                    $value['selected_option_id'] = $q->options[$h % count($q->options)]->option_id;
                } else {
                    $text = $remarks[$h % count($remarks)];
                    if ($text === '') continue;                    // optional question left blank
                    $value['answer_text'] = $text;
                }
                // Anonymous mode, exactly as SurveyService writes it: no
                // submission id on the answers, timestamp truncated to the hour.
                SurveyAnswer::create($value + [
                    'survey_id' => $survey->survey_id, 'question_id' => $q->question_id,
                    'submission_id' => null, 'answer_group' => $group,
                    'created_at' => $submittedAt->copy()->startOfHour(),
                ]);
            }
        }
    }

    protected function seedNotifications(): void
    {
        foreach ($this->notifications($this->now) as [$slug, $title, $message, $type, $eventTitle, $read]) {
            $at = $this->now->copy()->subHours(3);
            Notification::create([
                'user_id' => $this->users[$slug]->user_id, 'title' => $title, 'message' => $message,
                'notification_type' => $type,
                'related_event_id' => $eventTitle ? ($this->made[$eventTitle]->event_id ?? null) : null,
                'read_at' => $read ? $at->copy()->addHour() : null,
                'sent_at' => $at, 'delivery_status' => 'Sent', 'created_at' => $at,
            ]);
        }
    }

    /* =====================================================================
     | Verification - the application's own rules, read back from the DB
     ===================================================================== */

    protected function verify(string $password): void
    {
        $errors = [];

        // Every account this run set up signs in with the supplied password, is
        // Active, recognisably demo, and holds exactly the roster's roles.
        $roster = DemoRoster::all();
        foreach ($this->users as $slug => $u) {
            $u = $u->fresh('roles');
            if (! Hash::check($password, (string) $u->password_hash)) $errors[] = "{$u->email}: the supplied password does not verify.";
            if ($u->account_status !== 'Active' || $u->trashed()) $errors[] = "{$u->email}: not an active account.";
            if (! DemoDataCleaner::isDemoAccount($u)) $errors[] = "{$u->email}: does not carry the demo identity.";
            $have = $u->roles->pluck('role_name')->sort()->values()->all();
            $want = collect($roster[$slug]['roles'])->sort()->values()->all();
            if ($have !== $want) $errors[] = "{$u->email}: roles ".implode(',', $have).' instead of '.implode(',', $want).'.';
        }
        $surveys = app(SurveyService::class);
        $conflicts = app(ConflictDetectionService::class);

        foreach ($this->made as $title => $event) {
            $event = $event->fresh();
            $start = $event->start_datetime; $end = $event->end_datetime;
            $eventDays = self::calendarDays($start, $end);

            $status = $event->event_status;
            if ($status === 'Completed' && $end->gt($this->now)) $errors[] = "{$title}: Completed but has not ended.";
            if ($status === 'Ongoing' && ! ($start->lte($this->now) && $end->gt($this->now))) $errors[] = "{$title}: Ongoing outside its window.";
            if ($status === 'Published' && $start->lte($this->now)) $errors[] = "{$title}: Published but already started.";

            $eventDates = [];
            for ($d = 0; $d < $eventDays; $d++) $eventDates[] = $start->copy()->startOfDay()->addDays($d)->toDateString();

            $sessions = $event->attendanceSessions()->get();
            foreach ($sessions as $ss) {
                if ($ss->session_start->lt($start) || $ss->session_end->gt($end)) {
                    $errors[] = "{$title}: session {$ss->session_name} is outside the event window.";
                }
                if (! in_array($ss->session_start->toDateString(), $eventDates, true)
                    || ! in_array($ss->session_end->toDateString(), $eventDates, true)) {
                    $errors[] = "{$title}: session {$ss->session_name} is on a date the event does not cover.";
                }
                $expected = $ss->session_end->lte($this->now) ? 'Closed' : ($ss->session_start->lte($this->now) ? 'Open' : 'Scheduled');
                if ($event->event_status === 'Published') $expected = 'Scheduled';
                if ($ss->session_status !== $expected) $errors[] = "{$title}: session {$ss->session_name} is {$ss->session_status}, expected {$expected}.";
                foreach (AttendanceRecord::where('session_id', $ss->session_id)->get() as $rec) {
                    if ($rec->check_in_time->lt($ss->session_start) || $rec->check_in_time->gt($ss->session_end)
                        || $rec->check_in_time->gt($this->now)) {
                        $errors[] = "{$title}: a check-in lies outside session {$ss->session_name}.";
                    }
                }
            }
            if ($sessions->count() > $eventDays) {
                $errors[] = "{$title}: {$sessions->count()} sessions for a {$eventDays}-day event.";
            }
            $schedule = EventAnalyticsService::schedule($event, $sessions);
            if ($schedule && $schedule['outside_event_dates']) $errors[] = "{$title}: sessions outside the event's recorded dates.";

            if (in_array($event->event_status, ['Published', 'Ongoing'], true) && $event->venue_id) {
                if ($conflicts->check($event->venue_id, $start, $end, $event->event_id)['has_conflict']) {
                    $errors[] = "{$title}: double-books its venue.";
                }
            }

            foreach ($event->surveys()->get() as $sv) {
                foreach (SurveySubmission::where('survey_id', $sv->survey_id)->get() as $sub) {
                    if (! $surveys->isEligible($sv, (int) $sub->user_id)) {
                        $errors[] = "{$title}: survey answered by user #{$sub->user_id}, who is not eligible.";
                    }
                }
                if ($sv->survey_status !== 'Draft' && $event->event_status !== 'Completed') {
                    $errors[] = "{$title}: survey {$sv->survey_status} before the event completed.";
                }
            }

            if ($event->registration_start && $event->registration_end && $event->registration_end->lt($event->registration_start)) {
                $errors[] = "{$title}: registration closes before it opens.";
            }
        }

        // Accounts referenced by real data, and kept accounts, are byte-for-byte unchanged.
        foreach ($this->protected as $id => $before) {
            if (self::accountFingerprint($id) !== $before) $errors[] = "account #{$id} was modified but must not be.";
        }

        if ($errors) {
            foreach ($errors as $e) $this->line('  CHECK FAILED: '.$e);
            throw new \RuntimeException('Demo data failed verification; the transaction was rolled back. '.$errors[0]);
        }
    }

    /* =====================================================================
     | Output
     ===================================================================== */

    protected function summary(int $files): void
    {
        foreach ($this->log as $l) $this->line($l);
        $this->line(str_repeat('-', 72));
        $this->line("  replaced: {$this->removedEvents} previous demo event(s) removed, {$this->removedAccounts} unused demo account(s) removed");
        $this->line('  created:  '.count($this->made).' event(s), '.count($this->users).' account(s)'
            .($files ? ", {$files} orphaned upload(s) deleted" : ''));
        foreach ($this->skipped as $s) $this->line('  NOTE     '.$s);
        $this->line('  verified: sessions inside event dates, statuses match the clock, no venue double-booking,');
        $this->line('            every survey response from an eligible participant, protected accounts unchanged,');
        $this->line('            every account below signs in with the supplied password and has its roles');
        $this->line('');
        $this->line('  ACCOUNTS FOR '.strtoupper($this->label()).'  - password: the EUNIFY_DEMO_PASSWORD you supplied (never printed)');
        foreach ($this->sheet as $r) {
            $this->line(sprintf('    %-42s %-14s %s%s', $r['email'], $r['roles'], $r['name'],
                $r['note'] ? "   [{$r['note']}]" : ''));
        }
        if ($this->keptAccounts) {
            $this->line('');
            $this->line('  NOT FOR EVALUATORS - left exactly as they were, previous passwords unchanged:');
            foreach ($this->keptAccounts as $e) $this->line("    {$e}");
        }
        $this->line('');
        $this->line('  This list (without passwords) is saved to storage/app/private/'.$this->accountSheetPath());
        $this->line('');
    }

    protected function passwordHelp(string $problem): void
    {
        $class = class_basename(static::class);
        $this->line('  ABORTED: '.$problem.' Nothing was written.');
        $this->line('  Demo accounts need a password you choose ('.self::PASSWORD_RULE.').');
        $this->line('  PowerShell:');
        $this->line("      \$env:EUNIFY_DEMO_PASSWORD = '<your choice>'");
        $this->line("      php artisan db:seed --class={$class}");
        $this->line('      Remove-Item Env:\\EUNIFY_DEMO_PASSWORD');
    }

    protected function defaultDescription(array $s): string
    {
        $days = self::calendarDays($s['start'], $s['end']);
        return "{$s['title']} is ".($days > 1 ? "a {$days}-day programme" : 'a single-day programme')
             .' organised for the MSEUF community.';
    }

    protected function min(Carbon $a, Carbon $b): Carbon
    {
        return $a->lt($b) ? $a : $b;
    }

    protected function line(string $text): void
    {
        if (isset($this->command)) $this->command->getOutput()->writeln($text);
    }
}
