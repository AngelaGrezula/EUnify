<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class SurveyTemplate extends Model
{
    protected $table = 'survey_templates';
    protected $primaryKey = 'template_id';
    protected $fillable = ['template_name','description','created_by','is_system','template_status'];
    protected function casts(): array { return ['is_system'=>'boolean']; }

    /** System templates are institution-wide and administrator-managed. */
    public function isSystem(): bool { return (bool) $this->is_system; }
    public function questions(): HasMany { return $this->hasMany(SurveyTemplateQuestion::class,'template_id')->orderBy('display_order'); }
}
