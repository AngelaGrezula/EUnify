<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{EventCategory, Venue, CollaboratorType, Department, Classification, AcceptedEmailDomain};
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Administrator-managed institution presets.
 *
 * The approved API design already specified administrator write access to these
 * lookups; only the read side had been implemented, which forced administrators
 * to edit rows directly in MySQL. This controller closes that gap using the
 * EXISTING tables - no new table, no new permission concept, no generic
 * "preset builder". Authorization is the existing `role:Administrator` gate.
 *
 * Presets are deactivated rather than deleted whenever they are referenced by
 * real data, because the foreign keys are ON DELETE RESTRICT and historical
 * events must keep their category, venue and collaborator type.
 */
class PresetController extends Controller
{
    /** Whitelist: preset key => [model, display column, extra writable columns, table, FK column] */
    private const PRESETS = [
        'event-categories'   => [EventCategory::class,   'category_name',       ['description'], 'events',              'category_id'],
        'venues'             => [Venue::class,           'venue_name',          ['building','capacity','latitude','longitude','geofence_radius_meters'], 'events', 'venue_id'],
        'collaborator-types' => [CollaboratorType::class,'type_name',           ['description'], 'event_collaborators', 'collaborator_type_id'],
        'departments'        => [Department::class,      'department_name',     ['department_code'], 'users',           'department_id'],
        'classifications'    => [Classification::class,  'classification_name', [], 'user_classifications',             'classification_id'],
        // Accepted sign-up domains. Added here rather than as a separate screen
        // because it is exactly the same shape of administrator-managed
        // institutional reference data, and reusing this controller means one
        // authorization gate and one CRUD implementation instead of two.
        // No usage table: a domain may be removed even after accounts exist on
        // it, which only stops FUTURE sign-ups and leaves existing users alone.
        'email-domains'      => [AcceptedEmailDomain::class, 'domain',           ['is_active'], null, null],
    ];

    private function resolve(string $preset): array
    {
        abort_unless(isset(self::PRESETS[$preset]), 404, 'Unknown preset type.');
        return self::PRESETS[$preset];
    }

    public function index(Request $request, string $preset)
    {
        [$model, $label] = $this->resolve($preset);
        return $this->ok(
            $model::orderBy($label)->get()->map(fn ($row) => $this->present($row, $preset))
        );
    }

    public function store(Request $request, string $preset)
    {
        [$model, $label, $extra] = $this->resolve($preset);

        $data = $request->validate($this->rules($preset, $label, $extra));

        if ($preset === 'email-domains') {
            $data['domain'] = app(\App\Services\EmailDomainService::class)->normalise($data['domain']);
        }

        $row = $model::create($data + ['is_active' => true]);

        ActivityLogger::log('preset.created', 'Administration',
            "Created {$preset}: {$row->$label}", $request->user()->user_id, 'Preset', $row->getKey());

        return $this->ok($this->present($row, $preset), [], 201);
    }

    public function update(Request $request, string $preset, int $id)
    {
        [$model, $label, $extra] = $this->resolve($preset);
        $row = $model::findOrFail($id);

        $data = $request->validate(
            $this->rules($preset, $label, $extra, $id) + ['is_active' => ['sometimes','boolean']]
        );

        $row->update($data);

        ActivityLogger::log('preset.updated', 'Administration',
            "Updated {$preset}: {$row->$label}", $request->user()->user_id, 'Preset', $row->getKey());

        return $this->ok($this->present($row->fresh(), $preset));
    }

    /**
     * Delete if unused; otherwise deactivate.
     *
     * Deleting a category that historical events point at would break those
     * events, and the FK is RESTRICT so the database would refuse. Deactivating
     * removes it from the pickers while leaving history intact.
     */
    public function destroy(Request $request, string $preset, int $id)
    {
        [$model, $label, , $usageTable, $usageColumn] = $this->resolve($preset);
        $row = $model::findOrFail($id);

        // Some presets have no usage table. An accepted email domain is one:
        // removing it stops FUTURE sign-ups on that domain and deliberately
        // leaves existing accounts untouched, so there is nothing to check and
        // nothing that would be orphaned by a hard delete.
        $inUse = $usageTable !== null
            && DB::table($usageTable)->where($usageColumn, $id)->exists();

        if ($inUse) {
            $row->update(['is_active' => false]);
            ActivityLogger::log('preset.deactivated', 'Administration',
                "Deactivated {$preset}: {$row->$label} (still referenced by existing records)",
                $request->user()->user_id, 'Preset', $id);

            return $this->ok([
                'deactivated' => true,
                'message'     => "\"{$row->$label}\" is used by existing records, so it was deactivated "
                               . "instead of deleted. It no longer appears in pickers, and existing "
                               . "records keep their history.",
            ]);
        }

        $name = $row->$label;
        $row->delete();

        ActivityLogger::log('preset.deleted', 'Administration',
            "Deleted {$preset}: {$name}", $request->user()->user_id, 'Preset', $id);

        return $this->ok(['deactivated' => false, 'message' => "\"{$name}\" was deleted."]);
    }

    private function rules(string $preset, string $label, array $extra, ?int $ignoreId = null): array
    {
        $model = self::PRESETS[$preset][0];
        $table = (new $model)->getTable();
        $key   = (new $model)->getKeyName();

        $unique = "unique:{$table},{$label}" . ($ignoreId ? ",{$ignoreId},{$key}" : '');

        $rules = [$label => [$ignoreId ? 'sometimes' : 'required', 'string', 'max:200', $unique]];

        // A domain is not free text: reject '@x', 'not a domain', or a full
        // email address pasted in by mistake.
        if ($preset === 'email-domains') {
            $rules[$label][] = 'regex:/^@?[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$/';
        }

        foreach ($extra as $column) {
            $rules[$column] = match ($column) {
                'capacity'               => ['nullable','integer','min:1'],
                'latitude'               => ['nullable','numeric','between:-90,90'],
                'longitude'              => ['nullable','numeric','between:-180,180'],
                'geofence_radius_meters' => ['nullable','integer','min:5','max:2000'],
                'description'            => ['nullable','string'],
                'is_active'              => ['nullable','boolean'],
                default                  => ['nullable','string','max:150'],
            };
        }
        return $rules;
    }

    private function present($row, string $preset): array
    {
        [$model, $label, $extra] = self::PRESETS[$preset];
        $out = [
            'id'        => $row->getKey(),
            'label'     => $row->$label,
            'is_active' => (bool) $row->is_active,
        ];
        foreach ($extra as $column) {
            $out[$column] = $row->$column;
        }
        return $out;
    }
}
