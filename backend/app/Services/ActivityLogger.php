<?php
namespace App\Services;

use App\Models\ActivityLog;

/**
 * THE ADMINISTRATIVE AUDIT TRAIL - NOT A HISTORY OF EVERY USER ACTION.
 *
 * Append-only, written by services, never by clients. The API exposes read
 * routes only.
 *
 * WHY THIS FILTERS. Every login, every QR scan and every survey submission used
 * to become a row here. At EUnify's real size - roughly 9,000 accounts - one
 * event's attendance alone could write thousands of entries, and an audit trail
 * that records everything records nothing: the administrative action you need to
 * trace is buried under routine traffic that the attendance, registration and
 * survey tables already hold authoritatively.
 *
 * THE RULE, in one place rather than scattered over 40 call sites:
 *
 *   If the action represents a significant administrative change, override,
 *   configuration change, security-sensitive administrative action, or an
 *   important event/report lifecycle action that may need to be traced later,
 *   it is recorded. Otherwise it is not.
 *
 * Call sites are deliberately left alone. A caller still reports what it did;
 * this decides whether it belongs in the audit trail. Moving an action between
 * the two lists below is the whole of the change needed to reclassify it, and
 * nothing about the underlying feature is affected either way - dropping
 * attendance.checked_in from the log does not alter a single attendance record.
 */
class ActivityLogger
{
    /**
     * RECORDED. Significant administrative, lifecycle and security actions.
     *
     * An allow-list, not a deny-list, because the failure mode matters: a
     * missing audit entry is visible and fixable, while a routine action
     * accidentally left in would quietly drown the trail at scale. Anything not
     * named here is not recorded, and ActivityLoggerCoverageTest fails if any
     * action string used in the application is missing from BOTH lists - so a
     * new action cannot be forgotten silently.
     */
    public const AUDITABLE = [
        // --- Event lifecycle -------------------------------------------------
        'event.created',
        'event.updated',
        'event.published',
        'event.status_changed',          // covers cancelled / on-hold / resumed / completed / archived
        'event.deleted',

        // --- Collaboration and access ---------------------------------------
        'event.collaborator_added',
        'event.collaborator_revoked',
        'event.collaborator_deleted',
        'event.external_participant_added',

        // --- Attendance ADMINISTRATION (never routine scans) -----------------
        'attendance.session_created',
        'attendance.session_deleted',
        'attendance.session_rescheduled', // a session's date corrected by eunify:session-date-fix, before/after kept
        'attendance.manual_recorded',    // organizer recorded someone by hand, with a reason
        'attendance.adjusted',           // a status was corrected after the fact
        'attendance.time_corrected',     // check-in/out times corrected by an organizer, before/after kept
        'attendance.dispute_resolved',
        'attendance.online_report_applied',

        // --- Reporting lifecycle ---------------------------------------------
        'report.created',
        'report.ai_draft_generated',
        'report.finalized',
        'report.reopened',
        'report.archived',
        'report.unarchived',
        'report.exported',

        // --- Survey and certificate configuration ----------------------------
        'survey.created',
        'survey.access_requested',       // the exception path, not per-participant traffic
        'survey.access_approved',        // SurveyController logs 'survey.access_'.strtolower($status),
        'survey.access_rejected',        // and $status is Approved | Rejected

        // --- Institution configuration ---------------------------------------
        'preset.created',
        'preset.updated',
        'preset.deactivated',
        'preset.deleted',

        // --- Event documents --------------------------------------------------
        'attachment.uploaded',           // changes what an event carries

        // --- User administration ----------------------------------------------
        'user.created',
        'user.updated',
        'user.roles_changed',
        'user.status_changed',
        'user.deleted',
        'user.activation_reissued',
        'user.password_reset_issued',
        // An administrator set a temporary password for a user who could not
        // reach their email. WHO reset WHOSE account and WHEN - never the
        // password, which CodeDeliveryService and this logger both refuse to
        // carry.
        'user.temporary_password_issued',

        // --- Security-sensitive account events ---------------------------------
        // Routine login and logout are NOT here; these are not routine.
        'auth.activated',
        'auth.password_reset',
        'auth.logout_all',               // every session for an account revoked
        'auth.token_reuse_detected',     // a rotated refresh token was replayed
    ];

    /**
     * NOT RECORDED. High-volume routine activity, listed explicitly so the
     * omission is a decision on the record rather than an oversight.
     *
     * In every case the feature's own table remains the authoritative account
     * of what happened: attendance_records for a scan, event_registrations for
     * a registration, survey_submissions for a submission.
     */
    public const ROUTINE = [
        'auth.login',                    // ~9,000 accounts; says nothing administrative
        'auth.logout',
        'attendance.checked_in',         // attendance_records is the authority
        'event.registered',              // event_registrations is the authority
        'event.registration_cancelled',
        'survey.submitted',              // survey_submissions is the authority
        'attachment.downloaded',         // reading a document is not a change
        'user.avatar_updated',           // self-service profile detail
        'user.avatar_removed',
    ];

    /** Is this action part of the administrative audit trail? */
    public static function isAuditable(string $actionType): bool
    {
        return in_array($actionType, self::AUDITABLE, true);
    }

    /** 'auditable' | 'routine' | 'unclassified' - used by the coverage test. */
    public static function classify(string $actionType): string
    {
        return match (true) {
            in_array($actionType, self::AUDITABLE, true) => 'auditable',
            in_array($actionType, self::ROUTINE, true)   => 'routine',
            default                                      => 'unclassified',
        };
    }

    /** The modules that can appear, for the filter controls. */
    public static function modules(): array
    {
        return ['Events', 'Attendance', 'Reporting', 'Survey', 'Users', 'Authentication', 'Configuration'];
    }

    public static function log(string $actionType, string $module, string $description,
        ?int $userId = null, ?string $targetType = null, ?int $targetId = null, ?array $changes = null): void
    {
        // Routine traffic never reaches the table. The caller is unaffected:
        // nothing here throws, and nothing here touches the caller's own data.
        if (! self::isAuditable($actionType)) {
            return;
        }

        $request = request();
        ActivityLog::create([
            'user_id'            => $userId ?? optional(auth()->user())->user_id,
            'action_type'        => $actionType,
            'module_name'        => $module,
            'target_type'        => $targetType,
            'target_id'          => $targetId,
            'description'        => $description,
            'changes_json'       => $changes,
            'ip_address'         => $request?->ip(),
            'device_information' => substr((string) $request?->userAgent(), 0, 255),
            'created_at'         => now(),
        ]);
    }
}
