<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/** Only the SHA-256 hash is stored; the raw token exists solely in transit. */
class RefreshToken extends Model
{
    protected $table = 'refresh_tokens';
    protected $primaryKey = 'refresh_token_id';
    protected $fillable = ['user_id','token_hash','device_label','ip_address','issued_at','expires_at','revoked_at','replaced_by_id'];
    protected function casts(): array {
        return ['issued_at'=>'datetime','expires_at'=>'datetime','revoked_at'=>'datetime'];
    }
    public function user(): BelongsTo { return $this->belongsTo(User::class,'user_id'); }
    public function isUsable(): bool { return $this->revoked_at === null && $this->expires_at->isFuture(); }
}
