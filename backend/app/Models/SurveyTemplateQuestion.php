<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class SurveyTemplateQuestion extends Model
{
    protected $table = 'survey_template_questions';
    protected $primaryKey = 'template_question_id';
    protected $fillable = ['template_id','question_text','question_type','options_json','category',
                           'category_order','rating_scale','is_required','display_order'];
    protected function casts(): array
    {
        return ['options_json'=>'array','is_required'=>'boolean','rating_scale'=>'integer'];
    }
}
