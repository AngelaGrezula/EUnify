<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCertificate, AttendanceSession,
                AttendanceRecord, EventRegistration};
use App\Services\{CertificateService, UserService};
use Illuminate\Support\Facades\Hash;

/**
 * PHASE 3-5 — certificates, event reports, CSV preview, location flagging.
 */
class CertificateReportImportTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $email, array $roles, array $over = []): User
    {
        $u = User::create(array_merge([
            'first_name' => 'Juan', 'last_name' => 'Dela Cruz', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ], $over));
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner, array $over = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Orientation', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => '2026-09-15 09:00:00', 'end_datetime' => '2026-09-17 17:00:00',
            'visibility_type' => 'Public', 'event_status' => 'Completed',
            'published_at' => now(), 'enable_registration' => true,
        ], $over));
    }

    private function attend(Event $e, User $u, string $status = 'Present'): AttendanceRecord
    {
        $session = AttendanceSession::create([
            'event_id' => $e->event_id, 'session_name' => 'Day 1',
            'session_start' => $e->start_datetime, 'session_end' => $e->end_datetime,
            'session_status' => 'Closed', 'require_geofence' => false,
        ]);
        return AttendanceRecord::create([
            'session_id' => $session->session_id, 'user_id' => $u->user_id,
            'attendance_method' => 'Manual', 'attendance_status' => $status,
            'check_in_time' => now(),
        ]);
    }

    // ================= CERTIFICATE ELIGIBILITY =================

    public function test_certificates_are_unavailable_while_disabled(): void
    {
        $o = $this->user('own1.ct@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('par1.ct@mseuf.edu.ph', ['Participant']);
        $e = $this->event($o, ['enable_certificates' => false]);
        $this->attend($e, $p, 'Present');

        $this->assertFalse(app(CertificateService::class)->isEligible($e, $p->user_id));

        $this->actingAs($p, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/certificate/download")
            ->assertNotFound();
    }

    public function test_a_present_participant_is_eligible(): void
    {
        $o = $this->user('own2.ct@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('par2.ct@mseuf.edu.ph', ['Participant']);
        $e = $this->event($o, ['enable_certificates' => true]);
        $this->attend($e, $p, 'Present');

        $this->assertTrue(app(CertificateService::class)->isEligible($e, $p->user_id));

        $this->actingAs($p, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/certificate/eligibility")
            ->assertOk()->assertJsonPath('data.eligible', true);
    }

    public function test_a_late_participant_is_eligible(): void
    {
        $o = $this->user('own3.ct@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('par3.ct@mseuf.edu.ph', ['Participant']);
        $e = $this->event($o, ['enable_certificates' => true]);
        $this->attend($e, $p, 'Late');

        $this->assertTrue(app(CertificateService::class)->isEligible($e, $p->user_id));
    }

    public function test_an_absent_participant_is_not_eligible(): void
    {
        $o = $this->user('own4.ct@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('par4.ct@mseuf.edu.ph', ['Participant']);
        $e = $this->event($o, ['enable_certificates' => true]);
        $this->attend($e, $p, 'Absent');

        $this->assertFalse(app(CertificateService::class)->isEligible($e, $p->user_id));

        $this->actingAs($p, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/certificate/download")
            ->assertForbidden();
    }

    /** Registering is not attending. */
    public function test_registration_alone_does_not_earn_a_certificate(): void
    {
        $o = $this->user('own5.ct@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('par5.ct@mseuf.edu.ph', ['Participant']);
        $e = $this->event($o, ['enable_certificates' => true]);

        EventRegistration::create([
            'event_id' => $e->event_id, 'user_id' => $p->user_id,
            'registration_status' => 'Registered', 'registered_at' => now(),
        ]);

        $this->assertFalse(app(CertificateService::class)->isEligible($e, $p->user_id));
    }

    public function test_one_participant_cannot_obtain_another_participants_certificate(): void
    {
        $o  = $this->user('own6.ct@mseuf.edu.ph', ['Organizer']);
        $p1 = $this->user('par6a.ct@mseuf.edu.ph', ['Participant']);
        $p2 = $this->user('par6b.ct@mseuf.edu.ph', ['Participant']);
        $e  = $this->event($o, ['enable_certificates' => true]);
        $this->attend($e, $p1, 'Present');

        // p2 never attended. The endpoint takes no user id, so the only
        // certificate p2 can ask for is their own - and they do not qualify.
        $this->actingAs($p2, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/certificate/download")
            ->assertForbidden();
    }

    public function test_an_unrelated_user_cannot_configure_the_certificate(): void
    {
        $o = $this->user('own7.ct@mseuf.edu.ph', ['Organizer']);
        $x = $this->user('other7.ct@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, ['enable_certificates' => true]);

        $this->actingAs($x, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/certificate/toggle", ['enabled' => false])
            ->assertForbidden();
    }

    public function test_the_organizer_can_toggle_and_configure_placement(): void
    {
        $o = $this->user('own8.ct@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/certificate/toggle", ['enabled' => true])
            ->assertOk()->assertJsonPath('data.enabled', true);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", ['name_y' => 520])
            ->assertOk()->assertJsonPath('data.name_y', 520);
    }

    public function test_a_name_position_off_the_page_is_refused(): void
    {
        $o = $this->user('own9.ct@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, ['enable_certificates' => true]);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", ['name_y' => 9000])
            ->assertStatus(422);
    }

    public function test_downloading_without_a_template_fails_clearly(): void
    {
        $o = $this->user('own10.ct@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('par10.ct@mseuf.edu.ph', ['Participant']);
        $e = $this->event($o, ['enable_certificates' => true]);
        $this->attend($e, $p, 'Present');

        // Eligible, but the organizer never uploaded a background.
        $this->actingAs($p, 'sanctum')
            ->getJson("/api/v1/events/{$e->event_id}/certificate/download")
            ->assertStatus(422);
    }

    // ================= EVENT REPORTS =================

    public function test_the_report_separates_registered_from_actual_attendees(): void
    {
        $o  = $this->user('own11.rp@mseuf.edu.ph', ['Organizer']);
        $e  = $this->event($o);

        $registeredOnly = $this->user('reg.rp@mseuf.edu.ph', ['Participant']);
        $attendee       = $this->user('att.rp@mseuf.edu.ph', ['Participant']);

        foreach ([$registeredOnly, $attendee] as $u) {
            EventRegistration::create([
                'event_id' => $e->event_id, 'user_id' => $u->user_id,
                'registration_status' => 'Registered', 'registered_at' => now(),
            ]);
        }
        $this->attend($e, $attendee, 'Present');

        $row = collect($this->actingAs($o, 'sanctum')
            ->getJson('/api/v1/reports/events?from=2026-09-01&to=2026-09-30')
            ->assertOk()->json('data'))->firstWhere('event_id', $e->event_id);

        $this->assertSame(2, $row['registered_participants']);
        $this->assertSame(1, $row['actual_attendees'],
            'Only people with a qualifying attendance record are attendees.');
    }

    public function test_a_multi_day_event_reports_its_date_range(): void
    {
        $o = $this->user('own12.rp@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);

        $row = collect($this->actingAs($o, 'sanctum')
            ->getJson('/api/v1/reports/events?from=2026-09-01&to=2026-09-30')
            ->assertOk()->json('data'))->firstWhere('event_id', $e->event_id);

        $this->assertTrue($row['is_multi_day']);
        $this->assertSame('2026-09-15', $row['start_date']);
        $this->assertSame('2026-09-17', $row['end_date']);
        $this->assertStringContainsString('15', $row['date_label']);
        $this->assertStringContainsString('17', $row['date_label']);
    }

    public function test_the_date_filter_excludes_events_outside_the_range(): void
    {
        $o = $this->user('own13.rp@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);

        $ids = array_column($this->actingAs($o, 'sanctum')
            ->getJson('/api/v1/reports/events?from=2026-11-01&to=2026-11-30')
            ->assertOk()->json('data'), 'event_id');

        $this->assertNotContains($e->event_id, $ids);
    }

    public function test_an_organizer_sees_only_events_they_may_access(): void
    {
        $a = $this->user('own14a.rp@mseuf.edu.ph', ['Organizer']);
        $b = $this->user('own14b.rp@mseuf.edu.ph', ['Organizer']);
        $eventOfA = $this->event($a);

        $ids = array_column($this->actingAs($b, 'sanctum')
            ->getJson('/api/v1/reports/events?from=2026-09-01&to=2026-09-30')
            ->assertOk()->json('data'), 'event_id');

        $this->assertNotContains($eventOfA->event_id, $ids);
    }

    public function test_an_administrator_sees_every_event_in_range(): void
    {
        $o     = $this->user('own15.rp@mseuf.edu.ph', ['Organizer']);
        $admin = $this->user('adm15.rp@mseuf.edu.ph', ['Administrator']);
        $e     = $this->event($o);

        $ids = array_column($this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/reports/events?from=2026-09-01&to=2026-09-30')
            ->assertOk()->json('data'), 'event_id');

        $this->assertContains($e->event_id, $ids);
    }

    public function test_an_invalid_date_range_is_refused(): void
    {
        $o = $this->user('own16.rp@mseuf.edu.ph', ['Organizer']);

        $this->actingAs($o, 'sanctum')
            ->getJson('/api/v1/reports/events?from=2026-09-30&to=2026-09-01')
            ->assertStatus(422);
    }

    // ================= CSV IMPORT PREVIEW =================

    private function csv(array $lines): \Illuminate\Http\UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'csv') . '.csv';
        file_put_contents($path, implode("\n", $lines));
        return new \Illuminate\Http\UploadedFile($path, 'users.csv', 'text/csv', null, true);
    }

    public function test_the_preview_reports_counts_and_creates_nothing(): void
    {
        $admin  = $this->user('adm.cs@mseuf.edu.ph', ['Administrator']);
        $before = User::count();

        $file = $this->csv([
            'first_name,last_name,email,student_number',
            'Ana,Cruz,ana.cruz@mseuf.edu.ph,S-1001',
            'Ben,Reyes,ben.reyes@mseuf.edu.ph,S-1002',
            ',Missing,no.first@mseuf.edu.ph,S-1003',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.total_rows', 3)
            ->assertJsonPath('data.valid_count', 2)
            ->assertJsonPath('data.invalid_count', 1);

        $this->assertSame($before, User::count(), 'A dry run must not create accounts.');
    }

    public function test_the_preview_separates_duplicates_from_invalid_rows(): void
    {
        $admin = $this->user('adm2.cs@mseuf.edu.ph', ['Administrator']);
        $this->user('taken.cs@mseuf.edu.ph', ['Participant']);

        $file = $this->csv([
            'first_name,last_name,email,student_number',
            'New,Person,brand.new@mseuf.edu.ph,S-2001',
            'Taken,Person,taken.cs@mseuf.edu.ph,S-2002',
            'Bad,Email,not-an-email,S-2003',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.valid_count', 1)
            ->assertJsonPath('data.duplicate_count', 1)
            ->assertJsonPath('data.invalid_count', 1);
    }

    public function test_a_duplicate_inside_the_file_is_reported(): void
    {
        $admin = $this->user('adm3.cs@mseuf.edu.ph', ['Administrator']);

        $file = $this->csv([
            'first_name,last_name,email,student_number',
            'Ana,Cruz,same.person@mseuf.edu.ph,S-3001',
            'Ana,Cruz,same.person@mseuf.edu.ph,S-3002',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.valid_count', 1)
            ->assertJsonPath('data.duplicate_count', 1);
    }

    public function test_a_file_missing_a_required_column_is_refused(): void
    {
        $admin = $this->user('adm4.cs@mseuf.edu.ph', ['Administrator']);

        $file = $this->csv(['first_name,email', 'Ana,ana@mseuf.edu.ph']);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/import/preview', ['file' => $file])
            ->assertStatus(422);
    }

    /** A malformed row must be REPORTED, not silently dropped from the counts. */
    public function test_a_malformed_row_is_counted_as_invalid(): void
    {
        $admin = $this->user('adm5.cs@mseuf.edu.ph', ['Administrator']);

        $file = $this->csv([
            'first_name,last_name,email,student_number',
            'Ana,Cruz,ana.ok@mseuf.edu.ph,S-4001',
            'OnlyOneCell',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.total_rows', 2)
            ->assertJsonPath('data.invalid_count', 1);
    }

    public function test_only_valid_rows_are_created_on_commit(): void
    {
        $admin = $this->user('adm6.cs@mseuf.edu.ph', ['Administrator']);

        $file = $this->csv([
            'first_name,last_name,email,student_number',
            'Good,One,good.one@mseuf.edu.ph,S-5001',
            ',Bad,bad.row@mseuf.edu.ph,S-5002',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/import', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.skipped_count', 1);

        $this->assertTrue(User::where('email', 'good.one@mseuf.edu.ph')->exists());
        $this->assertFalse(User::where('email', 'bad.row@mseuf.edu.ph')->exists());
    }

    public function test_import_requires_administrator_authorization(): void
    {
        $organizer = $this->user('org.cs@mseuf.edu.ph', ['Organizer']);
        $file = $this->csv(['first_name,last_name,email,student_number', 'A,B,a.b@mseuf.edu.ph,S-6001']);

        $this->actingAs($organizer, 'sanctum')
            ->post('/api/v1/users/import/preview', ['file' => $file])
            ->assertForbidden();
    }
}
