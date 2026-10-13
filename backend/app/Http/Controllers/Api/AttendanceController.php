<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Event, AttendanceSession, AttendanceRecord, AttendanceAdjustment, EventExternalParticipant};
use App\Services\{AttendanceService, QrTokenService, ActivityLogger};
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function __construct(
        private AttendanceService $attendance,
        private QrTokenService $qr,
    ) {}

    public function sessions(Request $request, Event $event)
    {
        $this->authorize('view', $event);
        $user = $request->user();

        $full = $user->can('manageAttendance', $event);
        if (! $full && ! $user->can('participate', $event) && ! $user->can('viewManagement', $event)) {
            return $this->fail('NOT_ELIGIBLE', 'This event is not open to you.', 403);
        }

        $this->attendance->syncSchedule($event->event_id);

        if (! $full) {
            return $this->ok($event->attendanceSessions()->orderBy('session_start')->get()
                ->map(fn ($s) => self::participantSessionShape($s))->values());
        }


        return $this->ok(
            $event->attendanceSessions()
                ->withCount('records')
                ->orderBy('session_start')
                ->get()
                ->map(function ($s) {
                    $s->has_records = $s->records_count > 0;
                    return $s;
                })
        );
    }

    public static function participantSessionShape(AttendanceSession $s): array
    {
        return [
            'session_id'       => $s->session_id,
            'event_id'         => $s->event_id,
            'session_name'     => $s->session_name,
            'session_start'    => $s->session_start,
            'session_end'      => $s->session_end,
            'grace_minutes'    => $s->grace_minutes,
            'session_status'   => $s->session_status,
            'effective_status' => $s->effectiveStatus(),
            'is_open'          => $s->isOpen(),
            'has_expired'      => $s->hasExpired(),
            'require_geofence' => (bool) $s->require_geofence,
            'require_checkout' => (bool) $s->require_checkout,
        ];
    }

    public function createSession(Request $request, Event $event)
    {
        $this->authorize('manageAttendance', $event);

        $data = $request->validate([
            'session_name'           => ['required','string','max:200'],
            'session_start'          => ['required','date'],
            'session_end'            => ['required','date','after:session_start'],
            'grace_minutes'          => ['nullable','integer','min:0','max:240'],
            'require_checkout'       => ['boolean'],
            'require_geofence'       => ['boolean'],
            'geofence_latitude'      => ['nullable','numeric','between:-90,90'],
            'geofence_longitude'     => ['nullable','numeric','between:-180,180'],
            'geofence_radius_meters' => ['nullable','integer','min:5','max:2000'],
            'qr_rotation_seconds'    => ['nullable','integer','min:10','max:600'],
        ]);

        if (strtotime($data['session_start']) < $event->start_datetime->timestamp
            || strtotime($data['session_end']) > $event->end_datetime->timestamp) {
            return $this->fail('SESSION_OUTSIDE_EVENT',
                'The session must fall within the event start and end times.', 422);
        }

        if (($data['require_geofence'] ?? false)) {
            if (empty($data['geofence_latitude']) || empty($data['geofence_longitude'])) {
                $venue = $event->venue;
                if (! $venue || ! $venue->hasCoordinates()) {
                    return $this->fail('GEOFENCE_COORDINATES_REQUIRED',
                        'Select a preset venue with coordinates, or enter them manually, to require a location check.', 422);
                }
                $data['geofence_latitude']      = $venue->latitude;
                $data['geofence_longitude']     = $venue->longitude;
                $data['geofence_radius_meters'] = $data['geofence_radius_meters'] ?? $venue->geofence_radius_meters;
            }
        }

        $data['event_id']             = $event->event_id;
        $data['gps_tolerance_meters'] = config('eunify.gps_tolerance_meters');
        $data['qr_rotation_seconds']  = $data['qr_rotation_seconds'] ?? config('eunify.qr_rotation_seconds');

        $session = AttendanceSession::create($data);
        ActivityLogger::log('attendance.session_created','Attendance',
            "Created session {$session->session_name}", $request->user()->user_id,'AttendanceSession',$session->session_id);

        return $this->ok($session, [], 201);
    }

    public function updateSession(Request $request, AttendanceSession $session)
    {
        $this->authorize('manageAttendance', $session->event);

        $locked = $session->records()->exists();

        $rules = ['session_name' => ['sometimes','string','max:200']];
        if (! $locked) {
            $rules += [
                'session_start'          => ['sometimes','date'],
                'session_end'            => ['sometimes','date','after:session_start'],
                'grace_minutes'          => ['sometimes','integer','min:0','max:240'],
                'require_checkout'       => ['sometimes','boolean'],
                'require_geofence'       => ['sometimes','boolean'],
                'geofence_radius_meters' => ['sometimes','integer','min:5','max:2000'],
                'qr_rotation_seconds'    => ['sometimes','integer','min:10','max:600'],
            ];
        }

        $data = $request->validate($rules);

        if (($data['require_geofence'] ?? false) && ! $session->geofence_latitude) {
            $venue = $session->event->venue;
            if (! $venue || ! $venue->hasCoordinates()) {
                return $this->fail('GEOFENCE_COORDINATES_REQUIRED',
                    'Select a preset venue with coordinates before requiring a location check.', 422);
            }
            $data['geofence_latitude']  = $venue->latitude;
            $data['geofence_longitude'] = $venue->longitude;
        }

        if (isset($data['session_start']) || isset($data['session_end'])) {
            $start = isset($data['session_start']) ? strtotime($data['session_start']) : $session->session_start->timestamp;
            $end   = isset($data['session_end'])   ? strtotime($data['session_end'])   : $session->session_end->timestamp;
            $event = $session->event;
            if ($start < $event->start_datetime->timestamp || $end > $event->end_datetime->timestamp) {
                return $this->fail('SESSION_OUTSIDE_EVENT',
                    'The session must fall within the event start and end times.', 422);
            }
            if ($end <= $start) {
                return $this->fail('SESSION_WINDOW_INVALID', 'The session must end after it starts.', 422);
            }
        }

        $session->update($data);

        return $this->ok($session->fresh(), $locked
            ? ['note' => 'This session has attendance records, so only its name can be changed.']
            : []);
    }

    public function deleteSession(Request $request, AttendanceSession $session)
    {
        $this->authorize('manageAttendance', $session->event);

        if ($session->records()->exists()) {
            return $this->fail('SESSION_HAS_ATTENDANCE',
                'This session already has attendance records and cannot be deleted. '.
                'Attendance is evidence - close the session instead.', 409);
        }

        if ($session->isOpen()) {
            return $this->fail('SESSION_IS_OPEN',
                'Close the session before deleting it.', 409);
        }
        if (! $session->event->isEditable()) {
            return $this->fail('EVENT_IS_LIVE',
                'This event is live and read-only. Put it on hold first.', 409);
        }

        $this->qr->pruneForSession($session);   
        $name = $session->session_name;
        $eventId = $session->event_id;
        $session->delete();

        ActivityLogger::log('attendance.session_deleted','Attendance',
            "Deleted attendance session {$name}", $request->user()->user_id, 'Event', $eventId);

        return response()->noContent();
    }

    public function openSession(Request $request, AttendanceSession $session)
    {
        $this->authorize('manageAttendance', $session->event);

        if ($session->hasExpired()) {
            return $this->fail('SESSION_EXPIRED',
                'This session ended at '.$session->session_end->format('g:i A').
                ' and can no longer be opened. Record anyone who attended using Manual entry, '.
                'or change the session end time if the schedule itself was wrong.', 409);
        }

        $session->update(['session_status' => 'Open']);
        $token = $this->qr->rotate($session);  
        return $this->ok(['session' => $session->fresh(), 'qr' => $this->qrPayload($session, $token)]);
    }

    public function closeSession(Request $request, AttendanceSession $session)
    {
        $this->authorize('manageAttendance', $session->event);
        $session->update(['session_status' => 'Closed']);
        return $this->ok($session->fresh());
    }

    public function currentQr(Request $request, AttendanceSession $session)
    {
        $this->authorize('manageAttendance', $session->event);

        if ($session->hasExpired()) {
            return $this->fail('SESSION_EXPIRED',
                'This session ended at '.$session->session_end->format('g:i A').
                '. The check-in code is no longer available.', 409);
        }
        if (! $session->isOpen()) {
            return $this->fail('SESSION_NOT_OPEN','Open the session to display the check-in code.',409);
        }
        return $this->ok($this->qrPayload($session, $this->qr->currentToken($session)));
    }

    public function importOnlineAttendance(Request $request, Event $event)
    {
        $this->authorize('manageAttendance', $event);

        $data = $request->validate([
            'file'     => ['required','file','mimes:csv,txt','max:5120'],
            'platform' => ['nullable','string','in:zoom'],
            'dry_run'  => ['nullable','boolean'],
        ]);

        $file    = $request->file('file');
        $dryRun  = (bool) ($data['dry_run'] ?? false);

        $result = app(\App\Services\OnlineAttendanceService::class)->apply(
            $event,
            (string) file_get_contents($file->getRealPath()),
            $data['platform'] ?? 'zoom',
            $request->user()->user_id,
            $file->getClientOriginalName(),
            $dryRun,
        );

        if (! $dryRun) {
            ActivityLogger::log('attendance.online_report_applied', 'Attendance',
                sprintf('Applied online attendance report "%s" to %s - %d attendee(s) matched',
                    $file->getClientOriginalName(), $event->title,
                    (int) ($result['matched_attendees'] ?? 0)),
                $request->user()->user_id, 'Event', $event->event_id, [
                    'file'      => $file->getClientOriginalName(),
                    'platform'  => $data['platform'] ?? 'zoom',
                    'matched'   => (int) ($result['matched_attendees'] ?? 0),
                    'unmatched' => (int) ($result['unmatched_attendees'] ?? 0),
                ]);
        }

        return $this->ok($result);
    }

    public function onlineAttendanceImports(Request $request, Event $event)
    {
        $this->authorize('manageAttendance', $event);

        return $this->ok(
            \App\Models\OnlineAttendanceImport::where('event_id', $event->event_id)
                ->orderByDesc('created_at')->limit(10)->get()
        );
    }

    protected function qrPayload(AttendanceSession $session, $token): array
    {
        return [

            'event_id'          => $session->event_id,
            'token_value'       => $token->token_value,
            'short_code'        => $token->short_code,
            'expires_at'        => $token->expires_at->toIso8601String(),
            'rotation_seconds'  => $session->qr_rotation_seconds,

            'seconds_remaining' => (int) max(0, now()->diffInSeconds($token->expires_at, false)),
        ];
    }

    public function checkIn(Request $request)
    {
        $data = $request->validate([
            'session_id'          => ['required','integer','exists:attendance_sessions,session_id'],
            'token_value'         => ['nullable','string'],
            'short_code'          => ['nullable','string','max:8'],
            'latitude'            => ['nullable','numeric','between:-90,90'],
            'longitude'           => ['nullable','numeric','between:-180,180'],
            'gps_accuracy_meters' => ['nullable','numeric','min:0'],

            'location_mocked'     => ['nullable','boolean'],
            'platform'            => ['nullable','string','in:ios,android,web'],
        ]);

        if (empty($data['token_value']) && empty($data['short_code'])) {
            return $this->fail('QR_REQUIRED','Scan the code displayed by the organizer, or type the short code.',422);
        }

        $session = AttendanceSession::with('event')->findOrFail($data['session_id']);

        $result = $this->attendance->checkIn(
            $session,
            $data['token_value'] ?? null,
            $data['short_code'] ?? null,
            $request->user()->user_id,
            null,
            $data['latitude'] ?? null,
            $data['longitude'] ?? null,
            $data['gps_accuracy_meters'] ?? null,
            array_key_exists('location_mocked', $data) ? (bool) $data['location_mocked'] : null,
            $data['platform'] ?? null
        );

        $record = $result['record'];

        return $this->ok([
            'attendance_id'     => $record->attendance_id,
            'attendance_status' => $record->attendance_status,
            'attendance_method' => $record->attendance_method,
            'location_flagged'  => (bool) $record->location_flagged,
            'session_name'      => $session->session_name,
            'event_title'       => $session->event->title,
            'check_in_time'     => $record->check_in_time?->toIso8601String(),
            'already_checked_in'=> $result['already'],
            'geofence'          => [
                'required'        => (bool) $session->require_geofence,
                'passed'          => $record->geofence_passed,
                'distance_meters' => $record->distance_from_center_meters,
            ],
        ], [], $result['already'] ? 200 : 201);
    }

    public function checkOut(Request $request)
    {
        $data = $request->validate(['session_id' => ['required','integer','exists:attendance_sessions,session_id']]);
        $session = AttendanceSession::findOrFail($data['session_id']);
        $record  = $this->attendance->checkOut($session, $request->user()->user_id, null);
        return $this->ok([
            'attendance_id'  => $record->attendance_id,
            'check_out_time' => $record->check_out_time?->toIso8601String(),
        ]);
    }

    public function records(Request $request, AttendanceSession $session)
    {
        $this->authorize('manageAttendance', $session->event);
        $data = $request->validate([
            'search'   => ['nullable', 'string', 'max:100'],
            'status'   => ['nullable', 'in:Present,Late,Absent,Excused'],
            'flagged'  => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page'     => ['nullable', 'integer', 'min:1'],
        ]);

        $query = $session->records()
            ->with('user:user_id,first_name,last_name', 'externalParticipant')
            ->withCount(['adjustments as corrections_count' => fn ($a) => $a
                ->where('adjustment_type', 'OrganizerOverride')->where('adjustment_status', 'Applied')])
            ->when($data['status'] ?? null, fn ($q, $st) => $q->where('attendance_status', $st))
            ->when($request->boolean('flagged'), fn ($q) => $q->where('location_flagged', true))
            ->when($data['search'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes(trim($term), '\\%_').'%';
                $q->where(fn ($w) => $w
                    ->whereHas('user', fn ($u) => $u->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]))
                    ->orWhereHas('externalParticipant', fn ($x) => $x->where('full_name', 'like', $like)));
            })
            ->orderBy('check_in_time')->orderBy('attendance_id');

        $page = $query->paginate((int) ($data['per_page'] ?? 25));

        return $this->ok(collect($page->items())->map(fn ($r) => [
                'attendance_id'     => $r->attendance_id,
                'user_id'           => $r->user_id,
                'external_participant_id' => $r->external_participant_id,
                'participant_name'  => $r->user?->full_name ?? $r->externalParticipant?->full_name,
                'is_external'       => $r->external_participant_id !== null,
                'attendance_status' => $r->attendance_status,
                'attendance_method' => $r->attendance_method,
                'check_in_time'     => $r->check_in_time?->toIso8601String(),
                'check_out_time'    => $r->check_out_time?->toIso8601String(),
                'geofence_passed'   => $r->geofence_passed,
                'distance_meters'   => $r->distance_from_center_meters,

                'location_flagged'     => (bool) $r->location_flagged,
                'location_flag_reason' => $r->location_flag_reason,
                'manually_corrected'   => $r->corrections_count > 0,
            ])->values(), [
                'current_page'  => $page->currentPage(),
                'last_page'     => $page->lastPage(),
                'total'         => $page->total(),
                'per_page'      => $page->perPage(),
                'from'          => $page->firstItem(),
                'to'            => $page->lastItem(),
                'session_total' => $session->records()->count(),
                'flagged_total' => $session->records()->where('location_flagged', true)->count(),
            ]);
    }

    public function correctTimes(Request $request, AttendanceRecord $record)
    {
        $this->authorize('manageAttendance', $record->session->event);
        $data = $request->validate([
            'check_in_time'     => ['nullable', 'date'],
            'check_out_time'    => ['nullable', 'date'],
            'clear_check_out'   => ['sometimes', 'boolean'],
            'attendance_status' => ['nullable', 'in:Present,Late,Absent,Excused'],
            'reason'            => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $record = $this->attendance->correctTimes($record, \Illuminate\Support\Arr::except($data, ['reason']),
            $data['reason'], $request->user());

        return $this->ok([
            'attendance_id'      => $record->attendance_id,
            'attendance_status'  => $record->attendance_status,
            'check_in_time'      => $record->check_in_time?->toIso8601String(),
            'check_out_time'     => $record->check_out_time?->toIso8601String(),
            'manually_corrected' => true,
        ]);
    }

    public function live(Request $request, AttendanceSession $session)
    {
        $this->authorize('manageAttendance', $session->event);
        return $this->ok($this->attendance->liveStats($session));
    }

    public function manual(Request $request, AttendanceSession $session)
    {
        $this->authorize('manageAttendance', $session->event);
        $data = $request->validate([
            'user_id'                 => ['nullable','integer','exists:users,user_id'],
            'external_participant_id' => ['nullable','integer','exists:event_external_participants,external_participant_id'],
            'attendance_status'       => ['required','in:Present,Late,Absent,Excused'],
            'reason'                  => ['required','string','min:3','max:1000'], 
        ]);

        if (empty($data['user_id']) === empty($data['external_participant_id'])) {
            return $this->fail('PARTICIPANT_REQUIRED','Specify exactly one participant.',422);
        }

        $record = $this->attendance->recordManually($session,
            $data['user_id'] ?? null, $data['external_participant_id'] ?? null,
            $data['attendance_status'], $data['reason'], $request->user());

        return $this->ok(['attendance_id'=>$record->attendance_id,'attendance_status'=>$record->attendance_status], [], 201);
    }

    public function adjust(Request $request, AttendanceRecord $record)
    {
        $this->authorize('manageAttendance', $record->session->event);
        $data = $request->validate([
            'attendance_status' => ['required','in:Present,Late,Absent,Excused'],
            'reason'            => ['required','string','min:3','max:1000'],
        ]);
        $adjustment = $this->attendance->adjust($record, $data['attendance_status'], $data['reason'], $request->user());
        return $this->ok($adjustment, [], 201);
    }

    public function dispute(Request $request)
    {
        $data = $request->validate([
            'session_id'        => ['required','integer','exists:attendance_sessions,session_id'],
            'attendance_id'     => ['nullable','integer','exists:attendance_records,attendance_id'],
            'requested_status'  => ['required','in:Present,Late,Absent,Excused'],
            'reason'            => ['required','string','min:5','max:1000'],
        ]);

        $session = AttendanceSession::with('event')->findOrFail($data['session_id']);

        $record  = ($data['attendance_id'] ?? null) ? AttendanceRecord::find($data['attendance_id']) : null;


        $this->authorize('view', $session->event);
        if (! $request->user()->can('participate', $session->event)) {
            return $this->fail('NOT_ELIGIBLE', 'This event is not open to you.', 403);
        }
        if ($record && ((int) $record->user_id !== (int) $request->user()->user_id
                        || (int) $record->session_id !== (int) $session->session_id)) {
            return $this->fail('NOT_YOUR_RECORD',
                'You can only dispute your own attendance for this session.', 403);
        }

        $adjustment = $this->attendance->raiseDispute($session, $record,
            $data['requested_status'], $data['reason'], $request->user());

        return $this->ok(['adjustment_id'=>$adjustment->adjustment_id,'adjustment_status'=>'Pending'], [], 201);
    }

    public function resolveDispute(Request $request, AttendanceAdjustment $adjustment)
    {
        $this->authorize('manageAttendance', $adjustment->attendanceRecord?->session->event
            ?? AttendanceSession::find($adjustment->session_id)->event);
        $data = $request->validate(['action' => ['required','in:approve,reject']]);
        return $this->ok($this->attendance->resolveDispute($adjustment, $data['action']==='approve', $request->user()));
    }

    public function myAttendance(Request $request)
    {
        $data = $request->validate([
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = AttendanceRecord::where('user_id',$request->user()->user_id)
            ->with('session:session_id,event_id,session_name,session_start', 'session.event:event_id,title,start_datetime')
            ->orderByDesc('check_in_time')->orderByDesc('attendance_id');

        $shape = fn ($r) => [
                'attendance_id'     => $r->attendance_id,

                'session_id'        => $r->session_id,
                'event_id'          => $r->session?->event_id,
                'event_title'       => $r->session?->event?->title,
                'session_name'      => $r->session?->session_name,
                'session_start'     => $r->session?->session_start?->toIso8601String(),
                'attendance_status' => $r->attendance_status,
                'check_in_time'     => $r->check_in_time?->toIso8601String(),
                'check_out_time'    => $r->check_out_time?->toIso8601String(),
            ];

        if (isset($data['page']) || isset($data['per_page'])) {
            $page = $query->paginate((int) ($data['per_page'] ?? 10));
            return $this->ok(collect($page->items())->map($shape)->values(), [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'total' => $page->total(), 'per_page' => $page->perPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ]);
        }

        return $this->ok($query->limit(100)->get()->map($shape));
    }
}
