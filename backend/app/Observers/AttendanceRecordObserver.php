<?php
namespace App\Observers;

use App\Events\AttendanceUpdated;
use App\Models\AttendanceRecord;
use App\Support\Realtime;

/**
 * Announces attendance changes WITHOUT touching the attendance rules.
 *
 * AttendanceService, the guest controller, manual entry and the online report
 * import all keep their logic exactly as it is; this only listens for the
 * resulting row. Anything that saves a record - by any path - produces one
 * live update, and a broadcasting failure is absorbed by Realtime.
 *
 * ATTACHED WITH #[ObservedBy] ON THE MODEL, not in a service provider. It used
 * to be registered in AppServiceProvider::boot(), and bootstrap/providers.php
 * was missing, so the provider never loaded and this observer was never
 * attached: no check-in ever dispatched attendance.updated and the organizer's
 * roster was never told anything had changed.
 */
class AttendanceRecordObserver
{
    public function saved(AttendanceRecord $record): void
    {
        self::announce($record);
    }

    /**
     * THE ONE PLACE A LIVE ATTENDANCE UPDATE IS RAISED.
     *
     * Eloquent model events only fire for writes that go THROUGH a model, and
     * one important write does not: AttendanceService::checkOut() claims the
     * departure with an atomic conditional query
     *
     *     AttendanceRecord::whereKey(...)->whereNull('check_out_time')->update(...)
     *
     * which is deliberate - it is what makes checking out a one-time
     * transition that cannot be replayed - but a query-builder update bypasses
     * observers completely. So check-out changed the roster and announced
     * nothing, and the organizer only saw it after a refresh.
     *
     * checkOut() calls this directly after a successful claim. Same event, same
     * channels, same payload: there is no second broadcast system, and the
     * atomic write is untouched.
     */
    public static function announce(AttendanceRecord $record): void
    {
        if (! Realtime::enabled()) return;

        $eventId = $record->session()->value('event_id');
        if (! $eventId) return;

        // One announcement per session per request, however many rows changed.
        Realtime::once('attendance.' . $record->session_id,
            new AttendanceUpdated((int) $eventId, (int) $record->session_id));
    }
}
