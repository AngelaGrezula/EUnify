<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\{
    AuthController, UserController, EventController, AttendanceController,
    SurveyController, ParticipationController, NotificationController, ActivityLogController,
    PresetController, SurveyTemplateController, CertificateController, ReportController,
    EventReportController,
    GuestController
};

/*
|--------------------------------------------------------------------------
| EUnify API v1
|--------------------------------------------------------------------------
| Every route below maps to an approved feature, a real workflow, a database
| table, and an authorized actor.
|
| DELIBERATELY ABSENT - these features are out of scope:
|   * budget proposal creation / line items / totals  (upload only)
|   * Zoom or any third-party attendance integration
|   * SSO, RFID, event approval routing
|   * financial management, liquidation, auditing
|   * participant-generated QR / organizer scanning a participant's code
|   * any write route on activity_logs
|
| Reporting (Sprint 4) - analytics, Google Gemini API narrative draft, organizer
| review and approval, PDF, report library and archive - is under EVENT REPORT
| LIBRARY below. WebSocket channel authorization lives in routes/channels.php.
*/

Route::prefix('v1')->group(function () {

    // ---------- PUBLIC (Sprint 1) ----------
    // #20 - 5 attempts per 15 MINUTES locked people out during ordinary use (a
    // couple of typos and a page reload). 10 per minute still stops brute force
    // - an attacker gets 10 guesses a minute, not thousands - while a real user
    // who mistypes twice is never blocked. Protection kept, usability restored.
    /*
    |--------------------------------------------------------------------------
    | EVERY THROTTLE CARRIES ITS OWN NAME, AND THAT IS NOT COSMETIC
    |--------------------------------------------------------------------------
    |
    | The third argument to `throttle` is ThrottleRequests' $prefix, and it is
    | the ONLY thing that separates one limiter's counter from another's. The
    | middleware builds its cache key as
    |
    |     $prefix . resolveRequestSignature($request)
    |
    | and for an unauthenticated request that signature is
    | formatIdentifier($route->getDomain() . '|' . $request->ip()) - the ROUTE
    | URI IS NOT IN IT. With no prefix, every public throttled route shared one
    | counter per IP while each compared it against its own ceiling, so the
    | lowest ceiling tripped first: three requests to ANY of these endpoints
    | exhausted forgot-password (max 3), and a forgot-password request then put
    | a 60-minute decay on the shared counter, which could lock out login too.
    | Authenticated routes had the same defect keyed on the user id, so scanning
    | a QR code ate into the AI generation budget.
    |
    | Naming each one gives it its own bucket. No ceiling was raised: the limits
    | below are exactly as they were, they just no longer consume each other.
    */
    Route::post('auth/login',           [AuthController::class,'login'])->middleware('throttle:10,1,login');
    Route::post('auth/refresh',         [AuthController::class,'refresh'])->middleware('throttle:30,1,refresh');
    Route::post('auth/activate',        [AuthController::class,'activate'])->middleware('throttle:5,15,activate');
    Route::post('auth/forgot-password', [AuthController::class,'forgotPassword'])->middleware('throttle:3,60,forgot-password');
    Route::post('auth/reset-password',  [AuthController::class,'resetPassword'])->middleware('throttle:5,15,reset-password');
    // ---- GUEST PARTICIPANTS ------------------------------------------------
    // Registration is public and throttled; everything else requires the
    // Sanctum token issued here. The old base64 guest-access endpoint has been
    // REMOVED: base64 is an encoding, not a credential, and anyone could encode
    // a different id to read another guest's data.
    //
    // Access is EMAIL-FIRST: step one says whether this address already has a
    // guest identity, and returns a session only when it does. An address with
    // no identity gets no token - just an instruction to register - so the
    // lookup cannot be used to obtain a session for somebody else.
    Route::post('guest/access',   [GuestController::class,'access'])->middleware('throttle:10,15,guest-access');
    Route::post('guest/register', [GuestController::class,'register'])->middleware('throttle:10,15,guest-register');
    // Redeeming the one-time code is the ONLY route that mints a guest token.
    // Throttled in its own right so the per-code attempt ceiling cannot be
    // sidestepped by requesting a fresh code between guesses.
    Route::post('guest/verify',   [GuestController::class,'verify'])->middleware('throttle:10,15,guest-verify');

    /*
     | AUTHENTICATED GUEST AREA
     |
     | Deliberately NOT inside the university group. That group applies
     | 'account.active', which reads $user->account_status - a column a
     | GuestParticipant does not have, so the comparison against 'Active' was
     | always unequal and every authenticated guest request was refused with 403.
     |
     | Guests get the same auth:sanctum driver (personal_access_tokens is
     | polymorphic) plus their own active-status check. The guest is resolved
     | from the token; no endpoint here accepts a guest identifier.
     */
    Route::middleware(['auth:sanctum', 'guest.active'])->group(function () {
        Route::get ('guest/me',                        [GuestController::class,'me']);
        Route::post('guest/logout',                    [GuestController::class,'logout']);
        Route::get ('guest/dashboard',                 [GuestController::class,'dashboard']);
        // DISCOVERY vs PARTICIPATION, kept as two endpoints because they are two
        // different questions. The calendar shows everything a guest may SEE
        // (a Public event with external participation off included); the events
        // list carries only what they may JOIN. Both answers are decided here,
        // so neither client has to re-derive a visibility rule.
        Route::get ('guest/calendar',                  [GuestController::class,'calendar']);
        // DERIVED from the guest's own participation state - notifications.user_id
        // is FK-bound to users, so a guest cannot own stored rows. Same shape as
        // the stored feed, so the same client list renders it.
        Route::get ('guest/notifications',             [GuestController::class,'notifications']);
        Route::get ('guest/events',                    [GuestController::class,'events']);
        Route::get ('guest/events/{event}',            [GuestController::class,'eventDetails']);
        Route::get ('guest/events/{event}/poster',     [GuestController::class,'poster']);
        Route::post('guest/events/{event}/register',   [GuestController::class,'registerForEvent']);
        // ATTENDANCE. The same AttendanceService the participant routes use -
        // it already accepts an external participant, so these are wrappers
        // that supply the guest's participation row, not a second mechanism.
        // Online events need none of this: the organizer's report establishes
        // attendance, and the result simply appears in my_attendance.
        Route::get ('guest/events/{event}/sessions',   [GuestController::class,'sessions']);
        Route::post('guest/attendance/check-in',       [GuestController::class,'checkIn'])
            ->middleware('throttle:20,1,guest-check-in');
        Route::post('guest/attendance/check-out',      [GuestController::class,'checkOut']);
        // Survey. The SAME surveys table, questions, service and anonymity rule
        // as the university route - this is the guest-facing entrance to it,
        // not a second survey system.
        Route::get ('guest/surveys/{survey}',          [GuestController::class,'survey']);
        Route::post('guest/surveys/{survey}/submit',   [GuestController::class,'submitSurvey']);
        Route::get ('guest/events/{event}/certificate',[GuestController::class,'certificateEligibility']);
        Route::get ('guest/events/{event}/certificate/download',
                                                       [GuestController::class,'downloadCertificate']);
    });

    // ---------- AUTHENTICATED ----------
    // 'password.changed' refuses every route except change-password / me /
    // logout / refresh while must_change_password is set, so an administrator's
    // temporary password cannot be used as an ordinary one.
    Route::middleware(['auth:sanctum','account.active','password.changed'])->group(function () {

        // ----- Auth / session (Sprint 1) -----
        Route::get ('auth/me',              [AuthController::class,'me']);
        Route::post('auth/logout',          [AuthController::class,'logout']);
        Route::post('auth/logout-all',      [AuthController::class,'logoutAll']);
        Route::post('auth/change-password', [AuthController::class,'changePassword']);
        Route::get ('auth/sessions',        [AuthController::class,'sessions']);
        Route::delete('auth/sessions/{id}', [AuthController::class,'revokeSession']);

        // ----- Profile (Sprint 1) -----
        Route::get  ('profile', [AuthController::class,'me']);
        Route::patch('profile', [UserController::class,'updateProfile']);

        // Minimal user lookup for collaborator / invitation pickers.
        // Returns the RESTRICTED participant view only (name, department,
        // classification) - never email or institutional identifiers.
        // Profile picture: own picture, or anyone's if administrator.
        Route::post('users/{user}/avatar', [UserController::class,'uploadAvatar']);
        Route::get   ('users/{user}/avatar', [UserController::class,'avatar']);
        Route::delete('users/{user}/avatar', [UserController::class,'deleteAvatar']);

        Route::get('users/lookup', [UserController::class,'lookup'])
            ->middleware('role:Organizer,Administrator');

        // ----- Reference data -----
        Route::get('reference/users',  [UserController::class,'referenceData']);
        Route::get('reference/events', [EventController::class,'referenceData']);

        // ----- User management (Sprint 1) - Administrator only -----
        Route::middleware('role:Administrator')->group(function () {
            Route::get   ('users',                    [UserController::class,'index']);
            Route::post  ('users',                    [UserController::class,'store']);
            // Dry run first: the administrator approves a preview before any
            // account is created. Same validation rules as the real import.
            Route::post  ('users/import/preview',     [UserController::class,'importPreview']);
            Route::post  ('users/import',             [UserController::class,'import']);
            Route::get   ('users/{user}',             [UserController::class,'show']);
            Route::patch ('users/{user}',             [UserController::class,'update']);
            Route::patch ('users/{user}/status',      [UserController::class,'changeStatus']);
            Route::post  ('users/{user}/reset-password',[UserController::class,'resetPassword']);
            // S - reissue activation for an account still Pending Activation.
            Route::post  ('users/{user}/regenerate-activation',[UserController::class,'regenerateActivation']);
            Route::put   ('users/{user}/roles',       [UserController::class,'syncRoles']);
            Route::delete('users/{user}',             [UserController::class,'destroy']);
            Route::get   ('activity-logs',            [ActivityLogController::class,'index']);

            // Institution presets. The approved API design already specified
            // administrator write access to these lookups; only the read side
            // existed, which forced raw database editing. Same tables, no new
            // permission concept.
            //   preset = event-categories | venues | collaborator-types
            //          | departments | classifications
            Route::get   ('presets/{preset}',      [PresetController::class,'index']);
            Route::post  ('presets/{preset}',      [PresetController::class,'store']);
            Route::patch ('presets/{preset}/{id}', [PresetController::class,'update']);
            Route::delete('presets/{preset}/{id}', [PresetController::class,'destroy']);
        });

        // ----- Events (Sprint 2) -----
        Route::get ('events',               [EventController::class,'index']);
        Route::get ('events/calendar',      [EventController::class,'calendar']);
        Route::post('events/check-conflicts',[EventController::class,'checkConflicts']);
        Route::get ('events/{event}',       [EventController::class,'show']);

        // UPDATE is authorized by POLICY, not by role.
        //
        // Editing an event is a per-event grant, not a role: EventPolicy::update
        // admits an administrator, the main organizer, or an ACCEPTED
        // collaborator holding can_edit_event, and refuses everyone else. While
        // this route sat inside the role group below, a legitimately granted
        // collaborator who does not happen to hold the Organizer role was
        // rejected with 403 by the middleware before the policy could look at
        // their grant at all, so they could never save the contribution they
        // were invited to make.
        //
        // The endpoint is NOT unprotected: it stays behind auth:sanctum and
        // account.active, and EventController::update() calls
        // authorize('update', $event) as its first statement. A user with no
        // relationship to the event still gets 403 - from the policy now,
        // rather than from the role gate.
        //
        // Deliberately narrow: publish, status, destroy, collaborator
        // management, programme items, attachments and every other write route
        // stay role-gated below. Lifecycle authority is unchanged.
        Route::patch('events/{event}', [EventController::class,'update']);

        Route::middleware('role:Organizer,Administrator')->group(function () {
            Route::post  ('events',                  [EventController::class,'store']);
            Route::post  ('events/{event}/publish',  [EventController::class,'publish']);
            Route::post  ('events/{event}/status',   [EventController::class,'changeStatus']);
            Route::delete('events/{event}',          [EventController::class,'destroy']);

            // Collaboration
            Route::get   ('events/{event}/collaborators',                [EventController::class,'collaborators']);
            Route::post  ('events/{event}/collaborators',                [EventController::class,'addCollaborator']);
            Route::delete('events/{event}/collaborators/{collaborator}', [EventController::class,'removeCollaborator']);
            // Delete the association once it is already Revoked/Declined.
            Route::delete('events/{event}/collaborators/{collaborator}/purge', [EventController::class,'deleteCollaborator']);

            // Programme flow ("Flow" tab)
            Route::post  ('events/{event}/program-items',        [EventController::class,'addProgramItem']);
            Route::put   ('events/{event}/program-items/{item}', [EventController::class,'updateProgramItem']);
            Route::delete('events/{event}/program-items/{item}', [EventController::class,'deleteProgramItem']);

            // Invitations
            Route::post('events/{event}/invitations', [EventController::class,'invite']);

            // Attachments - poster / budget document / online attendance report.
            // All are STORED ONLY; none is parsed or interpreted.
            Route::post  ('events/{event}/attachments', [ParticipationController::class,'uploadAttachment']);
            Route::delete('attachments/{attachment}',   [ParticipationController::class,'deleteAttachment']);

            // External participants
            Route::get   ('events/{event}/external-participants',               [ParticipationController::class,'externalParticipants']);
            Route::post  ('events/{event}/external-participants',               [ParticipationController::class,'addExternalParticipant']);
            Route::delete('events/{event}/external-participants/{participant}', [ParticipationController::class,'removeExternalParticipant']);

            Route::get ('events/{event}/registrations', [ParticipationController::class,'registrations']);
            Route::post('events/{event}/announce',      [NotificationController::class,'announce']);
            Route::get ('events/{event}/activity-logs', [ActivityLogController::class,'forEvent']);
        });

        // Collaboration response - the INVITED user, who may be any role
        Route::post('collaborations/{collaborator}/respond', [EventController::class,'respondToCollaboration']);

        // ----- Registration (Sprint 2) -----
        Route::post  ('events/{event}/register', [ParticipationController::class,'register']);
        Route::delete('events/{event}/register', [ParticipationController::class,'cancelRegistration']);

        // Policy-gated file download
        Route::get('attachments/{attachment}/download', [ParticipationController::class,'downloadAttachment']);

        // ----- Attendance (Sprint 3) -----
        // Reading an event's attendance sessions is a PARTICIPANT action: the
        // mobile app needs it to show "Check-In Attendance" and reach the
        // scanner. AttendanceController::sessions() already calls
        // authorize('view', $event), so a user who cannot see the event still
        // gets 403. Every organizer action below stays role-gated.
        Route::get('events/{event}/sessions', [AttendanceController::class,'sessions']);

        // Reading the programme is a PARTICIPANT action - the agenda is part of
        // the published event. programItems() authorizes 'view' on the event, so
        // someone who cannot see the event still gets 403. Creating, editing and
        // deleting items stay organizer-only below.
        Route::get('events/{event}/program-items', [EventController::class,'programItems']);

        // Organizer side: create sessions, open them, display the ROTATING QR.
        Route::middleware('role:Organizer,Administrator')->group(function () {
            Route::post('events/{event}/sessions',   [AttendanceController::class,'createSession']);
            Route::patch ('sessions/{session}',      [AttendanceController::class,'updateSession']);
            Route::delete('sessions/{session}',      [AttendanceController::class,'deleteSession']);
            Route::post('sessions/{session}/open',   [AttendanceController::class,'openSession']);
            Route::post('sessions/{session}/close',  [AttendanceController::class,'closeSession']);

            // The organizer's QR display polls this at the rotation interval.
            Route::get ('sessions/{session}/qr',     [AttendanceController::class,'currentQr']);

            Route::get ('sessions/{session}/records',[AttendanceController::class,'records']);
            Route::get ('sessions/{session}/live',   [AttendanceController::class,'live']);
            Route::post('sessions/{session}/manual', [AttendanceController::class,'manual']);
            Route::post('attendance/{record}/adjust',[AttendanceController::class,'adjust']);
            // Correct a record's check-in / check-out times (manageAttendance, audited).
            Route::post('attendance/{record}/correct-times',[AttendanceController::class,'correctTimes']);
            Route::post('adjustments/{adjustment}/resolve',[AttendanceController::class,'resolveDispute']);
        });

        // Participant side: SCAN the organizer's code. There is no route for a
        // participant to generate a code, by design.
        Route::post('attendance/check-in',  [AttendanceController::class,'checkIn'])->middleware('throttle:20,1,check-in');
        Route::post('attendance/check-out', [AttendanceController::class,'checkOut']);
        Route::post('attendance/dispute',   [AttendanceController::class,'dispute']);
        Route::get ('my-attendance',        [AttendanceController::class,'myAttendance']);

        // ----- Surveys (Sprint 3) -----
        Route::get('survey-templates', [SurveyController::class,'templates']);

        // SURVEY TEMPLATES.
        //
        // Not role-gated as a group: an organizer owns their own templates and
        // an administrator owns the system ones, and that distinction is
        // per-template, not per-role. SurveyTemplateController checks ownership
        // on every action, refusing an organizer who tries to edit a system
        // template while still letting them duplicate it.
        Route::get   ('survey-templates/{template}',            [SurveyTemplateController::class,'show']);
        Route::post  ('survey-templates',                       [SurveyTemplateController::class,'store']);
        Route::patch ('survey-templates/{template}',            [SurveyTemplateController::class,'update']);
        Route::delete('survey-templates/{template}',            [SurveyTemplateController::class,'destroy']);
        Route::post  ('survey-templates/{template}/questions',  [SurveyTemplateController::class,'addQuestion']);
        Route::patch ('survey-templates/{template}/questions/{question}',
                                                                [SurveyTemplateController::class,'updateQuestion']);
        Route::delete('survey-templates/{template}/questions/{question}',
                                                                [SurveyTemplateController::class,'deleteQuestion']);
        Route::post  ('survey-templates/{template}/duplicate',  [SurveyTemplateController::class,'duplicate']);
        Route::post  ('survey-templates/{template}/apply/{survey}',
                                                                [SurveyTemplateController::class,'applyToSurvey']);
        Route::post  ('surveys/{survey}/save-as-template',      [SurveyTemplateController::class,'saveSurveyAsTemplate']);

        // ---- EVENT REPORTS (not analytics: an on-screen operational listing)
        Route::get('reports/events', [ReportController::class,'events']);

        // ---- EVENT REPORT LIBRARY (Sprint 4)
        // Analytics -> Google Gemini API draft -> organizer review/edit ->
        // organizer approval -> PDF -> archive. Authorized per event inside the
        // controller through EventPolicy viewReport / manageReport / approveReport.
        Route::get ('reports',                              [EventReportController::class,'library']);
        Route::get ('reports/candidates',                   [EventReportController::class,'candidates']);
        Route::get ('reports/ai-diagnostics',               [EventReportController::class,'aiDiagnostics']);
        Route::get ('events/{event}/report',                [EventReportController::class,'forEvent']);
        Route::post('events/{event}/report',                [EventReportController::class,'store']);
        Route::get ('reports/{report}',                     [EventReportController::class,'show'])->whereNumber('report');
        Route::get ('reports/{report}/versions/{version}',  [EventReportController::class,'version'])->whereNumber(['report','version']);
        Route::post('reports/{report}/generate',            [EventReportController::class,'generate'])
             ->whereNumber('report')->middleware('throttle:10,1,ai-generate');   // each call is a paid third-party request
        Route::post('reports/{report}/versions',            [EventReportController::class,'save'])->whereNumber('report');
        Route::post('reports/{report}/versions/{version}/restore',
                                                            [EventReportController::class,'restore'])->whereNumber(['report','version']);
        Route::post('reports/{report}/finalize',            [EventReportController::class,'finalize'])->whereNumber('report');
        Route::post('reports/{report}/reopen',              [EventReportController::class,'reopen'])->whereNumber('report');
        Route::post('reports/{report}/archive',             [EventReportController::class,'archive'])->whereNumber('report');
        Route::post('reports/{report}/unarchive',           [EventReportController::class,'unarchive'])->whereNumber('report');
        Route::get ('reports/{report}/pdf',                 [EventReportController::class,'pdf'])->whereNumber('report');



        // ---- ONLINE ATTENDANCE REPORT (Online / Hybrid events)
        // A functional attendance input, not a stored document: the CSV is
        // parsed, matched and reconciled into real attendance records.
        Route::post('events/{event}/online-attendance', [AttendanceController::class,'importOnlineAttendance']);
        Route::get ('events/{event}/online-attendance', [AttendanceController::class,'onlineAttendanceImports']);

        // The upload ceiling that ACTUALLY applies, so the UI never advertises
        // a size the server will reject.
        Route::get('config/upload-limits', function () {
            $bytes = \App\Services\FileStorageService::effectiveMaxBytes();
            return response()->json(['success' => true, 'data' => [
                'max_bytes'      => $bytes,
                'max_mb'         => round($bytes / 1048576, 1),
                'configured_mb'  => (int) config('eunify.max_upload_mb'),
                'php_upload_max' => ini_get('upload_max_filesize'),
                'php_post_max'   => ini_get('post_max_size'),
            ]]);
        });

        // ---- CERTIFICATE OF PARTICIPATION
        // Configuration is organizer-side, authorized by EventPolicy::update
        // inside the controller. Download is participant-side and takes no user
        // parameter, so nobody can request another participant's certificate.
        Route::get  ('events/{event}/certificate',              [CertificateController::class,'show']);
        Route::post ('events/{event}/certificate/toggle',       [CertificateController::class,'toggle']);
        Route::patch('events/{event}/certificate',              [CertificateController::class,'update']);
        Route::post ('events/{event}/certificate/template',     [CertificateController::class,'uploadTemplate']);
        Route::post ('events/{event}/certificate/preview',      [CertificateController::class,'preview']);
        Route::get  ('events/{event}/certificate/eligibility',  [CertificateController::class,'myEligibility']);
        Route::get  ('events/{event}/certificate/download',     [CertificateController::class,'download']);
        Route::get('events/{event}/surveys', [SurveyController::class,'index']);

        Route::middleware('role:Organizer,Administrator')->group(function () {
            Route::post  ('events/{event}/surveys',              [SurveyController::class,'store']);
            Route::patch ('surveys/{survey}',                    [SurveyController::class,'update']);
            Route::post  ('surveys/{survey}/questions',          [SurveyController::class,'addQuestion']);
            // Accepts BOTH verbs. PATCH is the correct verb for a partial
            // update and is what the sibling template route already uses
            // (survey-templates/{template}/questions/{question}); the existing
            // web client sends PUT. Registering only PUT made an otherwise
            // valid PATCH return 405, and silently changing the verb would
            // have broken that client. The controller handles partial payloads
            // either way, so both map to the same action.
            Route::match(['put','patch'], 'surveys/{survey}/questions/{question}',
                [SurveyController::class,'updateQuestion']);
            Route::delete('surveys/{survey}/questions/{question}',[SurveyController::class,'deleteQuestion']);
            Route::post  ('surveys/{survey}/open',               [SurveyController::class,'open']);
            Route::post  ('surveys/{survey}/close',              [SurveyController::class,'close']);
            Route::get   ('surveys/{survey}/results',            [SurveyController::class,'results']);
            // #6 - individual responses, paginated. Anonymity preserved.
            Route::get   ('surveys/{survey}/responses',          [SurveyController::class,'responses']);
            // Survey access requests - organizer queue + decision.
            Route::get ('surveys/{survey}/access-requests', [SurveyController::class,'accessRequests']);
            Route::post('surveys/{survey}/access-requests/{accessRequest}/resolve',
                        [SurveyController::class,'resolveAccessRequest']);
        });

        Route::get ('surveys/{survey}',        [SurveyController::class,'show']);
        Route::post('surveys/{survey}/submit', [SurveyController::class,'submit']);
        // A participant who is not eligible may ask the organizer to unlock it.
        Route::post('surveys/{survey}/request-access', [SurveyController::class,'requestAccess']);
        Route::get ('surveys/{survey}/my-access-request', [SurveyController::class,'myAccessRequest']);
        Route::get ('my-surveys',              [SurveyController::class,'mySurveys']);

        // ----- Notifications -----
        Route::get  ('notifications',               [NotificationController::class,'index']);
        Route::get  ('notifications/unread-count',  [NotificationController::class,'unreadCount']);
        Route::patch('notifications/read-all',      [NotificationController::class,'markAllRead']);
        Route::patch('notifications/{notification}/read',[NotificationController::class,'markRead']);
    });
});
