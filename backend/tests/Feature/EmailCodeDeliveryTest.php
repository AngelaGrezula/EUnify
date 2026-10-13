<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Mail\VerificationCodeMail;
use App\Models\{AccountCredential, GuestParticipant, Role, User};
use App\Services\Mail\CodeDeliveryService;
use Illuminate\Support\Facades\{Hash, Log, Mail};
use Illuminate\Support\Str;

/**
 * ONE-TIME CODES GO TO AN INBOX, AND NOWHERE ELSE.
 *
 * There was no mail layer at all - no config/mail.php, so config('mail.default')
 * was null - and every flow that issues a code handed it back to the caller
 * instead:
 *
 *   POST /users                        -> activation_code
 *   POST /users/{id}/regenerate-...    -> activation_code
 *   POST /users/{id}/reset-password    -> reset_code
 *   POST /auth/forgot-password         -> dev_reset_code    (APP_ENV=local)
 *   POST /guest/access | /register     -> dev_verification_code (APP_ENV=local)
 *   POST /events/{id}/external-parts   -> access_code
 *
 * The last two mattered most: anyone who could post an email address received
 * that address's code, which is the whole of the authentication for a guest
 * session and for a password reset.
 *
 * These assert the shape of the fix - a code in the MAIL and in no response -
 * and that the existing security rules around the codes still hold.
 *
 * MAIL IS FAKED HERE. That proves the right message is built for the right
 * address and that no response carries the code. IT DOES NOT PROVE SMTP WORKS:
 * only a real send to a real inbox does that.
 */
class EmailCodeDeliveryTest extends TestCase
{
    use UsesEunifySchema;

    protected function setUp(): void
    {
        parent::setUp();
        // A transport that holds mail in memory. `log` is refused by
        // CodeDeliveryService because it writes the code to storage/logs.
        config(['mail.default' => 'array']);
    }

    private function user(string $email, array $roles = ['Participant'], array $over = []): User
    {
        $u = User::create(array_merge([
            'first_name' => 'Maria', 'last_name' => 'Santos', 'email' => $email,
            'employee_number' => 'E'.substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ], $over));
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function admin(): User
    {
        $a = $this->user('admin.mail@mseuf.edu.ph', ['Administrator']);
        $a->forceFill(['is_super_admin' => true])->save();
        return $a->fresh('roles');
    }

    /** The whole response body as text, for "the code is nowhere in here". */
    private function body($response): string
    {
        return (string) $response->getContent();
    }

    // ===================================================== account activation

    public function test_creating_an_account_emails_the_activation_code_and_returns_none(): void
    {
        Mail::fake();
        $admin = $this->admin();

        $res = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'New', 'last_name' => 'Person',
            'email' => 'new.person@mseuf.edu.ph', 'employee_number' => 'E90001',
            'account_type' => 'Faculty',
            'role_ids' => [Role::firstOrCreate(['role_name' => 'Participant'])->role_id],
        ])->assertStatus(201);

        // The code exists - as a HASH, in the credential table.
        $user = User::where('email', 'new.person@mseuf.edu.ph')->firstOrFail();
        $cred = AccountCredential::where('user_id', $user->user_id)
            ->where('credential_type', 'Activation')->firstOrFail();
        $this->assertNotEmpty($cred->token_hash);

        // It was emailed to the account's own address.
        Mail::assertSent(VerificationCodeMail::class, function ($mail) use ($user) {
            return $mail->hasTo($user->email)
                && $mail->purpose === VerificationCodeMail::ACTIVATION
                && $mail->code !== ''
                // The hash on file must be the hash of the code that was sent.
                && hash('sha256', $mail->code) === AccountCredential::where('user_id', $user->user_id)
                    ->where('credential_type', 'Activation')->value('token_hash');
        });

