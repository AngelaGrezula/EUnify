<?php
namespace App\Services;

use App\Models\{Notification, Event, User};
use Illuminate\Support\Collection;

/** In-system notifications only. Email and multi-channel delivery are out of scope. */
class NotificationService
{
    public function send(int $userId, string $title, string $message, string $type, ?int $eventId = null): Notification
    {
        return Notification::create([
            'user_id'           => $userId,
            'title'             => $title,
            'message'           => $message,
            'notification_type' => $type,
            'related_event_id'  => $eventId,
            'delivery_status'   => 'Sent',
            'sent_at'           => now(),
            'created_at'        => now(),
        ]);
    }

    /**
     * Notify an event's target audience.
     *
     * Invitation-Only  -> invited users who match every selected targeting dimension.
     * Internal         -> active participants matching every selected target.
     * Public           -> the same; with no targets that is every active participant.
     *
     * Note the deliberate rule: non-invited internal users still SEE the event
     * on the calendar, they simply receive no notification.
     */
    public function notifyEventAudience(Event $event, string $title, string $message, string $type): int
    {
        $recipients = $this->resolveAudience($event);
        foreach ($recipients as $userId) {
            $this->send($userId, $title, $message, $type, $event->event_id);
        }
        return $recipients->count();
    }

    protected function resolveAudience(Event $event): Collection
    {
        if ($event->visibility_type === 'Invitation-Only') {
            // Invited AND matching the selected targeting - the same audience
            // EventPolicy::view() admits. Role and account status are not
            // added here; this branch never consulted them.
            return $this->applyTargeting(
                User::query()->whereIn('user_id', $event->invitations()->select('user_id')),
                $event
            )->pluck('user_id');
        }

        // Only users who actually hold the Participant role receive
        // participant event notifications. Holding Organizer as well does not
        // remove that; holding ONLY Organizer means this event is not theirs.
        $query = User::query()
            ->where('account_status', 'Active')
            ->whereHas('roles', fn ($r) => $r->where('role_name', 'Participant'));

        // Participant notifications go to the people the event is FOR - the
        // targeting, as in EventPolicy::participate(). For a Public event that
        // is everyone when nothing is selected; selected targets narrow the
        // notification exactly as they narrow registration (Rule A: they do
        // not hide the event from anyone's calendar).
        if (in_array($event->visibility_type, ['Internal', 'Public'], true)) {
            $query = $this->applyTargeting($query, $event);
        }

        return $query->pluck('user_id');
    }

    /** OR within a dimension, AND across; an unused dimension is no filter. */
    protected function applyTargeting($query, Event $event)
    {
        $departmentIds     = $event->departments()->pluck('departments.department_id');
        $classificationIds = $event->targetClassifications()->pluck('classifications.classification_id');

        // TARGETING IS AND, matching the event listing exactly. Each
        // dimension the organizer actually used must match; an unused one
        // is not a filter. Faculty + CCMS therefore notifies Faculty in
        // CCMS only - not every Faculty member and everyone in CCMS.
        if ($classificationIds->isNotEmpty()) {
            // The account type counts as the classification of the same
            // name (User::targetingClassificationIds()), so a Faculty
            // account with no user_classifications row is still notified
            // of a Faculty-targeted event.
            $accountTypes = \App\Models\Classification::whereIn('classification_id', $classificationIds)
                ->where('is_active', true)->pluck('classification_name');
            $query->where(fn ($m) => $m
                ->whereHas('classifications', fn ($c) =>
                    $c->whereIn('classifications.classification_id', $classificationIds))
                ->orWhereIn('account_type', $accountTypes));
        }
        if ($departmentIds->isNotEmpty()) {
            $query->whereIn('department_id', $departmentIds);
        }

        return $query;
    }
}
