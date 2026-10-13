<?php
namespace App\Services;

use App\Models\{AttendanceSession, SessionQrToken};
use Illuminate\Support\Str;

/**
 * ROTATING / DYNAMIC QR generation and validation.
 *
 * Why rotation: a static code can be photographed and shared, which is exactly
 * the proxy-attendance problem the project set out to solve. Rotating every
 * 60 seconds makes a shared screenshot useless within a minute.
 *
 * Why stored rows instead of a computed HMAC/TOTP: storing each token lets us
 * record which token a check-in consumed (attendance_records.qr_token_id),
 * which is auditable evidence and makes a failed scan debuggable.
 */
class QrTokenService
{
    /** Return the live token for a session, minting a new one if the last expired. */
    public function currentToken(AttendanceSession $session): SessionQrToken
    {
        $active = SessionQrToken::where('session_id', $session->session_id)
            ->where('is_active', true)
            ->where('expires_at', '>', now())
            ->orderByDesc('qr_token_id')
            ->first();

        return $active ?: $this->rotate($session);
    }

    /** Deactivate the outgoing token and mint its replacement. */
    public function rotate(AttendanceSession $session): SessionQrToken
    {
        SessionQrToken::where('session_id', $session->session_id)
            ->where('is_active', true)
            ->update(['is_active' => false]);

        $seconds = $session->qr_rotation_seconds ?: config('eunify.qr_rotation_seconds');

        return SessionQrToken::create([
            'session_id'  => $session->session_id,
            'token_value' => hash('sha256', Str::random(48) . microtime(true)),
            // The short code is a representation of the SAME token, so it
            // rotates with it. Ambiguous characters (0/O, 1/I) are excluded.
            'short_code'  => strtoupper(Str::substr(str_replace(['0','O','1','I'], ['2','P','3','J'],
                                Str::random(6)), 0, 6)),
            'issued_at'   => now(),
            'expires_at'  => now()->addSeconds($seconds),
            'is_active'   => true,
            'created_at'  => now(),
        ]);
    }

    /**
     * Resolve a scanned token_value or a typed short_code to a valid token.
     * Returns null when it cannot be validated (caller maps that to QR_EXPIRED).
     */
    public function resolve(AttendanceSession $session, ?string $tokenValue, ?string $shortCode): ?SessionQrToken
    {
        $query = SessionQrToken::where('session_id', $session->session_id);

        if ($tokenValue) {
            $token = (clone $query)->where('token_value', $tokenValue)->first();
        } elseif ($shortCode) {
            $token = (clone $query)->where('short_code', strtoupper($shortCode))
                ->orderByDesc('qr_token_id')->first();
        } else {
            return null;
        }

        if (! $token) return null;

        // Clock-skew grace: someone scanning at the instant of rotation would
        // otherwise fail for a reason they cannot perceive.
        return $token->isValidNow(config('eunify.qr_skew_grace_seconds')) ? $token : null;
    }

    public function pruneForSession(AttendanceSession $session): int
    {
        return SessionQrToken::where('session_id', $session->session_id)->delete();
    }
}
