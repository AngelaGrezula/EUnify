<?php
namespace App\Http\Middleware;

use App\Support\Realtime;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * WHY PRIVATE CHANNELS WERE REFUSED, AND WHY NOTHING SAID SO.
 *
 * POST /api/broadcasting/auth is Laravel's own endpoint: it authenticates the
 * caller, runs the matching callback in routes/channels.php, and - when that
 * callback returns true - answers with a SIGNATURE:
 *
 *     {"auth":"<app key>:<hmac sha256 of socket_id:channel>"}
 *
 * Laravel Echo hands that string to Reverb in the pusher:subscribe frame, and
 * Reverb recomputes the HMAC with REVERB_APP_SECRET before letting anyone in.
 *
 * With BROADCAST_CONNECTION=null, Laravel's NullBroadcaster::auth() is an empty
 * method. It returns null, the controller returns null, and the framework
 * renders that as HTTP 200 WITH AN EMPTY BODY. Nothing failed, so the browser
 * subscribed anyway - with `auth: undefined`, which JSON.stringify drops
 * entirely. Reverb received exactly:
 *
 *     {"event":"pusher:subscribe","data":{"channel":"private-session.2"}}
 *
 * ...had no signature to verify, and did the only correct thing:
 *
 *     Connection is unauthorized
 *     Connection Closed
 *
 * So the browser was configured for realtime while the backend was not, and the
 * only symptom was a channel that silently never subscribed.
 *
 * THIS MIDDLEWARE DOES NOT AUTHORIZE ANYTHING. Authorization stays exactly
 * where it was: `auth:sanctum` resolves the user and routes/channels.php
 * decides. All this does is refuse to answer 200 when the answer carries no
 * signature, so a misconfigured server says so in words instead of producing a
 * subscription that cannot possibly work.
 */
class BroadcastAuthGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        // 1. No broadcast driver: there is no key to sign with, so there is no
        //    honest 200 to give. Say what to set.
        if (! Realtime::enabled()) {
            return $this->refuse(
                'REALTIME_DISABLED',
                'Live updates are switched off on this server, so this subscription cannot be authorized.',
                self::configHint(),
                'broadcasting.default is '.var_export(config('broadcasting.default'), true)
                    .'; the null driver cannot sign a channel subscription.'
            );
        }

        $response = $next($request);

        // 2. A 200 that carries no signature is not a success. Left alone it
        //    becomes an unauthorized subscribe frame and a closed connection.
        if ($response->getStatusCode() === 200 && ! self::carriesSignature($response)) {
            Log::error('Broadcast auth returned no signature', [
                'driver'  => config('broadcasting.default'),
                'channel' => $request->input('channel_name'),
                'body'    => substr((string) $response->getContent(), 0, 200),
            ]);

            return $this->refuse(
                'REALTIME_MISCONFIGURED',
                'This server accepted the subscription request but could not sign it.',
                self::configHint(),
                'The broadcaster returned no auth signature.'
            );
        }

        return $response;
    }

    /** Does the body actually contain an `auth` signature Echo can use? */
    public static function carriesSignature(Response $response): bool
    {
        $body = (string) $response->getContent();
        if (trim($body) === '') return false;

        $data = json_decode($body, true);

        return is_array($data)
            && isset($data['auth'])
            && is_string($data['auth'])
            && $data['auth'] !== '';
    }

    /** The one thing an operator has to do, named exactly. */
    public static function configHint(): string
    {
        return file_exists(config_path('broadcasting.php'))
            ? 'Set BROADCAST_CONNECTION=reverb in backend/.env (it is currently not a live driver), '
              .'then run: php artisan config:clear'
            : 'config/broadcasting.php is missing. Run: composer require laravel/reverb && php artisan reverb:install, '
              .'then set BROADCAST_CONNECTION=reverb in backend/.env and run: php artisan config:clear';
    }

    /**
     * 503, in the same envelope as every other EUnify error, with the fix in
     * `details.hint`. 503 and not 403: the user is not the problem, the server
     * is, and the client must not treat this as "you are not allowed".
     */
    private function refuse(string $code, string $message, string $hint, string $logDetail): Response
    {
        Log::warning('Broadcast auth refused: '.$code, ['reason' => $logDetail]);

        return response()->json([
            'success' => false,
            'error'   => ['code' => $code, 'message' => $message, 'details' => ['hint' => $hint]],
        ], 503);
    }
}
