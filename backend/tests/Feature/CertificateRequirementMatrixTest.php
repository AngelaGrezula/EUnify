<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventCertificate, EventRegistration,
                AttendanceSession, AttendanceRecord, Survey, SurveySubmission};
use App\Services\CertificateService;
use Illuminate\Support\Facades\Hash;

/**
 * CONFIGURABLE CERTIFICATE REQUIREMENTS.
 *
 * The organizer chooses any combination of Registration, Attendance and Survey
 * completion. Selected requirements are combined with AND: an enabled one must
 * be satisfied, a disabled one must never block eligibility.
 */
class CertificateRequirementMatrixTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $email, array $roles = ['Participant']): User
    {
        $u = User::create([
            'first_name' => 'P', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner): Event
    {
        return Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Matrix Event', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->subDays(2), 'end_datetime' => now()->subDay(),
            'visibility_type' => 'Public', 'event_status' => 'Completed',
            'published_at' => now()->subDays(5),
            'enable_registration' => true, 'enable_surveys' => true,
            'enable_certificates' => true,
        ]);
    }

    /** Configure which prerequisites apply to this event. */
    private function requirements(Event $e, bool $reg, bool $att, bool $sur): EventCertificate
    {
        return EventCertificate::updateOrCreate(
            ['event_id' => $e->event_id],
            ['require_registration' => $reg, 'require_attendance' => $att, 'require_survey' => $sur]
        );
    }

    private function register(Event $e, User $u): void
    {
        EventRegistration::create([
            'event_id' => $e->event_id, 'user_id' => $u->user_id,
            'registration_status' => 'Registered', 'registered_at' => now(),
        ]);
    }

    private function attend(Event $e, User $u, string $status): void
    {
        $session = AttendanceSession::create([
            'event_id' => $e->event_id, 'session_name' => 'Main',
            'session_start' => $e->start_datetime, 'session_end' => $e->end_datetime,
            'session_status' => 'Closed', 'require_geofence' => false,
        ]);
        AttendanceRecord::create([
            'session_id' => $session->session_id, 'user_id' => $u->user_id,
            'attendance_method' => 'Manual', 'attendance_status' => $status,
            'check_in_time' => now()->subDay(),
        ]);
    }

    private function survey(Event $e): Survey
    {
        return Survey::create([
            'event_id' => $e->event_id, 'title' => 'Evaluation',
            'opening_datetime' => now()->subDay(), 'closing_datetime' => now()->addDay(),
            'anonymous_mode' => true, 'survey_status' => 'Open',
        ]);
    }

    private function completeSurvey(Survey $s, User $u): void
    {
        SurveySubmission::create([
            'survey_id' => $s->survey_id, 'user_id' => $u->user_id, 'submitted_at' => now(),
        ]);
    }

    private function eligible(Event $e, User $u): bool
    {
        return app(CertificateService::class)->isEligible($e->fresh(), $u->user_id);
    }

    // ---- DEFAULT: attendance only -------------------------------------

    public function test_the_default_configuration_is_attendance_only(): void
    {
        $o = $this->user('own0.m@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);

        $config = app(CertificateService::class)->configFor($e);

        $this->assertFalse((bool) $config->require_registration);
        $this->assertTrue((bool) $config->require_attendance);
        $this->assertFalse((bool) $config->require_survey);
    }

    // ---- A. ATTENDANCE ONLY -------------------------------------------

    public function test_attendance_only_present_qualifies(): void
    {
        $o = $this->user('own1.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p1.m@mseuf.edu.ph');
        $this->requirements($e, false, true, false);
        $this->attend($e, $p, 'Present');

        $this->assertTrue($this->eligible($e, $p));
    }

    public function test_attendance_only_late_qualifies(): void
    {
        $o = $this->user('own2.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p2.m@mseuf.edu.ph');
        $this->requirements($e, false, true, false);
        $this->attend($e, $p, 'Late');

        $this->assertTrue($this->eligible($e, $p));
    }

    public function test_attendance_only_absent_does_not_qualify(): void
    {
        $o = $this->user('own3.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p3.m@mseuf.edu.ph');
        $this->requirements($e, false, true, false);
        $this->attend($e, $p, 'Absent');

        $this->assertFalse($this->eligible($e, $p));
    }

    /** A DISABLED requirement must never block. */
    public function test_attendance_only_does_not_require_registration(): void
    {
        $o = $this->user('own4.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p4.m@mseuf.edu.ph');
        $this->requirements($e, false, true, false);
        $this->attend($e, $p, 'Present');
        // Deliberately NOT registered and NO survey response.

        $this->assertTrue($this->eligible($e, $p));
    }

    // ---- B. ATTENDANCE + SURVEY ---------------------------------------

    public function test_attendance_and_survey_requires_both(): void
    {
        $o = $this->user('own5.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p5.m@mseuf.edu.ph');
        $s = $this->survey($e);
        $this->requirements($e, false, true, true);

        $this->attend($e, $p, 'Present');
        $this->assertFalse($this->eligible($e, $p), 'Attendance alone is not enough.');

        $this->completeSurvey($s, $p);
        $this->assertTrue($this->eligible($e, $p));
    }

    // ---- C. SURVEY ONLY ------------------------------------------------

    public function test_survey_only_does_not_require_attendance(): void
    {
        $o = $this->user('own6.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p6.m@mseuf.edu.ph');
        $s = $this->survey($e);
        $this->requirements($e, false, false, true);

        $this->completeSurvey($s, $p);
        // No attendance record at all.
        $this->assertTrue($this->eligible($e, $p));
    }

    public function test_survey_only_without_a_response_is_ineligible(): void
    {
        $o = $this->user('own7.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p7.m@mseuf.edu.ph');
        $this->survey($e);
        $this->requirements($e, false, false, true);
        $this->attend($e, $p, 'Present');

        $this->assertFalse($this->eligible($e, $p));
    }

    // ---- D. REGISTRATION ONLY ------------------------------------------

    public function test_registration_only(): void
    {
        $o = $this->user('own8.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p8.m@mseuf.edu.ph');
        $this->requirements($e, true, false, false);

        $this->assertFalse($this->eligible($e, $p));
        $this->register($e, $p);
        $this->assertTrue($this->eligible($e, $p));
    }

    // ---- Registration + Attendance -------------------------------------

    public function test_registration_and_attendance_requires_both(): void
    {
        $o = $this->user('own9.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p9.m@mseuf.edu.ph');
        $this->requirements($e, true, true, false);

        $this->attend($e, $p, 'Present');
        $this->assertFalse($this->eligible($e, $p), 'Registration is required and missing.');

        $this->register($e, $p);
        $this->assertTrue($this->eligible($e, $p));
    }

    // ---- Registration + Survey -----------------------------------------

    public function test_registration_and_survey_ignores_attendance(): void
    {
        $o = $this->user('own10.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p10.m@mseuf.edu.ph');
        $s = $this->survey($e);
        $this->requirements($e, true, false, true);

        $this->register($e, $p);
        $this->completeSurvey($s, $p);
        $this->attend($e, $p, 'Absent');      // must not matter

        $this->assertTrue($this->eligible($e, $p));
    }

    // ---- E. ALL THREE ---------------------------------------------------

    public function test_all_three_requirements(): void
    {
        $o = $this->user('own11.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p11.m@mseuf.edu.ph');
        $s = $this->survey($e);
        $this->requirements($e, true, true, true);

        $this->register($e, $p);
        $this->assertFalse($this->eligible($e, $p));

        $this->attend($e, $p, 'Late');
        $this->assertFalse($this->eligible($e, $p));

        $this->completeSurvey($s, $p);
        $this->assertTrue($this->eligible($e, $p));
    }

    // ---- The breakdown returned to the participant -----------------------

    public function test_the_evaluation_reports_which_requirement_is_missing(): void
    {
        $o = $this->user('own12.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $p = $this->user('p12.m@mseuf.edu.ph');
        $this->survey($e);
        $this->requirements($e, true, true, true);
        $this->register($e, $p);
        $this->attend($e, $p, 'Present');

        $result = app(CertificateService::class)->evaluate($e->fresh(), $p->user_id);

        $this->assertFalse($result['eligible']);
        $this->assertSame(['survey'], $result['missing']);
        $this->assertTrue($result['satisfied']['registration']);
        $this->assertTrue($result['satisfied']['attendance']);
        $this->assertFalse($result['satisfied']['survey']);
    }

    public function test_a_disabled_certificate_is_never_eligible(): void
    {
        $o = $this->user('own13.m@mseuf.edu.ph', ['Organizer']);
        $e = $this->event($o);
        $e->update(['enable_certificates' => false]);
        $p = $this->user('p13.m@mseuf.edu.ph');
        $this->requirements($e, false, true, false);
        $this->attend($e, $p, 'Present');

        $this->assertFalse($this->eligible($e, $p));
    }

    // ---- Configuration guards -------------------------------------------

    public function test_saving_with_no_requirement_selected_is_refused(): void
    {
        $o = $this->user('own14.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", [
                'require_registration' => false,
                'require_attendance'   => false,
                'require_survey'       => false,
            ])->assertStatus(422);
    }

    /** An unsatisfiable prerequisite is refused rather than silently ignored. */
    public function test_requiring_a_survey_when_the_event_has_none_is_refused(): void
    {
        $o = $this->user('own15.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        // No survey created for this event.

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", ['require_survey' => true])
            ->assertStatus(422);
    }

    public function test_requiring_a_survey_is_allowed_once_one_exists(): void
    {
        $o = $this->user('own16.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);
        $this->survey($e);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", ['require_survey' => true])
            ->assertOk()->assertJsonPath('data.require_survey', true);
    }

    public function test_the_organizer_can_switch_to_registration_only(): void
    {
        $o = $this->user('own17.m@mseuf.edu.ph', ['Organizer']); $e = $this->event($o);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", [
                'require_registration' => true, 'require_attendance' => false,
            ])->assertOk()
            ->assertJsonPath('data.require_registration', true)
            ->assertJsonPath('data.require_attendance', false);
    }

    // ---- Configuring requirements while the event is a DRAFT ---------------

    /** A draft event, the state an organizer plans a certificate in. */
    private function draftEvent(User $owner): Event
    {
        return Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Planned Event', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(10), 'end_datetime' => now()->addDays(10)->addHours(4),
            'visibility_type' => 'Public', 'event_status' => 'Draft',
            'enable_registration' => true, 'enable_surveys' => true,
            'enable_certificates' => true,
        ]);
    }

    /**
     * THE QA FINDING: Require Survey could not be selected before a survey
     * existed, which forced the survey to be written before the certificate
     * could be planned.
     */
    public function test_survey_completion_can_be_required_while_the_event_is_a_draft(): void
    {
        $o = $this->user('draft.cert@mseuf.edu.ph', ['Organizer']);
        $e = $this->draftEvent($o);

        $this->assertFalse($e->surveys()->exists(), 'The draft deliberately has no survey yet.');

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", ['require_survey' => true])
            ->assertOk();

        $this->assertTrue((bool) EventCertificate::where('event_id', $e->event_id)
            ->value('require_survey'));
    }

    /** All three requirements are configurable in a draft. */
    public function test_all_three_requirements_are_configurable_in_a_draft(): void
    {
        $o = $this->user('draft.cert2@mseuf.edu.ph', ['Organizer']);
        $e = $this->draftEvent($o);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", [
                'require_registration' => true,
                'require_attendance'   => true,
                'require_survey'       => true,
            ])->assertOk();

        $cfg = EventCertificate::where('event_id', $e->event_id)->first();
        $this->assertTrue((bool) $cfg->require_registration);
        $this->assertTrue((bool) $cfg->require_attendance);
        $this->assertTrue((bool) $cfg->require_survey);
    }

    /**
     * The rule did not disappear, it moved to where it can bite. A LIVE event
     * with no survey still refuses the requirement, because a published event
     * with an unsatisfiable prerequisite strands real participants.
     */
    public function test_a_published_event_with_no_survey_still_refuses_the_requirement(): void
    {
        $o = $this->user('live.cert@mseuf.edu.ph', ['Organizer']);
        $e = $this->draftEvent($o);
        $e->update(['event_status' => 'Published', 'published_at' => now()]);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", ['require_survey' => true])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SURVEY_REQUIREMENT_UNAVAILABLE');
    }

    /** PUBLISH is the gate: a plan that cannot be kept must not reach anyone. */
    public function test_publishing_is_blocked_when_a_required_survey_does_not_exist(): void
    {
        $o = $this->user('pub.cert@mseuf.edu.ph', ['Organizer']);
        $e = $this->draftEvent($o);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", ['require_survey' => true])
            ->assertOk();

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/publish")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CERTIFICATE_REQUIRES_SURVEY');

        $this->assertSame('Draft', $e->fresh()->event_status);
    }

    /** With the survey in place the same event publishes normally. */
    public function test_publishing_succeeds_once_the_survey_exists(): void
    {
        $o = $this->user('pub.cert2@mseuf.edu.ph', ['Organizer']);
        $e = $this->draftEvent($o);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", ['require_survey' => true])
            ->assertOk();

        Survey::create([
            'event_id' => $e->event_id, 'title' => 'Evaluation',
            'opening_datetime' => now(), 'closing_datetime' => now()->addDays(30),
            'anonymous_mode' => true, 'survey_status' => 'Draft',
        ]);

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/publish")
            ->assertOk();

        $this->assertSame('Published', $e->fresh()->event_status);
    }

    /** An event that requires no survey is unaffected by any of this. */
    public function test_publishing_is_unaffected_when_survey_is_not_required(): void
    {
        $o = $this->user('pub.cert3@mseuf.edu.ph', ['Organizer']);
        $e = $this->draftEvent($o);

        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/events/{$e->event_id}/certificate", [
                'require_attendance' => true, 'require_survey' => false,
            ])->assertOk();

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/events/{$e->event_id}/publish")
            ->assertOk();
    }
}
