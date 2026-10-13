<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Per-event certificate configuration. One row per event, created on demand. */
class EventCertificate extends Model
{
    protected $table = 'event_certificates';
    protected $primaryKey = 'certificate_id';
    protected $fillable = ['event_id','template_path','template_mime',
                           'require_registration','require_attendance','require_survey','name_y',
                           'name_font_size','name_color','issued_title','configured_by'];

    protected function casts(): array
    {
        return ['name_y' => 'integer', 'name_font_size' => 'integer',
                'require_registration' => 'boolean', 'require_attendance' => 'boolean',
                'require_survey' => 'boolean'];
    }

    public function event(): BelongsTo { return $this->belongsTo(Event::class, 'event_id'); }
}
