<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
/**
 * Venues exist so schedule-conflict detection can compare a stable identifier
 * (free text cannot be compared reliably), and so geofence coordinates are
 * stored once rather than retyped for every attendance session.
 */
class Venue extends Model
{
    protected $table = 'venues';
    protected $primaryKey = 'venue_id';
    protected $fillable = ['venue_name','building','capacity','latitude','longitude','geofence_radius_meters','is_active'];
    protected function casts(): array {
        return ['latitude' => 'float', 'longitude' => 'float', 'is_active' => 'boolean'];
    }
    public function hasCoordinates(): bool { return $this->latitude !== null && $this->longitude !== null; }
}