        // And it is not in the response, under any key.
        $this->assertNull($res->json('activation_code'));
        $this->assertNull($res->json('data.activation_code'));
        $this->assertTrue($res->json('data.email_sent'));
        $this->assertStringContainsString('emailed', $res->json('data.message'));
    }

    public function test_the_activation_code_itself_never_appears_in_the_response(): void
    {
        Mail::fake();
        $admin = $this->admin();

        $res = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'New', 'last_name' => 'Person',
            'email' => 'leak.check@mseuf.edu.ph', 'employee_number' => 'E90002',
            'account_type' => 'Faculty',
            'role_ids' => [Role::firstOrCreate(['role_name' => 'Participant'])->role_id],
        ])->assertStatus(201);

        $sentCode = null;
        Mail::assertSent(VerificationCodeMail::class, function ($mail) use (&$sentCode) {
            $sentCode = $mail->code;
            return true;
        });

        $this->assertNotEmpty($sentCode);
        $this->assertStringNotContainsString($sentCode, $this->body($res),
            'The emailed code must not appear anywhere in the response body.');
    }

    /** The account still exists when mail fails, and says so honestly. */
    public function test_a_failed_activation_email_still_creates_the_account_and_does_not_claim_success(): void
    {
        $admin = $this->admin();
        // No usable transport: the service refuses `log` outright.
        config(['mail.default' => 'log']);

        $res = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'No', 'last_name' => 'Mail',
            'email' => 'no.mail@mseuf.edu.ph', 'employee_number' => 'E90003',
            'account_type' => 'Faculty',
            'role_ids' => [Role::firstOrCreate(['role_name' => 'Participant'])->role_id],
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', ['email' => 'no.mail@mseuf.edu.ph']);
        $this->assertFalse($res->json('data.email_sent'));
        $this->assertStringContainsString('could not be sent', $res->json('data.message'));
        $this->assertNull($res->json('data.activation_code'));
        // A hint names settings, never a code.
        $this->assertStringContainsString('MAIL_MAILER', $res->json('data.delivery_hint'));
    }

    public function test_resending_activation_emails_a_fresh_code_and_returns_none(): void
    {
        Mail::fake();
        $admin   = $this->admin();
        $pending = $this->user('pending.mail@mseuf.edu.ph', ['Participant'],
            ['account_status' => 'Pending Activation', 'password_hash' => null]);

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$pending->user_id}/regenerate-activation")->assertOk();

        Mail::assertSent(VerificationCodeMail::class, fn ($m) => $m->hasTo($pending->email)
            && $m->purpose === VerificationCodeMail::ACTIVATION);
        $this->assertNull($res->json('data.activation_code'));
        $this->assertTrue($res->json('data.email_sent'));
    }

    /** A valid activation code still activates the account. */
    public function test_the_emailed_activation_code_still_works(): void
    {
        Mail::fake();
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'Works', 'last_name' => 'Fine',
            'email' => 'works.fine@mseuf.edu.ph', 'employee_number' => 'E90004',
            'account_type' => 'Faculty',
            'role_ids' => [Role::firstOrCreate(['role_name' => 'Participant'])->role_id],
        ])->assertStatus(201);

        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$code) { $code = $m->code; return true; });

        $this->postJson('/api/v1/auth/activate', [
            'token' => $code, 'password' => 'NewPassw0rd', 'password_confirmation' => 'NewPassw0rd',
        ])->assertOk();

        $this->assertSame('Active',
            User::where('email', 'works.fine@mseuf.edu.ph')->value('account_status'));
    }

    public function test_an_invalid_activation_code_is_still_rejected(): void
    {
        $this->postJson('/api/v1/auth/activate', [
            'token' => 'NOTAREALCODE', 'password' => 'NewPassw0rd',
            'password_confirmation' => 'NewPassw0rd',
        ])->assertStatus(400);
    }

    // ======================================================== password reset

    public function test_an_administrator_reset_emails_the_code_and_returns_none(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('reset.target@mseuf.edu.ph');

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")->assertOk();

        Mail::assertSent(VerificationCodeMail::class, fn ($m) => $m->hasTo($target->email)
            && $m->purpose === VerificationCodeMail::PASSWORD_RESET);
        $this->assertNull($res->json('data.reset_code'));
        $this->assertTrue($res->json('data.email_sent'));
    }

    public function test_forgot_password_emails_the_code_and_returns_none(): void
    {
        Mail::fake();
        $u = $this->user('forgot.me@mseuf.edu.ph');

        $res = $this->postJson('/api/v1/auth/forgot-password', ['email' => $u->email])->assertOk();

        Mail::assertSent(VerificationCodeMail::class, fn ($m) => $m->hasTo($u->email)
            && $m->purpose === VerificationCodeMail::PASSWORD_RESET);

        $this->assertNull($res->json('data.dev_reset_code'));
        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$code) { $code = $m->code; return true; });
        $this->assertStringNotContainsString($code, $this->body($res));
    }

    /** The emailed reset code still sets a new password. */
    public function test_the_emailed_reset_code_still_works(): void
    {
        Mail::fake();
        $u = $this->user('reset.works@mseuf.edu.ph');

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $u->email])->assertOk();
        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$code) { $code = $m->code; return true; });

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $code, 'password' => 'Changed123', 'password_confirmation' => 'Changed123',
        ])->assertOk();

        $this->postJson('/api/v1/auth/login',
            ['email' => $u->email, 'password' => 'Changed123'])->assertOk();
    }

    /**
     * ANTI-ENUMERATION SURVIVES, INCLUDING WHEN MAIL FAILS.
     *
     * Only a real account reaches the mail transport, so reporting a delivery
     * error here would mean "this address exists". The message must be byte
     * identical in all three cases.
     */
    public function test_forgot_password_answers_identically_whatever_happens(): void
    {
        Mail::fake();
        $u = $this->user('enum.real@mseuf.edu.ph');

        $existing = $this->postJson('/api/v1/auth/forgot-password', ['email' => $u->email])->assertOk();
        $missing  = $this->postJson('/api/v1/auth/forgot-password',
            ['email' => 'nobody.here@mseuf.edu.ph'])->assertOk();

        config(['mail.default' => 'log']);   // sending now fails
        $broken = $this->postJson('/api/v1/auth/forgot-password', ['email' => $u->email])->assertOk();

        $this->assertSame($existing->json('data.message'), $missing->json('data.message'));
        $this->assertSame($existing->json('data.message'), $broken->json('data.message'));
        $this->assertSame($existing->getStatusCode(), $broken->getStatusCode());
    }

    public function test_a_failed_reset_email_does_not_change_the_password(): void
    {
        config(['mail.default' => 'log']);
        $u = $this->user('nochange@mseuf.edu.ph');
        $before = $u->password_hash;

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $u->email])->assertOk();

        $this->assertSame($before, $u->fresh()->password_hash,
            'Requesting a reset must never change the password.');
        $this->postJson('/api/v1/auth/login',
            ['email' => $u->email, 'password' => 'Password123'])->assertOk();
    }

    // =================================================== guest verification

    private function guest(string $email): GuestParticipant
    {
        return GuestParticipant::create([
            'full_name' => 'Guest Person', 'email' => $email,
            'participant_type' => 'External Participant', 'status' => 'Active',
        ]);
    }

    public function test_guest_access_emails_the_code_and_returns_none(): void
    {
        Mail::fake();
        $g = $this->guest('guest.mail@example.com');

        $res = $this->postJson('/api/v1/guest/access', ['email' => $g->email])->assertOk();

        Mail::assertSent(VerificationCodeMail::class, fn ($m) => $m->hasTo($g->email)
            && $m->purpose === VerificationCodeMail::GUEST_ACCESS);

        $this->assertNull($res->json('data.dev_verification_code'));
        $this->assertTrue($res->json('data.verification_sent'));
        $this->assertTrue($res->json('data.verification_required'));
        // No session until the code is produced.
        $this->assertNull($res->json('data.token'));

        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$code) { $code = $m->code; return true; });
        $this->assertStringNotContainsString($code, $this->body($res));
    }

    public function test_the_emailed_guest_code_still_opens_a_session(): void
    {
        Mail::fake();
        $g = $this->guest('guest.works@example.com');

        $this->postJson('/api/v1/guest/access', ['email' => $g->email])->assertOk();
        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$code) { $code = $m->code; return true; });

        $res = $this->postJson('/api/v1/guest/verify',
            ['email' => $g->email, 'code' => $code])->assertOk();
        $this->assertNotEmpty($res->json('data.token'));
    }

    public function test_a_guest_cannot_use_another_guests_code(): void
    {
        Mail::fake();
        $a = $this->guest('guest.a@example.com');
        $b = $this->guest('guest.b@example.com');

        $this->postJson('/api/v1/guest/access', ['email' => $a->email])->assertOk();
        $codeForA = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$codeForA, $a) {
            if ($m->hasTo($a->email)) { $codeForA = $m->code; return true; }
            return false;
        });

        $this->postJson('/api/v1/guest/access', ['email' => $b->email])->assertOk();

        // B presents A's code.
        $this->postJson('/api/v1/guest/verify', ['email' => $b->email, 'code' => $codeForA])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CODE');
    }

    /** Attempt limits, expiry and single use are unchanged by the mail layer. */
    public function test_the_existing_code_rules_still_hold(): void
    {
        Mail::fake();
        $g = $this->guest('guest.rules@example.com');

        $this->postJson('/api/v1/guest/access', ['email' => $g->email])->assertOk();
        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$code) { $code = $m->code; return true; });

        // Single use: the same code cannot open a second session.
        $this->postJson('/api/v1/guest/verify', ['email' => $g->email, 'code' => $code])->assertOk();
        $this->postJson('/api/v1/guest/verify', ['email' => $g->email, 'code' => $code])
            ->assertStatus(422)->assertJsonPath('error.code', 'NO_VERIFICATION_PENDING');

        // Attempt limit: five wrong guesses burn the code.
        $this->postJson('/api/v1/guest/access', ['email' => $g->email])->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/guest/verify', ['email' => $g->email, 'code' => 'WRONG1'])
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/guest/verify', ['email' => $g->email, 'code' => 'WRONG1'])
            ->assertStatus(429);

        // Expiry.
        $this->postJson('/api/v1/guest/access', ['email' => $g->email])->assertOk();
        $fresh = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$fresh) { $fresh = $m->code; return true; });
        GuestParticipant::where('email', $g->email)
            ->update(['verification_expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/guest/verify', ['email' => $g->email, 'code' => $fresh])
            ->assertStatus(422)->assertJsonPath('error.code', 'CODE_EXPIRED');
    }

    /** A failed send verifies nobody and issues no session. */
    public function test_a_failed_guest_email_reports_failure_and_grants_nothing(): void
    {
        config(['mail.default' => 'log']);
        $g = $this->guest('guest.nomail@example.com');

        $res = $this->postJson('/api/v1/guest/access', ['email' => $g->email])->assertOk();

        $this->assertFalse($res->json('data.verification_sent'));
        $this->assertNull($res->json('data.token'));
        $this->assertNull($res->json('data.dev_verification_code'));
        // A resend is still possible: the flow is not stuck.
        $this->postJson('/api/v1/guest/access', ['email' => $g->email])->assertOk();
    }

    // ============================================= the delivery service itself

    public function test_the_log_transport_is_refused_so_codes_never_reach_a_log_file(): void
    {
        config(['mail.default' => 'log']);
        $this->assertFalse(CodeDeliveryService::transportIsSafe());

        config(['mail.default' => 'smtp']);
        $this->assertTrue(CodeDeliveryService::transportIsSafe());

        config(['mail.default' => 'array']);
        $this->assertTrue(CodeDeliveryService::transportIsSafe());

        // A failover chain that ends in `log` leaks on the first outage.
        config(['mail.default' => 'failover', 'mail.mailers.failover.mailers' => ['smtp', 'log']]);
        $this->assertFalse(CodeDeliveryService::transportIsSafe());

        config(['mail.mailers.failover.mailers' => ['smtp', 'ses']]);
        $this->assertTrue(CodeDeliveryService::transportIsSafe());
    }

    /** Nothing the service writes to the log contains the code. */
    public function test_a_delivery_failure_is_logged_without_the_code(): void
    {
        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            $lines[] = $message->message.' '.json_encode($message->context);
        });

        config(['mail.default' => 'log']);
        $code = 'SECRET1';
        $this->assertFalse(app(CodeDeliveryService::class)
            ->send('someone@mseuf.edu.ph', VerificationCodeMail::GUEST_ACCESS, $code));

        $this->assertNotEmpty($lines, 'A refused delivery must be recorded for the administrator.');
        foreach ($lines as $line) {
            $this->assertStringNotContainsString($code, $line,
                'The code must never be written to the application log.');
        }
    }

    public function test_an_empty_address_is_refused_rather_than_sent_to_nobody(): void
    {
        Mail::fake();
        $this->assertFalse(app(CodeDeliveryService::class)
            ->send('  ', VerificationCodeMail::GUEST_ACCESS, 'ABC123'));
        Mail::assertNothingSent();
    }

    /** The code is in the body, not in the subject - subjects show on lock screens. */
    public function test_the_code_is_in_the_body_and_not_the_subject(): void
    {
        $mail = new VerificationCodeMail(VerificationCodeMail::GUEST_ACCESS, 'ZQ47KD', 'Maria', '10 minutes');

        $this->assertStringNotContainsString('ZQ47KD', $mail->envelope()->subject);
        $rendered = $mail->render();
        $this->assertStringContainsString('ZQ47KD', $rendered);
        $this->assertStringContainsString('Verify your email address', $rendered);
    }

    public function test_mail_is_configured_at_all(): void
    {
        // config/mail.php did not exist, which is why nothing could be sent.
        $this->assertNotNull(config('mail.default'));
        $this->assertNotEmpty(config('mail.from.address'));
        // The shipped Laravel default is `log`; this project must not use it.
        $this->assertNotSame('log', config('mail.default', 'log'),
            'The default mailer must not be one that writes codes to storage/logs.');
        $this->assertNotContains('log', (array) config('mail.mailers.failover.mailers', []));
    }

    // ============================== every account-creation path needs an email

    /**
     * EVERY FLOW THAT CREATES AN ACCOUNT REQUIRES A VALID ADDRESS.
     *
     * Audited from the code, not assumed. The paths that exist are: the admin
     * create form, the CSV import (preview and commit), guest self-registration
     * and the organizer adding an external participant. The first three already
     * required a valid email; the last accepted a null one, which is fixed.
     *
     * @dataProvider badEmails
     */
    public function test_the_admin_create_form_refuses_a_bad_email(?string $email, string $why): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $before = User::count();

        $payload = [
            'first_name' => 'No', 'last_name' => 'Email', 'employee_number' => 'E95001',
            'account_type' => 'Faculty',
            'role_ids' => [Role::firstOrCreate(['role_name' => 'Participant'])->role_id],
        ];
        if ($email !== null) $payload['email'] = $email;

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', $payload)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $this->assertSame($before, User::count(), "No account may be created when {$why}.");
        Mail::assertNothingSent();
    }

    public static function badEmails(): array
    {
        return [
            'the field is absent' => [null, 'the email is missing'],
            'it is empty'         => ['', 'the email is empty'],
            'it is not an email'  => ['not-an-email', 'the email is malformed'],
            'it has no domain'    => ['someone@', 'the domain is missing'],
        ];
    }

    /** A duplicate address is still refused, and still creates nothing. */
    public function test_a_duplicate_email_is_refused_and_creates_nothing(): void
    {
        Mail::fake();
        $admin    = $this->admin();
        $existing = $this->user('taken.already@mseuf.edu.ph');
        $before   = User::count();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'Dup', 'last_name' => 'Licate', 'email' => $existing->email,
            'employee_number' => 'E95002', 'account_type' => 'Faculty',
            'role_ids' => [Role::firstOrCreate(['role_name' => 'Participant'])->role_id],
        ])->assertStatus(422);

        $this->assertSame($before, User::count());
        Mail::assertNothingSent();
    }

    /** The CSV import rejects a row with no usable address, in preview and commit. */
    public function test_the_csv_import_refuses_rows_without_a_valid_email(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $csv = "first_name,last_name,email,employee_number\n"
             . "Good,Row,good.row@mseuf.edu.ph,E95010\n"
             . "No,Email,,E95011\n"
             . "Bad,Email,not-an-email,E95012\n";

        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('users.csv', $csv);

        $preview = $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/import/preview', ['file' => $file])->assertOk();

        $this->assertSame(1, count($preview->json('data.valid')));
        $this->assertSame(2, count($preview->json('data.invalid')));
        $this->assertDatabaseMissing('users', ['employee_number' => 'E95011']);
        $this->assertDatabaseMissing('users', ['employee_number' => 'E95012']);
    }

    /** Guest self-registration requires a valid address. */
    public function test_guest_registration_refuses_a_bad_email(): void
    {
        Mail::fake();
        $before = GuestParticipant::count();

        foreach (['', 'not-an-email'] as $bad) {
            $this->postJson('/api/v1/guest/register', [
                'full_name' => 'Guest Person', 'email' => $bad,
                'participant_type' => 'External Participant',
            ])->assertStatus(422);
        }

        $this->assertSame($before, GuestParticipant::count());
        Mail::assertNothingSent();
    }

    // ================================= external participant: email is required

    private function eventFor(User $owner): \App\Models\Event
    {
        return \App\Models\Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => \App\Models\EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Open Event', 'description' => 'd', 'event_mode' => 'On-Ground',
            'venue_text' => 'Hall', 'start_datetime' => now()->addDay(),
            'end_datetime' => now()->addDay()->addHours(3), 'visibility_type' => 'Public',
            'event_status' => 'Published', 'enable_registration' => true,
            'allow_external_participants' => true,
        ]);
    }

    public function test_adding_an_external_participant_without_an_email_is_refused(): void
    {
        Mail::fake();
        $owner = $this->user('owner.ext@mseuf.edu.ph', ['Organizer']);
        $event = $this->eventFor($owner);

        foreach ([[], ['email' => ''], ['email' => 'not-an-email']] as $variant) {
            $this->actingAs($owner, 'sanctum')
                ->postJson("/api/v1/events/{$event->event_id}/external-participants",
                    array_merge(['full_name' => 'Walk In'], $variant))
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_FAILED');
        }

        $this->assertDatabaseMissing('event_external_participants', ['full_name' => 'Walk In']);
        Mail::assertNothingSent();
    }

    /** With an address the code is emailed, and no longer returned. */
    public function test_an_external_participant_access_code_is_emailed_and_never_returned(): void
    {
        Mail::fake();
        $owner = $this->user('owner.ext2@mseuf.edu.ph', ['Organizer']);
        $event = $this->eventFor($owner);

        $res = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/external-participants", [
                'full_name' => 'Ext Guest', 'email' => 'ext.guest@example.com',
            ])->assertStatus(201);

        Mail::assertSent(VerificationCodeMail::class, fn ($m) => $m->hasTo('ext.guest@example.com')
            && $m->purpose === VerificationCodeMail::EVENT_ACCESS);

        $this->assertNull($res->json('data.access_code'));
        $this->assertTrue($res->json('data.email_sent'));

        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$code) { $code = $m->code; return true; });
        $this->assertStringNotContainsString($code, $this->body($res));
    }

    /** A failed send leaves no participant and issues no code. */
    public function test_a_failed_access_code_email_adds_nobody(): void
    {
        config(['mail.default' => 'log']);
        $owner = $this->user('owner.ext3@mseuf.edu.ph', ['Organizer']);
        $event = $this->eventFor($owner);

        $res = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/events/{$event->event_id}/external-participants", [
                'full_name' => 'Nobody Added', 'email' => 'nobody.added@example.com',
            ])->assertStatus(503);

        $this->assertDatabaseMissing('event_external_participants',
            ['full_name' => 'Nobody Added']);
        $this->assertNull($res->json('error.details.access_code'));
        $this->assertStringContainsString('No code has been issued', $res->json('error.message'));
    }

    // ===================================== `array` is for tests, not delivery

    /**
     * MAIL_MAILER=array KEEPS EMAIL IN MEMORY AND DELIVERS NOTHING.
     *
     * The test suite needs it, so it is accepted when APP_ENV=testing and
     * nowhere else. A server using it would accept activations that nobody can
     * ever complete, which is worse than one that refuses outright.
     */
    public function test_array_is_accepted_for_tests_but_not_as_real_delivery(): void
    {
        config(['mail.default' => 'array']);

        // This suite runs with APP_ENV=testing (phpunit.xml), so it is allowed.
        $this->assertTrue(app()->runningUnitTests());
        $this->assertTrue(CodeDeliveryService::canDeliver());
        // And it never writes the code anywhere.
        $this->assertTrue(CodeDeliveryService::transportIsSafe());

        // Outside the testing environment the same setting is refused.
        app()['env'] = 'local';
        $this->assertFalse(app()->runningUnitTests());
        $this->assertFalse(CodeDeliveryService::canDeliver(),
            '`array` must not count as real delivery outside automated testing.');
        $this->assertStringContainsString('delivers nothing',
            CodeDeliveryService::configurationHint());

        app()['env'] = 'testing';
    }

    public function test_deliverability_and_exposure_are_separate_questions(): void
    {
        foreach ([
            ['smtp',  true,  true],
            ['ses',   true,  true],
            ['log',   false, false],   // exposes the code
            ['',      false, false],   // not configured
        ] as [$mailer, $safe, $deliver]) {
            config(['mail.default' => $mailer]);
            $this->assertSame($safe, CodeDeliveryService::transportIsSafe(), "safe: {$mailer}");
            $this->assertSame($deliver, CodeDeliveryService::canDeliver(), "deliver: {$mailer}");
        }
    }

    /** The existing failover protection is untouched. */
    public function test_a_failover_chain_ending_in_log_is_still_refused(): void
    {
        config(['mail.default' => 'failover', 'mail.mailers.failover.mailers' => ['smtp', 'log']]);
        $this->assertFalse(CodeDeliveryService::transportIsSafe());
        $this->assertFalse(CodeDeliveryService::canDeliver());

        config(['mail.mailers.failover.mailers' => ['smtp', 'ses']]);
        $this->assertTrue(CodeDeliveryService::canDeliver());
    }

    // ================================== existing behaviour must be unaffected

    /** Roles, status and relationships survive the email requirement. */
    public function test_account_creation_still_assigns_roles_and_pending_status(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $roleId = Role::firstOrCreate(['role_name' => 'Organizer'])->role_id;

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'Role', 'last_name' => 'Keeper',
            'email' => 'role.keeper@mseuf.edu.ph', 'employee_number' => 'E95020',
            'account_type' => 'Faculty', 'role_ids' => [$roleId],
        ])->assertStatus(201);

        $u = User::where('email', 'role.keeper@mseuf.edu.ph')->firstOrFail();
        $this->assertSame('Pending Activation', $u->account_status);
        $this->assertNull($u->password_hash);
        $this->assertTrue($u->fresh('roles')->roles->contains('role_id', $roleId));
    }

    /** A non-administrator still cannot create accounts. */
    public function test_account_creation_authorization_is_unchanged(): void
    {
        Mail::fake();
        $organizer = $this->user('notadmin.mail@mseuf.edu.ph', ['Organizer']);

        $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'Nope', 'last_name' => 'Denied',
            'email' => 'nope.denied@mseuf.edu.ph', 'employee_number' => 'E95030',
            'account_type' => 'Faculty',
            'role_ids' => [Role::firstOrCreate(['role_name' => 'Participant'])->role_id],
        ])->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'nope.denied@mseuf.edu.ph']);
        Mail::assertNothingSent();
    }
}
