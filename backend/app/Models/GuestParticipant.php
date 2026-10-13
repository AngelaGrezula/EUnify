<?php
namespace App\Models;

use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

/**
 * A guest's MASTER identity, independent of any single event.
 *
 * Uses HasApiTokens so a guest session is a real Sanctum token against this
 * model - personal_access_tokens is polymorphic, so no parallel auth system is
 * needed. The previous base64-encoded JSON "token" was forgeable by anyone who
 * could encode a different id; a Sanctum token is random, stored hashed, and
 * revocable.
 *
 * Deliberately NOT a User: a guest has no institutional account, no password
 * and no role.
 */
class GuestParticipant extends Model implements AuthenticatableContract
{
    use HasApiTokens, AuthenticatableTrait;

    protected $table = 'guest_participants';
    protected $primaryKey = 'guest_participant_id';
    protected $fillable = ['full_name','email','contact_number','organization',
                           'participant_type','status','last_seen_at'];
    // Verification state must never reach a client, even by accident.
    protected $hidden = ['remember_token', 'verification_code_hash',
                         'verification_expires_at', 'verification_attempts'];

    /**
     * EMPTY ON PURPOSE: guest_participants has no remember_token column.
     *
     * The Authenticatable trait guards both remember-token accessors with a
     * non-empty check on THIS method, so returning '' makes them no-ops rather
     * than letting a "remember me" path read or write a column that does not
     * exist. Guests authenticate by token only; there is no session to remember.
     *
     * Overridden as a METHOD rather than by redeclaring the trait's
     * $rememberTokenName property: PHP rejects a trait property redeclared with
     * a different default value as an incompatible composition, which is a
     * fatal error at class-load time, not a recoverable one.
     */
    public function getRememberTokenName(): string { return ''; }

    /**
     * The verification columns are deliberately NOT fillable.
     *
     * They are authentication state, not profile data, and the only code that
     * may set them is GuestAccessService. Leaving them out of $fillable means
     * no validated request payload can ever reach them by accident.
     */
    protected function casts(): array
    {
        return [
            'last_seen_at'            => 'datetime',
            'verification_expires_at' => 'datetime',
            'verification_attempts'   => 'integer',
        ];
    }

    public function eventParticipations(): HasMany
    {
        return $this->hasMany(EventExternalParticipant::class, 'guest_participant_id');
    }

    public function isActive(): bool { return $this->status === 'Active'; }

    /** Lower-cased, trimmed - the form used for all matching. */
    public static function normaliseEmail(string $email): string
    {
        return strtolower(trim($email));
    }
}
