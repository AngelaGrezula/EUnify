<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Role extends Model
{
    protected $table = 'roles';
    protected $primaryKey = 'role_id';
    protected $fillable = ['role_name','description'];

    public const ADMINISTRATOR = 'Administrator';
    public const ORGANIZER     = 'Organizer';
    public const PARTICIPANT   = 'Participant';
}
