<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
/** The agenda on the Flow tab / PROGRAM FLOW screen. NOT an attendance session. */
class EventProgramItem extends Model
{
    protected $table = 'event_program_items';
    protected $primaryKey = 'program_item_id';
    protected $fillable = ['event_id','event_day','start_time','end_time','activity_name','speaker_name','display_order'];

    protected function casts(): array
    {
        // 'date:Y-m-d', NOT 'date'.
        //
        // The plain 'date' cast serializes through Carbon's toJSON(), which
        // converts to UTC. With APP_TIMEZONE=Asia/Manila that turns a stored
        // 2026-09-11 into '2026-09-10T16:00:00Z', and any client reading the
        // first ten characters gets the PREVIOUS DAY. A date-only column has no
        // time and no zone, so it must serialize as a plain date string with no
        // conversion at all. This is the root cause of the off-by-one day, and
        // the reason no +1/-1 offset is applied anywhere.
        return ['event_day' => 'date:Y-m-d'];
    }
}
