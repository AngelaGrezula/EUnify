<?php
namespace App\Console\Commands;

use App\Events\AttendanceUpdated;
use App\Models\{AttendanceRecord, AttendanceSession};
use App\Support\Realtime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Broadcast, Event, Route};

/**
 * `php artisan eunify:realtime-check`
 *
 * Answers, in one screen, the question that cost a debugging session: WHY did
 * Reverb say "Connection is unauthorized"?
 *
 * The WebSocket server starting and the browser connecting prove nothing about
 * private channels. A subscription is authorized over HTTP, by
 * POST /api/broadcasting/auth, and that endpoint can only sign a subscription
 * when a real broadcast driver is configured. This prints every link in that
 * chain and names the one that is broken.
 *
 * It never prints REVERB_APP_SECRET. The app KEY is public - the browser has it
 * - so its presence is reported; the secret is reported only as set/not set.
 */
class RealtimeCheck extends Command
{
    protected $signature   = 'eunify:realtime-check {--broadcast= : session id to send a real attendance.updated for}';
    protected $description = 'Diagnose WebSocket (Reverb) authorization AND whether attendance changes are actually broadcast';

    public function handle(): int
    {
        $this->line('');
        $this->info('EUnify realtime check');
        $this->line('');

        $driver = config('broadcasting.default');
        $ok     = Realtime::enabled();

        $this->line('BROADCAST DRIVER');
        $this->line('  config/broadcasting.php  '.(file_exists(config_path('broadcasting.php')) ? 'present' : 'MISSING'));
        $this->line('  broadcasting.default ... '.var_export($driver, true).($ok ? '' : '   <-- not a live driver'));
        $this->line('  config cached .......... '.(app()->configurationIsCached() ? 'YES (run php artisan config:clear after editing .env)' : 'no'));
        $this->line('');

        $this->line('REVERB CREDENTIALS');
        $key = config('reverb.apps.apps.0.key') ?? env('REVERB_APP_KEY');
        $sec = config('reverb.apps.apps.0.secret') ?? env('REVERB_APP_SECRET');
        $this->line('  REVERB_APP_ID .......... '.(env('REVERB_APP_ID') ? 'set' : 'NOT SET'));
        $this->line('  REVERB_APP_KEY ......... '.($key ? $key.'   (public - the browser needs this too)' : 'NOT SET'));
        $this->line('  REVERB_APP_SECRET ...... '.($sec ? 'set ('.strlen((string) $sec).' chars, never printed)' : 'NOT SET'));
        $this->line('  REVERB_HOST:PORT ....... '.(env('REVERB_HOST', 'localhost').':'.env('REVERB_PORT', 8080)));
        $this->line('');

        $this->line('AUTHORIZATION ENDPOINT');
        $route = collect(Route::getRoutes())->first(
            fn ($r) => str_ends_with($r->uri(), 'broadcasting/auth'));
        $this->line('  route .................. '.($route ? '/'.$route->uri() : 'NOT REGISTERED'));
        $this->line('  middleware ............. '.($route ? implode(', ', $route->gatherMiddleware()) : '-'));
        $this->line('');

        // Broadcaster::$channels is protected; read it without changing the
        // framework, and never let a diagnostic be the thing that crashes.
        try {
            $channels = array_keys((fn () => $this->channels ?? [])->call(Broadcast::driver()) ?: []);
        } catch (\Throwable $e) {
            $channels = [];
            $this->line('  (could not read the channel list: '.$e->getMessage().')');
        }
        $this->line('CHANNELS (routes/channels.php)');
        $this->line('  registered ............. '.($channels ? implode(', ', $channels) : 'NONE - channels.php was not loaded'));
        $this->line('');

        /**
         * IS ANYTHING ACTUALLY ANNOUNCED WHEN ATTENDANCE CHANGES?
         *
         * This is the link that was broken and that nothing reported. The
         * observer was registered in AppServiceProvider, bootstrap/providers.php
         * was missing, so the provider never loaded and no check-in ever
         * dispatched attendance.updated. Reverb connected, the channel
         * authorized, and the roster was simply never told anything.
         */
        $providers = is_file(base_path('bootstrap/providers.php'));

        // ASK BEFORE TOUCHING THE MODEL, THEN ASK AGAIN AFTER.
        //
        // These are two different facts and the difference is the whole story.
        // Model::bootIfNotBooted() runs from the CONSTRUCTOR, and #[ObservedBy]
        // is only read there (HasEvents::bootHasEvents -> whenBooted). So an
        // attribute-registered observer is absent from the dispatcher until
        // something first instantiates the model - which is why a bare tinker
        // session reported false. An earlier version of THIS COMMAND asked only
        // the first question and reported "NOT ATTACHED" for a registration
        // that would in fact have fired on a real write. Both are now shown.
        $atBoot = Event::hasListeners('eloquent.saved: '.AttendanceRecord::class);
        new AttendanceRecord;                       // force bootIfNotBooted()
        $events = ['saved', 'created', 'updated'];
        $after  = [];
        foreach ($events as $e) {
            $after[$e] = Event::hasListeners("eloquent.{$e}: ".AttendanceRecord::class);
        }
        $observed = $atBoot && $after['saved'];

        $this->line('ATTENDANCE ANNOUNCEMENTS');
        $this->line('  bootstrap/providers.php  '.($providers ? 'present' : 'MISSING - app service providers are NOT loaded'));
        $this->line('  AppServiceProvider ..... '.(app()->getProviders(\App\Providers\AppServiceProvider::class) ? 'registered' : 'NOT registered'));
        $this->line('  listeners AT APP BOOT .. '.($atBoot ? 'yes' : 'NO'));
        foreach ($events as $e) {
            $this->line("  eloquent.{$e} ".str_repeat('.', max(1, 12 - strlen($e))).' '
                .($after[$e] ? 'registered' : 'NOT registered'));
        }
        $this->line('  record observer ........ '.match (true) {
            $observed   => 'ATTACHED',
            $after['saved'] => 'attached only AFTER the model is first used - registered by '
                               .'#[ObservedBy], not by a provider. It will fire on a real write, '
                               .'but a bare tinker check cannot see it.',
            default     => 'NOT ATTACHED - nothing will ever be broadcast',
        });
        $this->line('  check-out announcement . '.(method_exists(\App\Observers\AttendanceRecordObserver::class, 'announce')
            ? 'wired (the atomic check-out write bypasses model events)' : 'MISSING'));
        $this->line('');
        $this->line('  Verify independently of this command:');
        $this->line('    php artisan tinker');
        $this->line('    >>> $d = \App\Models\AttendanceRecord::getEventDispatcher();');
        $this->line('    >>> $d->hasListeners(\'eloquent.saved: App\Models\AttendanceRecord\');');
        $this->line('    (true on the FIRST line, with no query beforehand, is the proof)');
        $this->line('');

        if ($session = $this->option('broadcast')) {
            return $this->sendTestBroadcast((int) $session, $ok);
        }

        if ($ok && $key && $sec && $route && $channels && $observed) {
            $this->info('Realtime is configured end to end. If a subscription is still refused, the');
            $this->info('channel callback returned false for that user - which is authorization working.');
            $this->line('  Start the server with:  php artisan reverb:start --debug');
            $this->line('  The browser also needs:  VITE_REVERB_APP_KEY='.$key.'  in web/.env');
            $this->line('  Prove delivery without a participant:');
            $this->line('     php artisan eunify:realtime-check --broadcast=<session id>');
            $this->line('');
            return self::SUCCESS;
        }

        $this->error('Private channels CANNOT be authorized in this state.');
        $this->line('');
        $this->line('Next step:');
        if (! file_exists(config_path('broadcasting.php'))) {
            $this->line('  composer require laravel/reverb && php artisan reverb:install');
        } elseif (! $ok) {
            $this->line('  Set BROADCAST_CONNECTION=reverb in backend/.env');
            $this->line('  Then:  php artisan config:clear');
        } elseif (! $key || ! $sec) {
            $this->line('  Set REVERB_APP_ID / REVERB_APP_KEY / REVERB_APP_SECRET in backend/.env');
            $this->line('  Then:  php artisan config:clear');
        } elseif (! $route) {
            $this->line('  bootstrap/app.php must call withBroadcasting(routes/channels.php, ...)');
        } elseif (! $observed) {
            $this->line('  AppServiceProvider::boot() must call');
            $this->line('      AttendanceRecord::observe(AttendanceRecordObserver::class);');
            $this->line('  and bootstrap/providers.php must list AppServiceProvider.');
            $this->line('  Then:  php artisan config:clear  (and restart php artisan serve)');
        } else {
            $this->line('  routes/channels.php registered no channels - check that the file is loaded.');
        }
        $this->line('');

        return self::FAILURE;
    }

