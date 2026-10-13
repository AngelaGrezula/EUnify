<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\SerializesLocalDates;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};
use Carbon\Carbon;
/**
 * A check-in window. Distinct from EventProgramItem (which is display agenda).
 * Every field here maps to a control on the session-creation screen:
 *   session_name, session_start/end, grace_minutes ("After this, check-ins are Late"),
 *   require_checkout ("Require checking out as well as in"),
 *   require_geofence ("Require the participant to be at the venue").
 */
class AttendanceSession extends Model
{
    use SerializesLocalDates;

    protected $table = 'attendance_sessions';
    protected $primaryKey = 'session_id';
    protected $fillable = ['event_id','session_name','session_start','session_end','grace_minutes',
        'require_checkout','require_geofence','geofence_latitude','geofence_longitude',
        'geofence_radius_meters','gps_tolerance_meters','qr_rotation_seconds','session_status'];

    protected function casts(): array {
        return ['session_start'=>'datetime','session_end'=>'datetime',
            'require_checkout'=>'boolean','require_geofence'=>'boolean',
            'geofence_latitude'=>'float','geofence_longitude'=>'float'];
    }

    public function event(): BelongsTo { return $this->belongsTo(Event::class,'event_id'); }
    public function qrTokens(): HasMany { return $this->hasMany(SessionQrToken::class,'session_id'); }
    public function records(): HasMany { return $this->hasMany(AttendanceRecord::class,'session_id'); }

    /**
     * THE CONFIGURED END TIME IS THE OUTER LIMIT, AND NOTHING OVERRIDES IT.
     *
     * session_status is an ORGANIZER INTENT ("I opened this early", "I closed
     * this early"). session_end is the SCHEDULE. Until now isOpen() read the
     * intent alone, so a session the organizer opened manually stayed Open for
     * ever: AttendanceService::checkIn() let people scan into it and
     * AttendanceController::currentQr() kept minting codes for it, long after
     * the window in session_end had passed.
     *
     * The two are combined here instead, in ONE place, so every existing caller
     * becomes correct without a second lifecycle system and without a background
     * job: an expired session behaves EXACTLY as a manually closed one does.
     * AttendanceService::syncSchedule() still writes the status through, so the
     * stored column catches up as well - this only makes the answer right in
     * between those writes.
     */
    public function hasExpired(?Carbon $at = null): bool
    {
        return $this->session_end !== null
            && ($at ?? now())->greaterThanOrEqualTo($this->session_end);
    }

    /**
     * What the session IS right now, as opposed to what was last written.
     * Serialized for clients as `effective_status` so no screen has to re-derive
     * the rule for itself.
     */
    public function effectiveStatus(?Carbon $at = null): string
    {
        return $this->hasExpired($at) ? 'Closed' : (string) $this->session_status;
    }

    public function isOpen(): bool { return $this->effectiveStatus() === 'Open'; }

    /**
     * Clients read these three instead of interpreting session_status, which
     * stays the stored organizer intent for the organizer's own screens.
     */
    protected $appends = ['effective_status', 'is_open', 'has_expired'];

    public function getEffectiveStatusAttribute(): string { return $this->effectiveStatus(); }
    public function getIsOpenAttribute(): bool            { return $this->isOpen(); }
    public function getHasExpiredAttribute(): bool        { return $this->hasExpired(); }

    /** Present within the grace window; Late thereafter. */
    public function deriveStatus(Carbon $at): string
    {
        return $at->lessThanOrEqualTo($this->session_start->copy()->addMinutes($this->grace_minutes))
            ? 'Present' : 'Late';
    }

    /** Effective geofence radius = configured radius + GPS drift allowance. */
    public function effectiveRadiusMeters(): float
    {
        return (float) (($this->geofence_radius_meters ?? 50) + $this->gps_tolerance_meters);
    }
}
