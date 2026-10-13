<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Stage one of authorization: does this user hold a role permitted to ATTEMPT
 * this action? Stage two (does it apply to THIS record?) is the policy layer.
 *
 * Usage in routes:  ->middleware('role:Administrator')
 *                   ->middleware('role:Organizer,Administrator')
 */
class RoleGate
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $user = $request->user();
        if (! $user || ! $user->hasAnyRole($roles)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'FORBIDDEN',
                              'message' => 'You do not have permission to perform this action.'],
            ], 403);
        }
        return $next($request);
    }
}
