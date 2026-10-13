<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * A TEMPORARY PASSWORD GETS YOU TO THE CHANGE-PASSWORD SCREEN AND NOWHERE ELSE.
 *
 * When an administrator issues a temporary password, must_change_password is
 * set. The user can sign in with it - they have to, in order to choose their
 * own - but until they do, every other route is refused.
 *
 * ENFORCED HERE, NOT IN THE CLIENT. UserResource reports the flag so the
 * interface can route the user straight to the right screen, but that is a
 * courtesy. If a client ignored it, or someone used the API directly, this
 * middleware still refuses: an administrator must never be left able to use an
 * account with a password they themselves chose.
 *
 * The allow-list is the minimum needed to comply or leave:
 *   auth/change-password  the one thing they are here to do
 *   auth/me               so the interface knows who it is routing
 *   auth/logout*          leaving is always allowed
 *   auth/refresh          a 15-minute access token must still renew while the
 *                         user is on the change-password screen
 */
class EnsurePasswordChanged
{
    /** Suffixes matched against the path, after the api/v1 prefix. */
    public const ALLOWED = [
        'auth/change-password',
        'auth/me',
        'auth/logout',
        'auth/logout-all',
        'auth/refresh',
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        // Only university accounts carry the flag. A guest token has no column
        // for it and is handled by EnsureAccountActive.
        if (! $user instanceof \App\Models\User || ! $user->must_change_password) {
            return $next($request);
        }

        foreach (self::ALLOWED as $path) {
            if ($request->is("api/v1/{$path}") || $request->is("api/{$path}")) {
                return $next($request);
            }
        }

        return response()->json([
            'success' => false,
            'error'   => [
                'code'    => 'PASSWORD_CHANGE_REQUIRED',
                'message' => 'An administrator issued you a temporary password. '
                           . 'Please choose your own password before continuing.',
            ],
        ], 403);
    }
}
