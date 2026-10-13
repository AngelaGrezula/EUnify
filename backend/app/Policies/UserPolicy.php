<?php
namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool { return $actor->isAdministrator(); }
    public function view(User $actor, User $target): bool
    {
        return $actor->isAdministrator() || $actor->user_id === $target->user_id;
    }
    public function create(User $actor): bool { return $actor->isAdministrator(); }
    public function update(User $actor, User $target): bool { return $actor->isAdministrator(); }
    public function changeStatus(User $actor, User $target): bool
    {
        // An administrator cannot suspend themselves out of the system.
        return $actor->isAdministrator() && $actor->user_id !== $target->user_id;
    }
    /** Granting the Administrator role requires super-admin. */
    public function grantAdministrator(User $actor): bool { return $actor->is_super_admin; }
    public function delete(User $actor, User $target): bool
    {
        return $actor->isAdministrator() && $actor->user_id !== $target->user_id;
    }
}
