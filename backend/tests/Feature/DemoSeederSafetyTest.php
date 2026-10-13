<?php
namespace Tests\Feature;

use App\Models\{AttendanceRecord, AttendanceSession, Event, EventCollaborator, EventInvitation, EventRegistration,
                Role, Survey, SurveySubmission, SurveyTemplate, User};
use App\Support\DemoData\DemoDataCleaner;
use Database\Seeders\{DefenseSeeder, EvaluationSeeder};
use Database\Seeders\Demo\{DemoDataset, DemoRoster};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UsesEunifySchema;
use Tests\TestCase;

/**
 * WHAT THE DEMO SEEDERS MUST NEVER DO TO DATA THAT IS NOT THEIRS.
 *
 * Covers: a demo account that real data refers to is neither modified nor
 * deleted; an account that cannot be reused unchanged aborts the run BEFORE
 * any write; switching in both directions and re-running leave real data
 * byte-for-byte identical; dry-run issues no write statement at all; the
 * marker alone never makes a real event disposable.
 */
class DemoSeederSafetyTest extends TestCase
{
    use UsesEunifySchema;

    /** Generated per test run: no fixed password is ever written into the repository. */
    private static ?string $pw = null;
    private static function password(): string { return self::$pw ??= 'Ev'.bin2hex(random_bytes(5)).'7x'; }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-14 10:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        foreach (['EUNIFY_DEMO_DRY_RUN', 'EUNIFY_DEMO_PASSWORD', 'EUNIFY_DEMO_CONFIRM'] as $k) $this->unsetEnv($k);
        parent::tearDown();
    }

    private function setEnv(string $k, string $v): void { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
    private function unsetEnv(string $k): void { putenv($k); unset($_ENV[$k], $_SERVER[$k]); }

    private function seedProfile(string $class): void
    {
        (new $class())->withPassword(self::password())->run();
    }

    private function user(string $slug): User
    {
        return User::where('email', DemoRoster::email($slug))->firstOrFail();
    }

    private function real(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    /** Every row of every table, hashed: proves "nothing was written". */
    private function wholeDatabase(): string
    {
        $out = [];
        foreach (DB::select('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $t) {
            $name = array_values((array) $t)[0];
            $out[$name] = md5(json_encode(DB::table($name)->get()->map(fn ($r) => (array) $r)
                ->sortBy(fn ($r) => json_encode($r))->values()));
        }
        return md5(json_encode($out));
    }

    /** Every row that is NOT demo data, hashed. */
    private function realData(): string
    {
        $s = (new DemoDataCleaner())->scope(true);
        $tables = [];
        foreach (DB::select('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $t) {
            $name = array_values((array) $t)[0];
            $cols = \Illuminate\Support\Facades\Schema::getColumnListing($name);
            $q = DB::table($name);
            if ($name === 'users')                         $q->whereNotIn('user_id', $s['accounts']);
            elseif ($name === 'events')                    $q->whereNotIn('event_id', $s['events']);
            elseif (in_array('event_id', $cols, true))     $q->whereNotIn('event_id', $s['events']);
            elseif (in_array('session_id', $cols, true))   $q->whereNotIn('session_id', $s['sessions']);
            elseif (in_array('survey_id', $cols, true))    $q->whereNotIn('survey_id', $s['surveys']);
            elseif (in_array('report_id', $cols, true))    $q->whereNotIn('report_id', $s['reports']);
            elseif ($name === 'survey_question_options')   $q->whereNotIn('question_id',
                DB::table('survey_questions')->whereIn('survey_id', $s['surveys'])->pluck('question_id'));
            elseif (in_array('user_id', $cols, true))      $q->where(fn ($w) => $w->whereNull('user_id')->orWhereNotIn('user_id', $s['accounts']));
            elseif (in_array('tokenable_id', $cols, true)) $q->whereNotIn('tokenable_id', $s['accounts']);
            $tables[$name] = md5(json_encode($q->get()->map(fn ($r) => (array) $r)->sortBy(fn ($r) => json_encode($r))->values()));
        }
        return md5(json_encode($tables));
    }

    private function realEvent(string $title = 'Real Department Meeting'): Event
    {
        return Event::create([
            'organizer_id' => $this->real('m.santos@mseuf.edu.ph')->user_id,
            'category_id' => DB::table('event_categories')->value('category_id'), 'venue_text' => 'Faculty Lounge',
            'title' => $title, 'description' => 'A real event.', 'event_mode' => 'On-Ground',
            'start_datetime' => '2026-10-10 09:00', 'end_datetime' => '2026-10-10 11:00',
            'event_status' => 'Completed', 'enable_registration' => true, 'enable_attendance' => true, 'published_at' => '2026-10-01',
        ]);
    }

    // ========================================== 5. referenced accounts are untouched

    /** Each way the current schema lets real data point at a demo account. */
    public static function references(): array
    {
        return [
            'organizes a real event'        => ['demo.organizer1', 'events.organizer_id'],
            'registered for a real event'   => ['demo.participant03', 'event_registrations.user_id'],
            'attended a real event'         => ['demo.participant04', 'attendance_records.user_id'],
            'recorded real attendance'      => ['demo.organizer2', 'attendance_records.recorded_by'],
            'answered a real survey'        => ['demo.participant05', 'survey_submissions.user_id'],
            'collaborates on a real event'  => ['demo.organizer2', 'event_collaborators.user_id'],
            'invited to a real event'       => ['demo.participant06', 'event_invitations.user_id'],
            'created a survey template'     => ['demo.organizer1', 'survey_templates.created_by'],
            'assigned a real user a role'   => ['demo.admin', 'user_roles.assigned_by'],
            'created an accepted domain'    => ['demo.admin', 'accepted_email_domains.created_by'],
        ];
    }

    /** Create the reference; return a callable that reads the referencing row back. */
    private function makeReference(User $demo, string $kind): \Closure
    {
        $ana = $this->real('a.reyes@mseuf.edu.ph');
        $event = $this->realEvent();
        switch ($kind) {
            case 'events.organizer_id':
                $event->update(['organizer_id' => $demo->user_id]);
                return fn () => Event::find($event->event_id)?->toArray();
            case 'event_registrations.user_id':
                $r = EventRegistration::create(['event_id' => $event->event_id, 'user_id' => $demo->user_id,
                    'registration_status' => 'Registered', 'registered_at' => '2026-10-05 09:00']);
                return fn () => EventRegistration::find($r->registration_id)?->toArray();
            case 'attendance_records.user_id':
            case 'attendance_records.recorded_by':
                $s = AttendanceSession::create(['event_id' => $event->event_id, 'session_name' => 'Main Session',
                    'session_start' => '2026-10-10 09:00', 'session_end' => '2026-10-10 11:00', 'session_status' => 'Closed']);
                $rec = AttendanceRecord::withoutEvents(fn () => AttendanceRecord::create(['session_id' => $s->session_id,
                    'user_id' => $kind === 'attendance_records.user_id' ? $demo->user_id : $ana->user_id,
                    'recorded_by' => $kind === 'attendance_records.recorded_by' ? $demo->user_id : null,
                    'attendance_method' => 'Manual', 'attendance_status' => 'Present', 'check_in_time' => '2026-10-10 09:05']));
                return fn () => AttendanceRecord::find($rec->attendance_id)?->toArray();
            case 'survey_submissions.user_id':
                $sv = Survey::create(['event_id' => $event->event_id, 'title' => 'Real survey', 'opening_datetime' => '2026-10-10 11:00',
                    'closing_datetime' => '2026-10-17 11:00', 'survey_status' => 'Closed']);
                $sub = SurveySubmission::create(['survey_id' => $sv->survey_id, 'user_id' => $demo->user_id, 'submitted_at' => '2026-10-11 09:00']);
                return fn () => SurveySubmission::find($sub->submission_id)?->toArray();
            case 'event_collaborators.user_id':
                $c = EventCollaborator::create(['event_id' => $event->event_id, 'user_id' => $demo->user_id,
                    'collaborator_type_id' => DB::table('collaborator_types')->value('collaborator_type_id'),
                    'invitation_status' => 'Accepted', 'invited_by' => $event->organizer_id]);
                return fn () => EventCollaborator::find($c->event_collaborator_id)?->toArray();
            case 'event_invitations.user_id':
                $i = EventInvitation::create(['event_id' => $event->event_id, 'user_id' => $demo->user_id,
                    'invitation_status' => 'Pending', 'invited_by' => $event->organizer_id]);
                return fn () => EventInvitation::find($i->invitation_id)?->toArray();
            case 'survey_templates.created_by':
                $t = SurveyTemplate::create(['created_by' => $demo->user_id, 'template_name' => 'Workshop feedback', 'is_system' => false]);
                return fn () => SurveyTemplate::find($t->template_id)?->toArray();
            case 'user_roles.assigned_by':
                $role = Role::where('role_name', 'Organizer')->value('role_id');
                DB::table('user_roles')->insert(['user_id' => $ana->user_id, 'role_id' => $role,
                    'assigned_by' => $demo->user_id, 'assigned_at' => '2026-10-05 09:00']);
                return fn () => (array) DB::table('user_roles')->where('user_id', $ana->user_id)->where('role_id', $role)->first();
            case 'accepted_email_domains.created_by':
                $id = DB::table('accepted_email_domains')->insertGetId(['domain' => 'partner.example.edu', 'is_active' => 1,
                    'created_by' => $demo->user_id, 'created_at' => '2026-10-05 09:00', 'updated_at' => '2026-10-05 09:00']);
                return fn () => (array) DB::table('accepted_email_domains')->where('domain_id', $id)->first();
        }
        throw new \LogicException($kind);
    }

    /** The substitute the seeder uses for a roster account: demo.e1.<rest>@mseuf.edu.ph */
    private function substitute(string $slug, int $g = 1): ?User
    {
        return User::where('email', DemoRoster::email('demo.e'.$g.'.'.substr($slug, 5)))->first();
    }

    /** The account signs in with the supplied password through the application's own login. */
    private function assertSignsIn(User $u): void
    {
        $result = app(\App\Services\AuthService::class)->login($u->email, self::password(), 'test', '127.0.0.1');
        $this->assertSame($u->user_id, $result['user']->user_id, "{$u->email} could not sign in");
    }

    #[DataProvider('references')]
    public function test_a_demo_account_referenced_by_real_data_is_never_modified(string $slug, string $kind): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $demo = $this->user($slug);
        $read = $this->makeReference($demo, $kind);

        $this->assertSame('entangled', (new DemoDataCleaner())->classify($demo), $kind);
        $accountBefore = DemoDataset::accountFingerprint($demo->user_id);
        $refBefore = $read();
        $real = $this->realData();

        // Evaluation again, Defense, and back: every run needs this roster account.
        foreach ([EvaluationSeeder::class, DefenseSeeder::class, EvaluationSeeder::class] as $class) {
            $this->seedProfile($class);
            $this->assertSame($accountBefore, DemoDataset::accountFingerprint($demo->user_id), "{$kind}: account changed ({$class})");
        }

        // Evaluators get a fresh substitute with the shared password and the right role.
        $sub = $this->substitute($slug);
        $this->assertNotNull($sub, "{$kind}: no substitute was created");
        $this->assertSame('Active', $sub->account_status);
        $this->assertSame(DemoRoster::all()[$slug]['roles'], $sub->roles()->pluck('role_name')->all());
        $this->assertSignsIn($sub);
        if (in_array('Organizer', DemoRoster::all()[$slug]['roles'], true)) {
            $this->assertGreaterThan(0, Event::where('organizer_id', $sub->user_id)->count(), 'the substitute runs the demo events');
            $this->assertSame(0, (new DemoDataCleaner())->demoEvents()->where('organizer_id', $demo->user_id)->count());
        }

        $this->assertEquals($refBefore, $read(), "{$kind}: the real record changed");
        $this->assertSame($real, $this->realData(), "{$kind}: real data changed");
        $this->assertSame(15, (new DemoDataCleaner())->demoEvents()->count(), 'the profile still seeded');
    }

    public function test_a_referenced_demo_account_the_profile_does_not_use_is_kept_untouched(): void
    {
        $this->seedProfile(DefenseSeeder::class);
        $p30 = $this->user('demo.participant30');
        $read = $this->makeReference($p30, 'event_registrations.user_id');
        $before = DemoDataset::accountFingerprint($p30->user_id);
        $real = $this->realData();

        $this->seedProfile(EvaluationSeeder::class);

        $this->assertSame($before, DemoDataset::accountFingerprint($p30->user_id));
        $this->assertNotNull($read());
        $this->assertSame($real, $this->realData());
        $this->assertNull(User::withTrashed()->where('email', DemoRoster::email('demo.participant31'))->first(),
            'an unreferenced unused demo account is removed');
    }

    public function test_a_demo_account_named_only_in_the_audit_log_is_not_deleted(): void
    {
        $this->seedProfile(DefenseSeeder::class);
        $p31 = $this->user('demo.participant31');
        DB::table('activity_logs')->insert(['user_id' => $p31->user_id, 'action_type' => 'auth.login',
            'module_name' => 'Auth', 'description' => 'Signed in', 'created_at' => '2026-10-14 09:00']);
        $before = DemoDataset::accountFingerprint($p31->user_id);

        $this->seedProfile(EvaluationSeeder::class);

        $this->assertSame($before, DemoDataset::accountFingerprint($p31->user_id));
        $this->assertSame(1, DB::table('activity_logs')->where('user_id', $p31->user_id)->count(), 'attribution kept');
    }

    // ============== 2-4. an account that cannot be reused gets a fresh substitute

    public static function unusable(): array
    {
        return [
            'suspended'      => [fn (User $u) => $u->update(['account_status' => 'Suspended'])],
            'role removed'   => [fn (User $u) => $u->roles()->detach()],
            'soft-deleted'   => [fn (User $u) => $u->delete()],
            'own password'   => [fn (User $u) => $u->update(['password_hash' => \Illuminate\Support\Facades\Hash::make('TheirOwn9pass')])],
        ];
    }

    #[DataProvider('unusable')]
    public function test_an_entangled_account_is_left_alone_and_a_fresh_substitute_is_used(\Closure $spoil): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $demo = $this->user('demo.organizer1');
        $read = $this->makeReference($demo, 'events.organizer_id');
        $spoil($demo);
        $before = DemoDataset::accountFingerprint($demo->user_id);
        $real = $this->realData();

        $this->seedProfile(EvaluationSeeder::class);

        $this->assertSame($before, DemoDataset::accountFingerprint($demo->user_id), 'original untouched');
        $this->assertNotNull($read());
        $this->assertSame($real, $this->realData());
        $sub = $this->substitute('demo.organizer1');
        $this->assertSame('DEMO-O001-E1', $sub->employee_number);
        $this->assertSame(['Organizer'], $sub->roles()->pluck('role_name')->all());
        $this->assertSignsIn($sub);
        $this->assertSame(15, (new DemoDataCleaner())->demoEvents()->count());
    }

    public function test_a_real_account_holding_a_substitute_identity_is_skipped_too(): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $this->makeReference($this->user('demo.organizer1'), 'events.organizer_id');
        $realE1 = User::create(['first_name' => 'Real', 'last_name' => 'Person', 'email' => DemoRoster::email('demo.e1.organizer1'),
            'employee_number' => 'EMP-REAL-E1', 'account_type' => 'Faculty', 'account_status' => 'Active']);
        $before = DemoDataset::accountFingerprint($realE1->user_id);

        $this->seedProfile(EvaluationSeeder::class);

        $this->assertSame($before, DemoDataset::accountFingerprint($realE1->user_id));
        $this->assertSignsIn($this->substitute('demo.organizer1', 2));
    }

    public function test_when_every_identity_is_unsafe_the_run_aborts_before_any_write(): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $this->makeReference($this->user('demo.organizer1'), 'events.organizer_id');
        for ($g = 1; $g <= DemoDataset::MAX_SUBSTITUTES; $g++) {
            User::create(['first_name' => 'Real', 'last_name' => "Person{$g}", 'email' => DemoRoster::email("demo.e{$g}.organizer1"),
                'employee_number' => "EMP-REAL-{$g}", 'account_type' => 'Faculty', 'account_status' => 'Active']);
        }
        // Plus a stale demo session that a successful run WOULD have removed.
        $any = (new DemoDataCleaner())->demoEvents()->first();
        AttendanceSession::create(['event_id' => $any->event_id, 'session_name' => 'Stray',
            'session_start' => $any->end_datetime->copy()->addDay(), 'session_end' => $any->end_datetime->copy()->addDay()->addHour()]);
        $before = $this->wholeDatabase();

        try {
            $this->seedProfile(EvaluationSeeder::class);
            $this->fail('The run must abort.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('aborted', strtolower($e->getMessage()));
        }
        $this->assertSame($before, $this->wholeDatabase(), 'not a single row changed');
    }

    // =============================== 6. evaluation accounts: roles and sign-in

    public function test_every_evaluation_account_has_its_role_and_signs_in_with_the_shared_password(): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $roster = DemoRoster::all();
        $seeder = new EvaluationSeeder();
        $this->assertCount(15, $seeder->accountSlugs());

        foreach ($seeder->accountSlugs() as $slug) {
            $u = $this->user($slug);
            $this->assertSame($roster[$slug]['roles'], $u->roles()->pluck('role_name')->all(), $slug);
            $this->assertSignsIn($u);
        }
        // Through the HTTP endpoint as well, one account per role.
        foreach (['demo.admin' => 'Administrator', 'demo.organizer1' => 'Organizer', 'demo.participant01' => 'Participant'] as $slug => $role) {
            $this->postJson('/api/v1/auth/login', ['email' => DemoRoster::email($slug), 'password' => self::password(),
                'device_label' => 'test'])->assertOk()->assertJsonPath('data.user.roles', [$role]);
        }
        // The account sheet lists them, with no password in it.
        $sheet = \Illuminate\Support\Facades\Storage::disk('local')->get($seeder->accountSheetPath());
        foreach ($seeder->accountSlugs() as $slug) $this->assertStringContainsString(DemoRoster::email($slug), $sheet);
        $this->assertStringNotContainsString(self::password(), $sheet);
    }

    public function test_the_account_sheet_separates_substitutes_from_untouched_accounts(): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $orig = $this->user('demo.participant03');
        $this->makeReference($orig, 'event_registrations.user_id');
        $this->seedProfile(EvaluationSeeder::class);

        $sheet = \Illuminate\Support\Facades\Storage::disk('local')->get((new EvaluationSeeder())->accountSheetPath());
        $this->assertStringContainsString('"demo.e1.participant03@mseuf.edu.ph"', $sheet);
        $this->assertStringContainsString('substitute for demo.participant03@mseuf.edu.ph', $sheet);
        $this->assertMatchesRegularExpression('/"demo\.participant03@mseuf\.edu\.ph",.*UNCHANGED \(previous password\) - not for evaluators/', $sheet);
    }

    // ============================================ 13. dry-run issues no write at all

    public function test_dry_run_writes_nothing(): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $this->makeReference($this->user('demo.participant03'), 'event_registrations.user_id');
        $any = (new DemoDataCleaner())->demoEvents()->first();
        AttendanceSession::create(['event_id' => $any->event_id, 'session_name' => 'Stray',
            'session_start' => $any->end_datetime->copy()->addDay(), 'session_end' => $any->end_datetime->copy()->addDay()->addHour()]);
        $before = $this->wholeDatabase();
        $sheet = \Illuminate\Support\Facades\Storage::disk('local')->get((new EvaluationSeeder())->accountSheetPath());

        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|truncate|drop|alter|create)\b/i', $q->sql)) $writes[] = $q->sql;
        });
        $this->setEnv('EUNIFY_DEMO_DRY_RUN', '1');
        foreach ([DefenseSeeder::class, EvaluationSeeder::class] as $class) {
            (new $class())->run();                       // no password needed, none supplied
        }

        $this->assertSame([], $writes, 'dry-run issued a write statement');
        $this->assertSame($before, $this->wholeDatabase());
        $this->assertSame($sheet, \Illuminate\Support\Facades\Storage::disk('local')->get((new EvaluationSeeder())->accountSheetPath()),
            'dry-run did not rewrite the account sheet');
    }

    public function test_dry_run_shows_the_substitute_a_real_run_would_create(): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $demo = $this->user('demo.organizer1');
        $this->makeReference($demo, 'events.organizer_id');
        $demo->update(['account_status' => 'Suspended']);

        $plan = (new EvaluationSeeder())->analyse();
        $this->assertSame('create', $plan['accounts']['demo.organizer1']['action']);
        $this->assertSame(DemoRoster::email('demo.e1.organizer1'), $plan['accounts']['demo.organizer1']['email']);
        $this->assertArrayHasKey($demo->email, $plan['retained']);
        $this->assertSame([], $plan['aborts']);
    }

    // ========================================== 1-4. re-run and switch in both directions

    public function test_rerunning_evaluation_accumulates_nothing_and_changes_no_real_data(): void
    {
        $this->realEvent();
        $real = $this->realData();
        $this->seedProfile(EvaluationSeeder::class);
        $counts = fn () => [
            Event::count(), User::count(), EventRegistration::count(), AttendanceSession::count(),
            AttendanceRecord::count(), SurveySubmission::count(), DB::table('notifications')->count(),
            DB::table('survey_answers')->count(), DB::table('event_collaborators')->count(),
        ];
        $first = $counts();
        $this->seedProfile(EvaluationSeeder::class);
        $this->seedProfile(EvaluationSeeder::class);

        $this->assertSame($first, $counts());
        $this->assertSame($real, $this->realData());
    }

    public function test_switching_evaluation_to_defense_and_back_preserves_real_data(): void
    {
        $event = $this->realEvent();
        EventRegistration::create(['event_id' => $event->event_id, 'user_id' => $this->real('a.reyes@mseuf.edu.ph')->user_id,
            'registration_status' => 'Registered', 'registered_at' => '2026-10-05 09:00']);
        $real = $this->realData();
        $cleaner = fn () => new DemoDataCleaner();

        $this->seedProfile(EvaluationSeeder::class);
        $this->assertSame(15, $cleaner()->demoEvents()->count());
        $this->assertSame($real, $this->realData());

        $this->seedProfile(DefenseSeeder::class);                  // defense day
        $this->assertSame(56, $cleaner()->demoEvents()->count());
        $this->assertFalse($cleaner()->demoEvents()->pluck('title')->contains(EvaluationSeeder::REFERENCE_EVENT));
        $this->assertSame(44, $cleaner()->demoAccounts()->count());
        $this->assertSame($real, $this->realData());

        $this->seedProfile(EvaluationSeeder::class);               // and back
        $this->assertSame(15, $cleaner()->demoEvents()->count());
        $this->assertFalse($cleaner()->demoEvents()->pluck('title')->contains('Cybersecurity Awareness Week'));
        $this->assertSame(15, $cleaner()->demoAccounts()->count());
        $this->assertSame($real, $this->realData());
    }

    // ======================================================= ownership of events

    public function test_the_marker_alone_never_makes_a_real_event_disposable(): void
    {
        $pasted = $this->realEvent('Copied description');
        $pasted->update(['description' => "Text copied from a demo event.\n\n".DemoDataCleaner::MARKER]);
        $this->seedProfile(EvaluationSeeder::class);

        // An evaluator's own event, created as a demo organizer, without the marker.
        $own = $this->realEvent('Evaluator test event');
        $own->update(['organizer_id' => $this->user('demo.organizer1')->user_id]);

        $this->seedProfile(DefenseSeeder::class);
        $this->assertNotNull(Event::find($pasted->event_id), 'real organizer: kept despite the marker');
        $this->assertNotNull(Event::find($own->event_id), 'no marker: kept even though a demo account organizes it');
    }

    public function test_demo_clean_keeps_referenced_accounts_untouched(): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $p3 = $this->user('demo.participant03');
        $read = $this->makeReference($p3, 'event_registrations.user_id');
        $before = DemoDataset::accountFingerprint($p3->user_id);

        $this->artisan('eunify:demo-clean', ['--force' => true])->assertSuccessful();

        $this->assertSame(0, (new DemoDataCleaner())->demoEvents()->count());
        $this->assertSame($before, DemoDataset::accountFingerprint($p3->user_id));
        $this->assertNotNull($read());
        $this->assertSame(1, (new DemoDataCleaner())->demoAccounts()->count(), 'only the referenced account remains');
    }

    // ================================================== schema compatibility

    public function test_the_current_schema_has_every_column_the_seeder_writes(): void
    {
        $this->assertSame([], DemoDataset::schemaProblems());
    }

    public function test_a_missing_required_column_aborts_before_any_write(): void
    {
        $this->seedProfile(EvaluationSeeder::class);
        $before = $this->wholeDatabase();
        // A seeder that needs a column this database does not have (as an older schema would).
        $needsMore = new class extends EvaluationSeeder {
            public const WRITES = parent::WRITES + ['events_extra_check' => ['x']];
        };
        try {
            $needsMore->withPassword(self::password())->run();
            $this->fail('must abort');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('schema is older', $e->getMessage());
        }
        $this->assertSame($before, $this->wholeDatabase());
    }

    public function test_a_clean_demo_account_is_released_from_a_forced_password_change_when_the_column_exists(): void
    {
        if (! DemoDataset::hasColumn('users', 'must_change_password')) {
            $this->markTestSkipped('This database predates users.must_change_password; the seeder skips that column.');
        }
        $this->seedProfile(EvaluationSeeder::class);
        $p1 = $this->user('demo.participant01');
        DB::table('users')->where('user_id', $p1->user_id)->update(['must_change_password' => true]);

        $this->seedProfile(EvaluationSeeder::class);
        $this->assertSame(0, (int) DB::table('users')->where('user_id', $p1->user_id)->value('must_change_password'));
    }

    // ======================================================== terminal behaviour

    public function test_the_artisan_command_names_resolve_and_a_non_interactive_run_needs_confirmation(): void
    {
        $before = $this->wholeDatabase();
        $this->setEnv('EUNIFY_DEMO_PASSWORD', self::password());
        try {
            $this->artisan('db:seed', ['--class' => 'EvaluationSeeder', '--no-interaction' => true])->run();
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Not confirmed', $e->getMessage());
        }
        $this->assertSame($before, $this->wholeDatabase(), 'unconfirmed: nothing written');

        // Interactive: the question names the target database; "no" writes nothing, "yes" proceeds.
        $question = 'Replace the demo dataset in '.DemoDataset::target().' with the Testing and Evaluation profile?';
        try {
            $this->artisan('db:seed', ['--class' => 'EvaluationSeeder'])->expectsConfirmation($question, 'no')->run();
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Not confirmed', $e->getMessage());
        }
        $this->assertSame($before, $this->wholeDatabase(), 'declined: nothing written');
        $this->artisan('db:seed', ['--class' => 'EvaluationSeeder'])->expectsConfirmation($question, 'yes')->assertSuccessful();
        $this->assertSame(15, (new DemoDataCleaner())->demoEvents()->count());

        $this->setEnv('EUNIFY_DEMO_CONFIRM', 'yes');
        $this->artisan('db:seed', ['--class' => 'EvaluationSeeder', '--no-interaction' => true])->assertSuccessful();
        $this->assertSame(15, (new DemoDataCleaner())->demoEvents()->count());
    }
}
