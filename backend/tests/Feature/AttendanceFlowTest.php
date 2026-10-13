<?php
namespace Tests\Feature;

use Tests\TestCase;
use App\Models\{User, Role, Event, EventCategory, AttendanceSession, AttendanceRecord};
use App\Services\{AttendanceService, QrTokenService};
use Tests\Support\UsesEunifySchema;
use Illuminate\Support\Facades\Hash;

/**
 * The approved attendance flow: ORGANIZER displays a rotating QR, PARTICIPANT
 * scans it. There is no participant-generated code anywhere in this system.
 */
class AttendanceFlowTest extends TestCase
{
    use UsesEunifySchema;

    private function scaffold(bool $requireGeofence = false, int $graceMinutes = 15): array
    {
        $role = Role::firstOrCreate(['role_name'=>'Participant']);
        $organizer = User::create(['first_name'=>'O','last_name'=>'Rg','email'=>'o@mseuf.edu.ph',
            'employee_number'=>'E1','password_hash'=>Hash::make('Password123'),
            'account_type'=>'Faculty','account_status'=>'Active']);
        // The organizer routes (open, close, QR) sit behind role:Organizer.
        // Without the role the reopen/QR tests below were refused 403 by the
        // middleware before reaching the behaviour they test.
        $organizer->roles()->attach(Role::firstOrCreate(['role_name'=>'Organizer'])->role_id, ['assigned_at'=>now()]);
        $participant = User::create(['first_name'=>'P','last_name'=>'Art','email'=>'p@mseuf.edu.ph',
            'student_number'=>'S1','password_hash'=>Hash::make('Password123'),
            'account_type'=>'Student','account_status'=>'Active']);
        $participant->roles()->attach($role->role_id, ['assigned_at'=>now()]);

        $category = EventCategory::firstOrCreate(['category_name'=>'Seminar']);
        $event = Event::create(['organizer_id'=>$organizer->user_id,'category_id'=>$category->category_id,
            'title'=>'E','description'=>'d','event_mode'=>'On-Ground','venue_text'=>'Hall',
            'start_datetime'=>now()->subHour(),'end_datetime'=>now()->addHours(4),
            'visibility_type'=>'Public','event_status'=>'Ongoing','enable_registration'=>false]);

        $session = AttendanceSession::create([
            'event_id'=>$event->event_id,'session_name'=>'Main Attendance Session',
            'session_start'=>now()->subMinutes(5),'session_end'=>now()->addHours(3),
            'grace_minutes'=>$graceMinutes,'require_geofence'=>$requireGeofence,
            'geofence_latitude'=>$requireGeofence ? 13.9314 : null,
            'geofence_longitude'=>$requireGeofence ? 121.6173 : null,
            'geofence_radius_meters'=>50,'gps_tolerance_meters'=>25,
            'qr_rotation_seconds'=>60,'session_status'=>'Open',
        ]);

        // `event` is returned too: the cancellation-window tests assert on the
        // event itself. Additive - every existing caller destructures by name.
        return compact('participant','session','event');
    }

    public function test_participant_can_check_in_by_scanning_the_current_qr(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold();
        $token = app(QrTokenService::class)->currentToken($s);

        $result = app(AttendanceService::class)->checkIn($s, $token->token_value, null, $p->user_id, null, null, null, null);

        $this->assertSame('Present', $result['record']->attendance_status);
        $this->assertSame('QR', $result['record']->attendance_method);
        $this->assertSame($token->qr_token_id, $result['record']->qr_token_id);
    }

    /** The short code is the "No camera?" fallback for the SAME token. */
    public function test_participant_can_check_in_with_the_short_code(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold();
        $token = app(QrTokenService::class)->currentToken($s);

        $result = app(AttendanceService::class)->checkIn($s, null, $token->short_code, $p->user_id, null, null, null, null);
        $this->assertSame('Present', $result['record']->attendance_status);
    }

