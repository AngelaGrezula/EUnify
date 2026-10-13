<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, BelongsToMany, HasMany};
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, SoftDeletes;

    protected $table = 'users';
    protected $primaryKey = 'user_id';

    protected $fillable = [
        'employee_number','student_number','first_name','middle_name','last_name','suffix',
        'email','password_hash','contact_number','job_title','profile_picture_path',
        'department_id','account_type','account_status','is_super_admin','last_login_at',
        'must_change_password',
    ];

    // password_hash is never serialized. It must not appear in any API response.
    protected $hidden = ['password_hash','remember_token'];

    protected function casts(): array
    {
        return ['is_super_admin' => 'boolean', 'last_login_at' => 'datetime',
                'must_change_password' => 'boolean'];
    }

    // Laravel's auth expects getAuthPassword() to return the hash column.
    public function getAuthPassword() { return $this->password_hash; }

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}" . ($this->suffix ? " {$this->suffix}" : ''));
    }

    public function department(): BelongsTo { return $this->belongsTo(Department::class, 'department_id'); }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles', 'user_id', 'role_id')
            ->withPivot('assigned_by','assigned_at');
    }

    public function classifications(): BelongsToMany
    {
        return $this->belongsToMany(Classification::class, 'user_classifications', 'user_id', 'classification_id');
    }

    /** Per-instance cache; a request asks this many times for one user. */
    protected ?\Illuminate\Support\Collection $targetingClassificationIdsCache = null;

    /**
     * THE CLASSIFICATIONS AN EVENT'S "TARGET PARTICIPANTS" IS MATCHED AGAINST.
     *
     * Every account has an account_type - Faculty, Staff or Student - and the
     * classification list carries those same three names. Targeting used to read
     * ONLY the optional user_classifications rows, which the user form does not
     * require and the demo seeder never writes, so a Faculty account with no row
     * was not "Faculty": an event targeted at Faculty was hidden from it and
     * refused with "This action is unauthorized."
     *
     * The account's own type now counts as its classification of the same name,
     * alongside any rows assigned explicitly (e.g. "Graduate Student"). Nothing
     * is stored or changed; this is how the existing data is read. Used by every
     * targeting decision - EventPolicy, Event::scopeAudienceIncludes, the event
     * listing and the notification audience - so they cannot disagree.
     */
    public function targetingClassificationIds(): \Illuminate\Support\Collection
    {
        if ($this->targetingClassificationIdsCache !== null) return $this->targetingClassificationIdsCache;

        $ids = $this->classifications()->pluck('classifications.classification_id');

        if ($this->account_type) {
            $ids = $ids->merge(Classification::where('classification_name', $this->account_type)
                ->where('is_active', true)->pluck('classification_id'));
        }

        return $this->targetingClassificationIdsCache = $ids->map(fn ($id) => (int) $id)->unique()->values();
    }

    /**
     * A RECOGNIZED INSTITUTIONAL ACCOUNT - the baseline audience of an Internal
     * event.
     *
     * Every row in `users` is a university account: guests (external
     * participants) are GuestParticipant records with their own tokens and
     * never reach this model. The existing recognition is an Active account of
     * one of the three institutional account types, which is what this checks;
     * the accepted-email-domain rule is applied when an account is created and
     * is deliberately not re-applied here.
     */
    public function isInstitutionalAccount(): bool
    {
        return $this->isActive()
            && in_array($this->account_type, ['Faculty', 'Staff', 'Student'], true);
    }

    public function refreshTokens(): HasMany { return $this->hasMany(RefreshToken::class, 'user_id'); }
    public function organizedEvents(): HasMany { return $this->hasMany(Event::class, 'organizer_id'); }
    public function notifications(): HasMany { return $this->hasMany(Notification::class, 'user_id'); }

    /** Role check. A user may hold several roles simultaneously. */
    public function hasRole(string $roleName): bool
    {
        return $this->roles->contains(fn ($r) => $r->role_name === $roleName);
    }

    public function hasAnyRole(array $roleNames): bool
    {
        return $this->roles->contains(fn ($r) => in_array($r->role_name, $roleNames, true));
    }

    public function isAdministrator(): bool { return $this->hasRole('Administrator'); }
    public function isActive(): bool { return $this->account_status === 'Active'; }
}
