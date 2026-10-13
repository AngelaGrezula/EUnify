<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\SerializesLocalDates;

/** A record that a report version was exported, and where the file is kept. */
class ReportExport extends Model
{
    use SerializesLocalDates;

    public const UPDATED_AT = null;

    protected $table = 'report_exports';
    protected $primaryKey = 'export_id';
    protected $fillable = ['report_id', 'version_id', 'file_type', 'stored_path', 'exported_by'];

    public function report(): BelongsTo { return $this->belongsTo(EventReport::class, 'report_id'); }
    public function version(): BelongsTo { return $this->belongsTo(ReportVersion::class, 'version_id'); }
    public function exporter(): BelongsTo { return $this->belongsTo(User::class, 'exported_by'); }
}