    /**
     * Send a REAL attendance.updated for one session, so the Reverb --debug
     * terminal can be checked without arranging a participant check-in. This
     * announces only; no attendance record is created, read or changed.
     */
    private function sendTestBroadcast(int $sessionId, bool $enabled): int
    {
        $session = AttendanceSession::find($sessionId);
        if (! $session) {
            $this->error("No attendance session with id {$sessionId}.");
            return self::FAILURE;
        }
        if (! $enabled) {
            $this->error('No live broadcast driver, so nothing can be sent. Fix the driver first.');
            return self::FAILURE;
        }

        $this->line('SENDING attendance.updated');
        $this->line('  event id ............... '.$session->event_id);
        $this->line('  session id ............. '.$session->session_id);
        $this->line('  channels ............... private-event.'.$session->event_id
                                      .', private-session.'.$session->session_id);
        $this->line('');

        // Realtime::dispatch() swallows failures the way a check-in needs it to,
        // so ask it directly here and report what actually happened.
        try {
            broadcast(new AttendanceUpdated((int) $session->event_id, (int) $session->session_id));
            $this->info('Sent. The reverb:start --debug terminal should now show attendance.updated');
            $this->info('on private-session.'.$session->session_id.', and an organizer with that');
            $this->info("event's roster open should refresh it without touching the page.");
            $this->line('');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('The broadcast failed: '.$e->getMessage());
            $this->line('');
            $this->line('A check-in would still have succeeded - Realtime logs and swallows this -');
            $this->line('but no live update would reach the browser. Check REVERB_* and that');
            $this->line('php artisan reverb:start is running.');
            return self::FAILURE;
        }
    }
}
