<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventRegistration, AttendanceRecord,
                GuestParticipant, EventExternalParticipant, EventCertificate};
use App\Services\{OnlineAttendanceService, CertificateService};
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\UploadedFile;

/**
 * ONLINE ATTENDANCE RECONCILIATION.
 *
 * For an Online event the meeting platform already recorded who attended, so
 * participants do not check in a second time. The organizer uploads the export;
 * EUnify matches BY EMAIL and writes ordinary attendance records that the rest
 * of the system - certificates, reports - reads exactly like a QR check-in.
 */
class OnlineAttendanceTest extends TestCase
{
    use UsesEunifySchema;

    /**
     * A participant for this test, REUSED if the canonical schema already seeds
     * that address.
     *
     * EUnify_Final_Database.sql seeds real people - Ana Reyes
     * (a.reyes@mseuf.edu.ph) among them - and `php artisan eunify:test-db`
     * loads that same file into eunify_test. Creating unconditionally therefore
     * collided with users.uq_users_email for any seeded address, and the
     * regression below deliberately names Ana Reyes because she is the
     * canonical matched participant.
     */
    private function user(string $email, array $roles = ['Participant']): User
    {
        $u = User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();

        if (! $u) {
            $u = User::create([
                'first_name' => 'P', 'last_name' => 'User', 'email' => $email,
                'employee_number' => 'E' . substr(md5($email), 0, 6),
                'password_hash' => Hash::make('Password123'),
                'account_type' => 'Faculty', 'account_status' => 'Active',
            ]);
        }

        foreach ($roles as $r) {
            $roleId = Role::firstOrCreate(['role_name' => $r])->role_id;

            // A seeded user already holds their roles; attaching again would
            // duplicate the pivot row.
            if (! $u->roles()->where('roles.role_id', $roleId)->exists()) {
                $u->roles()->attach($roleId, ['assigned_at' => now()]);
            }
        }

        return $u->fresh('roles');
    }

