<?php
namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use App\Models\{User, Event, AttendanceRecord};
use App\Observers\AttendanceRecordObserver;
use App\Policies\{UserPolicy, EventPolicy};

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Event::class, EventPolicy::class);

        /**
         * LIVE ATTENDANCE UPDATES - THE ONE REGISTRATION, AND WHY IT IS HERE.
         *
         * This is the only place the observer is attached. The model carries no
         * #[ObservedBy] attribute; having both would attach it twice and
         * broadcast twice.
         *
         * WHY NOT THE ATTRIBUTE. HasEvents reads #[ObservedBy] through
         * whenBooted(), which only runs from Model::bootIfNotBooted() - called
         * from the model's CONSTRUCTOR. So with the attribute, nothing is
         * registered until something first instantiates or queries the model,
         * and a check for it answers false until then:
         *
         *     AttendanceRecord::getEventDispatcher()
         *         ->hasListeners('eloquent.saved: App\Models\AttendanceRecord')
         *
         * because getEventDispatcher() is a plain accessor that boots nothing.
         *
         * observe() does `$instance = new static`, so calling it HERE boots the
         * model during application boot and the listeners exist before the
         * first request - and before the first line of `php artisan tinker`,
         * which is what makes the registration verifiable at all.
         *
         * This provider only loads because bootstrap/providers.php exists. That
         * file was missing, which is how the observer came to be unregistered
         * in the first place; it must stay. The policies above survived that
         * outage because Laravel discovers App\Policies\EventPolicy for
         * App\Models\Event by naming convention - which is exactly why channel
         * authorization kept working while nothing was ever broadcast.
         *
         * Attendance rules are untouched by this: the observer only listens for
         * a saved row, and it is inert while BROADCAST_CONNECTION is null.
         */
        AttendanceRecord::observe(AttendanceRecordObserver::class);
    }
}
