<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * Handles BOTH organizer overrides (created 'Applied', effective immediately)
 * and participant disputes (created 'Pending', changing nothing until resolved).
 * Append-only: the sequence of rows IS the audit trail for a contested record.
 */
class AttendanceAdjustment extends Model
{
    protected $table = 'attendance_adjustments';
    protected $primaryKey = 'adjustment_id';
    protected $fillable = ['attendance_id','session_id','adjustment_type','requested_by',
        'previous_status','requested_status','reason','adjustment_status','resolved_by','resolved_at'];
    protected function casts(): array { return ['resolved_at'=>'datetime']; }
    public function attendanceRecord(): BelongsTo { return $this->belongsTo(AttendanceRecord::class,'attendance_id'); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class,'requested_by'); }
}
