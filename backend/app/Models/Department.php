<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Department extends Model
{
    protected $table = 'departments';
    protected $primaryKey = 'department_id';
    protected $fillable = ['department_name','department_code','is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
}
