<?php
namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * THE ONE WAY EUNIFY BROADCASTS, AND WHY IT NEVER THROWS.
 *
 * Live updates are a convenience layered over data that is already saved. If
 * the WebSocket server (Laravel Reverb) is down, misconfigured or not installed,
 * a check-in must still succeed and a report must still save - the screens
 * catch up through their HTTP polling fallback. So every broadcast goes
 * through here: skipped entirely when broadcasting is switched off, and any
 * failure is logged and swallowed instead of reaching the request.
 *
 * Broadcast payloads are NUDGES, not data: an id and what changed. The actual
 * figures are always fetched again through the authorized HTTP endpoints, so a
 * channel can never become a second, less-guarded way to read them.
 */
class Realtime
{
    public static function enabled(): bool
    {
        $driver = config('broadcasting.default');
        return ! empty($driver) && $driver !== 'null';
    }

    /** @var array<string, object> events waiting for the end of the request */
    private static array $pending = [];

    /**
     * Broadcast once per key, when the current request has finished.
     *
     * An online meeting report import writes a record per participant; without
     * this it would announce the same session hundreds of times in one request.
     * Deferring to the end of the request also keeps the broadcast off the
     * response path of the check-in itself.
     */
    public static function once(string $key, object $event): void
    {
        if (! self::enabled()) return;

        if (self::$pending === []) {
            app()->terminating(function () { self::flush(); });
        }
        self::$pending[$key] = $event;
    }

    /** Send everything deferred so far. Also called directly outside HTTP. */
    public static function flush(): void
    {
        $events = self::$pending;
        self::$pending = [];
        foreach ($events as $event) self::dispatch($event);
    }

    public static function dispatch(object $event): void
    {
        if (! self::enabled()) return;

        try {
            broadcast($event);
        } catch (Throwable $e) {
            Log::warning('Realtime broadcast skipped', [
                'event'  => $event::class,
                'reason' => $e->getMessage(),
            ]);
        }
    }
}
