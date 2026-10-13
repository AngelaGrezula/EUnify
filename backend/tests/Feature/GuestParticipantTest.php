<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, GuestParticipant, EventExternalParticipant,
                EventRegistration, EventCertificate, AttendanceSession, AttendanceRecord,
                Survey, SurveyQuestion, SurveySubmission, SurveyAnswer};
use App\Services\{GuestAccessService, CertificateService, QrTokenService};
use Illuminate\Support\Facades\Hash;

/**
 * GUEST PARTICIPANT ACCESS.
 *
 * A guest is a master identity in guest_participants with an event-specific
 * row in event_external_participants. Authentication is a Sanctum token; the
 * guest is always read from that token, never from the request.
 */
class GuestParticipantTest extends TestCase
{
    use UsesEunifySchema;

    private function organizer(string $email = 'own.g@mseuf.edu.ph'): User
    {
        $u = User::create([
            'first_name' => 'O', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ]);
        $u->roles()->attach(Role::firstOrCreate(['role_name' => 'Organizer'])->role_id,
            ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    private function event(User $o, array $over = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $o->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Guest Event', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(3), 'end_datetime' => now()->addDays(3)->addHours(4),
            'visibility_type' => 'Public', 'event_status' => 'Published',
            'published_at' => now(), 'enable_registration' => true,
            'allow_external_participants' => true, 'enable_attendance' => true,
        ], $over));
    }

    /**
     * Register a guest and carry them all the way to a session.
     *
     * Registration no longer returns a token: it issues a one-time code, and
     * only /guest/verify mints the session. The helper therefore walks the real
     * flow rather than short-cutting it.
     *
     * The code is issued through the service because the API echoes the raw
     * value only in a local environment, and the test environment is not local.
     * The redemption itself still goes through the real HTTP endpoint, so the
     * verification path is genuinely exercised.
     */
    private function guestToken(array $over = []): array
    {
        $payload = array_merge([
            'full_name' => 'Juan Dela Cruz', 'email' => 'juan@example.com',
            'organization' => 'ABC Company', 'participant_type' => 'Industry Partner',
        ], $over);

        $this->postJson('/api/v1/guest/register', $payload)->assertCreated();

        $guest = GuestParticipant::whereRaw('LOWER(email) = ?',
            [strtolower($payload['email'])])->firstOrFail();

        $token = $this->redeemCode($guest);

        return [$token, $guest->fresh()];
    }

    /** Issue a fresh code for this guest and redeem it through the API. */
    private function redeemCode(GuestParticipant $guest): string
    {
        $code = app(GuestAccessService::class)->issueVerificationCode($guest);

        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/guest/verify',
            ['email' => $guest->email, 'code' => $code])
            ->assertOk()->json('data.token');
    }

    /**
     * Send the next request as this guest.
     *
     * forgetGuards() is REQUIRED, not tidiness. Illuminate's RequestGuard caches
     * the resolved user on the guard instance, and that instance lives in the
     * container - which persists across requests inside a single test, unlike
     * real HTTP where every request gets a fresh process. Without this, a token
     * that authenticated once keeps working for the rest of the test even after
     * it is revoked or its guest is suspended, because the guard never
     * re-resolves it.
     *
     * This makes each call behave like a separate HTTP request. It does not
     * relax the assertion: the rejection still has to come from the auth layer.
     */
    private function asGuest(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    // ---- Identity --------------------------------------------------------

    public function test_registering_creates_a_master_guest_identity(): void
    {
        [$token, $guest] = $this->guestToken();

        $this->assertNotEmpty($token);
        $this->assertSame('Juan Dela Cruz', $guest->full_name);
        $this->assertSame('juan@example.com', $guest->email);
        // A guest is NOT a university user.
        $this->assertFalse(User::whereRaw('LOWER(email) = ?', ['juan@example.com'])->exists());
    }

    public function test_the_same_email_reuses_one_identity(): void
    {
        $this->guestToken();
        $this->guestToken(['full_name' => 'Juan D']);

        $this->assertSame(1, GuestParticipant::whereRaw('LOWER(email) = ?', ['juan@example.com'])->count());
    }

    public function test_an_email_belonging_to_a_university_account_is_refused(): void
    {
        $this->organizer('staff.g@mseuf.edu.ph');

        $this->postJson('/api/v1/guest/register', [
            'full_name' => 'Impostor', 'email' => 'staff.g@mseuf.edu.ph',
            'participant_type' => 'Other',
        ])->assertStatus(409);
    }

    // ---- Security --------------------------------------------------------

    public function test_guest_endpoints_reject_an_unauthenticated_request(): void
    {
        $this->getJson('/api/v1/guest/dashboard')->assertUnauthorized();
    }

    public function test_an_invalid_token_is_rejected(): void
    {
        $this->asGuest('not-a-real-token')->getJson('/api/v1/guest/dashboard')->assertUnauthorized();
    }

    /** Base64 was an encoding, never a credential. */
    public function test_a_forged_base64_token_is_rejected(): void
    {
        [, $guest] = $this->guestToken();

        $forged = base64_encode(json_encode([
            'guest_participant_id' => $guest->guest_participant_id, 'email' => $guest->email,
        ]));

        $this->asGuest($forged)->getJson('/api/v1/guest/dashboard')->assertUnauthorized();
    }

    public function test_the_removed_guest_access_endpoint_no_longer_exists(): void
    {
        $this->postJson('/api/v1/auth/guest-access', ['email' => 'juan@example.com', 'code' => 'x'])
            ->assertStatus(404);
    }

    public function test_a_revoked_token_is_rejected(): void
    {
        [$token] = $this->guestToken();

        $this->asGuest($token)->postJson('/api/v1/guest/logout')->assertNoContent();
        $this->asGuest($token)->getJson('/api/v1/guest/dashboard')->assertUnauthorized();
    }

    /** Identity comes from the token, so there is no id to tamper with. */
    public function test_one_guest_cannot_read_another_guests_profile(): void
    {
        [$tokenA] = $this->guestToken(['email' => 'a@example.com', 'full_name' => 'Guest A']);
        $this->guestToken(['email' => 'b@example.com', 'full_name' => 'Guest B']);

        $this->asGuest($tokenA)->getJson('/api/v1/guest/me')
            ->assertOk()->assertJsonPath('data.email', 'a@example.com');
    }

    public function test_a_guest_token_cannot_reach_organizer_endpoints(): void
    {
        [$token] = $this->guestToken();

        $this->asGuest($token)->getJson('/api/v1/users')->assertForbidden();
    }

    /** Suspension takes effect immediately, mid-session. */
    public function test_a_suspended_guest_is_refused(): void
    {
        [$token, $guest] = $this->guestToken();

        $this->asGuest($token)->getJson('/api/v1/guest/dashboard')->assertOk();

        $guest->update(['status' => 'Suspended']);

        $this->asGuest($token)->getJson('/api/v1/guest/dashboard')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'GUEST_SUSPENDED');
    }

    public function test_a_suspended_guest_cannot_open_a_new_session(): void
    {
        [, $guest] = $this->guestToken();
        $guest->update(['status' => 'Suspended']);

        $this->postJson('/api/v1/guest/register', [
            'full_name' => 'Juan Dela Cruz', 'email' => 'juan@example.com',
            'participant_type' => 'Other',
        ])->assertForbidden();
    }

    /** A university token is refused by TYPE, not by a missing column. */
    public function test_a_university_user_cannot_use_guest_endpoints(): void
    {
        $staff = $this->organizer('staff2.g@mseuf.edu.ph');

        $this->actingAs($staff, 'sanctum')->getJson('/api/v1/guest/dashboard')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'GUEST_ONLY');
    }

    /** A refused institutional email must leave no guest identity behind. */
    public function test_a_rejected_university_email_creates_no_guest_record(): void
    {
        $this->organizer('staff3.g@mseuf.edu.ph');
        $before = GuestParticipant::count();

        $this->postJson('/api/v1/guest/register', [
            'full_name' => 'Impostor', 'email' => 'staff3.g@mseuf.edu.ph',
            'participant_type' => 'Other',
        ])->assertStatus(409);

        $this->assertSame($before, GuestParticipant::count(),
            'Rejecting the email must happen before any identity is created.');
    }

    // ---- Visibility ------------------------------------------------------

    public function test_a_public_event_is_discoverable(): void
    {
        $o = $this->organizer(); $this->event($o);
        [$token] = $this->guestToken();

        $titles = array_column($this->asGuest($token)->getJson('/api/v1/guest/dashboard')
            ->assertOk()->json('data.upcoming'), 'title');

        $this->assertContains('Guest Event', $titles);
    }

    /** Internal stays hidden even when external participation is ON. */
    public function test_an_internal_event_is_hidden_from_guests(): void
    {
        $o = $this->organizer('own2.g@mseuf.edu.ph');
        $this->event($o, ['visibility_type' => 'Internal', 'allow_external_participants' => true]);
        [$token] = $this->guestToken();

        $data = $this->asGuest($token)->getJson('/api/v1/guest/dashboard')->assertOk()->json('data');
        $titles = array_merge(
            array_column($data['upcoming'], 'title'),
            array_column($data['ongoing'], 'title'),
            array_column($data['past'], 'title'));

        $this->assertNotContains('Guest Event', $titles);
    }

    public function test_an_invitation_only_event_is_hidden_unless_the_guest_is_linked(): void
    {
        $o = $this->organizer('own3.g@mseuf.edu.ph');
        $e = $this->event($o, ['visibility_type' => 'Invitation-Only']);
        [$token, $guest] = $this->guestToken();

        $titles = array_column($this->asGuest($token)->getJson('/api/v1/guest/dashboard')
            ->assertOk()->json('data.upcoming'), 'title');
        $this->assertNotContains('Guest Event', $titles);

        // The organizer admits them by creating the event-specific row.
        EventExternalParticipant::create([
            'event_id' => $e->event_id, 'guest_participant_id' => $guest->guest_participant_id,
            'full_name' => $guest->full_name, 'email' => $guest->email, 'added_by' => $o->user_id,
        ]);

        $titles = array_column($this->asGuest($token)->getJson('/api/v1/guest/dashboard')
            ->assertOk()->json('data.upcoming'), 'title');
        $this->assertContains('Guest Event', $titles);
    }

    // ---- External participation is a SEPARATE gate ------------------------

    public function test_a_public_event_with_external_participation_off_stays_visible_but_is_not_registerable(): void
    {
        $o = $this->organizer('own4.g@mseuf.edu.ph');
        $e = $this->event($o, ['allow_external_participants' => false]);
        [$token] = $this->guestToken();

        $upcoming = $this->asGuest($token)->getJson('/api/v1/guest/dashboard')
            ->assertOk()->json('data.upcoming');

        $row = collect($upcoming)->firstWhere('title', 'Guest Event');
        $this->assertNotNull($row, 'Visibility and participation are separate: it stays visible.');
        $this->assertNotNull($row['participation_blocked_reason']);

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")
            ->assertForbidden();
    }

    // ---- Registration ----------------------------------------------------

    public function test_a_guest_can_register_and_reuses_existing_architecture(): void
    {
        $o = $this->organizer('own5.g@mseuf.edu.ph');
        $e = $this->event($o);
        [$token, $guest] = $this->guestToken();

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")
            ->assertCreated()->assertJsonPath('data.registration_status', 'Registered');

        $link = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $guest->guest_participant_id)->first();

        $this->assertNotNull($link);
        $this->assertTrue(EventRegistration::where('event_id', $e->event_id)
            ->where('external_participant_id', $link->external_participant_id)->exists());
    }

    public function test_duplicate_registration_is_blocked(): void
    {
        $o = $this->organizer('own6.g@mseuf.edu.ph');
        $e = $this->event($o);
        [$token] = $this->guestToken();

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertStatus(409);

        $this->assertSame(1, EventRegistration::where('event_id', $e->event_id)->count());
    }

    public function test_one_guest_can_take_part_in_several_events(): void
    {
        $o = $this->organizer('own7.g@mseuf.edu.ph');
        $e1 = $this->event($o); $e2 = $this->event($o, ['title' => 'Second Event']);
        [$token, $guest] = $this->guestToken();

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e1->event_id}/register")->assertCreated();
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e2->event_id}/register")->assertCreated();

        // ONE master identity, two event-specific rows.
        $this->assertSame(1, GuestParticipant::where('email', $guest->email)->count());
        $this->assertSame(2, EventExternalParticipant::where(
            'guest_participant_id', $guest->guest_participant_id)->count());
    }

    // ---- Certificate: same service as university participants -------------

    public function test_a_guest_certificate_uses_the_configured_requirements(): void
    {
        $o = $this->organizer('own8.g@mseuf.edu.ph');
        // The event is still OPEN when the guest registers, then completes.
        //
        // Creating it as Completed and registering afterwards returned 403, and
        // correctly so: participationBlocker() refuses registration for an event
        // that has already finished. The rule is right - the fixture was
        // describing an impossible sequence. A real guest registers while the
        // event is open and collects the certificate after it ends.
        $e = $this->event($o, ['enable_certificates' => true]);
        [$token, $guest] = $this->guestToken();

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $e->update([
            'start_datetime' => now()->subDays(2),
            'end_datetime'   => now()->subDay(),
            'event_status'   => 'Completed',
        ]);
        $e->refresh();
        $link = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $guest->guest_participant_id)->first();

        EventCertificate::updateOrCreate(['event_id' => $e->event_id],
            ['require_registration' => false, 'require_attendance' => true, 'require_survey' => false]);

        // Registered but not attended: the default requirement is attendance.
        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}/certificate")
            ->assertOk()->assertJsonPath('data.eligible', false);

        $session = AttendanceSession::create([
            'event_id' => $e->event_id, 'session_name' => 'Main',
            'session_start' => $e->start_datetime, 'session_end' => $e->end_datetime,
            'session_status' => 'Closed', 'require_geofence' => false,
        ]);
        AttendanceRecord::create([
            'session_id' => $session->session_id,
            'external_participant_id' => $link->external_participant_id,
            'attendance_method' => 'Manual', 'attendance_status' => 'Present',
            'check_in_time' => now()->subDay(),
        ]);

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}/certificate")
            ->assertOk()->assertJsonPath('data.eligible', true);
    }

    public function test_a_guest_cannot_download_a_certificate_they_are_not_eligible_for(): void
    {
        $o = $this->organizer('own9.g@mseuf.edu.ph');
        $e = $this->event($o, ['enable_certificates' => true]);
        [$token] = $this->guestToken();

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}/certificate/download")
            ->assertForbidden();
    }

    /**
     * A guest with NO participation row must not inherit somebody else's.
     *
     * evaluate() narrows each check with when($id, ...), so calling it without
     * a participant left every clause unapplied and asked "has ANYONE
     * registered / attended / responded" - true the moment one other person
     * took part.
     */
    public function test_a_guest_who_never_took_part_is_not_eligible_off_another_participant(): void
    {
        $o = $this->organizer('own10.g@mseuf.edu.ph');
        $e = $this->event($o, ['enable_certificates' => true]);

        // Another guest registers and attends.
        [$tokenA, $guestA] = $this->guestToken(['email' => 'took.part@example.com']);
        $this->asGuest($tokenA)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        EventCertificate::updateOrCreate(['event_id' => $e->event_id],
            ['require_registration' => true, 'require_attendance' => false, 'require_survey' => false]);

        // A bystander who never registered.
        [$tokenB] = $this->guestToken(['email' => 'bystander@example.com']);

        $this->asGuest($tokenB)->getJson("/api/v1/guest/events/{$e->event_id}/certificate")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.missing', ['registration']);
    }

    /** The client is told WHAT is outstanding, so it never has to work it out. */
    public function test_certificate_eligibility_names_the_missing_requirements(): void
    {
        $o = $this->organizer('own11.g@mseuf.edu.ph');
        $e = $this->event($o, ['enable_certificates' => true]);
        [$token] = $this->guestToken();

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        EventCertificate::updateOrCreate(['event_id' => $e->event_id],
            ['require_registration' => true, 'require_attendance' => true, 'require_survey' => true]);

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}/certificate")
            ->assertOk()
            ->assertJsonPath('data.satisfied.registration', true)
            ->assertJsonPath('data.missing', ['attendance', 'survey']);
    }

    // ---- Email-first access ----------------------------------------------

    /** An address with no identity gets NO session - only an instruction. */
    public function test_access_reports_an_unknown_email_as_unregistered_and_issues_no_token(): void
    {
        $this->postJson('/api/v1/guest/access', ['email' => 'brand.new@example.com'])
            ->assertOk()
            ->assertJsonPath('data.registered', false)
            ->assertJsonMissingPath('data.token');

        $this->assertFalse(GuestParticipant::whereRaw('LOWER(email) = ?', ['brand.new@example.com'])->exists(),
            'A lookup must not create an identity.');
    }

    // ---- The one-time verification code -----------------------------------

    /**
     * THE CENTRAL SECURITY PROPERTY: knowing the address is not enough.
     *
     * Before this, /guest/access returned a working Sanctum token for any
     * address someone could guess.
     */
    public function test_email_alone_never_returns_a_session(): void
    {
        [, $guest] = $this->guestToken();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/guest/access', ['email' => 'JUAN@example.com'])
            ->assertOk()
            ->assertJsonPath('data.registered', true)
            ->assertJsonPath('data.verification_required', true)
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.guest');

        // No duplicate identity was created by the lookup either.
        $this->assertSame(1, GuestParticipant::whereRaw('LOWER(email) = ?', ['juan@example.com'])->count());
    }

    /** Registration does not short-circuit verification either. */
    public function test_registration_returns_a_challenge_rather_than_a_session(): void
    {
        $this->postJson('/api/v1/guest/register', [
            'full_name' => 'New Guest', 'email' => 'fresh@example.com',
            'participant_type' => 'Other',
        ])->assertCreated()
          ->assertJsonPath('data.verification_required', true)
          ->assertJsonMissingPath('data.token');
    }

    /** The raw code is never stored, so a database leak yields nothing usable. */
    public function test_only_a_hash_of_the_code_is_stored(): void
    {
        [, $guest] = $this->guestToken();
        $code = app(GuestAccessService::class)->issueVerificationCode($guest);

        $stored = $guest->fresh()->verification_code_hash;

        $this->assertNotSame($code, $stored);
        $this->assertSame(hash('sha256', $code), $stored);
    }

    public function test_a_correct_code_opens_a_session_for_that_guest(): void
    {
        [, $guest] = $this->guestToken();
        $token = $this->redeemCode($guest);

        $this->asGuest($token)->getJson('/api/v1/guest/me')
            ->assertOk()->assertJsonPath('data.guest_participant_id', $guest->guest_participant_id);
    }

    public function test_a_wrong_code_is_refused(): void
    {
        [, $guest] = $this->guestToken();
        app(GuestAccessService::class)->issueVerificationCode($guest);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/guest/verify', ['email' => $guest->email, 'code' => 'WRONGX'])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CODE');
    }

    /** SINGLE USE: the same code cannot open a second session. */
    public function test_a_code_cannot_be_used_twice(): void
    {
        [, $guest] = $this->guestToken();
        $code = app(GuestAccessService::class)->issueVerificationCode($guest);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/guest/verify', ['email' => $guest->email, 'code' => $code])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/guest/verify', ['email' => $guest->email, 'code' => $code])
            ->assertStatus(422)->assertJsonPath('error.code', 'NO_VERIFICATION_PENDING');
    }

    /** Issuing a new code invalidates the previous one. */
    public function test_issuing_a_new_code_invalidates_the_old_one(): void
    {
        [, $guest] = $this->guestToken();
        $svc = app(GuestAccessService::class);

        $first  = $svc->issueVerificationCode($guest);
        $second = $svc->issueVerificationCode($guest->fresh());

        $this->assertNotSame($first, $second);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/guest/verify', ['email' => $guest->email, 'code' => $first])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CODE');

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/guest/verify', ['email' => $guest->email, 'code' => $second])
            ->assertOk();
    }

    public function test_an_expired_code_is_refused(): void
    {
        [, $guest] = $this->guestToken();
        $code = app(GuestAccessService::class)->issueVerificationCode($guest);

        // Past the TTL the service itself declares.
        $this->travel(GuestAccessService::CODE_TTL_MINUTES + 1)->minutes();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/guest/verify', ['email' => $guest->email, 'code' => $code])
            ->assertStatus(422)->assertJsonPath('error.code', 'CODE_EXPIRED');

        $this->travelBack();
    }

    /** Guessing burns the code rather than being retryable indefinitely. */
    public function test_too_many_wrong_attempts_burn_the_code(): void
    {
        [, $guest] = $this->guestToken();
        $code = app(GuestAccessService::class)->issueVerificationCode($guest);

        for ($i = 0; $i < GuestAccessService::MAX_CODE_ATTEMPTS; $i++) {
            $this->app['auth']->forgetGuards();
            $this->postJson('/api/v1/guest/verify',
                ['email' => $guest->email, 'code' => 'BADXX' . $i])->assertStatus(422);
        }

        // Even the CORRECT code no longer works once the ceiling is reached.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/guest/verify', ['email' => $guest->email, 'code' => $code])
            ->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');
    }

    /** An unknown address gets the same refusal as a wrong code, not a hint. */
    public function test_verifying_an_unknown_email_does_not_reveal_whether_it_exists(): void
    {
        $this->postJson('/api/v1/guest/verify',
            ['email' => 'nobody@example.com', 'code' => 'ABC123'])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CODE');
    }

    /** The code is not echoed to the client outside local development. */
    public function test_the_raw_code_is_not_returned_in_a_non_local_environment(): void
    {
        $this->assertFalse(app()->environment('local'),
            'This test only means something when the environment is not local.');

        $this->postJson('/api/v1/guest/register', [
            'full_name' => 'Quiet Guest', 'email' => 'quiet@example.com',
            'participant_type' => 'Other',
        ])->assertCreated()->assertJsonMissingPath('data.dev_verification_code');
    }

    public function test_access_refuses_an_email_belonging_to_a_university_account(): void
    {
        $this->organizer('staff4.g@mseuf.edu.ph');

        $this->postJson('/api/v1/guest/access', ['email' => 'staff4.g@mseuf.edu.ph'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'USE_UNIVERSITY_LOGIN');
    }

    public function test_access_refuses_a_suspended_guest(): void
    {
        [, $guest] = $this->guestToken();
        $guest->update(['status' => 'Suspended']);

        $this->postJson('/api/v1/guest/access', ['email' => 'juan@example.com'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'GUEST_SUSPENDED');
    }

    // ---- Survey: the SAME architecture, reached as a guest -----------------

    /**
     * Builds an ended event the guest attended, with an open survey.
     *
     * @return array{0:string,1:\App\Models\Event,2:\App\Models\Survey}
     */
    private function attendedEventWithSurvey(string $ownerEmail, array $surveyOver = []): array
    {
        $o = $this->organizer($ownerEmail);
        $e = $this->event($o, ['enable_certificates' => true]);
        [$token, $guest] = $this->guestToken();

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $e->update([
            'start_datetime' => now()->subDays(2),
            'end_datetime'   => now()->subDay(),
            'event_status'   => 'Completed',
        ]);
        $e->refresh();

        $link = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $guest->guest_participant_id)->firstOrFail();

        $session = AttendanceSession::create([
            'event_id' => $e->event_id, 'session_name' => 'Main',
            'session_start' => $e->start_datetime, 'session_end' => $e->end_datetime,
            'session_status' => 'Closed', 'require_geofence' => false,
        ]);
        AttendanceRecord::create([
            'session_id' => $session->session_id,
            'external_participant_id' => $link->external_participant_id,
            'attendance_method' => 'Manual', 'attendance_status' => 'Present',
            'check_in_time' => now()->subDay(),
        ]);

        $survey = Survey::create(array_merge([
            'event_id' => $e->event_id, 'title' => 'Event Evaluation',
            'opening_datetime' => now()->subDay(), 'closing_datetime' => now()->addDays(7),
            'anonymous_mode' => false, 'survey_status' => 'Open',
        ], $surveyOver));

        SurveyQuestion::create([
            'survey_id' => $survey->survey_id, 'question_text' => 'How was it?',
            'question_type' => 'Rating', 'rating_scale' => 5,
            'is_required' => true, 'display_order' => 1, 'category_order' => 0,
        ]);

        return [$token, $e, $survey];
    }

    public function test_a_guest_can_answer_the_events_survey_through_the_existing_architecture(): void
    {
        [$token, , $survey] = $this->attendedEventWithSurvey('own12.g@mseuf.edu.ph');

        $form = $this->asGuest($token)->getJson("/api/v1/guest/surveys/{$survey->survey_id}")
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.already_submitted', false)
            ->json('data');

        $questionId = $form['questions'][0]['question_id'];

        $this->asGuest($token)->postJson("/api/v1/guest/surveys/{$survey->survey_id}/submit", [
            'answers' => [['question_id' => $questionId, 'rating_value' => 5]],
        ])->assertCreated();

        // ONE submissions table, keyed by the event-specific participation row.
        $this->assertSame(1, SurveySubmission::where('survey_id', $survey->survey_id)
            ->whereNotNull('external_participant_id')->count());

        $this->asGuest($token)->getJson("/api/v1/guest/surveys/{$survey->survey_id}")
            ->assertOk()->assertJsonPath('data.already_submitted', true);
    }

    public function test_a_guest_cannot_answer_the_same_survey_twice(): void
    {
        [$token, , $survey] = $this->attendedEventWithSurvey('own13.g@mseuf.edu.ph');

        $questionId = SurveyQuestion::where('survey_id', $survey->survey_id)->value('question_id');
        $payload = ['answers' => [['question_id' => $questionId, 'rating_value' => 4]]];

        $this->asGuest($token)->postJson("/api/v1/guest/surveys/{$survey->survey_id}/submit", $payload)
            ->assertCreated();
        $this->asGuest($token)->postJson("/api/v1/guest/surveys/{$survey->survey_id}/submit", $payload)
            ->assertStatus(409);
    }

    /** A guest who never took part in the event cannot reach its survey. */
    public function test_a_guest_who_did_not_take_part_cannot_open_the_survey(): void
    {
        [, , $survey] = $this->attendedEventWithSurvey('own14.g@mseuf.edu.ph');

        [$outsider] = $this->guestToken(['email' => 'outsider@example.com']);

        $this->asGuest($outsider)->getJson("/api/v1/guest/surveys/{$survey->survey_id}")
            ->assertForbidden()->assertJsonPath('error.code', 'NOT_A_PARTICIPANT');

        $questionId = SurveyQuestion::where('survey_id', $survey->survey_id)->value('question_id');
        $this->asGuest($outsider)->postJson("/api/v1/guest/surveys/{$survey->survey_id}/submit", [
            'answers' => [['question_id' => $questionId, 'rating_value' => 3]],
        ])->assertForbidden();
    }

    /** A guest response to an anonymous survey is as unattributable as any other. */
    public function test_an_anonymous_survey_stores_no_link_to_the_guest(): void
    {
        [$token, , $survey] = $this->attendedEventWithSurvey('own15.g@mseuf.edu.ph',
            ['anonymous_mode' => true]);

        $questionId = SurveyQuestion::where('survey_id', $survey->survey_id)->value('question_id');

        $this->asGuest($token)->postJson("/api/v1/guest/surveys/{$survey->survey_id}/submit", [
            'answers' => [['question_id' => $questionId, 'rating_value' => 5]],
        ])->assertCreated();

        $this->assertSame(0, SurveyAnswer::where('survey_id', $survey->survey_id)
            ->whereNotNull('submission_id')->count(),
            'An anonymous answer must carry no submission link at all.');
    }

    /** The dashboard hands the client the decisions, rather than the inputs. */
    public function test_a_past_event_carries_its_survey_and_certificate_state(): void
    {
        [$token, $event, $survey] = $this->attendedEventWithSurvey('own16.g@mseuf.edu.ph');

        EventCertificate::updateOrCreate(['event_id' => $event->event_id],
            ['require_registration' => false, 'require_attendance' => true, 'require_survey' => true]);

        $past = $this->asGuest($token)->getJson('/api/v1/guest/dashboard')
            ->assertOk()->json('data.past');

        $row = collect($past)->firstWhere('event_id', $event->event_id);

        $this->assertNotNull($row);
        $this->assertSame($survey->survey_id, $row['survey']['survey_id']);
        $this->assertTrue($row['survey']['eligible']);
        $this->assertFalse($row['survey']['already_submitted']);
        $this->assertTrue($row['certificate']['satisfied']['attendance']);
        $this->assertSame(['survey'], $row['certificate']['missing']);
    }

    // ---- Discovery vs participation, as two separate lists -----------------

    /**
     * PUBLIC + EXTERNAL ON: discoverable, joinable, and in both lists.
     */
    public function test_public_with_external_on_appears_on_the_calendar_and_in_events(): void
    {
        $o = $this->organizer('disc1.g@mseuf.edu.ph');
        $e = $this->event($o, ['allow_external_participants' => true]);
        [$token] = $this->guestToken();

        $cal = $this->asGuest($token)->getJson('/api/v1/guest/calendar?from='
            . now()->subMonth()->toIso8601String() . '&to=' . now()->addMonths(2)->toIso8601String())
            ->assertOk()->json('data.events');

        $row = collect($cal)->firstWhere('event_id', $e->event_id);
        $this->assertNotNull($row, 'A public event must be discoverable.');
        $this->assertTrue($row['can_participate']);

        $upcoming = $this->asGuest($token)->getJson('/api/v1/guest/events')
            ->assertOk()->json('data.upcoming');
        $this->assertContains($e->event_id, array_column($upcoming, 'event_id'));
    }

    /**
     * PUBLIC + EXTERNAL OFF: still discoverable and still openable, but NOT a
     * joinable event.
     *
     * This is the distinction the whole guest model rests on. Hiding the event
     * would make a public university event invisible to the public; listing it
     * as joinable would offer a registration the organizer switched off.
     */
    public function test_public_with_external_off_is_discoverable_but_not_joinable(): void
    {
        $o = $this->organizer('disc2.g@mseuf.edu.ph');
        $e = $this->event($o, ['allow_external_participants' => false]);
        [$token] = $this->guestToken();

        // On the calendar, flagged as not joinable.
        $cal = $this->asGuest($token)->getJson('/api/v1/guest/calendar?from='
            . now()->subMonth()->toIso8601String() . '&to=' . now()->addMonths(2)->toIso8601String())
            ->assertOk()->json('data.events');

        $row = collect($cal)->firstWhere('event_id', $e->event_id);
        $this->assertNotNull($row, 'A public event stays discoverable when external participation is off.');
        $this->assertFalse($row['can_participate']);

        // Absent from the joinable Events list.
        $events = $this->asGuest($token)->getJson('/api/v1/guest/events')->assertOk()->json('data');
        $allIds = array_merge(
            array_column($events['ongoing'], 'event_id'),
            array_column($events['upcoming'], 'event_id'),
            array_column($events['past'], 'event_id'));
        $this->assertNotContains($e->event_id, $allIds,
            'An event the guest cannot join must not be listed as joinable.');

        // Details still open, and say why registration is unavailable.
        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}")
            ->assertOk()
            ->assertJsonPath('data.can_participate', false)
            ->assertJsonPath('data.event_id', $e->event_id);

        // And registering is still refused by the server.
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")
            ->assertForbidden();
    }

    /** INTERNAL: absent from every guest surface, and not openable. */
    public function test_an_internal_event_is_absent_from_calendar_events_and_details(): void
    {
        $o = $this->organizer('disc3.g@mseuf.edu.ph');
        $e = $this->event($o, ['visibility_type' => 'Internal',
                               'allow_external_participants' => true]);
        [$token] = $this->guestToken();

        $cal = $this->asGuest($token)->getJson('/api/v1/guest/calendar?from='
            . now()->subMonth()->toIso8601String() . '&to=' . now()->addMonths(2)->toIso8601String())
            ->assertOk()->json('data.events');
        $this->assertNotContains($e->event_id, array_column($cal, 'event_id'));

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}")
            ->assertForbidden()->assertJsonPath('error.code', 'EVENT_NOT_AVAILABLE');
    }

    /** INVITE ONLY: hidden until the organizer admits the guest, then visible. */
    public function test_an_invitation_only_event_opens_only_once_the_guest_is_admitted(): void
    {
        $o = $this->organizer('disc4.g@mseuf.edu.ph');
        $e = $this->event($o, ['visibility_type' => 'Invitation-Only']);
        [$token, $guest] = $this->guestToken();

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}")
            ->assertForbidden();

        EventExternalParticipant::create([
            'event_id' => $e->event_id, 'guest_participant_id' => $guest->guest_participant_id,
            'full_name' => $guest->full_name, 'email' => $guest->email, 'added_by' => $o->user_id,
        ]);

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}")
            ->assertOk()->assertJsonPath('data.event_id', $e->event_id);
    }

    /** Event details carry no organizer surface at all. */
    public function test_event_details_expose_no_organizer_controls(): void
    {
        $o = $this->organizer('disc5.g@mseuf.edu.ph');
        $e = $this->event($o);
        [$token] = $this->guestToken();

        $data = $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}")
            ->assertOk()->json('data');

        foreach (['collaborators','departments','target_classifications','budget',
                  'registered_count','attachments','can_edit','organizer_id'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $data,
                "Guest event details must not carry '{$forbidden}'.");
        }
    }

    /** An event a guest already joined stays in their list if the flag flips. */
    public function test_an_already_registered_event_remains_listed_if_external_is_switched_off(): void
    {
        $o = $this->organizer('disc6.g@mseuf.edu.ph');
        $e = $this->event($o);
        [$token] = $this->guestToken();

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")
            ->assertCreated();

        $e->update(['allow_external_participants' => false]);

        $upcoming = $this->asGuest($token)->getJson('/api/v1/guest/events')
            ->assertOk()->json('data.upcoming');

        $this->assertContains($e->event_id, array_column($upcoming, 'event_id'),
            'Withdrawing the option to join must not erase a commitment already made.');
    }

    // ---- The derived guest notification feed -------------------------------

    /**
     * A guest cannot own a notifications row - notifications.user_id is NOT
     * NULL and foreign-keyed to users - so the feed is derived from their own
     * participation state. It must still speak the SAME vocabulary the stored
     * feed uses, because the same client list renders both.
     */
    public function test_the_guest_feed_reports_their_own_registration(): void
    {
        $o = $this->organizer('notif1.g@mseuf.edu.ph');
        $e = $this->event($o);
        [$token] = $this->guestToken();

        // Nothing to say before they join.
        $this->asGuest($token)->getJson('/api/v1/guest/notifications')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")
            ->assertCreated();

        $feed = $this->asGuest($token)->getJson('/api/v1/guest/notifications')
            ->assertOk()->json('data');

        $this->assertNotEmpty($feed);

        $titles = array_column($feed, 'title');
        $this->assertContains('Registration confirmed', $titles);

        // The shape the shared notification list renders.
        foreach ($feed as $item) {
            foreach (['notification_id','notification_type','title','message',
                      'related_event_id','created_at','read_at'] as $key) {
                $this->assertArrayHasKey($key, $item);
            }
            $this->assertContains($item['notification_type'],
                ['Invitation','Reminder','Announcement','Attendance','Survey','System'],
                'A derived item must use an existing notification_type.');
        }
    }

    /** The feed says nothing about events the guest never joined. */
    public function test_the_guest_feed_is_limited_to_their_own_participation(): void
    {
        $o = $this->organizer('notif2.g@mseuf.edu.ph');
        $e = $this->event($o);

        // Another guest registers; ours does not.
        [$other] = $this->guestToken(['email' => 'joined@example.com']);
        $this->asGuest($other)->postJson("/api/v1/guest/events/{$e->event_id}/register")
            ->assertCreated();

        [$mine] = $this->guestToken(['email' => 'bystander2@example.com']);

        $this->asGuest($mine)->getJson('/api/v1/guest/notifications')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    /** A past event with an open survey surfaces it. */
    public function test_the_guest_feed_announces_an_available_survey(): void
    {
        [$token, $event] = $this->attendedEventWithSurvey('notif3.g@mseuf.edu.ph');

        $feed = $this->asGuest($token)->getJson('/api/v1/guest/notifications')
            ->assertOk()->json('data');

        $types = array_column($feed, 'notification_type');
        $this->assertContains('Survey', $types);

        $survey = collect($feed)->firstWhere('notification_type', 'Survey');
        $this->assertSame($event->event_id, $survey['related_event_id']);
    }

    // ---- Attendance: the SAME service the participant uses ------------------

    /** An open, on-ground attendance session the guest could check in to. */
    private function openSession(Event $event): AttendanceSession
    {
        return AttendanceSession::create([
            'event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => now()->subMinutes(5), 'session_end' => now()->addHours(3),
            'grace_minutes' => 15, 'require_geofence' => false,
            'qr_rotation_seconds' => 60, 'session_status' => 'Open',
        ]);
    }

    /**
     * A guest checks in by scanning the organizer's rotating QR, exactly as a
     * university participant does, and the record lands in attendance_records
     * against their event participation row.
     */
    public function test_a_guest_can_check_in_with_the_organizers_qr(): void
    {
        $o = $this->organizer('att1.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        [$token, $guest] = $this->guestToken();

        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")
            ->assertCreated();

        $session = $this->openSession($e);
        $qr = app(QrTokenService::class)->currentToken($session);

        $this->asGuest($token)->postJson('/api/v1/guest/attendance/check-in', [
            'session_id' => $session->session_id, 'token_value' => $qr->token_value,
        ])->assertOk();

        $link = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $guest->guest_participant_id)->firstOrFail();

        $record = AttendanceRecord::where('session_id', $session->session_id)
            ->where('external_participant_id', $link->external_participant_id)->first();

        $this->assertNotNull($record, 'The guest must get an ordinary attendance record.');
        $this->assertContains($record->attendance_status, ['Present', 'Late']);
        // Written against the guest's participation row, never a user row.
        $this->assertNull($record->user_id);
    }

    /** No QR, no check-in. The guest cannot simply declare attendance. */
    public function test_a_guest_cannot_check_in_without_a_code(): void
    {
        $o = $this->organizer('att2.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        [$token] = $this->guestToken();
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $session = $this->openSession($e);

        $this->asGuest($token)->postJson('/api/v1/guest/attendance/check-in',
            ['session_id' => $session->session_id])
            ->assertStatus(422)->assertJsonPath('error.code', 'QR_REQUIRED');
    }

    /** A stale code is refused by the same rotation rule participants face. */
    public function test_a_guest_check_in_is_refused_with_an_invalid_code(): void
    {
        $o = $this->organizer('att3.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        [$token] = $this->guestToken();
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $session = $this->openSession($e);

        $this->asGuest($token)->postJson('/api/v1/guest/attendance/check-in', [
            'session_id' => $session->session_id, 'token_value' => 'not-the-current-token',
        ])->assertStatus(400)->assertJsonPath('error.code', 'QR_EXPIRED');
    }

    /** Participation rules still gate attendance, not just registration. */
    public function test_a_guest_cannot_check_in_when_external_participation_is_off(): void
    {
        $o = $this->organizer('att4.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'allow_external_participants' => false,
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        [$token] = $this->guestToken();

        $session = $this->openSession($e);
        $qr = app(QrTokenService::class)->currentToken($session);

        $this->asGuest($token)->postJson('/api/v1/guest/attendance/check-in', [
            'session_id' => $session->session_id, 'token_value' => $qr->token_value,
        ])->assertForbidden()->assertJsonPath('error.code', 'PARTICIPATION_NOT_ALLOWED');
    }

    /** The session list reports the guest's OWN record and nobody else's. */
    public function test_the_session_list_carries_only_the_guests_own_attendance(): void
    {
        $o = $this->organizer('att5.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        $session = $this->openSession($e);

        // Another guest checks in.
        [$otherToken] = $this->guestToken(['email' => 'other.att@example.com']);
        $this->asGuest($otherToken)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();
        $qr = app(QrTokenService::class)->currentToken($session);
        $this->asGuest($otherToken)->postJson('/api/v1/guest/attendance/check-in', [
            'session_id' => $session->session_id, 'token_value' => $qr->token_value,
        ])->assertOk();

        // Ours has not.
        [$mine] = $this->guestToken(['email' => 'mine.att@example.com']);
        $this->asGuest($mine)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $rows = $this->asGuest($mine)->getJson("/api/v1/guest/events/{$e->event_id}/sessions")
            ->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['my_attendance'],
            'One guest must never see another guest\'s attendance.');
    }

    /**
     * THE SESSION LIST MUST REPORT require_checkout.
     *
     * The guest attendance screen is the participant's own component, and it
     * offers Check out only where the SESSION asks for one. This field was
     * missing from the guest payload while the university endpoint returned the
     * whole model, so the control never rendered and a guest could check in but
     * not out. The capability existed; the fact was not being reported.
     */
    public function test_the_guest_session_list_reports_whether_a_check_out_is_required(): void
    {
        $o = $this->organizer('att6.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);

        $session = $this->openSession($e);
        $session->forceFill(['require_checkout' => true])->save();

        [$token] = $this->guestToken();
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}/sessions")
            ->assertOk()
            ->assertJsonPath('data.0.require_checkout', true);
    }

    /**
     * A GUEST CHECKS OUT THROUGH THE EXISTING SERVICE.
     *
     * Same route shape, same AttendanceService::checkOut(), same record - the
     * only difference is that the record is keyed to the guest's participation
     * row rather than a user. No second attendance system.
     */
    public function test_a_guest_can_check_out_of_a_session_they_checked_into(): void
    {
        $o = $this->organizer('att7.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);

        $session = $this->openSession($e);
        $session->forceFill(['require_checkout' => true])->save();

        [$token, $guest] = $this->guestToken();
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $qr = app(QrTokenService::class)->currentToken($session);
        $this->asGuest($token)->postJson('/api/v1/guest/attendance/check-in', [
            'session_id' => $session->session_id, 'token_value' => $qr->token_value,
        ])->assertOk();

        $this->asGuest($token)->postJson('/api/v1/guest/attendance/check-out', [
            'session_id' => $session->session_id,
        ])->assertOk();

        $link = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $guest->guest_participant_id)->firstOrFail();

        $record = AttendanceRecord::where('session_id', $session->session_id)
            ->where('external_participant_id', $link->external_participant_id)->firstOrFail();

        $this->assertNotNull($record->check_out_time,
            'Checking out must record the time on the guest\'s own attendance record.');
        // The record stays keyed to the participation row, never a user.
        $this->assertNull($record->user_id);

        // And the session list now reports it, so the screen can state the fact
        // instead of offering the action a second time.
        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}/sessions")
            ->assertOk()
            ->assertJsonPath('data.0.my_attendance.check_out_time', fn ($v) => $v !== null);

        // ONE-TIME, ENFORCED BY THE SERVER. Hiding the button is a courtesy;
        // this is the rule, and it applies to a guest exactly as it does to a
        // university participant.
        $this->asGuest($token)->postJson('/api/v1/guest/attendance/check-out', [
            'session_id' => $session->session_id,
        ])->assertStatus(409)->assertJsonPath('error.code', 'ALREADY_CHECKED_OUT');
    }

    /**
     * THE GUEST TOKEN MUST NOT INHERIT THE UNIVERSITY ACCESS-TOKEN EXPIRY.
     *
     * sanctum.expiration is 15 MINUTES, which is right for a university access
     * token because that client renews it against our own rotating refresh
     * table. A guest has no refresh token and no refresh route, so inheriting
     * that default ended a guest session a quarter of an hour after verifying
     * and the app was left holding a dead token - the profile went blank and
     * the only way back was another one-time code by email.
     *
     * The token therefore carries an EXPLICIT expiry. This asserts it is set,
     * that it is the configured guest lifetime rather than the sanctum default,
     * and that the session is still bounded.
     */
    public function test_a_guest_token_carries_its_own_expiry_not_the_sanctum_default(): void
    {
        config(['eunify.guest_session_hours' => 12, 'sanctum.expiration' => 15]);

        [, $guest] = $this->guestToken(['email' => 'expiry.guest@example.com']);

        $token = $guest->tokens()->latest('id')->firstOrFail();

        $this->assertNotNull($token->expires_at,
            'A guest token must carry its own expiry, or Sanctum applies the 15-minute default.');

        // Comfortably past the 15-minute default, and still bounded.
        $this->assertTrue($token->expires_at->greaterThan(now()->addHours(11)),
            'The guest session must last the configured lifetime, not 15 minutes.');
        $this->assertTrue($token->expires_at->lessThan(now()->addHours(13)),
            'The guest session must remain bounded.');
    }

    /** The configured lifetime is what is applied, so it can be tuned per deployment. */
    public function test_the_guest_session_lifetime_is_configurable(): void
    {
        config(['eunify.guest_session_hours' => 3]);

        [, $guest] = $this->guestToken(['email' => 'shortlived.guest@example.com']);

        $token = $guest->tokens()->latest('id')->firstOrFail();

        $this->assertTrue($token->expires_at->between(now()->addHours(2), now()->addHours(4)));
    }

    /**
     * SIGNING OUT MUST ACTUALLY END THE SESSION.
     *
     * Not merely navigate away: the old token must stop working. This drives a
     * real request through the guest routes afterwards rather than inspecting
     * the table, so it fails if the token survives for any reason.
     */
    public function test_signing_out_revokes_the_token_so_it_cannot_be_reused(): void
    {
        [$token] = $this->guestToken(['email' => 'signout.guest@example.com']);

        // The session works before signing out.
        $this->asGuest($token)->getJson('/api/v1/guest/me')->assertOk();

        $this->asGuest($token)->postJson('/api/v1/guest/logout')->assertNoContent();

        // And is refused afterwards, with the SAME token.
        $this->asGuest($token)->getJson('/api/v1/guest/me')->assertUnauthorized();
        $this->asGuest($token)->getJson('/api/v1/guest/events')->assertUnauthorized();
    }

    /**
     * Verification returns the profile alongside the token, so a client never
     * has to hold a session without the identity that came with it.
     */
    public function test_verification_returns_the_profile_with_the_token(): void
    {
        $email = 'profilepayload@example.com';
        $this->postJson('/api/v1/guest/register', [
            'full_name' => 'Ana Reyes', 'email' => $email,
            'organization' => 'ABC Company', 'participant_type' => 'Industry Partner',
        ])->assertCreated();

        $guest = GuestParticipant::whereRaw('LOWER(email) = ?', [strtolower($email)])->firstOrFail();
        $code  = app(GuestAccessService::class)->issueVerificationCode($guest);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/guest/verify', ['email' => $email, 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.guest.full_name', 'Ana Reyes')
            ->assertJsonPath('data.guest.email', $email)
            ->assertJsonStructure(['data' => ['token', 'expires_at',
                'guest' => ['guest_participant_id','full_name','email',
                            'contact_number','organization','participant_type']]]);
    }

    /**
     * THE GUEST LISTING REPORTS THE GUEST'S OWN ATTENDANCE.
     *
     * The event card needs to say ATTENDED or NOT ATTENDED, and it must read a
     * fact rather than infer one from the event being over. `my_attended` is
     * that fact, under the same field name and the same Present/Late rule the
     * university listing uses, so the shared status resolver reads one concept.
     */
    public function test_the_guest_listing_reports_the_guests_own_attendance(): void
    {
        $o = $this->organizer('att8.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        $session = $this->openSession($e);

        [$token] = $this->guestToken(['email' => 'attended.guest@example.com']);
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        // Before checking in: attendance applies, but none is recorded.
        $this->asGuest($token)->getJson('/api/v1/guest/events')->assertOk()
            ->assertJsonPath('data.ongoing.0.my_attended', false);

        $qr = app(QrTokenService::class)->currentToken($session);
        $this->asGuest($token)->postJson('/api/v1/guest/attendance/check-in', [
            'session_id' => $session->session_id, 'token_value' => $qr->token_value,
        ])->assertOk();

        $this->asGuest($token)->getJson('/api/v1/guest/events')->assertOk()
            ->assertJsonPath('data.ongoing.0.my_attended', true);
    }

    /** An event that takes no attendance reports null, never a false accusation. */
    public function test_my_attended_is_null_where_attendance_does_not_apply(): void
    {
        $o = $this->organizer('att9.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'enable_attendance' => false,
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);

        [$token] = $this->guestToken(['email' => 'noattend.guest@example.com']);
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $this->asGuest($token)->getJson('/api/v1/guest/events')->assertOk()
            ->assertJsonPath('data.ongoing.0.my_attended', null);
    }

    /**
     * ONE GUEST'S ATTENDANCE IS NEVER ANOTHER'S.
     *
     * The query is keyed on the participation row derived from the caller's own
     * token, so a guest who did not attend reads false even while another guest
     * at the same session reads true.
     */
    public function test_my_attended_never_reports_another_participants_record(): void
    {
        $o = $this->organizer('att10.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        $session = $this->openSession($e);

        // Guest A attends.
        [$tokenA] = $this->guestToken(['email' => 'present.guest@example.com']);
        $this->asGuest($tokenA)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();
        $qr = app(QrTokenService::class)->currentToken($session);
        $this->asGuest($tokenA)->postJson('/api/v1/guest/attendance/check-in', [
            'session_id' => $session->session_id, 'token_value' => $qr->token_value,
        ])->assertOk();

        // Guest B does not.
        [$tokenB] = $this->guestToken(['email' => 'absent.guest@example.com']);
        $this->asGuest($tokenB)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $this->asGuest($tokenA)->getJson('/api/v1/guest/events')->assertOk()
            ->assertJsonPath('data.ongoing.0.my_attended', true);

        $this->asGuest($tokenB)->getJson('/api/v1/guest/events')->assertOk()
            ->assertJsonPath('data.ongoing.0.my_attended', false,
                'A guest must never read another guest\'s attendance.');
    }

    /**
     * MULTI-SESSION: THE CARD AND THE DETAILS SCREEN READ THE SAME RECORDS.
     *
     * Present at the first session, Absent at the second, on an event whose end
     * time has passed while its stored status still says Ongoing. The overall
     * answer the card renders is ATTENDED (a qualifying record exists), and the
     * per-session rows the details screen renders report BOTH sessions as they
     * were recorded - not the latest row standing in for the whole event, which
     * is what used to make Details say "Absent" beneath an ATTENDED card.
     */
    public function test_multi_session_guest_attendance_is_reported_per_session_and_overall(): void
    {
        $o = $this->organizer('att12.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status'   => 'Ongoing',
                               'start_datetime' => now()->subHours(6),
                               'end_datetime'   => now()->subHour()]);

        $first = AttendanceSession::create([
            'event_id' => $e->event_id, 'session_name' => 'Morning',
            'session_start' => now()->subHours(5), 'session_end' => now()->subHours(4),
            'grace_minutes' => 15, 'require_geofence' => false,
            'qr_rotation_seconds' => 60, 'session_status' => 'Closed',
        ]);
        $second = AttendanceSession::create([
            'event_id' => $e->event_id, 'session_name' => 'Afternoon',
            'session_start' => now()->subHours(3), 'session_end' => now()->subHours(2),
            'grace_minutes' => 15, 'require_geofence' => false,
            'qr_rotation_seconds' => 60, 'session_status' => 'Closed',
        ]);

        [$token, $guest] = $this->guestToken(['email' => 'multi.guest@example.com']);
        $this->asGuest($token)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $link = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $guest->guest_participant_id)->firstOrFail();

        // Both sessions are over, so the records are written as the organizer's
        // processing would leave them; the Absent row is the NEWER one.
        AttendanceRecord::create(['session_id' => $first->session_id,
            'external_participant_id' => $link->external_participant_id,
            'attendance_method' => 'QR', 'attendance_status' => 'Present',
            'check_in_time' => now()->subHours(5)]);
        AttendanceRecord::create(['session_id' => $second->session_id,
            'external_participant_id' => $link->external_participant_id,
            'attendance_method' => 'Manual', 'attendance_status' => 'Absent']);

        // CARD: the listing files it as past by its end time and says attended.
        $this->asGuest($token)->getJson('/api/v1/guest/events')->assertOk()
            ->assertJsonPath('data.past.0.event_id', $e->event_id)
            ->assertJsonPath('data.past.0.my_attended', true);

        // DETAILS header data agrees with the card.
        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}")->assertOk()
            ->assertJsonPath('data.my_attended', true);

        // DETAILS attendance section: each session as recorded, in order.
        $this->asGuest($token)->getJson("/api/v1/guest/events/{$e->event_id}/sessions")->assertOk()
            ->assertJsonPath('data.0.session_name', 'Morning')
            ->assertJsonPath('data.0.my_attendance.status', 'Present')
            ->assertJsonPath('data.1.session_name', 'Afternoon')
            ->assertJsonPath('data.1.my_attendance.status', 'Absent');
    }

    /**
     * THE PARTICIPANT CARD AND THE GUEST CARD RECEIVE THE SAME CERTIFICATE STATE.
     *
     * Both listings carry `certificate`, CertificateService::evaluate() for the
     * viewer alone. The web guest card simply never rendered it, so an eligible
     * guest saw ATTENDED with no "Certificate ready" beside it. These pin the
     * server half of that: equal answers for equal participation, and each
     * guest judged only on their own participation row.
     */
    public function test_participant_and_guest_listings_carry_the_same_certificate_state(): void
    {
        $o = $this->organizer('cert1.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing', 'enable_certificates' => true,
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        // Attendance only - the default requirement, stated explicitly.
        EventCertificate::updateOrCreate(['event_id' => $e->event_id],
            ['require_registration' => false, 'require_attendance' => true, 'require_survey' => false]);
        $session = $this->openSession($e);

        // An internal participant who attended.
        $student = User::create([
            'first_name' => 'S', 'last_name' => 'Tudent', 'email' => 'cert1.student@mseuf.edu.ph',
            'student_number' => 'S' . substr(md5('cert1'), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Student', 'account_status' => 'Active',
        ]);
        $student->roles()->attach(Role::firstOrCreate(['role_name' => 'Participant'])->role_id,
            ['assigned_at' => now()]);
        AttendanceRecord::create(['session_id' => $session->session_id, 'user_id' => $student->user_id,
            'attendance_method' => 'QR', 'attendance_status' => 'Present', 'check_in_time' => now()]);

        // Guest A attended; guest B registered and did not.
        [$tokenA, $guestA] = $this->guestToken(['email' => 'cert.a@example.com']);
        $this->asGuest($tokenA)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();
        $linkA = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $guestA->guest_participant_id)->firstOrFail();
        AttendanceRecord::create(['session_id' => $session->session_id,
            'external_participant_id' => $linkA->external_participant_id,
            'attendance_method' => 'QR', 'attendance_status' => 'Present', 'check_in_time' => now()]);

        [$tokenB] = $this->guestToken(['email' => 'cert.b@example.com']);
        $this->asGuest($tokenB)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        // A. The eligible internal participant's card data.
        $this->app['auth']->forgetGuards();
        $row = collect($this->actingAs($student, 'sanctum')
            ->getJson('/api/v1/events?scope=participant&tab=ongoing')
            ->assertOk()->json('data'))->firstWhere('event_id', $e->event_id);
        $this->assertNotNull($row, 'The participant must see the event in their listing.');
        $this->assertTrue($row['certificate']['enabled']);
        $this->assertTrue($row['certificate']['eligible']);

        // B. The eligible guest receives the SAME answer, in the same shape.
        $guestRow = $this->asGuest($tokenA)->getJson('/api/v1/guest/events')
            ->assertOk()->json('data.ongoing.0');
        $this->assertSame($e->event_id, $guestRow['event_id']);
        $this->assertTrue($guestRow['certificate']['enabled']);
        $this->assertTrue($guestRow['certificate']['eligible']);
        $this->assertSame([], $guestRow['certificate']['missing']);
        $this->assertSame(array_keys($row['certificate']), array_keys($guestRow['certificate']),
            'Both cards must receive the same certificate shape.');

        // D/E. Guest B is judged on their own row, never on guest A's.
        $this->asGuest($tokenB)->getJson('/api/v1/guest/events')->assertOk()
            ->assertJsonPath('data.ongoing.0.event_id', $e->event_id)
            ->assertJsonPath('data.ongoing.0.certificate.eligible', false)
            ->assertJsonPath('data.ongoing.0.certificate.missing', ['attendance']);
    }

    /**
     * A GUEST WHO NEVER JOINED IS NEVER SHOWN "CERTIFICATE READY".
     *
     * downloadCertificate() refuses a guest with no participation row. On an
     * event whose certificate configuration holds no requirement, evaluate()
     * finds nothing missing, so the card would have promised a certificate the
     * download then refuses. The card state now gives the download's answer.
     */
    public function test_a_guest_with_no_participation_is_not_reported_certificate_eligible(): void
    {
        $o = $this->organizer('cert2.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing', 'enable_certificates' => true,
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        // Written directly: the API refuses to save a configuration with no
        // requirement, but stored data must still never produce a false ready.
        EventCertificate::updateOrCreate(['event_id' => $e->event_id],
            ['require_registration' => false, 'require_attendance' => false, 'require_survey' => false]);

        [$token] = $this->guestToken(['email' => 'cert.none@example.com']);

        $this->asGuest($token)->getJson('/api/v1/guest/events')->assertOk()
            ->assertJsonPath('data.ongoing.0.event_id', $e->event_id)
            ->assertJsonPath('data.ongoing.0.certificate.enabled', true)
            ->assertJsonPath('data.ongoing.0.certificate.eligible', false);

        // And the download agrees, as it always did.
        $this->asGuest($token)->get("/api/v1/guest/events/{$e->event_id}/certificate/download")
            ->assertStatus(403);
    }

    /**
     * THE CHECK-IN REQUEST CARRIES NO PARTICIPANT IDENTIFIER.
     *
     * The mobile guest now reaches the same participant-side scanner the
     * internal participant uses, so this pins the property that makes sharing it
     * safe: the endpoint resolves the guest from the token and ignores anything
     * the client tries to name. Sending another participant's ids records
     * attendance for the CALLER, not for them.
     */
    public function test_guest_check_in_ignores_any_identity_the_client_supplies(): void
    {
        $o = $this->organizer('att11.g@mseuf.edu.ph');
        $e = $this->event($o, ['event_status' => 'Ongoing',
                               'start_datetime' => now()->subHour(),
                               'end_datetime'   => now()->addHours(4)]);
        $session = $this->openSession($e);

        [$victimToken, $victim] = $this->guestToken(['email' => 'victim.guest@example.com']);
        $this->asGuest($victimToken)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        [$attackerToken, $attacker] = $this->guestToken(['email' => 'attacker.guest@example.com']);
        $this->asGuest($attackerToken)->postJson("/api/v1/guest/events/{$e->event_id}/register")->assertCreated();

        $victimLink = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $victim->guest_participant_id)->firstOrFail();

        $qr = app(QrTokenService::class)->currentToken($session);

        // Every identity field the client could think to send.
        $this->asGuest($attackerToken)->postJson('/api/v1/guest/attendance/check-in', [
            'session_id'              => $session->session_id,
            'token_value'             => $qr->token_value,
            'user_id'                 => 1,
            'guest_participant_id'    => $victim->guest_participant_id,
            'external_participant_id' => $victimLink->external_participant_id,
        ])->assertOk();

        $attackerLink = EventExternalParticipant::where('event_id', $e->event_id)
            ->where('guest_participant_id', $attacker->guest_participant_id)->firstOrFail();

        // The record belongs to the CALLER.
        $this->assertTrue(
            AttendanceRecord::where('session_id', $session->session_id)
                ->where('external_participant_id', $attackerLink->external_participant_id)->exists(),
            'The caller\'s own attendance must be the one recorded.');

        // And the named victim has nothing.
        $this->assertFalse(
            AttendanceRecord::where('session_id', $session->session_id)
                ->where('external_participant_id', $victimLink->external_participant_id)->exists(),
            'A client-supplied identifier must never record attendance for somebody else.');

        // No university record was created either.
        $this->assertFalse(
            AttendanceRecord::where('session_id', $session->session_id)
                ->whereNotNull('user_id')->exists());
    }
}
