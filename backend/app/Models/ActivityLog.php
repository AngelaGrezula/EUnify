<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * APPEND-ONLY. The API exposes read endpoints only - no create, update or
 * delete route exists. An audit log that can be edited is not an audit log.
 */
class ActivityLog extends Model
{
    public $timestamps = false;
    protected $table = 'activity_logs';
    protected $primaryKey = 'log_id';
    protected $fillable = ['user_id','action_type','module_name','target_type','target_id',
        'description','changes_json','ip_address','device_information','created_at'];
    protected function casts(): array { return ['changes_json'=>'array','created_at'=>'datetime']; }
    public function user(): BelongsTo { return $this->belongsTo(User::class,'user_id'); }
}