    /** A screenshot of an old code must not work - that is the point of rotation. */
    public function test_an_expired_qr_token_is_rejected(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold();
        $token = app(QrTokenService::class)->currentToken($s);

        // Push the token well past its expiry plus the skew grace.
        $token->update(['expires_at' => now()->subMinutes(5)]);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);
        app(AttendanceService::class)->checkIn($s, $token->token_value, null, $p->user_id, null, null, null, null);
    }

    public function test_rotation_deactivates_the_previous_token(): void
    {
        ['session'=>$s] = $this->scaffold();
        $qr = app(QrTokenService::class);

        $first  = $qr->currentToken($s);
        $second = $qr->rotate($s);

        $this->assertNotSame($first->token_value, $second->token_value);
        $this->assertNotSame($first->short_code,  $second->short_code);
        $this->assertFalse($first->fresh()->is_active);
        $this->assertTrue($second->is_active);
    }

    /** Scanning twice returns the existing record; it is a no-op, not a duplicate. */
    public function test_scanning_twice_does_not_create_a_second_record(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold();
        $token = app(QrTokenService::class)->currentToken($s);
        $svc   = app(AttendanceService::class);

        $svc->checkIn($s, $token->token_value, null, $p->user_id, null, null, null, null);
        $second = $svc->checkIn($s, $token->token_value, null, $p->user_id, null, null, null, null);

        $this->assertTrue($second['already']);
        $this->assertSame(1, AttendanceRecord::where('session_id',$s->session_id)->count());
    }

    /** Past the grace window the status becomes Late, not Present. */
    public function test_check_in_after_the_grace_window_is_marked_late(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold(graceMinutes: 0);
        $s->update(['session_start' => now()->subMinutes(30)]);

        $token  = app(QrTokenService::class)->currentToken($s->fresh());
        $result = app(AttendanceService::class)->checkIn($s->fresh(), $token->token_value, null, $p->user_id, null, null, null, null);

        $this->assertSame('Late', $result['record']->attendance_status);
    }

    /** QR-ONLY attendance remains fully valid when geofence is not required. */
    public function test_qr_only_attendance_is_valid_without_any_location(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold(requireGeofence: false);
        $token = app(QrTokenService::class)->currentToken($s);

        $result = app(AttendanceService::class)->checkIn($s, $token->token_value, null, $p->user_id, null, null, null, null);

        $this->assertSame('QR', $result['record']->attendance_method);
        $this->assertNull($result['record']->geofence_passed);
    }

    /** When geofence IS required, a nearby participant passes. */
    public function test_geofence_passes_within_the_radius(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold(requireGeofence: true);
        $token = app(QrTokenService::class)->currentToken($s);

        // ~30 m from the venue centre - inside 50 m + 25 m tolerance.
        $result = app(AttendanceService::class)->checkIn(
            $s, $token->token_value, null, $p->user_id, null, 13.93167, 121.6173, 10.0
        );

        $this->assertSame('QR+Geofence', $result['record']->attendance_method);
        $this->assertTrue($result['record']->geofence_passed);
    }

    /** A participant far from the venue is refused. */
    public function test_geofence_rejects_someone_far_away(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold(requireGeofence: true);
        $token = app(QrTokenService::class)->currentToken($s);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);
        // ~1.1 km north of the venue.
        app(AttendanceService::class)->checkIn(
            $s, $token->token_value, null, $p->user_id, null, 13.9414, 121.6173, 10.0
        );
    }

    /**
     * CHECKING OUT IS A ONE-TIME TRANSITION.
     *
     * checkOut() used to write check_out_time unconditionally, so a second call
     * silently moved the recorded departure later - rewriting evidence about
     * when someone actually left. A duplicate tap, a replayed request or a
     * stale client all had that effect. The refusal lives in the service, so it
     * applies however the request arrives and does not depend on a client
     * hiding a button.
     */
    public function test_a_second_check_out_is_refused_and_the_first_time_stands(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold();
        $token = app(QrTokenService::class)->currentToken($s);
        $svc   = app(AttendanceService::class);

        $svc->checkIn($s, $token->token_value, null, $p->user_id, null, null, null, null);

        $first = $svc->checkOut($s, $p->user_id, null);
        $this->assertNotNull($first->check_out_time, 'The first check-out must be recorded.');
        $recorded = $first->check_out_time->copy();

        // Time moves on, so an accepted second call would be visibly different.
        $this->travel(5)->minutes();

        try {
            $svc->checkOut($s, $p->user_id, null);
            $this->fail('A second check-out must be refused.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertSame('ALREADY_CHECKED_OUT',
                json_decode($e->getResponse()->getContent(), true)['error']['code'] ?? null);
        }

        $this->assertTrue(
            $recorded->equalTo(AttendanceRecord::where('session_id', $s->session_id)
                ->where('user_id', $p->user_id)->firstOrFail()->check_out_time),
            'The originally recorded check-out time must not be overwritten.'
        );
    }

    /** Checking out without having checked in is still a separate refusal. */
    public function test_checking_out_without_checking_in_is_refused(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold();

        try {
            app(AttendanceService::class)->checkOut($s, $p->user_id, null);
            $this->fail('Checking out without a record must be refused.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame('NOT_CHECKED_IN',
                json_decode($e->getResponse()->getContent(), true)['error']['code'] ?? null);
        }
    }

    /**
     * ================= SESSION EXPIRY =================
     *
     * MANUAL OPEN IS AN OVERRIDE WITHIN THE SCHEDULE, NOT OVER IT.
     *
     * session_status carried the organizer's intent and isOpen() read nothing
     * else, so a session opened manually stayed Open for ever: people could go
     * on scanning into a window that had closed minutes earlier, and the
     * organizer's screen agreed with them. The end time is now applied to that
     * intent in one place - AttendanceSession::isOpen() - so an expired session
     * behaves EXACTLY as a manually closed one does, everywhere at once.
     */

    /** 1. Before the end time, a manually opened session is usable. */
    public function test_a_manually_opened_session_works_before_its_end_time(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold();
        $s->update(['session_status' => 'Open', 'session_end' => now()->addMinutes(3)]);

        $this->assertTrue($s->fresh()->isOpen());
        $token = app(QrTokenService::class)->currentToken($s->fresh());
        $result = app(AttendanceService::class)->checkIn(
            $s->fresh(), $token->token_value, null, $p->user_id, null, null, null, null);

        $this->assertSame('Present', $result['record']->attendance_status);
    }

    /** 2. At or after the end time it is effectively Closed, whatever is stored. */
    public function test_a_session_is_effectively_closed_once_its_end_time_passes(): void
    {
        ['session'=>$s] = $this->scaffold();
        $s->update(['session_status' => 'Open',
                    'session_start'  => now()->subMinutes(10),
                    'session_end'    => now()->subMinute()]);
        $s = $s->fresh();

        $this->assertSame('Open', $s->session_status, 'The stored intent is left alone.');
        $this->assertTrue($s->hasExpired());
        $this->assertSame('Closed', $s->effectiveStatus());
        $this->assertFalse($s->isOpen());
    }

    /** The boundary itself counts as over: at session_end the window has closed. */
    public function test_the_end_time_itself_is_already_closed(): void
    {
        ['session'=>$s] = $this->scaffold();
        $s->update(['session_status' => 'Open', 'session_end' => now()]);

        $this->assertTrue($s->fresh()->hasExpired());
        $this->assertFalse($s->fresh()->isOpen());
    }

    /** 3 & 4. Manual open does not bypass expiry: the scan is refused. */
    public function test_an_expired_session_cannot_be_checked_into_even_when_manually_opened(): void
    {
        ['participant'=>$p,'session'=>$s] = $this->scaffold();
        $token = app(QrTokenService::class)->currentToken($s);   // minted while valid

        // The organizer had opened it; then the configured end time arrived.
        $s->update(['session_status' => 'Open',
                    'session_start'  => now()->subMinutes(10),
                    'session_end'    => now()->subMinute()]);

        try {
            app(AttendanceService::class)->checkIn(
                $s->fresh(), $token->token_value, null, $p->user_id, null, null, null, null);
            $this->fail('An expired session must not accept a check-in.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame('SESSION_NOT_OPEN',
                json_decode($e->getResponse()->getContent(), true)['error']['code'] ?? null);
        }

        $this->assertSame(0, AttendanceRecord::where('session_id', $s->session_id)
            ->where('user_id', $p->user_id)->count(),
            'No record may be written for an expired session.');
    }

    /** Reopening a window that has closed is refused by the endpoint itself. */
    public function test_an_expired_session_cannot_be_reopened(): void
    {
        ['session'=>$s,'event'=>$e] = $this->scaffold();
        $organizer = User::findOrFail($e->organizer_id);
        $s->update(['session_status' => 'Closed',
                    'session_start'  => now()->subMinutes(10),
                    'session_end'    => now()->subMinute()]);

        $this->actingAs($organizer, 'sanctum')
            ->postJson("/api/v1/sessions/{$s->session_id}/open")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SESSION_EXPIRED');

        $this->assertSame('Closed', $s->fresh()->session_status,
            'A refused reopen must not change the stored status.');
    }

    /** A session still inside its window reopens exactly as it always did. */
    public function test_a_session_inside_its_window_can_still_be_reopened(): void
    {
        ['session'=>$s,'event'=>$e] = $this->scaffold();
        $organizer = User::findOrFail($e->organizer_id);
        $s->update(['session_status' => 'Closed', 'session_end' => now()->addHour()]);

        $this->actingAs($organizer, 'sanctum')
            ->postJson("/api/v1/sessions/{$s->session_id}/open")
            ->assertOk();

        $this->assertSame('Open', $s->fresh()->session_status);
    }

    /** No fresh QR is issued once the window has closed. */
    public function test_no_check_in_code_is_issued_for_an_expired_session(): void
    {
        ['session'=>$s,'event'=>$e] = $this->scaffold();
        $organizer = User::findOrFail($e->organizer_id);
        $s->update(['session_status' => 'Open',
                    'session_start'  => now()->subMinutes(10),
                    'session_end'    => now()->subMinute()]);

        $this->actingAs($organizer, 'sanctum')
            ->getJson("/api/v1/sessions/{$s->session_id}/qr")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SESSION_EXPIRED');
    }

    /** The sessions endpoint reports the effective status to every client. */
    public function test_the_sessions_endpoint_reports_the_effective_status(): void
    {
        ['session'=>$s,'event'=>$e,'participant'=>$p] = $this->scaffold();
        $s->update(['session_status' => 'Open',
                    'session_start'  => now()->subMinutes(10),
                    'session_end'    => now()->subMinute()]);

        $this->actingAs($p, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/sessions")
            ->assertOk()
            ->assertJsonPath('data.0.effective_status', 'Closed')
            ->assertJsonPath('data.0.is_open', false)
            ->assertJsonPath('data.0.has_expired', true);
    }

    /**
     * CANCELLATION FOLLOWS THE ORGANIZER'S REGISTRATION PERIOD.
     *
     * cancelRegistration() enforces it and the API reports it as
     * can_cancel_registration, both through cancellationBlockReason(), so a
     * client can trust the flag rather than reimplementing the rule.
     *
     * The predicate used to refuse the moment an event became Ongoing, under
     * the name EVENT_ALREADY_STARTED, regardless of the configured period - so
     * an organizer who deliberately left registration open through a running
     * event still had people locked into a registration they could not
     * withdraw. The lifecycle is no longer the rule; the window is.
     *
     * NOTE the fixtures set enable_registration explicitly. scaffold() builds
     * an event with registration OFF, and an event that takes no registrations
     * has nothing to cancel - so leaving it unset would make every one of these
     * pass for the wrong reason.
     */

    /** 1. Upcoming + registration open -> cancellation allowed. */
    public function test_cancellation_is_allowed_on_an_upcoming_event_while_the_window_is_open(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => true,
                       'registration_start' => now()->subDay(),
                       'registration_end'   => now()->addDays(2)])->save();

        $this->assertNull(\App\Services\EventService::cancellationBlockReason($e->fresh()));
    }

    /**
     * 2. Ongoing + registration open -> cancellation ALLOWED.
     *
     * The case the old rule got wrong: it refused purely because the event had
     * started, even with the organizer's period still open.
     */
    public function test_cancellation_is_allowed_on_an_ongoing_event_while_the_window_is_open(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Ongoing', 'enable_registration' => true,
                       'registration_start' => now()->subDay(),
                       'registration_end'   => now()->addDays(2)])->save();

        $this->assertNull(\App\Services\EventService::cancellationBlockReason($e->fresh()),
            'An ongoing event with an open registration period must still allow cancellation.');
    }

    /** 3. Ongoing + registration closed -> blocked. */
    public function test_cancellation_is_blocked_on_an_ongoing_event_once_the_window_has_closed(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Ongoing', 'enable_registration' => true,
                       'registration_start' => now()->subDays(2),
                       'registration_end'   => now()->subMinute()])->save();

        $this->assertSame('ENDED',
            \App\Services\EventService::cancellationBlockReason($e->fresh()));
    }

    /** Same for an event that has not started: the period is what closed. */
    public function test_cancellation_is_blocked_once_the_registration_period_has_passed(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => true,
                       'registration_start' => now()->subDays(2),
                       'registration_end'   => now()->subMinute()])->save();

        $this->assertSame('ENDED',
            \App\Services\EventService::cancellationBlockReason($e->fresh()));
    }

    /**
     * 4. Past -> blocked.
     *
     * This needs no clause of its own: a finished, cancelled or archived event
     * is not a registerable status, so the window is shut for it by definition.
     */
    public function test_cancellation_is_blocked_once_the_event_is_over(): void
    {
        ['event' => $e] = $this->scaffold();

        foreach (['Completed', 'Cancelled', 'Archived'] as $status) {
            $e->forceFill(['event_status' => $status, 'enable_registration' => true,
                           'registration_start' => null,
                           // Even with the period still nominally open.
                           'registration_end'   => now()->addDays(2)])->save();

            $this->assertSame('NOT_OPEN_STATUS',
                \App\Services\EventService::cancellationBlockReason($e->fresh()),
                "A {$status} event must not allow cancellation.");
        }
    }

    /** 5. Registration disabled -> blocked; there is nothing to cancel. */
    public function test_cancellation_is_blocked_when_registration_is_disabled(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => false,
                       'registration_start' => null, 'registration_end' => null])->save();

        $this->assertSame('NOT_ENABLED',
            \App\Services\EventService::cancellationBlockReason($e->fresh()));
    }

    /**
     * An event with NO registration deadline stays cancellable while it is open.
     * The deadline is optional, and its absence is not a closed window.
     */
    public function test_an_event_without_a_registration_deadline_stays_cancellable(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => true,
                       'registration_start' => null, 'registration_end' => null])->save();

        $this->assertNull(\App\Services\EventService::cancellationBlockReason($e->fresh()));
    }

    /**
     * REGISTERING AND CANCELLING ANSWER THE SAME WINDOW.
     *
     * Cancellation delegates to the registration window rather than restating
     * it, so the two cannot drift. This asserts the delegation across every
     * condition, which is what stops a future edit to one silently changing the
     * other without a test noticing.
     */
    public function test_cancellation_and_registration_resolve_the_same_window(): void
    {
        ['event' => $e] = $this->scaffold();

        foreach ([
            ['event_status' => 'Published', 'enable_registration' => true],
            ['event_status' => 'Ongoing',   'enable_registration' => true],
            ['event_status' => 'Completed', 'enable_registration' => true],
            ['event_status' => 'Published', 'enable_registration' => false],
            ['event_status' => 'Ongoing',   'enable_registration' => true,
             'registration_end' => now()->subMinute()],
            ['event_status' => 'Published', 'enable_registration' => true,
             'registration_start' => now()->addDay()],
        ] as $case) {
            $e->forceFill(array_merge([
                'registration_start' => null, 'registration_end' => null,
            ], $case))->save();

            $fresh = $e->fresh();
            $this->assertSame(
                \App\Services\EventService::registrationWindowBlockReason($fresh),
                \App\Services\EventService::cancellationBlockReason($fresh),
                'Cancellation must answer the same window as registration.');
        }
    }

    /**
     * THE REGISTRATION WINDOW HAS EXACTLY ONE DEFINITION.
     *
     * register() enforces it and the API reports it as `registration_open`,
     * both through registrationWindowBlockReason(). The clients previously
     * inferred it from fields that answer other questions -
     * can_cancel_registration for an internal participant, can_participate for
     * a guest - and neither is the registration window.
     */
    public function test_registration_is_open_inside_the_window(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => true,
                       'registration_start' => now()->subDay(),
                       'registration_end'   => now()->addDay()])->save();

        $this->assertNull(\App\Services\EventService::registrationWindowBlockReason($e->fresh()));
    }

    /**
     * registration_start WAS STORED BUT NEVER ENFORCED. The column is saved,
     * validated and returned by the API, yet no server path consulted it, so a
     * registration was accepted before the organizer said it opened.
     */
    public function test_registration_is_not_yet_open_before_the_opening_time(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => true,
                       'registration_start' => now()->addDay(),
                       'registration_end'   => now()->addDays(2)])->save();

        $this->assertSame('NOT_YET_OPEN',
            \App\Services\EventService::registrationWindowBlockReason($e->fresh()));
    }

    public function test_registration_is_closed_after_the_closing_time(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => true,
                       'registration_start' => now()->subDays(2),
                       'registration_end'   => now()->subMinute()])->save();

        $this->assertSame('ENDED',
            \App\Services\EventService::registrationWindowBlockReason($e->fresh()));
    }

    public function test_registration_is_closed_when_the_organizer_disabled_it(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => false,
                       'registration_start' => null, 'registration_end' => null])->save();

        $this->assertSame('NOT_ENABLED',
            \App\Services\EventService::registrationWindowBlockReason($e->fresh()));
    }

    /** No dates configured means an open-ended window, not a closed one. */
    public function test_registration_with_no_dates_is_open_while_published(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Published', 'enable_registration' => true,
                       'registration_start' => null, 'registration_end' => null])->save();

        $this->assertNull(\App\Services\EventService::registrationWindowBlockReason($e->fresh()));
    }

    /**
     * REGISTRATION FOLLOWS THE ORGANIZER'S PERIOD, NOT THE LIFECYCLE.
     *
     * An event already under way still registers people while its window is
     * open. The status only says whether the event is one people may join at
     * all; it is not a shortcut for "registration has closed".
     */
    public function test_an_ongoing_event_still_registers_while_its_window_is_open(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Ongoing', 'enable_registration' => true,
                       'registration_start' => now()->subDay(),
                       'registration_end'   => now()->addDay()])->save();

        $this->assertNull(\App\Services\EventService::registrationWindowBlockReason($e->fresh()));
    }

    public function test_an_ongoing_event_refuses_registration_once_its_window_has_closed(): void
    {
        ['event' => $e] = $this->scaffold();
        $e->forceFill(['event_status' => 'Ongoing', 'enable_registration' => true,
                       'registration_start' => now()->subDays(2),
                       'registration_end'   => now()->subMinute()])->save();

        $this->assertSame('ENDED',
            \App\Services\EventService::registrationWindowBlockReason($e->fresh()));
    }

    /** A finished, cancelled or draft event is not one anybody may join. */
    public function test_registration_is_refused_for_a_non_registerable_status(): void
    {
        ['event' => $e] = $this->scaffold();

        foreach (['Draft', 'Completed', 'Cancelled', 'Archived'] as $status) {
            $e->forceFill(['event_status' => $status, 'enable_registration' => true,
                           'registration_start' => null, 'registration_end' => null])->save();

            $this->assertSame('NOT_OPEN_STATUS',
                \App\Services\EventService::registrationWindowBlockReason($e->fresh()),
                "A {$status} event must not accept registrations.");
        }
    }

    /**
     * GUEST AND INTERNAL RESOLVE EXACTLY THE SAME CONDITION.
     *
     * The predicate briefly took an $allowOngoing flag so a guest could register
     * at a running event while an internal participant could not - a difference
     * in the RULE rather than in a permission, which meant the same event in the
     * same state answered two different questions depending on who asked. There
     * is now one call with no audience parameter, and this asserts that every
     * window condition, INCLUDING an ongoing event, reads identically.
     */
    public function test_guest_and_internal_share_the_registration_window(): void
    {
        ['event' => $e] = $this->scaffold();

        // Identical verdicts on every window condition.
        foreach ([
            ['enable_registration' => false, 'expected' => 'NOT_ENABLED'],
            ['registration_start' => null, 'registration_end' => now()->subMinute(),
             'expected' => 'ENDED'],
            ['registration_start' => now()->addDay(), 'registration_end' => null,
             'expected' => 'NOT_YET_OPEN'],
            ['registration_start' => null, 'registration_end' => null, 'expected' => null],
        ] as $case) {
            $expected = $case['expected'];
            unset($case['expected']);

            $e->forceFill(array_merge([
                'event_status' => 'Published', 'enable_registration' => true,
                'registration_start' => null, 'registration_end' => null,
            ], $case))->save();

            $this->assertSame($expected,
                \App\Services\EventService::registrationWindowBlockReason($e->fresh()));
        }

        // AND AN ONGOING EVENT, which used to be the one deliberate difference.
        // There is a single predicate, so there is a single answer: the window
        // is open, for everybody.
        $e->forceFill(['event_status' => 'Ongoing', 'enable_registration' => true,
                       'registration_start' => null, 'registration_end' => null])->save();

        $this->assertNull(
            \App\Services\EventService::registrationWindowBlockReason($e->fresh()),
            'An ongoing event with an open window registers guests and participants alike.');

        // The predicate takes no audience argument at all, so the two cannot
        // diverge again by passing a different flag.
        $reflection = new \ReflectionMethod(\App\Services\EventService::class,
                                            'registrationWindowBlockReason');
        $this->assertSame(1, $reflection->getNumberOfParameters(),
            'The registration window must not take an audience parameter.');
    }
}
