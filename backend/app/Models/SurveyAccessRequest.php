<?php
namespace App\Models;

use App\Models\Concerns\SerializesLocalDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A participant's request to be let into a survey they are not eligible for.
 *
 * This is a CONTROLLED exception, never a bypass. Access is granted only when an
 * organizer sets request_status='Approved', and only for that one participant
 * and that one survey.
 *
 * Legitimate cases: a phone that would not scan, GPS that would not fix, lost
 * connectivity, an excused absence, or attendance the organizer forgot to record.
 */
class SurveyAccessRequest extends Model
{
    use SerializesLocalDates;

    protected $table = 'survey_access_requests';
    protected $primaryKey = 'request_id';

    protected $fillable = [
        'survey_id','user_id','reason','request_status','resolved_by','resolved_at',
    ];

    protected function casts(): array { return ['resolved_at' => 'datetime']; }

    public function survey(): BelongsTo { return $this->belongsTo(Survey::class, 'survey_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class, 'user_id'); }
    public function resolver(): BelongsTo { return $this->belongsTo(User::class, 'resolved_by'); }

    public function isApproved(): bool { return $this->request_status === 'Approved'; }
}
