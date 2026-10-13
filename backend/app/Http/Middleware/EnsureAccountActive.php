<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Re-checks account status on EVERY request.
 * A user suspended thirty seconds ago is rejected here, mid-session, rather
 * than continuing to work until their access token happens to expire.
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        // A guest token must never satisfy a university route. Rejected by TYPE
        // rather than by falling through the status check below, which would
        // have refused them only as a side effect of GuestParticipant having no
        // account_status column - correct outcome, misleading reason.
        if ($user && ! $user instanceof \App\Models\User) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'UNIVERSITY_ACCOUNT_REQUIRED',
                              'message' => 'This area requires a university account.'],
            ], 403);
        }

        if ($user && $user->account_status !== 'Active') {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'ACCOUNT_INACTIVE',
                              'message' => 'This account is no longer active.'],
            ], 403);
        }
        return $next($request);
    }
}
