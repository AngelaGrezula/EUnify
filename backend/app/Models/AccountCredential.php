<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
/** Single-use, expiring secrets for account activation and password reset. */
class AccountCredential extends Model
{
    protected $table = 'account_credentials';
    protected $primaryKey = 'credential_id';
    protected $fillable = ['user_id','credential_type','token_hash','expires_at','used_at','created_by'];
    protected function casts(): array { return ['expires_at'=>'datetime','used_at'=>'datetime']; }
    public function isRedeemable(): bool { return $this->used_at === null && $this->expires_at->isFuture(); }
}
