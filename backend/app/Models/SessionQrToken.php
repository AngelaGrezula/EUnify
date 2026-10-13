<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\SerializesLocalDates;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * ROTATING / DYNAMIC QR token. A new row is minted every
 * AttendanceSession::qr_rotation_seconds; the previous one is deactivated.
 *
 * token_value (encoded in the QR image) and short_code (the "No camera?"
 * fallback) are two representations of the SAME token, so both rotate together.
 *
 * Rows are stored rather than computed (e.g. HMAC-TOTP) so that
 * AttendanceRecord::qr_token_id records exactly which code a check-in consumed
 * - auditable evidence, and it makes a failed scan debuggable.
 */
class SessionQrToken extends Model
{
    use SerializesLocalDates;

    public $timestamps = false;
    protected $table = 'session_qr_tokens';
    protected $primaryKey = 'qr_token_id';
    protected $fillable = ['session_id','token_value','short_code','issued_at','expires_at','is_active','created_at'];
    protected function casts(): array {
        return ['issued_at'=>'datetime','expires_at'=>'datetime','is_active'=>'boolean'];
    }
    public function session(): BelongsTo { return $this->belongsTo(AttendanceSession::class,'session_id'); }

    /** Valid if not past expiry, allowing a small clock-skew grace. */
    public function isValidNow(int $skewGraceSeconds = 10): bool
    {
        return now()->lessThanOrEqualTo($this->expires_at->copy()->addSeconds($skewGraceSeconds));
    }
}
