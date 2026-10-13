<?php
namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class AttendanceUpdated implements ShouldBroadcastNow
{
    public function __construct(
        public readonly int $eventId,
        public readonly int $sessionId,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('event.' . $this->eventId),
            new PrivateChannel('session.' . $this->sessionId),
        ];
    }

    public function broadcastAs(): string { return 'attendance.updated'; }

    public function broadcastWith(): array
    {
        return ['event_id' => $this->eventId, 'session_id' => $this->sessionId];
    }
}