    private function event(User $owner, string $mode = 'Online'): Event
    {
        return Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Online Summit', 'description' => 'd',
            'event_mode' => $mode, 'meeting_link' => 'https://zoom.us/j/123',
            'start_datetime' => now()->subDay(), 'end_datetime' => now()->subHours(20),
            'visibility_type' => 'Public', 'event_status' => 'Completed',
            'published_at' => now()->subDays(3),
            'enable_registration' => true, 'enable_attendance' => true,
            'enable_certificates' => true, 'allow_external_participants' => true,
        ]);
    }

    private function csv(array $lines): string { return implode("\n", $lines) . "\n"; }

    private function standardReport(array $emails): string
    {
        $rows = ['Name (Original Name),User Email,Join Time,Leave Time,Duration (Minutes)'];
        foreach ($emails as $e) {
            $rows[] = "Someone,{$e},09/11/2026 09:00:00 AM,09/11/2026 10:00:00 AM,60";
        }
        return $this->csv($rows);
    }

    private function apply(Event $e, string $csv, User $actor, bool $dry = false): array
    {
        return app(OnlineAttendanceService::class)
            ->apply($e, $csv, 'zoom', $actor->user_id, 'report.csv', $dry);
    }

    // ---- QR check-ins and the report coexist ------------------------------

    /**
     * Online events now take QR check-ins too. A report that names someone
     * already checked in by QR in the same session must not create a second
     * record or relabel the check-in as 'Online Report'; it only adds its
     * timings. A report covering someone with no QR record behaves as before.
     */
    public function test_an_imported_report_does_not_duplicate_or_relabel_a_qr_check_in(): void
    {
        $o  = $this->user('own.qrmix.oa@mseuf.edu.ph', ['Organizer']);
        $qr = $this->user('qr.mix@mseuf.edu.ph');
        $rp = $this->user('rp.mix@mseuf.edu.ph');
        $e  = $this->event($o);
        foreach ([$qr, $rp] as $u) {
            \App\Models\EventRegistration::create(['event_id' => $e->event_id, 'user_id' => $u->user_id,
                'registration_status' => 'Registered']);
        }
        // The organizer's session happens to be the one the import uses.
        $session = \App\Models\AttendanceSession::create(['event_id' => $e->event_id,
            'session_name' => 'Online Attendance', 'session_start' => $e->start_datetime,
            'session_end' => $e->end_datetime, 'session_status' => 'Closed', 'require_geofence' => false]);
        AttendanceRecord::create(['session_id' => $session->session_id, 'user_id' => $qr->user_id,
            'attendance_status' => 'Late', 'attendance_method' => 'QR', 'check_in_time' => now()->subDay()]);

        $this->apply($e, $this->standardReport(['qr.mix@mseuf.edu.ph', 'rp.mix@mseuf.edu.ph']), $o);

        $records = AttendanceRecord::where('session_id', $session->session_id)->get()->keyBy('user_id');
        $this->assertCount(2, $records);
        $this->assertSame('QR', $records[$qr->user_id]->attendance_method, 'the QR check-in keeps its method');
        $this->assertSame('Late', $records[$qr->user_id]->attendance_status, 'and its status');
        $this->assertNotNull($records[$qr->user_id]->online_join_at, 'the report adds its timings');
        $this->assertSame('Online Report', $records[$rp->user_id]->attendance_method);
    }

    // ---- Matching --------------------------------------------------------

    public function test_a_matched_participant_receives_a_present_attendance_record(): void
    {
        $o = $this->user('own1.oa@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('juan.delacruz@mseuf.edu.ph');
        $e = $this->event($o);

        $summary = $this->apply($e, $this->standardReport(['juan.delacruz@mseuf.edu.ph']), $o);

        $this->assertSame(1, $summary['matched_attendees']);
        $this->assertSame(0, $summary['unmatched_attendees']);

        $record = AttendanceRecord::where('user_id', $p->user_id)->first();
        $this->assertNotNull($record);
        $this->assertSame('Present', $record->attendance_status);
        $this->assertSame('Online Report', $record->attendance_method);
    }

    /** Email matching ignores case and surrounding whitespace. */
    public function test_email_matching_is_case_insensitive(): void
    {
        $o = $this->user('own2.oa@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('maria.santos@mseuf.edu.ph');
        $e = $this->event($o);

        $summary = $this->apply($e, $this->standardReport(['  MARIA.SANTOS@MSEUF.EDU.PH  ']), $o);

        $this->assertSame(1, $summary['matched_attendees']);
        $this->assertTrue(AttendanceRecord::where('user_id', $p->user_id)->exists());
    }

    /** An unknown address is REPORTED, never turned into an account or guest. */
    public function test_an_unknown_attendee_is_flagged_and_nothing_is_created(): void
    {
        $o = $this->user('own3.oa@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);
        $before = User::count();

        $summary = $this->apply($e, $this->standardReport(['stranger@gmail.com']), $o);

        $this->assertSame(0, $summary['matched_attendees']);
        $this->assertSame(1, $summary['unmatched_attendees']);
        $this->assertSame('stranger@gmail.com', $summary['unmatched'][0]['email']);

        $this->assertSame($before, User::count(), 'No user may be created from a report.');
        $this->assertSame(0, GuestParticipant::count(), 'No guest may be created from a report.');
        $this->assertSame(0, AttendanceRecord::count());
    }

    /** Registering is not attending. */
    public function test_a_registered_participant_absent_from_the_report_gets_no_attendance(): void
    {
        $o = $this->user('own4.oa@mseuf.edu.ph', ['Organizer']);
        $attended = $this->user('came@mseuf.edu.ph');
        $noShow   = $this->user('noshow@mseuf.edu.ph');
        $e = $this->event($o);

        foreach ([$attended, $noShow] as $u) {
            EventRegistration::create([
                'event_id' => $e->event_id, 'user_id' => $u->user_id,
                'registration_status' => 'Registered', 'registered_at' => now(),
            ]);
        }

        $summary = $this->apply($e, $this->standardReport(['came@mseuf.edu.ph']), $o);

        $this->assertSame(2, $summary['registered_participants']);
        $this->assertSame(1, $summary['matched_attendees']);
        $this->assertSame(1, $summary['registered_not_found']);
        $this->assertFalse(AttendanceRecord::where('user_id', $noShow->user_id)->exists());
    }

    // ---- Aggregation and idempotency ------------------------------------

    public function test_a_rejoining_participant_produces_one_record(): void
    {
        $o = $this->user('own5.oa@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('rejoin@mseuf.edu.ph');
        $e = $this->event($o);

        $csv = $this->csv([
            'Name,User Email,Join Time,Leave Time,Duration (Minutes)',
            'R,rejoin@mseuf.edu.ph,09/11/2026 09:00:00 AM,09/11/2026 09:30:00 AM,30',
            'R,rejoin@mseuf.edu.ph,09/11/2026 09:40:00 AM,09/11/2026 10:50:00 AM,70',
        ]);

        $summary = $this->apply($e, $csv, $o);

        $this->assertSame(1, $summary['matched_attendees']);
        $this->assertSame(1, AttendanceRecord::where('user_id', $p->user_id)->count());

        $record = AttendanceRecord::where('user_id', $p->user_id)->first();
        $this->assertSame(2, (int) $record->online_session_count);
        $this->assertSame(100, (int) $record->online_duration_minutes);
    }

    /** Re-uploading the same report must not double the attendance. */
    public function test_reprocessing_the_same_report_does_not_duplicate(): void
    {
        $o = $this->user('own6.oa@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('twice@mseuf.edu.ph');
        $e = $this->event($o);
        $csv = $this->standardReport(['twice@mseuf.edu.ph']);

        $first  = $this->apply($e, $csv, $o);
        $second = $this->apply($e, $csv, $o);

        $this->assertSame(1, $first['attendance_created']);
        $this->assertSame(0, $second['attendance_created']);
        $this->assertSame(1, $second['attendance_updated']);
        $this->assertSame(1, AttendanceRecord::where('user_id', $p->user_id)->count());
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $o = $this->user('own7.oa@mseuf.edu.ph', ['Organizer']);
        $this->user('preview@mseuf.edu.ph');
        $e = $this->event($o);

        $summary = $this->apply($e, $this->standardReport(['preview@mseuf.edu.ph']), $o, true);

        $this->assertTrue($summary['dry_run']);
        $this->assertSame(1, $summary['matched_attendees']);
        $this->assertSame(0, AttendanceRecord::count(), 'A preview must not record attendance.');
    }

    // ---- Realistic report structure (regression) -------------------------

    /**
     * REGRESSION: meeting metadata must never become an attendee.
     *
     * Header detection used to take the first row containing an email-like
     * column, so a metadata line carrying the host's address was adopted as the
     * participant header and the organizer was reported as the only attendee.
     */
    public function test_metadata_before_the_participant_table_is_ignored(): void
    {
        $o   = $this->user('own15.oa@mseuf.edu.ph', ['Organizer']);
        $ana = $this->user('a.reyes@mseuf.edu.ph');
        $e   = $this->event($o);

        $csv = $this->csv([
            '# Meeting Report: Team Weekly Sync',
            '# Meeting ID: 12345678901',
            '# Start Time: 09/10/2026 10:00:00 AM',
            '# End Time: 09/10/2026 11:00:00 AM',
            '# Host Email: organizer@mseuf.edu.ph',
            '# Total Number of Participants: 1',
            '',
            'Name (Original Name),User Email,Join Time,Leave Time,Duration (Minutes),Guest',
            'Ana Reyes,a.reyes@mseuf.edu.ph,09/10/2026 03:05:08 PM,09/10/2026 05:10:22 PM,125,No',
            'Ana Reyes,a.reyes@mseuf.edu.ph,09/10/2026 05:11:03 PM,09/10/2026 07:58:22 PM,167,No',
        ]);

        $summary = $this->apply($e, $csv, $o);

        $this->assertSame(1, $summary['matched_attendees']);
        $this->assertSame(0, $summary['unmatched_attendees'],
            'The organizer address in the metadata must not be reported as an attendee.');

        // Two Join/Leave rows become ONE attendance record.
        $records = AttendanceRecord::where('user_id', $ana->user_id)->get();
        $this->assertCount(1, $records);

        $record = $records->first();
        $this->assertSame('Present', $record->attendance_status);
        $this->assertSame('Online Report', $record->attendance_method);
        $this->assertSame(2,   (int) $record->online_session_count);
        $this->assertSame(292, (int) $record->online_duration_minutes);   // 125 + 167
        $this->assertSame('2026-09-10 15:05:08', $record->online_join_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-10 19:58:22', $record->online_leave_at->format('Y-m-d H:i:s'));
    }

    /**
     * The same protection without '#' markers: a plain metadata block whose own
     * header carries an email column. The participant table is chosen because
     * it is structurally stronger, not because of its position.
     */
    public function test_a_plain_metadata_block_carrying_an_email_column_is_ignored(): void
    {
        $o   = $this->user('own16.oa@mseuf.edu.ph', ['Organizer']);
        $ana = $this->user('a.reyes2@mseuf.edu.ph');
        $e   = $this->event($o);

        $csv = $this->csv([
            'Meeting ID,Topic,User Email,Start Time,End Time',
            '12345678901,Team Weekly Sync,organizer@mseuf.edu.ph,09/10/2026 10:00 AM,09/10/2026 11:00 AM',
            '',
            'Name (Original Name),User Email,Join Time,Leave Time,Duration (Minutes),Guest',
            'Ana Reyes,a.reyes2@mseuf.edu.ph,09/10/2026 03:05:08 PM,09/10/2026 05:10:22 PM,125,No',
        ]);

        $summary = $this->apply($e, $csv, $o);

        $this->assertSame(1, $summary['matched_attendees']);
        $this->assertSame(0, $summary['unmatched_attendees']);
        $this->assertTrue(AttendanceRecord::where('user_id', $ana->user_id)->exists());
    }

    /** A participant row with no email cannot be matched and is skipped. */
    public function test_a_participant_row_without_an_email_is_not_an_attendee(): void
    {
        $o    = $this->user('own17.oa@mseuf.edu.ph', ['Organizer']);
        $jane = $this->user('jane.doe@mseuf.edu.ph');
        $e    = $this->event($o);

        $csv = $this->csv([
            'Name (Original Name),User Email,Join Time,Leave Time,Duration (Minutes),Guest',
            'Jane Doe,jane.doe@mseuf.edu.ph,09/10/2026 09:58:12 AM,09/10/2026 11:01:05 AM,63,No',
            'John Smith,,09/10/2026 10:02:40 AM,09/10/2026 10:55:20 AM,53,Yes',
        ]);

        $summary = $this->apply($e, $csv, $o);

        $this->assertSame(1, $summary['total_rows'], 'The blank-email row is not a participant.');
        $this->assertSame(1, $summary['matched_attendees']);
    }

    // ---- Validation ------------------------------------------------------

    public function test_a_report_without_an_email_column_is_refused(): void
    {
        $o = $this->user('own8.oa@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);
        $this->apply($e, $this->csv(['Name,Join Time,Duration', 'Juan,09:00,30']), $o);
    }

    public function test_an_on_ground_event_refuses_an_online_report(): void
    {
        $o = $this->user('own9.oa@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o, 'On-Ground');

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);
        $this->apply($e, $this->standardReport(['x@mseuf.edu.ph']), $o);
    }

    public function test_a_hybrid_event_accepts_an_online_report(): void
    {
        $o = $this->user('own10.oa@mseuf.edu.ph', ['Organizer']);
        $this->user('hybrid@mseuf.edu.ph');
        $e = $this->event($o, 'Hybrid');

        $summary = $this->apply($e, $this->standardReport(['hybrid@mseuf.edu.ph']), $o);
        $this->assertSame(1, $summary['matched_attendees']);
    }

    // ---- Guests ----------------------------------------------------------

    public function test_a_guest_registered_for_the_event_is_matched(): void
    {
        $o = $this->user('own11.oa@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);

        $guest = GuestParticipant::create([
            'full_name' => 'Guest Speaker', 'email' => 'guest@example.com',
            'participant_type' => 'Guest Speaker',
        ]);
        $link = EventExternalParticipant::create([
            'event_id' => $e->event_id, 'guest_participant_id' => $guest->guest_participant_id,
            'full_name' => $guest->full_name, 'email' => $guest->email,
            'added_by' => $o->user_id,
        ]);

        $summary = $this->apply($e, $this->standardReport(['guest@example.com']), $o);

        $this->assertSame(1, $summary['matched_attendees']);
        $this->assertTrue(AttendanceRecord::where('external_participant_id',
            $link->external_participant_id)->exists());
    }

    // ---- Feeds the certificate service ----------------------------------

    public function test_online_attendance_satisfies_the_attendance_requirement(): void
    {
        $o = $this->user('own12.oa@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('cert@mseuf.edu.ph');
        $e = $this->event($o);

        EventCertificate::updateOrCreate(['event_id' => $e->event_id],
            ['require_registration' => false, 'require_attendance' => true, 'require_survey' => false]);

        $this->assertFalse(app(CertificateService::class)->isEligible($e->fresh(), $p->user_id));

        $this->apply($e, $this->standardReport(['cert@mseuf.edu.ph']), $o);

        $this->assertTrue(app(CertificateService::class)->isEligible($e->fresh(), $p->user_id),
            'A matched online attendee must satisfy the attendance requirement.');
    }

    // ---- Endpoint authorization -----------------------------------------

    public function test_an_unrelated_organizer_cannot_import(): void
    {
        $o = $this->user('own13.oa@mseuf.edu.ph', ['Organizer']);
        $x = $this->user('other13.oa@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);

        $file = UploadedFile::fake()->createWithContent('report.csv',
            $this->standardReport(['x@mseuf.edu.ph']));

        $this->actingAs($x, 'sanctum')
            ->post("/api/v1/events/{$e->event_id}/online-attendance", ['file' => $file])
            ->assertForbidden();
    }

    public function test_the_organizer_can_import_through_the_endpoint(): void
    {
        $o = $this->user('own14.oa@mseuf.edu.ph', ['Organizer']);
        $this->user('viaapi@mseuf.edu.ph');
        $e = $this->event($o);

        $file = UploadedFile::fake()->createWithContent('report.csv',
            $this->standardReport(['viaapi@mseuf.edu.ph']));

        $this->actingAs($o, 'sanctum')
            ->post("/api/v1/events/{$e->event_id}/online-attendance", ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.matched_attendees', 1);
    }
}
