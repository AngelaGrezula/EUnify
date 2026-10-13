<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\SerializesLocalDates;

/**
 * ONE SAVED STATE OF A REPORT. Written once, never changed.
 *
 * source:
 *   AIGenerated - the initial draft returned by the Google Gemini API
 *   HumanEdited - text the organizer saved (edited, written by hand, or an AI
 *                 draft they explicitly accepted by saving it)
 *
 * `content` is JSON (the column is LONGTEXT):
 *   narrative - the text
 *   analytics - the EXACT analytics snapshot this text was written against, so
 *               a finalized report and its PDF never shift when data changes
 *   ai        - for AIGenerated: model, time and any numbers the narrative
 *               contains that the snapshot does not (for the organizer to check)
 */
class ReportVersion extends Model
{
    use SerializesLocalDates;

    public const UPDATED_AT = null;          // the table has created_at only

    protected $table = 'report_versions';
    protected $primaryKey = 'version_id';
    protected $fillable = ['report_id', 'version_number', 'content', 'source', 'created_by'];

    public const AI    = 'AIGenerated';
    public const HUMAN = 'HumanEdited';

    public function report(): BelongsTo { return $this->belongsTo(EventReport::class, 'report_id'); }
    public function author(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    /** The decoded content, tolerating a row written as plain text. */
    public function payload(): array
    {
        $decoded = json_decode((string) $this->content, true);
        return is_array($decoded) ? $decoded : ['narrative' => (string) $this->content, 'analytics' => null];
    }

    public function narrative(): string { return (string) ($this->payload()['narrative'] ?? ''); }
}
