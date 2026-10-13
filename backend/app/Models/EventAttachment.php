<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * One table, four purposes.
 * A 'budget_document' is an ordinary stored file - never read, parsed,
 * itemized or totalled. An 'online_attendance_report' is likewise stored
 * only, never parsed or identity-matched (approved online-attendance decision).
 */
class EventAttachment extends Model
{
    protected $table = 'event_attachments';
    protected $primaryKey = 'attachment_id';
    protected $fillable = ['event_id','purpose','original_filename','stored_path','mime_type','file_size_bytes','uploaded_by'];

    public const PURPOSES = ['poster','budget_document','online_attendance_report','general'];

    public function event(): BelongsTo { return $this->belongsTo(Event::class,'event_id'); }
    public function uploader(): BelongsTo { return $this->belongsTo(User::class,'uploaded_by'); }

    /** Posters are public to anyone who can see the event; the rest are staff-only. */
    public function isPublicToParticipants(): bool { return $this->purpose === 'poster'; }
}
