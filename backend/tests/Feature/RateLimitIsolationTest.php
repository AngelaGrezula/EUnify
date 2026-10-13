<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{Role, User};
use Illuminate\Support\Facades\{Hash, Mail, Route};

/**
 * WHY "TOO MANY ATTEMPTS" APPEARED ON THE FIRST FORGOT-PASSWORD ATTEMPT.
 *
 * Not a ceiling that was too low, and not a bug in Laravel. ThrottleRequests
 * builds its cache key as
 *
 *     $prefix . sha1($route->getDomain() . '|' . $request->ip())
 *
 * for an unauthenticated request. THE ROUTE URI IS NOT IN THE KEY. $prefix -
 * the third argument to the `throttle` middleware - is the only thing that
 * separates one route's counter from another's, and none of the public routes
 * passed one. So /auth/login, /auth/activate, /auth/forgot-password,
 * /auth/reset-password and the three guest routes all incremented and read ONE
 * counter per IP, and that counter was governed by whichever route was hit:
 * three mistyped sign-ins were enough to exhaust forgot-password's 3-per-hour
 * allowance before the user ever opened it.
 *
 * The fix is a distinct $prefix per route. NO CEILING WAS RAISED AND NOTHING
 * WAS REMOVED - forgot-password is still 3 per hour, login still 10 per minute.
 *
 * These tests assert the three things that had to become true:
 *   1. every throttled route carries its own prefix (static, over the route
 *      table, so a route added later without one is caught here);
 *   2. spending one route's allowance leaves the others untouched;
 *   3. a real 429 says how long to wait, in wording that is identical for
 *      every endpoint and every address - forgot-password must not become an
 *      account-existence oracle through its rate-limit message.
 */
