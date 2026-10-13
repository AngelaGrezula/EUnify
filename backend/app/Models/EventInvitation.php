<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class EventInvitation extends Model
{
    protected $table = 'event_invitations';
    protected $primaryKey = 'invitation_id';
    protected $fillable = ['event_id','user_id','invitation_status','invited_by','responded_at'];
    protected function casts(): array { return ['responded_at'=>'datetime']; }
    public function event(): BelongsTo { return $this->belongsTo(Event::class,'event_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class,'user_id'); }
}
