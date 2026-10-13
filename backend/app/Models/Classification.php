<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Classification extends Model
{
    protected $table = 'classifications';
    protected $primaryKey = 'classification_id';
    protected $fillable = ['classification_name','is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
}
