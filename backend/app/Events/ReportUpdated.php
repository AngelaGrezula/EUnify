<?php
namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class ReportUpdated implements ShouldBroadcastNow
{
    public function __construct(
        public readonly int $reportId,
        public readonly string $action,
        public readonly ?int $versionNumber,
        public readonly string $reportStatus,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('report.' . $this->reportId)];
    }

    public function broadcastAs(): string { return 'report.updated'; }

    public function broadcastWith(): array
    {
        return [
            'report_id'      => $this->reportId,
            'action'         => $this->action,
            'version_number' => $this->versionNumber,
            'report_status'  => $this->reportStatus,
        ];
    }
}
