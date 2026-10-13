<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * Guests are NEVER written to `users`. They must not be created as fake
 * institutional accounts. Only full_name is required - the Ethics Committee
 * instructed that we collect only what is relevant and necessary.
 * The row is scoped to one event and is deleted with it.
 */
class EventExternalParticipant extends Model
{
    protected $table = 'event_external_participants';
    protected $primaryKey = 'external_participant_id';
    protected $fillable = ['guest_participant_id','event_id','full_name','email','contact_number','organization','access_code_hash','added_by'];
    protected $hidden = ['access_code_hash'];
    public function event(): BelongsTo { return $this->belongsTo(Event::class,'event_id'); }
}
