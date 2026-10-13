<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class SurveyQuestionOption extends Model
{
    protected $table = 'survey_question_options';
    protected $primaryKey = 'option_id';
    protected $fillable = ['question_id','option_text','display_order'];
}
