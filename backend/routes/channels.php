<?php

use App\Models\{AttendanceSession, Event, EventReport, User};
use Illuminate\Support\Facades\{Broadcast, Gate};

/*
|--------------------------------------------------------------------------
| WebSocket channel authorization (Sprint 4)
|--------------------------------------------------------------------------
|
| Every channel is PRIVATE and authorized with the SAME EventPolicy abilities
| that guard the matching HTTP endpoints, so subscribing to a channel can never
| reveal more than the user could already fetch. Payloads are ids only anyway;
| the data itself is always re-read through the authorized API.
|
| Guests are never authorized here: these are organizer-side channels, and the
| `instanceof User` check turns a guest token into a refusal rather than an error.
*/

// Live attendance for an event: its organizers and accepted collaborators.
Broadcast::channel('event.{eventId}', function ($user, $eventId) {
    $event = Event::find($eventId);
    return $user instanceof User && $event && Gate::forUser($user)->allows('viewReport', $event);
});

// Live attendance for one session: whoever may manage that event's attendance.
Broadcast::channel('session.{sessionId}', function ($user, $sessionId) {
    $event = AttendanceSession::find($sessionId)?->event;
    return $user instanceof User && $event && Gate::forUser($user)->allows('manageAttendance', $event);
});

// A report's own updates: whoever may read the report.
Broadcast::channel('report.{reportId}', function ($user, $reportId) {
    $event = EventReport::find($reportId)?->event;
    return $user instanceof User && $event && Gate::forUser($user)->allows('viewReport', $event);
});
