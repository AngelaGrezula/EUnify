<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class EventCategory extends Model
{
    protected $table = 'event_categories';
    protected $primaryKey = 'category_id';
    protected $fillable = ['category_name','description','is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
}
