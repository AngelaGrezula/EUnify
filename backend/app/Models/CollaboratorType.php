<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CollaboratorType extends Model
{
    protected $table = 'collaborator_types';
    protected $primaryKey = 'collaborator_type_id';
    protected $fillable = ['type_name','description','is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
}
