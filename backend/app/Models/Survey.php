<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\SerializesLocalDates;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};
class Survey extends Model
{
    use SerializesLocalDates;

    use SoftDeletes;
    protected $table = 'surveys';
    protected $primaryKey = 'survey_id';
    protected $fillable = ['event_id','template_id','title','description','opening_datetime',
        'closing_datetime','anonymous_mode','survey_status'];
    protected function casts(): array {
        return ['opening_datetime'=>'datetime','closing_datetime'=>'datetime','anonymous_mode'=>'boolean'];
    }
    public function event(): BelongsTo { return $this->belongsTo(Event::class,'event_id'); }
    public function questions(): HasMany { return $this->hasMany(SurveyQuestion::class,'survey_id')->orderBy('display_order'); }
    public function submissions(): HasMany { return $this->hasMany(SurveySubmission::class,'survey_id'); }
    public function answers(): HasMany { return $this->hasMany(SurveyAnswer::class,'survey_id'); }

    public function isAnonymous(): bool { return (bool) $this->anonymous_mode; }
    public function isAcceptingResponses(): bool
    {
        return $this->survey_status === 'Open'
            && now()->between($this->opening_datetime, $this->closing_datetime);
    }
    /** Anonymity may never be flipped once anyone has responded under a promise. */
    public function anonymityIsLocked(): bool { return $this->submissions()->exists(); }
}
