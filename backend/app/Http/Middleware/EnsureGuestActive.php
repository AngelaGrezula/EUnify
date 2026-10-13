<?php
namespace App\Http\Middleware;

use App\Models\GuestParticipant;
use Closure;
use Illuminate\Http\Request;

/**
 * Guest equivalent of EnsureAccountActive.
 *
 * A separate middleware because a guest is NOT a university account: it has
 * `status`, not `account_status`. Running guests through the university
 * middleware compared a column they do not have against 'Active', which is
 * always unequal, so every authenticated guest request was rejected.
 *
 * Adding an `account_status` column to GuestParticipant would have made the
 * university middleware pass, but only by pretending a guest is a user - the
 * two are deliberately distinct, so they get one small middleware each.
 *
 * Re-checked on EVERY request, like the university one: a guest suspended
 * mid-session stops working immediately rather than when their token expires.
 */
class EnsureGuestActive
{
    public function handle(Request $request, Closure $next)
    {
        $guest = $request->user();

        // A university user reaching a guest route is refused here rather than
        // deeper in a controller, so the boundary is visible in the route list.
        if (! $guest instanceof GuestParticipant) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'GUEST_ONLY',
                              'message' => 'This area is for guest participants.'],
            ], 403);
        }

        if (! $guest->isActive()) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'GUEST_SUSPENDED',
                              'message' => 'This guest profile is no longer active.'],
            ], 403);
        }

        return $next($request);
    }
}
