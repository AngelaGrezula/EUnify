<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};
use App\Models\Concerns\SerializesLocalDates;

/**
 * ONE REPORT PER EVENT (uq_report_event), with an immutable version history.
 *
 * report_status is the REPORT's lifecycle, never the event's:
 *   Draft     - being written and reviewed by the organizer
 *   Finalized - approved by the organizer; the current version is the report
 *   Archived  - a finalized report filed away; still retrievable
 * An event becoming Past says nothing about any of these.
 *
 * current_version_id points at the version the organizer is working on (and,
 * once finalized, the approved one). Versions are never updated or deleted, so
 * moving this pointer can never destroy anybody's wording.
 */
class EventReport extends Model
{
    use SerializesLocalDates;

    protected $table = 'event_reports';
    protected $primaryKey = 'report_id';
    protected $fillable = ['event_id', 'generated_by', 'current_version_id', 'report_status'];

    public const DRAFT     = 'Draft';
    public const FINALIZED = 'Finalized';
    public const ARCHIVED  = 'Archived';

    public function event(): BelongsTo { return $this->belongsTo(Event::class, 'event_id'); }
    public function generator(): BelongsTo { return $this->belongsTo(User::class, 'generated_by'); }
    public function currentVersion(): BelongsTo { return $this->belongsTo(ReportVersion::class, 'current_version_id'); }
    public function versions(): HasMany { return $this->hasMany(ReportVersion::class, 'report_id')->orderByDesc('version_number'); }
    public function exports(): HasMany { return $this->hasMany(ReportExport::class, 'report_id')->orderByDesc('export_id'); }

    public function isDraft(): bool { return $this->report_status === self::DRAFT; }
}
