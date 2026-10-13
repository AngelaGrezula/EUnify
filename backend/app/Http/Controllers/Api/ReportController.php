<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

/**
 * Event Reports — an on-screen operational listing, filtered by date range.
 *
 * NOT analytics. No charts, no trends, no predictions: a table of events with
 * the counts that were actually recorded.
 *
 * REGISTERED and ATTENDED ARE REPORTED SEPARATELY AND NEVER MERGED. They answer
 * different questions - how many signed up, and how many actually turned up -
 * and collapsing them into one "participants" figure would destroy the only
 * interesting thing in the report.
 *
 * AUTHORIZATION mirrors the event listing: an administrator sees everything, an
 * organizer sees events they own or collaborate on. Nothing here widens access.
 */
class ReportController extends Controller
{
    public function events(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'from'        => ['required','date'],
            'to'          => ['required','date','after_or_equal:from'],
            'status'      => ['nullable', Rule::in(['Draft','Published','Ongoing','On-Hold','Completed','Cancelled','Archived'])],
            'category_id' => ['nullable','integer','exists:event_categories,category_id'],
        ]);

        $from = Carbon::parse($data['from'])->startOfDay();
        $to   = Carbon::parse($data['to'])->endOfDay();

        $query = Event::with('category')
            // Interval overlap, so a multi-day event spanning the range boundary
            // is included rather than dropped for starting a day early.
            ->where('start_datetime', '<=', $to)
            ->where('end_datetime', '>=', $from)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('event_status', $s))
            ->when($data['category_id'] ?? null, fn ($q, $c) => $q->where('category_id', $c));

        if (! $user->isAdministrator()) {
            $query->where(fn ($outer) => $outer
                ->where('organizer_id', $user->user_id)
                ->orWhereHas('collaborators', fn ($c) => $c
                    ->where('user_id', $user->user_id)
                    ->where('invitation_status', 'Accepted')));
        }

        $rows = $query->orderBy('start_datetime')->get()->map(function (Event $e) {
            $registered = $e->registrations()
                // 'Registered' is the only active state; Cancelled and Waitlisted
                // are not registrations for reporting purposes.
                ->where('registration_status', 'Registered')
                ->count();

            // ACTUAL ATTENDEES: distinct people with a qualifying attendance
            // record. Distinct because an event may run several sessions and a
            // person attending three of them is still one attendee.
            $attended = \App\Models\AttendanceRecord::query()
                ->whereIn('attendance_status', ['Present','Late'])
                ->whereHas('session', fn ($q) => $q->where('event_id', $e->event_id))
                ->get()
                ->map(fn ($r) => $r->user_id ? 'u'.$r->user_id : 'x'.$r->external_participant_id)
                ->unique()->count();

            return [
                'event_id'      => $e->event_id,
                'title'         => $e->title,
                'category'      => $e->category?->category_name,
                'start_date'    => $e->start_datetime->toDateString(),
                'end_date'      => $e->end_datetime->toDateString(),
                'is_multi_day'  => $e->start_datetime->toDateString() !== $e->end_datetime->toDateString(),
                'date_label'    => $this->dateLabel($e),
                'registered_participants' => $registered,
                'actual_attendees'        => $attended,
                'event_status'  => $e->event_status,
                'rating'        => $this->ratingSummary($e),
            ];
        });

        return $this->ok($rows);
    }

    /** "Sept 15-17, 2026" for a span; a single date otherwise. */
    protected function dateLabel(Event $e): string
    {
        $s = $e->start_datetime; $t = $e->end_datetime;

        if ($s->toDateString() === $t->toDateString()) {
            return $s->format('M j, Y');
        }
        if ($s->format('Y-m') === $t->format('Y-m')) {
            return $s->format('M j') . '-' . $t->format('j, Y');
        }
        return $s->format('M j') . ' - ' . $t->format('M j, Y');
    }

    /**
     * Average of every Rating answer across the event's surveys.
     *
     * The calculation lives in EventAnalyticsService so this listing and the
     * Sprint 4 event report can never compute a different rating for the same
     * event. Behaviour is unchanged; only the location moved.
     */
    protected function ratingSummary(Event $e): ?array
    {
        return app(\App\Services\Reporting\EventAnalyticsService::class)->ratingSummary($e);
    }
}
