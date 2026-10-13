<?php
use Illuminate\Support\Facades\Schedule;
use App\Models\{Survey, Event, AttendanceSession};

/**
 * Automatic survey activation.
 * When an event reaches Completed, its draft survey opens by itself - this is
 * the "Automatic survey activation" behaviour in the approved design.
 */
Schedule::call(function () {
    Event::where('event_status','Ongoing')->where('end_datetime','<',now())
        ->update(['event_status' => 'Completed']);

    Survey::where('survey_status','Draft')
        ->whereHas('event', fn ($q) => $q->where('event_status','Completed'))
        ->where('opening_datetime','<=',now())
        ->update(['survey_status' => 'Open']);

    Survey::where('survey_status','Open')->where('closing_datetime','<',now())
        ->update(['survey_status' => 'Closed']);

    // #9 - attendance sessions follow their own schedule:
    //   Scheduled -> Open  at session_start
    //   Open      -> Closed at session_end
    // The organizer's manual Open Early / Close Early buttons remain overrides
    // on top of this, not replacements for it. Historical records are untouched:
    // only session_status changes.
    AttendanceSession::where('session_status','Scheduled')
        ->where('session_start','<=',now())
        ->where('session_end','>',now())
        ->update(['session_status' => 'Open']);

    AttendanceSession::whereIn('session_status',['Scheduled','Open'])
        ->where('session_end','<=',now())
        ->update(['session_status' => 'Closed']);
})->everyFiveMinutes()->name('eunify-lifecycle');
