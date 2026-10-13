<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\SerializesLocalDates;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * The evidentiary record the attendance module exists to produce.
 * distance_from_center_meters is computed SERVER-SIDE; the client sends raw
 * coordinates only and never reports a distance.
 */
/**
 * NO #[ObservedBy] HERE - THE OBSERVER IS REGISTERED IN AppServiceProvider.
 *
 * This model briefly carried #[ObservedBy([AttendanceRecordObserver::class])].
 * That attribute is read LAZILY, and that is the problem: HasEvents does
 *
 *     public static function bootHasEvents()
 *     { static::whenBooted(fn () => static::observe(static::resolveObserveAttributes())); }
 *
 * and bootHasEvents() only runs from bootIfNotBooted(), which Model calls from
 * its CONSTRUCTOR. So the attribute is not read until something first
 * instantiates or queries this model. Until then the dispatcher genuinely holds
 * no listener for it, and
 *
 *     AttendanceRecord::getEventDispatcher()
 *         ->hasListeners('eloquent.saved: App\Models\AttendanceRecord')
 *
 * answers false - getEventDispatcher() is a plain static accessor and boots
 * nothing. The registration could not be observed, and could not be trusted.
 *
 * AttendanceRecord::observe() in a provider does `$instance = new static`,
 * which boots the model during application boot, so the listeners exist before
 * the first request or the first tinker line. ONE registration, in the place
 * where it can be proven. Do not add the attribute back alongside it: that
 * would attach the observer twice and broadcast twice.
 */
class AttendanceRecord extends Model
{
    use SerializesLocalDates;

    protected $table = 'attendance_records';
    protected $primaryKey = 'attendance_id';
    protected $fillable = ['session_id','user_id','external_participant_id','attendance_method',
        'attendance_status','qr_token_id','latitude','longitude','gps_accuracy_meters',
        'distance_from_center_meters','geofence_passed','online_join_at','online_leave_at','online_duration_minutes','online_session_count','location_flagged','location_flag_reason','check_in_time','check_out_time','recorded_by'];
    /**
     * online_join_at / online_leave_at are DATETIME columns and must be cast.
     *
     * They were the only datetime columns on this table left out of the cast
     * list, so Eloquent handed them back as raw strings while check_in_time and
     * check_out_time came back as Carbon. Anything treating an attendance
     * timestamp uniformly - ->format(), date maths, or SerializesLocalDates,
     * which only rewrites values it recognises as dates - broke on the online
     * pair alone. Casting them makes the whole row behave the same way, and it
     * also means the API now emits them with the +08:00 institution offset
     * instead of an unqualified string.
     *
     * The stored values are untouched; this only governs how they are read.
     */
    protected function casts(): array {
        return ['latitude'=>'float','longitude'=>'float','geofence_passed'=>'boolean',
            'check_in_time'=>'datetime','check_out_time'=>'datetime',
            'online_join_at'=>'datetime','online_leave_at'=>'datetime',
            'online_duration_minutes'=>'integer','online_session_count'=>'integer'];
    }
    public function session(): BelongsTo { return $this->belongsTo(AttendanceSession::class,'session_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class,'user_id'); }
    public function externalParticipant(): BelongsTo { return $this->belongsTo(EventExternalParticipant::class,'external_participant_id'); }
    /** Organizer overrides and participant disputes about this record. */
    public function adjustments(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(AttendanceAdjustment::class,'attendance_id'); }
}
