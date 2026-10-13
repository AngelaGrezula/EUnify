<?php
namespace App\Services;

use App\Models\Event;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Schedule conflict detection.
 *
 * Two events conflict when they share a venue_id, both are in an active state
 * (Published or Ongoing), and their time intervals overlap.
 *
 * Overlap test:  new_start < existing_end  AND  new_end > existing_start
 * Note the STRICT inequalities: an event ending at 10:00 and another starting
 * at 10:00 do NOT conflict. Back-to-back bookings are legitimate.
 *
 * HONEST LIMITATION: events with only free-text venue_text and no venue_id are
 * NOT conflict-checked, because free-text venue names ("MPH", "Multi-Purpose
 * Hall", "multi purpose hall") cannot be compared reliably. The API reports
 * this explicitly rather than implying a check that did not happen.
 */
class ConflictDetectionService
{
    public function check(?int $venueId, Carbon $start, Carbon $end, ?int $excludeEventId = null): array
    {
        if ($venueId === null) {
            return [
                'checked'      => false,
                'has_conflict' => false,
                'conflicts'    => [],
                'note'         => 'No preset venue selected, so no conflict check was performed. '
                                . 'Free-text venues cannot be compared reliably.',
            ];
        }

        $conflicts = Event::query()
            ->where('venue_id', $venueId)
            ->whereIn('event_status', ['Published', 'Ongoing'])
            ->when($excludeEventId, fn ($q) => $q->where('event_id', '!=', $excludeEventId))
            ->where('start_datetime', '<', $end)
            ->where('end_datetime', '>', $start)
            ->with('organizer:user_id,first_name,last_name')
            ->get();

        return [
            'checked'      => true,
            'has_conflict' => $conflicts->isNotEmpty(),
            'conflicts'    => $this->format($conflicts),
            'note'         => null,
        ];
    }

    private function format(Collection $events): array
    {
        return $events->map(fn (Event $e) => [
            'event_id'       => $e->event_id,
            'title'          => $e->title,
            'start_datetime' => $e->start_datetime->toIso8601String(),
            'end_datetime'   => $e->end_datetime->toIso8601String(),
            'organizer_name' => $e->organizer?->full_name,
        ])->all();
    }
}