class RateLimitIsolationTest extends TestCase
{
    use UsesEunifySchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
        Mail::fake();
    }

    private function activeUser(string $email = 'rate.limit@mseuf.edu.ph'): User
    {
        $u = User::create([
            'first_name' => 'Rita', 'last_name' => 'Limon', 'email' => $email,
            'employee_number' => 'E'.substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ]);
        $u->roles()->attach(
            Role::firstOrCreate(['role_name' => 'Participant'])->role_id,
            ['assigned_at' => now()]
        );
        return $u->fresh('roles');
    }

    /**
     * Every `throttle:` middleware in the route table has all three arguments.
     *
     * This is the actual regression guard. A two-argument throttle anywhere
     * silently rejoins the shared bucket, and the symptom shows up on a
     * different route than the one that was changed.
     */
    public function test_every_throttled_route_declares_its_own_prefix(): void
    {
        $missing = [];
        $prefixes = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'throttle:')) {
                    continue;
                }
                $args = explode(',', substr($middleware, strlen('throttle:')));
                $label = implode('|', $route->methods()).' /'.$route->uri();

                if (count($args) < 3 || trim($args[2]) === '') {
                    $missing[] = $label.'  ->  '.$middleware;
                    continue;
                }
                $prefixes[trim($args[2])][] = $label;
            }
        }

        $this->assertSame([], $missing,
            "These throttled routes have no \$prefix, so they share one counter per IP:\n"
            .implode("\n", $missing));

        $this->assertNotEmpty($prefixes, 'No throttled routes were found at all - check the route table.');

        // A prefix reused across different URIs is a shared bucket by another
        // name. Several HTTP verbs on one URI are fine.
        foreach ($prefixes as $prefix => $routes) {
            $uris = array_unique(array_map(
                fn ($r) => substr($r, strpos($r, ' ') + 1),
                $routes
            ));
            $this->assertCount(1, $uris,
                "Throttle prefix \"{$prefix}\" is used by more than one route: ".implode(', ', $uris));
        }
    }

    /** The ceilings themselves are unchanged - this pass must not have loosened one. */
    public function test_throttle_ceilings_are_unchanged(): void
    {
        $expected = [
            'auth/login'           => ['10', '1'],
            'auth/refresh'         => ['30', '1'],
            'auth/activate'        => ['5', '15'],
            'auth/forgot-password' => ['3', '60'],
            'auth/reset-password'  => ['5', '15'],
        ];

        foreach ($expected as $uri => [$attempts, $minutes]) {
            $route = collect(Route::getRoutes())->first(
                fn ($r) => $r->uri() === 'api/'.$uri || $r->uri() === $uri
            );
            $this->assertNotNull($route, "Route {$uri} is missing.");

            $throttle = collect($route->gatherMiddleware())
                ->first(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));
            $this->assertNotNull($throttle, "Route {$uri} is no longer throttled.");

            $args = explode(',', substr($throttle, strlen('throttle:')));
            $this->assertSame($attempts, trim($args[0]), "Attempt ceiling changed on {$uri}.");
            $this->assertSame($minutes, trim($args[1]), "Decay window changed on {$uri}.");
        }
    }

    /**
     * Spending login's allowance does not lock the user out of forgot-password.
     *
     * This is the reported bug, reproduced through the real middleware stack.
     * forgot-password allows 3 per hour; if login shared the bucket, the first
     * call here would already be a 429.
     */
    public function test_failed_sign_ins_do_not_consume_the_forgot_password_allowance(): void
    {
        $user = $this->activeUser();

        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email, 'password' => 'WrongPassword'.$i,
            ]);
        }

        $response = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);

        $this->assertNotSame(429, $response->status(),
            'forgot-password returned 429 on its first attempt: the counters are still shared.');
        $response->assertOk();
    }

    /** And the reverse: forgot-password's three attempts must not lock sign-in. */
    public function test_forgot_password_attempts_do_not_lock_sign_in(): void
    {
        $user = $this->activeUser();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        }
        // The fourth is over forgot-password's own ceiling, which is correct.
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(429);

        // Sign-in keeps its own allowance.
        $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'Password123',
        ])->assertOk();
    }

    /**
     * A real 429 tells the user when to come back.
     *
     * The old response was the generic HTTP_ERROR branch, whose message was
     * Symfony's bare "Too Many Attempts." with no wait time - which reads like
     * a fault rather than a limit.
     */
    public function test_a_429_carries_a_retry_time_in_the_body_and_the_header(): void
    {
        $user = $this->activeUser();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);
        }
        $response = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);

        $response->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');

        $seconds = $response->json('error.details.retry_after_seconds');
        $this->assertIsInt($seconds, 'retry_after_seconds is missing from the 429 body.');
        $this->assertGreaterThan(0, $seconds);
        $this->assertLessThanOrEqual(3600, $seconds, 'A 3-per-60-minute limit cannot ask for more than an hour.');

        $this->assertSame((string) $seconds, $response->headers->get('Retry-After'));

        $message = $response->json('error.message');
        $this->assertStringContainsString('Too many attempts', $message);
        $this->assertMatchesRegularExpression('/\d+\s+(second|minute)s?/', $message,
            "The message must say how long to wait, got: {$message}");
    }

    /**
     * THE 429 IS NOT AN ACCOUNT-EXISTENCE ORACLE.
     *
     * forgot-password answers identically for a real and an unknown address;
     * the rate-limit response has to do the same, or the limit itself becomes
     * the enumeration channel.
     */
    public function test_the_rate_limit_response_is_identical_for_known_and_unknown_addresses(): void
    {
        $user = $this->activeUser();

        $strip = function (array $body): array {
            // The wait time counts down between calls; the wording is what matters.
            unset($body['error']['details']);
            return $body;
        };

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);
        }
        $known = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody.here@mseuf.edu.ph']);

        $known->assertStatus(429);
        $unknown->assertStatus(429);
        $this->assertSame($strip($known->json()), $strip($unknown->json()),
            'The 429 body differs between a real and an unknown address.');
    }

    /** And the 200 response is still the same for both - unchanged behaviour, asserted here too. */
    public function test_forgot_password_still_answers_generically(): void
    {
        $user = $this->activeUser();

        $known = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'stranger@mseuf.edu.ph']);

        $known->assertOk();
        $unknown->assertOk();
        $this->assertSame($known->json(), $unknown->json(),
            'The success response reveals whether the account exists.');

        foreach ([$known, $unknown] as $response) {
            $body = json_encode($response->json());
            $this->assertStringNotContainsString('dev_reset_code', $body);
            $this->assertStringNotContainsString('reset_code', $body);
        }
    }

    /** A suspended account also gets the generic answer, and no mail. */
    public function test_a_suspended_account_is_indistinguishable_and_receives_no_code(): void
    {
        $user = $this->activeUser('suspended.rate@mseuf.edu.ph');
        $user->update(['account_status' => 'Suspended']);

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();

        Mail::assertNothingSent();
    }
}
