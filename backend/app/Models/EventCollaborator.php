<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
/**
 * Collaboration is an INVITATION, not an instant assignment.
 * Permissions apply only when invitation_status === 'Accepted'.
 */
class EventCollaborator extends Model
{
    protected $table = 'event_collaborators';
    protected $primaryKey = 'event_collaborator_id';
    protected $fillable = ['event_id','user_id','collaborator_type_id','can_edit_event',
        'can_manage_attendance','can_manage_survey','invitation_status','invited_by','responded_at'];
    protected function casts(): array {
        return ['can_edit_event'=>'boolean','can_manage_attendance'=>'boolean',
                'can_manage_survey'=>'boolean','responded_at'=>'datetime'];
    }
    public function event(): BelongsTo { return $this->belongsTo(Event::class,'event_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class,'user_id'); }
    public function collaboratorType(): BelongsTo { return $this->belongsTo(CollaboratorType::class,'collaborator_type_id'); }
    public function isAccepted(): bool { return $this->invitation_status === 'Accepted'; }
}
