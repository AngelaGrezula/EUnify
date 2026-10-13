<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{ActivityLog, Event};
use App\Services\ActivityLogger;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public const PER_PAGE = 25;
    public const MAX_PER_PAGE = 100;

    public function index(Request $request)
    {
        $filters = $request->validate([
            'action_type' => ['nullable','string','max:100'],
            'module_name' => ['nullable','string','max:100'],
            'user_id'     => ['nullable','integer'],
            'actor'       => ['nullable','string','max:100'],   // name search
            'from'        => ['nullable','date'],
            'to'          => ['nullable','date'],
            'per_page'    => ['nullable','integer','min:1','max:'.self::MAX_PER_PAGE],
            'page'        => ['nullable','integer','min:1'],
        ]);

        $page = ActivityLog::with('user:user_id,first_name,last_name')
            ->when($filters['action_type'] ?? null, fn ($q, $a) => $q->where('action_type', $a))
            ->when($filters['module_name'] ?? null, fn ($q, $m) => $q->where('module_name', $m))
            ->when($filters['user_id'] ?? null,     fn ($q, $u) => $q->where('user_id', $u))

            ->when($filters['actor'] ?? null, fn ($q, $name) => $q->whereHas('user',
                fn ($u) => $u->where('first_name', 'like', "%{$name}%")
                             ->orWhere('last_name', 'like', "%{$name}%")))

            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', \Carbon\Carbon::parse($d)->startOfDay()))
            ->when($filters['to'] ?? null,   fn ($q, $d) => $q->where('created_at', '<=', \Carbon\Carbon::parse($d)->endOfDay()))
            ->orderByDesc('created_at')
            ->orderByDesc('log_id')          
            ->paginate(min((int) ($filters['per_page'] ?? self::PER_PAGE), self::MAX_PER_PAGE));

        return $this->ok(collect($page->items())->map(fn ($l) => [
            'log_id'      => $l->log_id,
            'actor'       => $l->user?->full_name ?? 'System',
            'action_type' => $l->action_type,

            'action_label'=> self::label($l->action_type),
            'module_name' => $l->module_name,
            'description' => $l->description,
            'ip_address'  => $l->ip_address,
            'created_at'  => $l->created_at?->toIso8601String(),
        ]), [
            'current_page' => $page->currentPage(),
            'last_page'    => $page->lastPage(),
            'per_page'     => $page->perPage(),
            'total'        => $page->total(),

            'filters' => [
                'modules' => ActivityLogger::modules(),
                'actions' => collect(ActivityLogger::AUDITABLE)
                    ->map(fn ($a) => ['value' => $a, 'label' => self::label($a)])
                    ->values()->all(),
            ],
        ]);
    }

    /**
     * 'event.collaborator_added' -> 'Collaborator added'.
     *
     * Derived rather than hand-mapped, so a new action is readable the moment
     * it is added and no table of strings can fall out of date.
     */
    public static function label(string $actionType): string
    {
        $parts = explode('.', $actionType, 2);

        return ucfirst(str_replace('_', ' ', $parts[1] ?? $parts[0]));
    }

    public function forEvent(Request $request, Event $event)
    {
        // The event's audit trail is management data. Seeing an event (a
        // Public or Internal preview) is not enough - EventPolicy::viewManagement.
        $this->authorize('viewManagement', $event);
        return $this->ok(ActivityLog::where('target_type','Event')->where('target_id',$event->event_id)
            ->with('user:user_id,first_name,last_name')->orderByDesc('created_at')->limit(100)->get());
    }
}
