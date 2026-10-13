<?php
namespace App\Services;

use App\Models\{User, RefreshToken, AccountCredential};
use Illuminate\Support\Facades\{Hash, DB};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The single place credentials are verified.
 *
 * This is also the seam that makes institutional SSO cheap to add later:
 * an SSO driver would slot in beside attemptLogin() without touching any
 * other module. SSO itself is out of scope (future recommendation only).
 */
class AuthService
{
    /** Verify email + password and issue a token pair. */
    public function login(string $email, string $password, ?string $deviceLabel, ?string $ip): array
    {
        $user = User::with('roles')->where('email', $email)->first();

        // Identical failure for unknown email and wrong password: never disclose
        // whether an account exists.
        if (! $user || ! $user->password_hash || ! Hash::check($password, $user->password_hash)) {
            throw ValidationException::withMessages(['email' => 'Invalid credentials.']);
        }

        $this->assertLoginable($user);

        $tokens = $this->issueTokenPair($user, $deviceLabel, $ip);
        $user->update(['last_login_at' => now()]);
        ActivityLogger::log('auth.login', 'Authentication', "User {$user->email} logged in", $user->user_id, 'User', $user->user_id);

        return ['user' => $user->fresh('roles'), ...$tokens];
    }

    /** Account status is re-checked on every login AND every refresh. */
    protected function assertLoginable(User $user): void
    {
        $messages = [
            'Pending Activation' => 'This account has not been activated yet.',
            'Suspended'          => 'This account is suspended. Contact your administrator.',
            'Deactivated'        => 'This account is inactive.',
            'Archived'           => 'This account is inactive.',
        ];
        if (isset($messages[$user->account_status])) {
            abort(403, $messages[$user->account_status]);
        }
    }

    public function issueTokenPair(User $user, ?string $deviceLabel, ?string $ip): array
    {
        $accessToken = $user->createToken(
            $deviceLabel ?? 'eunify-client',
            ['*'],
            now()->addMinutes(config('eunify.access_token_minutes'))
        )->plainTextToken;

        $raw = Str::random(64);
        RefreshToken::create([
            'user_id'      => $user->user_id,
            'token_hash'   => hash('sha256', $raw),
            'device_label' => $deviceLabel,
            'ip_address'   => $ip,
            'issued_at'    => now(),
            'expires_at'   => now()->addDays(config('eunify.refresh_token_days')),
        ]);

        return [
            'access_token'  => $accessToken,
            'refresh_token' => $raw,
            'expires_in'    => config('eunify.access_token_minutes') * 60,
        ];
    }

    /**
     * Rotation with reuse detection.
     *
     * Presenting an already-revoked token means two parties hold it, which
     * implies theft. The response is to revoke EVERY token for that user.
     */
    public function refresh(string $rawToken, ?string $ip): array
    {
        $hash   = hash('sha256', $rawToken);
        $record = RefreshToken::where('token_hash', $hash)->first();

        if (! $record) {
            abort(401, 'Invalid refresh token.');
        }

        if ($record->revoked_at !== null) {
            $this->revokeAllForUser($record->user_id);
            ActivityLogger::log('auth.token_reuse_detected', 'Authentication',
                'Revoked refresh token was presented again; all sessions revoked',
                $record->user_id, 'User', $record->user_id);
            abort(401, 'Token reuse detected. All sessions have been revoked for your security.');
        }

        if ($record->expires_at->isPast()) {
            abort(401, 'Refresh token expired.');
        }

        $user = User::with('roles')->findOrFail($record->user_id);
        $this->assertLoginable($user); // a suspended user cannot refresh

        $new = $this->issueTokenPair($user, $record->device_label, $ip);

        $replacement = RefreshToken::where('token_hash', hash('sha256', $new['refresh_token']))->first();
        $record->update(['revoked_at' => now(), 'replaced_by_id' => $replacement?->refresh_token_id]);

        return ['user' => $user, ...$new];
    }

    public function logout(User $user, ?string $rawRefreshToken): void
    {
        if ($rawRefreshToken) {
            RefreshToken::where('token_hash', hash('sha256', $rawRefreshToken))
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
        $user->currentAccessToken()?->delete();
        ActivityLogger::log('auth.logout', 'Authentication', 'User logged out', $user->user_id);
    }

    public function logoutAll(User $user): void
    {
        $this->revokeAllForUser($user->user_id);
        $user->tokens()->delete();
        ActivityLogger::log('auth.logout_all', 'Authentication', 'All device sessions revoked', $user->user_id);
    }

    public function revokeAllForUser(int $userId): void
    {
        RefreshToken::where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** Create a single-use, expiring credential. The raw value is returned ONCE. */
    public function issueCredential(User $user, string $type, ?int $createdBy = null, int $hours = 72): string
    {
        AccountCredential::where('user_id', $user->user_id)
            ->where('credential_type', $type)->whereNull('used_at')
            ->update(['used_at' => now()]); // invalidate prior unused credentials

        $raw = Str::upper(Str::random(12));
        AccountCredential::create([
            'user_id'         => $user->user_id,
            'credential_type' => $type,
            'token_hash'      => hash('sha256', $raw),
            'expires_at'      => now()->addHours($hours),
            'created_by'      => $createdBy,
        ]);
        return $raw;
    }

    /** Redeem an activation credential and set the user's own permanent password. */
    public function activate(string $rawToken, string $password): User
    {
        return DB::transaction(function () use ($rawToken, $password) {
            $cred = AccountCredential::where('token_hash', hash('sha256', $rawToken))
                ->where('credential_type', 'Activation')->lockForUpdate()->first();

            if (! $cred || ! $cred->isRedeemable()) {
                abort(400, 'This activation code is invalid or has expired.');
            }

            $user = User::findOrFail($cred->user_id);
            $user->update(['password_hash' => Hash::make($password), 'account_status' => 'Active']);
            $cred->update(['used_at' => now()]);
            $this->revokeAllForUser($user->user_id);

            ActivityLogger::log('auth.activated', 'Authentication', "Account {$user->email} activated", $user->user_id, 'User', $user->user_id);
            return $user;
        });
    }

    public function resetPassword(string $rawToken, string $password): User
    {
        return DB::transaction(function () use ($rawToken, $password) {
            $cred = AccountCredential::where('token_hash', hash('sha256', $rawToken))
                ->where('credential_type', 'PasswordReset')->lockForUpdate()->first();

            if (! $cred || ! $cred->isRedeemable()) {
                abort(400, 'This reset code is invalid or has expired.');
            }

            $user = User::findOrFail($cred->user_id);
            $user->update(['password_hash' => Hash::make($password)]);
            $cred->update(['used_at' => now()]);
            $this->revokeAllForUser($user->user_id);
            $user->tokens()->delete();

            ActivityLogger::log('auth.password_reset', 'Authentication', 'Password reset completed', $user->user_id, 'User', $user->user_id);
            return $user;
        });
    }
}
