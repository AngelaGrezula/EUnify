<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};
class SurveyQuestion extends Model
{
    protected $table = 'survey_questions';
    protected $primaryKey = 'question_id';
    protected $fillable = ['survey_id','question_text','question_type','category','category_order',
                           'rating_scale','is_required','display_order'];
    protected function casts(): array { return ['is_required'=>'boolean','rating_scale'=>'integer']; }

    /**
     * The ceiling a rating answer must respect.
     *
     * A Rating question created before scales existed has rating_scale NULL and
     * is treated as 1-5, which is the only scale that existed then, so its
     * stored answers stay valid.
     */
    public function effectiveScale(): int
    {
        return $this->rating_scale ?? config('eunify.default_rating_scale', 5);
    }
    public const TYPES = ['Rating','ShortText','MultipleChoice'];
    public function survey(): BelongsTo { return $this->belongsTo(Survey::class,'survey_id'); }
    public function options(): HasMany { return $this->hasMany(SurveyQuestionOption::class,'question_id')->orderBy('display_order'); }
}
