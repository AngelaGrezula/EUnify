<?php
namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * THE PRIVACY ENFORCEMENT POINT.
 *
 * What an ORGANIZER is allowed to see about a participant: enough to run the
 * event, and nothing more. No email, no contact number, no employee/student
 * number, no unrelated profile data.
 *
 * This is enforced server-side rather than by hiding fields in the UI, because
 * a UI that merely does not render a field has still transmitted it - visible
 * in browser devtools in seconds. Filtering here means it never leaves.
 *
 * Directly implements the Ethics Committee's instruction to collect and expose
 * only information that is relevant and necessary.
 */
class ParticipantSummaryResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'user_id'         => $this->user_id,
            'full_name'       => $this->full_name,
            'department'      => $this->department?->department_name,
            'classifications' => $this->whenLoaded('classifications', fn () => $this->classifications->pluck('classification_name')),
        ];
    }
}
