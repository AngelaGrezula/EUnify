<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\SerializesLocalDates;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/** In-system notifications only. Email/multi-channel delivery was removed from scope. */
class Notification extends Model
{
    use SerializesLocalDates;

    public $timestamps = false;
    protected $table = 'notifications';
    protected $primaryKey = 'notification_id';
    protected $fillable = ['user_id','title','message','notification_type','related_event_id',
        'read_at','scheduled_at','sent_at','delivery_status','created_at'];
    protected function casts(): array {
        return ['read_at'=>'datetime','scheduled_at'=>'datetime','sent_at'=>'datetime','created_at'=>'datetime'];
    }
    public function user(): BelongsTo { return $this->belongsTo(User::class,'user_id'); }
    public function markRead(): void { $this->update(['read_at' => now()]); }
}
