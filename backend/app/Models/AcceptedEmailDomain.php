<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An email domain the institution accepts for new accounts. */
class AcceptedEmailDomain extends Model
{
    protected $table = 'accepted_email_domains';
    protected $primaryKey = 'domain_id';
    protected $fillable = ['domain','is_active','created_by'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
}
