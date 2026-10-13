<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * Records WHAT was answered.
 *
 * THE ANONYMITY RULE:
 *   Survey::anonymous_mode === false -> submission_id is populated (attributable)
 *   Survey::anonymous_mode === true  -> submission_id is NULL
 *
 * When NULL there is no path from an answer back to a person, because the
 * value is never written. Filtering in the API would not achieve this: the
 * link would still be stored and one SQL join would undo it.
 *
 * answer_group is a random UUID grouping one respondent's answers together
 * WITHOUT identifying them, so narrative analysis stays meaningful.
 */
class SurveyAnswer extends Model
{
    public $timestamps = false;
    protected $table = 'survey_answers';
    protected $primaryKey = 'answer_id';
    protected $fillable = ['survey_id','question_id','submission_id','answer_text',
        'rating_value','selected_option_id','answer_group','created_at'];
    protected function casts(): array { return ['created_at'=>'datetime']; }

    public function survey(): BelongsTo { return $this->belongsTo(Survey::class,'survey_id'); }
    public function question(): BelongsTo { return $this->belongsTo(SurveyQuestion::class,'question_id'); }

    public function isAttributable(): bool { return $this->submission_id !== null; }
}
