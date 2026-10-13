<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Mail\VerificationCodeMail;
use App\Models\{AccountCredential, ActivityLog, Role, User};
use App\Services\UserService;
use Illuminate\Support\Facades\{Hash, Log, Mail, RateLimiter};

/**
 * TWO SEPARATE PASSWORD-RECOVERY WORKFLOWS.
 *
 *   The USER'S Forgot Password emails a one-time code to the registered
 *   address. Unchanged, and still the normal route.
 *
 *   An ADMINISTRATOR'S reset issues a temporary PASSWORD, returned once to the
 *   administrator and never emailed - because the only reason an administrator
 *   needs to intervene is that the user has lost access to that address, which
 *   makes the emailed code useless by definition.
 *
 * The temporary password is not a way in: must_change_password blocks every
 * route but change-password until the user chooses their own, enforced by
 * middleware rather than by the client.
 */
class AdminPasswordResetTest extends TestCase
{
    use UsesEunifySchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
        RateLimiter::clear('login');          // throttles are per-name now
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
        $a = $this->user('admin.reset@mseuf.edu.ph', ['Administrator']);
        $a->forceFill(['is_super_admin' => true])->save();
        return $a->fresh('roles');
    }

    // ------------------------------------------------- the administrator reset

    public function test_an_administrator_receives_a_temporary_password_that_is_not_emailed(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('reset.me@mseuf.edu.ph');

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")->assertOk();

        $temporary = $res->json('data.temporary_password');
        $this->assertNotEmpty($temporary);
        $this->assertTrue($res->json('data.must_change_password'));

        // NOT EMAILED. The premise is that the user cannot read their email.
        Mail::assertNothingSent();

        // It really is the account's password now, and a change is required.
        $target->refresh();
        $this->assertTrue(Hash::check($temporary, $target->password_hash));
        $this->assertTrue($target->must_change_password);
        // Status is untouched, so resetting does not re-enable a suspended account.
        $this->assertSame('Active', $target->account_status);
    }

    public function test_resetting_a_suspended_account_does_not_reactivate_it(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('suspended.reset@mseuf.edu.ph', ['Participant'],
            ['account_status' => 'Suspended']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")->assertOk();

        $this->assertSame('Suspended', $target->fresh()->account_status);
    }

    /** An outstanding emailed code must not remain a second way in. */
    public function test_an_outstanding_emailed_code_is_burned_by_an_administrator_reset(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('both.paths@mseuf.edu.ph');

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $target->email])->assertOk();
        $this->assertSame(1, AccountCredential::where('user_id', $target->user_id)
            ->whereNull('used_at')->count());

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")->assertOk();

        $this->assertSame(0, AccountCredential::where('user_id', $target->user_id)
            ->whereNull('used_at')->count(),
            'The emailed code must stop working once an administrator takes over.');
    }

    public function test_the_reset_is_audited_with_the_actor_and_the_target(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('audited.reset@mseuf.edu.ph');
        $before = now()->subSecond();

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")->assertOk();
        $temporary = $res->json('data.temporary_password');

        $entry = ActivityLog::where('action_type', 'user.temporary_password_issued')->firstOrFail();
        $this->assertSame($admin->user_id, $entry->user_id, 'WHO reset it.');
        $this->assertSame('User', $entry->target_type);
        $this->assertSame($target->user_id, (int) $entry->target_id, 'WHOSE account.');
        $this->assertTrue($entry->created_at->greaterThanOrEqualTo($before), 'WHEN.');

        // NEVER the credential itself.
        $this->assertStringNotContainsString($temporary, $entry->description);
        $this->assertStringNotContainsString($temporary, (string) json_encode($entry->changes_json));
    }

    /** Nothing the reset writes to the application log contains the password. */
    public function test_the_temporary_password_is_never_logged(): void
    {
        $lines = [];
        Log::listen(function ($m) use (&$lines) { $lines[] = $m->message.' '.json_encode($m->context); });

        $admin  = $this->admin();
        $target = $this->user('unlogged.reset@mseuf.edu.ph');

        $temporary = app(UserService::class)->issueTemporaryPassword($target, $admin);

        foreach ($lines as $line) {
            $this->assertStringNotContainsString($temporary, $line);
        }
    }

    /** @dataProvider unauthorizedActors */
    public function test_only_an_authorized_administrator_may_reset(string $role, string $email): void
    {
        Mail::fake();
        $actor  = $this->user($email, [$role], $role === 'Participant' ? [] : []);
        $target = $this->user('untouched.reset@mseuf.edu.ph');
        $before = $target->password_hash;

        $this->actingAs($actor, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")
            ->assertStatus(403);

        $this->assertSame($before, $target->fresh()->password_hash);
        $this->assertFalse($target->fresh()->must_change_password);
    }

    public static function unauthorizedActors(): array
    {
        return [
            'a participant' => ['Participant', 'noreset.participant@mseuf.edu.ph'],
            'an organizer'  => ['Organizer',   'noreset.organizer@mseuf.edu.ph'],
        ];
    }

    public function test_an_anonymous_request_cannot_reset(): void
    {
        $target = $this->user('anon.reset@mseuf.edu.ph');
        $this->postJson("/api/v1/users/{$target->user_id}/reset-password")->assertStatus(401);
    }

    // ------------------------------------------------- the forced change

    public function test_the_temporary_password_signs_in_but_reaches_nothing_else(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('forced.change@mseuf.edu.ph');

        $temporary = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")
            ->json('data.temporary_password');

        // It signs in, and the response says a change is required.
        $login = $this->postJson('/api/v1/auth/login',
            ['email' => $target->email, 'password' => $temporary])->assertOk();
        $this->assertTrue($login->json('data.user.must_change_password'));

        // But every ordinary route is refused.
        $this->actingAs($target->fresh(), 'sanctum')->getJson('/api/v1/events')
            ->assertStatus(403)->assertJsonPath('error.code', 'PASSWORD_CHANGE_REQUIRED');
    }

    /** @dataProvider allowedWhileForced */
    public function test_the_routes_needed_to_comply_or_leave_are_still_reachable(string $method, string $uri): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('allowed.routes@mseuf.edu.ph');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")->assertOk();

        $res = $this->actingAs($target->fresh(), 'sanctum')->json($method, $uri);

        $this->assertNotSame(403, $res->getStatusCode(),
            "{$method} {$uri} must stay reachable while a password change is required.");
    }

    public static function allowedWhileForced(): array
    {
        return [
            'who am i'  => ['GET',  '/api/v1/auth/me'],
            'sign out'  => ['POST', '/api/v1/auth/logout'],
            'change it' => ['POST', '/api/v1/auth/change-password'],
        ];
    }

    public function test_choosing_a_password_clears_the_requirement_and_restores_access(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('clears.flag@mseuf.edu.ph');

        $temporary = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")
            ->json('data.temporary_password');

        $this->actingAs($target->fresh(), 'sanctum')->postJson('/api/v1/auth/change-password', [
            'current_password' => $temporary,
            'password' => 'MyOwnPass1', 'password_confirmation' => 'MyOwnPass1',
        ])->assertOk();

        $target->refresh();
        $this->assertFalse($target->must_change_password);
        $this->assertTrue(Hash::check('MyOwnPass1', $target->password_hash));

        // The block is gone.
        $this->actingAs($target, 'sanctum')->getJson('/api/v1/events')->assertOk();
    }

    /** The wrong current password changes nothing and keeps the block. */
    public function test_a_wrong_temporary_password_does_not_clear_the_requirement(): void
    {
        Mail::fake();
        $admin  = $this->admin();
        $target = $this->user('wrong.temp@mseuf.edu.ph');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/users/{$target->user_id}/reset-password")->assertOk();

        $this->actingAs($target->fresh(), 'sanctum')->postJson('/api/v1/auth/change-password', [
            'current_password' => 'not-the-temporary-one',
            'password' => 'MyOwnPass1', 'password_confirmation' => 'MyOwnPass1',
        ])->assertStatus(401);

        $this->assertTrue($target->fresh()->must_change_password);
    }

    /** An ordinary account is never asked to change anything. */
    public function test_an_account_that_was_not_reset_is_unaffected(): void
    {
        $u = $this->user('ordinary.user@mseuf.edu.ph');
        $this->assertFalse($u->must_change_password);
        $this->actingAs($u, 'sanctum')->getJson('/api/v1/auth/me')->assertOk();
        $this->actingAs($u, 'sanctum')->getJson('/api/v1/events')->assertOk();
    }

    public function test_the_allow_list_is_the_minimum_needed(): void
    {
        $this->assertSame([
            'auth/change-password', 'auth/me', 'auth/logout', 'auth/logout-all', 'auth/refresh',
        ], EnsurePasswordChanged::ALLOWED);
    }

    // ------------------------------------------- the user's own flow is intact

    public function test_forgot_password_still_emails_a_code_and_is_independent(): void
    {
        Mail::fake();
        $u = $this->user('still.works@mseuf.edu.ph');

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $u->email])->assertOk();

        Mail::assertSent(VerificationCodeMail::class, fn ($m) => $m->hasTo($u->email)
            && $m->purpose === VerificationCodeMail::PASSWORD_RESET);

        // An emailed reset does NOT force a password change - the user chose it.
        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function ($m) use (&$code) { $code = $m->code; return true; });
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $code, 'password' => 'Emailed123', 'password_confirmation' => 'Emailed123',
        ])->assertOk();

        $this->assertFalse($u->fresh()->must_change_password);
    }

    // ----------------------------------------- the generated credential itself

    public function test_the_temporary_password_is_strong_and_readable(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $p = UserService::temporaryPassword();

            // Groups of four, so it can be read aloud.
            $this->assertMatchesRegularExpression('/^[A-Za-z2-9]{4}(-[A-Za-z2-9]{4}){3}$/', $p);

            // Satisfies the rules changePassword() will demand of the replacement.
            $bare = str_replace('-', '', $p);
            $this->assertSame(16, strlen($bare));
            $this->assertMatchesRegularExpression('/[a-z]/', $bare);
            $this->assertMatchesRegularExpression('/[A-Z]/', $bare);
            $this->assertMatchesRegularExpression('/[0-9]/', $bare);

            // No look-alikes: a credential read over the phone must be typeable.
            $this->assertDoesNotMatchRegularExpression('/[O0Il1]/', $bare);
        }

        // And it is not a constant.
        $this->assertNotSame(UserService::temporaryPassword(), UserService::temporaryPassword());
    }
}
