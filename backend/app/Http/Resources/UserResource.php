<?php
namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/** Full user view. Administrators and the user themselves only. */
class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'user_id'         => $this->user_id,
            'first_name'      => $this->first_name,
            'middle_name'     => $this->middle_name,
            'last_name'       => $this->last_name,
            'suffix'          => $this->suffix,
            'full_name'       => $this->full_name,
            'email'           => $this->email,
            'employee_number' => $this->employee_number,
            'student_number'  => $this->student_number,
            'contact_number'  => $this->contact_number,
            // Relative path only. The bytes are served by the policy-checked
            // GET /users/{user}/avatar route, never from public storage.
            'has_avatar'      => (bool) $this->profile_picture_path,
            'job_title'       => $this->job_title,
            'account_type'    => $this->account_type,
            'account_status'  => $this->account_status,
            'is_super_admin'  => (bool) $this->is_super_admin,
            // Set when an administrator issued a temporary password. The client
            // uses it to route the user to the change-password screen; the
            // server enforces it independently in EnsurePasswordChanged, so a
            // client that ignores this field gains nothing by it.
            'must_change_password' => (bool) $this->must_change_password,
            // When the account was created - the Users list sorts and shows it.
            'created_at'      => $this->created_at?->toIso8601String(),
            'department'      => $this->whenLoaded('department', fn () => [
                'department_id'   => $this->department->department_id,
                'department_name' => $this->department->department_name,
            ]),
            'roles'           => $this->whenLoaded('roles', fn () => $this->roles->pluck('role_name')),
            'classifications' => $this->whenLoaded('classifications', fn () => $this->classifications->pluck('classification_name')),
            'last_login_at'   => $this->last_login_at?->toIso8601String(),
        ];
        // password_hash is never included. It is also in $hidden on the model.
    }
}
