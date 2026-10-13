<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * Records WHO responded - and nothing about WHAT they said.
 *
 * Two reasons this table exists:
 *   1. duplicate prevention, enforced by UNIQUE(survey_id, user_id)
 *   2. the "SURVEY DONE" badge on the participant's Past Events card
 *
 * It holds ZERO answer content, which is what makes anonymity possible.
 */
class SurveySubmission extends Model
{
    protected $table = 'survey_submissions';
    protected $primaryKey = 'submission_id';
    protected $fillable = ['survey_id','user_id','external_participant_id','submitted_at'];
    protected function casts(): array { return ['submitted_at'=>'datetime']; }
    public function survey(): BelongsTo { return $this->belongsTo(Survey::class,'survey_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class,'user_id'); }
}
