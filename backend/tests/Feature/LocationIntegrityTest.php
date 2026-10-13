<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, Venue, AttendanceSession, AttendanceRecord};
use App\Services\AttendanceService;
use Illuminate\Support\Facades\Hash;

/**
 * PHASE 5 — location integrity: DETECT AND FLAG, never auto-reject.
 *
 * Geofencing answers "are these coordinates inside the venue". It cannot answer
 * "are these coordinates real": a mock-location app reports whatever it likes
 * and passes the distance check perfectly. These tests pin the flagging
 * behaviour and, just as importantly, that flagging never blocks a check-in.
 */
class LocationIntegrityTest extends TestCase
{
    use UsesEunifySchema;

    private function participant(string $email): User
    {
        $u = User::create([
            'first_name' => 'P', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Student', 'account_status' => 'Active',
        ]);
        $u->roles()->attach(Role::firstOrCreate(['role_name' => 'Participant'])->role_id,
            ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    /**
     * A geofenced session whose centre is exactly where the participant stands.
     *
     * NOT named session(): Laravel's base TestCase already declares a public
     * session() through MakesHttpRequests, and a private override of an
     * inherited public method is a fatal error.
     */
    private function makeGeofencedSession(): AttendanceSession
    {
        $owner = User::create([
            'first_name' => 'O', 'last_name' => 'Owner',
            'email' => 'own.li' . uniqid() . '@mseuf.edu.ph',
            'employee_number' => 'E' . substr(uniqid(), 0, 6),
            'password_hash' => Hash::make('x'), 'account_type' => 'Faculty',
            'account_status' => 'Active',
        ]);
        $owner->roles()->attach(Role::firstOrCreate(['role_name' => 'Organizer'])->role_id,
            ['assigned_at' => now()]);

        $venue = Venue::firstOrCreate(['venue_name' => 'Geo Hall'],
            ['is_active' => 1, 'latitude' => 13.9300, 'longitude' => 121.6100,
             'geofence_radius_meters' => 100]);

        $event = Event::create([
            'organizer_id' => $owner->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Geo Event', 'description' => 'd', 'event_mode' => 'On-Ground',
            'venue_id' => $venue->venue_id,
            'start_datetime' => now()->subHour(), 'end_datetime' => now()->addHours(3),
            'visibility_type' => 'Public', 'event_status' => 'Ongoing',
            'published_at' => now(), 'enable_registration' => false,
        ]);

        return AttendanceSession::create([
            'event_id' => $event->event_id, 'session_name' => 'Main',
            'session_start' => now()->subHour(), 'session_end' => now()->addHours(2),
            'session_status' => 'Open', 'require_geofence' => true,
            'geofence_latitude' => 13.9300, 'geofence_longitude' => 121.6100,
            'geofence_radius_meters' => 100,
        ]);
    }

    private function checkIn(AttendanceSession $s, User $u, ?bool $mocked, ?string $platform): AttendanceRecord
    {
        $token = app(\App\Services\QrTokenService::class)->currentToken($s);

        return app(AttendanceService::class)->checkIn(
            $s, $token->token_value, null, $u->user_id, null,
            13.9300, 121.6100, 5.0, $mocked, $platform
        )['record'];
    }

    public function test_a_normal_android_check_in_is_not_flagged(): void
    {
        $s = $this->makeGeofencedSession();
        $r = $this->checkIn($s, $this->participant('ok.li@mseuf.edu.ph'), false, 'android');

        $this->assertFalse((bool) $r->location_flagged);
        $this->assertNull($r->location_flag_reason);
    }

    /** THE CORE BEHAVIOUR: flagged, but still recorded. */
    public function test_a_mocked_android_location_is_flagged_but_still_recorded(): void
    {
        $s = $this->makeGeofencedSession();
        $r = $this->checkIn($s, $this->participant('mock.li@mseuf.edu.ph'), true, 'android');

        $this->assertTrue((bool) $r->location_flagged);
        $this->assertStringContainsString('mock', strtolower($r->location_flag_reason));

        // Not rejected: the record exists and counts as attendance.
        $this->assertNotNull($r->attendance_id);
        $this->assertContains($r->attendance_status, ['Present', 'Late']);
    }

    /**
     * iOS has no mock indicator in this stack. "Unknown" is not "suspicious":
     * flagging every iOS check-in would bury the Android signals that mean
     * something. The absence is recorded honestly instead.
     */
    public function test_an_ios_check_in_is_not_flagged_but_records_the_limitation(): void
    {
        $s = $this->makeGeofencedSession();
        $r = $this->checkIn($s, $this->participant('ios.li@mseuf.edu.ph'), null, 'ios');

        $this->assertFalse((bool) $r->location_flagged);
        $this->assertStringContainsString('unavailable', strtolower($r->location_flag_reason));
    }

    public function test_a_client_that_sends_no_indicator_is_not_flagged(): void
    {
        $s = $this->makeGeofencedSession();
        $r = $this->checkIn($s, $this->participant('none.li@mseuf.edu.ph'), null, null);

        $this->assertFalse((bool) $r->location_flagged);
        $this->assertNotNull($r->location_flag_reason);
    }

    /** A QR-only session collects no location, so there is nothing to judge. */
    public function test_a_session_without_geofencing_is_never_flagged(): void
    {
        $s = $this->makeGeofencedSession();
        $s->update(['require_geofence' => false]);

        $r = $this->checkIn($s, $this->participant('noflag.li@mseuf.edu.ph'), true, 'android');

        $this->assertFalse((bool) $r->location_flagged);
        $this->assertNull($r->location_flag_reason);
    }
}
