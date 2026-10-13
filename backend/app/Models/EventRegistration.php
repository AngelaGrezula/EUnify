<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\SerializesLocalDates;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/** Exactly one of user_id / external_participant_id is set (DB CHECK constraint). */
class EventRegistration extends Model
{
    use SerializesLocalDates;

    protected $table = 'event_registrations';
    protected $primaryKey = 'registration_id';
    protected $fillable = ['event_id','user_id','external_participant_id','registration_status','registered_at','cancelled_at'];
    protected function casts(): array { return ['registered_at'=>'datetime','cancelled_at'=>'datetime']; }
    public function event(): BelongsTo { return $this->belongsTo(Event::class,'event_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class,'user_id'); }
    public function externalParticipant(): BelongsTo { return $this->belongsTo(EventExternalParticipant::class,'external_participant_id'); }
}
