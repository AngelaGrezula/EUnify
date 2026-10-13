<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit record for one uploaded online-platform attendance report. */
class OnlineAttendanceImport extends Model
{
    protected $table = 'online_attendance_imports';
    protected $primaryKey = 'import_id';
    protected $fillable = ['event_id','session_id','platform','original_name','file_checksum',
                           'total_rows','matched_count','unmatched_count','created_count',
                           'updated_count','unmatched_json','imported_by'];
    protected function casts(): array { return ['unmatched_json' => 'array']; }
}
