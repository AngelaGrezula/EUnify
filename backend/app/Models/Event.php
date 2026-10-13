<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, BelongsToMany, HasMany, HasOne};

/**
 * The system's central entity.
 *
 * NOTE: there is deliberately NO budget column here. Budget proposal creation
 * was removed from scope; a budget file is an ordinary EventAttachment row
 * with purpose='budget_document' and the system reads nothing from it.
 */
class Event extends Model
{
    use SoftDeletes;

    protected $table = 'events';
    protected $primaryKey = 'event_id';

    protected $fillable = [
        'organizer_id','category_id','venue_id','title','description','speakers',
        'event_mode','venue_text','meeting_link','start_datetime','end_datetime',
        'enable_registration','registration_start','registration_end','participant_limit',
        'allow_external_participants','enable_attendance','enable_surveys','enable_ai_reports',
        'enable_certificates',
        'visibility_type','event_status','published_at',
    ];

    protected function casts(): array {
        return [
            'start_datetime'=>'datetime','end_datetime'=>'datetime',
            'registration_start'=>'datetime','registration_end'=>'datetime','published_at'=>'datetime',
            'enable_registration'=>'boolean','allow_external_participants'=>'boolean',
            'enable_attendance'=>'boolean','enable_surveys'=>'boolean','enable_ai_reports'=>'boolean',
            'enable_certificates'=>'boolean',
        ];
    }

    public function organizer(): BelongsTo { return $this->belongsTo(User::class,'organizer_id'); }
    public function category(): BelongsTo { return $this->belongsTo(EventCategory::class,'category_id'); }
    public function venue(): BelongsTo { return $this->belongsTo(Venue::class,'venue_id'); }
    public function collaborators(): HasMany { return $this->hasMany(EventCollaborator::class,'event_id'); }
    public function departments(): BelongsToMany { return $this->belongsToMany(Department::class,'event_departments','event_id','department_id'); }
    public function targetClassifications(): BelongsToMany { return $this->belongsToMany(Classification::class,'event_target_classifications','event_id','classification_id'); }
    public function programItems(): HasMany { return $this->hasMany(EventProgramItem::class,'event_id')->orderBy('display_order'); }
    public function attachments(): HasMany { return $this->hasMany(EventAttachment::class,'event_id'); }
    public function invitations(): HasMany { return $this->hasMany(EventInvitation::class,'event_id'); }
    public function registrations(): HasMany { return $this->hasMany(EventRegistration::class,'event_id'); }
    public function externalParticipants(): HasMany { return $this->hasMany(EventExternalParticipant::class,'event_id'); }
    public function attendanceSessions(): HasMany { return $this->hasMany(AttendanceSession::class,'event_id'); }
    public function surveys(): HasMany { return $this->hasMany(Survey::class,'event_id'); }
    /** The event's report (Sprint 4). One per event - uq_report_event. */
    public function report(): HasOne { return $this->hasOne(EventReport::class,'event_id'); }

    /** An Ongoing event is read-only ("EVENT IS LIVE (READ-ONLY)" in the UI). */
    public function isEditable(): bool
    {
        return in_array($this->event_status, ['Draft','Published','On-Hold'], true);
    }

    public function isVisibleToParticipants(): bool
    {
        return in_array($this->event_status, ['Published','Ongoing','On-Hold','Completed'], true);
    }

    /**
     * EVENTS WHOSE AUDIENCE INCLUDES THIS USER - the visibility half of
     * EventPolicy::view(), expressed as a query.
     *
     * A feed that lists an event the details endpoint then refuses is a broken
     * promise: the user taps it and gets "This action is unauthorized." The
     * calendar feed filtered only by status, so it offered Internal events
     * targeted at other departments or classifications, and other people's
     * Invitation-Only events. Seeded events are untargeted and always opened;
     * manually created ones usually carry targeting and did not.
     *
     * The same clauses as view(), in the same order: administrator; owner;
     * invited (Pending/Accepted) collaborator; otherwise Public; Internal for
     * any recognized institutional account (User::isInstitutionalAccount() -
     * discovery, NOT eligibility: targeting is applied by the participant
     * lists and participate()); or Invitation-Only with an invitation AND
     * matching targeting (scopeTargetingMatches()). STATUS IS NOT DECIDED HERE: callers
     * keep their own status rules. EventVisibilityConsistencyTest compares this
     * scope with the policy row by row.
     */
    public function scopeAudienceIncludes(Builder $query, User $user): Builder
    {
        if ($user->isAdministrator()) return $query;

        return $query->where(fn ($q) => $q
            ->where('organizer_id', $user->user_id)
            ->orWhereHas('collaborators', fn ($c) => $c
                ->where('user_id', $user->user_id)
                ->whereIn('invitation_status', ['Pending', 'Accepted']))
            ->orWhere('visibility_type', 'Public')
            ->when($user->isInstitutionalAccount(), fn ($w) => $w
                ->orWhere('visibility_type', 'Internal'))
            ->orWhere(fn ($inv) => $inv
                ->where('visibility_type', 'Invitation-Only')
                ->whereHas('invitations', fn ($x) => $x->where('user_id', $user->user_id))
                ->targetingMatches($user)));
    }

    /**
     * EVENTS WHOSE TARGETING THIS USER MATCHES - EventPolicy::
     * matchesParticipantTargeting() as a query. OR within a dimension, AND
     * across dimensions, an empty dimension is no filter. The user's
     * classifications include their account type
     * (User::targetingClassificationIds()).
     */
    public function scopeTargetingMatches(Builder $query, User $user): Builder
    {
        $classificationIds = $user->targetingClassificationIds();

        return $query
            ->where(fn ($c) => $c
                ->whereDoesntHave('targetClassifications')
                ->when($classificationIds->isNotEmpty(), fn ($x) => $x
                    ->orWhereHas('targetClassifications', fn ($t) => $t
                        ->whereIn('classifications.classification_id', $classificationIds))))
            ->where(fn ($d) => $d
                ->whereDoesntHave('departments')
                ->when($user->department_id !== null, fn ($x) => $x
                    ->orWhereHas('departments', fn ($t) => $t
                        ->where('departments.department_id', $user->department_id))));
    }

    /** Registered count, ignoring cancelled rows. Drives the capacity gate. */
    public function activeRegistrationCount(): int
    {
        return $this->registrations()->where('registration_status','Registered')->count();
    }

    public function capacityRemaining(): ?int
    {
        if ($this->participant_limit === null) return null; // NULL = unlimited
        return max(0, $this->participant_limit - $this->activeRegistrationCount());
    }
}
