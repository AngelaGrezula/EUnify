<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\{User, Role, Department, Classification};
use App\Mail\VerificationCodeMail;
use App\Services\{UserService, ActivityLogger};
use App\Services\Mail\CodeDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class UserController extends Controller
{
    public function __construct(
        private UserService $users,
        private CodeDeliveryService $mail,
    ) {}

    /** Backs the admin "User Accounts" table: Name / Email / Roles / Type / Status / Actions. */
    public function index(Request $request)
    {
        $this->authorize('viewAny', User::class);

        // SERVER-SIDE SEARCH, FILTERS, SORT AND PAGE. Search and every filter
        // apply to the whole table before paging, so a user on page 7 is found
        // from page 1. The page size is capped; the client never downloads
        // the user table to page it locally.
        $data = $request->validate([
            'search'         => ['nullable', 'string', 'max:100'],
            'account_status' => ['nullable', 'in:Pending Activation,Active,Suspended,Deactivated,Archived'],
            'account_type'   => ['nullable', 'in:Faculty,Staff,Student'],
            'department_id'  => ['nullable', 'integer'],
            'role_id'        => ['nullable', 'integer'],
            'sort'           => ['nullable', 'in:name,email,department,account_type,account_status,created_at'],
            'direction'      => ['nullable', 'in:asc,desc'],
            'per_page'       => ['nullable', 'integer', 'min:1', 'max:100'],
            'page'           => ['nullable', 'integer', 'min:1'],
        ]);
        $dir = $data['direction'] ?? 'asc';

        $query = User::query()->select('users.*')->with('roles','department')
            ->when($data['search'] ?? null, function ($q, $search) {
                $like = '%'.addcslashes(trim($search), '\\%_').'%';
                $q->where(function ($w) use ($like) {
                    $w->where('users.first_name','like',$like)
                      ->orWhere('users.last_name','like',$like)
                      ->orWhereRaw("CONCAT(users.first_name, ' ', users.last_name) LIKE ?", [$like])
                      ->orWhere('users.email','like',$like)
                      ->orWhere('users.employee_number','like',$like)
                      ->orWhere('users.student_number','like',$like);
                });
            })
            ->when($data['account_status'] ?? null, fn ($q, $s) => $q->where('users.account_status', $s))
            ->when($data['account_type'] ?? null, fn ($q, $t) => $q->where('users.account_type', $t))
            ->when($data['department_id'] ?? null, fn ($q, $d) => $q->where('users.department_id', $d))
            ->when($data['role_id'] ?? null, fn ($q, $r) => $q->whereHas('roles', fn ($x) => $x->where('roles.role_id', $r)));

        match ($data['sort'] ?? 'name') {
            'email'          => $query->orderBy('users.email', $dir),
            'department'     => $query->leftJoin('departments', 'departments.department_id', '=', 'users.department_id')
                                      ->orderBy('departments.department_name', $dir),
            'account_type'   => $query->orderBy('users.account_type', $dir),
            'account_status' => $query->orderBy('users.account_status', $dir),
            'created_at'     => $query->orderBy('users.created_at', $dir),
            default          => $query->orderBy('users.last_name', $dir)->orderBy('users.first_name', $dir),
        };
        $query->orderBy('users.user_id');   // stable pages when the sort key ties

        $page = $query->paginate((int) ($data['per_page'] ?? 20));

        return $this->ok(UserResource::collection($page->items()), [
            'current_page' => $page->currentPage(),
            'last_page'    => $page->lastPage(),
            'total'        => $page->total(),
            'per_page'     => $page->perPage(),
            'from'         => $page->firstItem(),
            'to'           => $page->lastItem(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', User::class);

        $data = $request->validate([
            'first_name'         => ['required','string','max:100'],
            'middle_name'        => ['nullable','string','max:100'],
            'last_name'          => ['required','string','max:100'],
            'suffix'             => ['nullable','string','max:20'],
            'email'              => ['required','email','max:255','unique:users,email'],
            'employee_number'    => ['nullable','string','max:50','unique:users,employee_number'],
            'student_number'     => ['nullable','string','max:50','unique:users,student_number'],
            'contact_number'     => ['nullable','string','max:30'],
            'job_title'          => ['nullable','string','max:100'],
            'department_id'      => ['nullable','integer','exists:departments,department_id'],
            'account_type'       => ['required','in:Faculty,Staff,Student'],
            'role_ids'           => ['required','array','min:1'],
            'role_ids.*'         => ['integer','exists:roles,role_id'],
            'classification_ids' => ['nullable','array'],
        ]);

        if (empty($data['employee_number']) && empty($data['student_number'])) {
            return $this->fail('IDENTIFIER_REQUIRED',
                'Provide either an employee number or a student number.', 422);
        }

        $result = $this->users->create($data, $request->user());
        $user   = $result['user'];

        /**
         * THE ACTIVATION CODE GOES TO THE USER, NOT TO THIS RESPONSE.
         *
         * It used to come back as `activation_code` with "Give it to the user
         * now", so the administrator read it off the screen - and anything
         * watching the response read it too. It is now emailed to the address
         * on the account and appears nowhere else.
         *
         * THE ACCOUNT IS STILL CREATED IF THE EMAIL FAILS. Reporting an error
         * for a row that exists would have the administrator retry and hit a
         * duplicate-email rejection. So creation succeeds, and the response
         * says plainly whether the email went out - no code either way, and no
         * claim that it was sent when it was not. Resend activation issues a
         * fresh code and tries again.
         */
        $sent = $this->mail->send($user->email, VerificationCodeMail::ACTIVATION,
            $result['activation_code'], $user->first_name, '72 hours');

        return $this->ok([
            'user'           => new UserResource($user->load('roles','department')),
            'email_sent'     => $sent,
            'message'        => $sent
                ? "Account created. An activation code has been emailed to {$user->email}."
                : 'Account created, but the activation email could not be sent. '
                  .'Use Resend activation once email is working.',
            'delivery_hint'  => $sent ? null : CodeDeliveryService::configurationHint(),
        ], [], 201);
    }

    public function show(Request $request, User $user)
    {
        $this->authorize('view', $user);
        return $this->ok(new UserResource($user->load('roles','department','classifications')));
    }

    public function update(Request $request, User $user)
    {
        $this->authorize('update', $user);

        $data = $request->validate([
            'first_name'         => ['sometimes','string','max:100'],
            'middle_name'        => ['nullable','string','max:100'],
            'last_name'          => ['sometimes','string','max:100'],
            'email'              => ['sometimes','email','max:255','unique:users,email,'.$user->user_id.',user_id'],
            // #3 - the admin editor may correct the institutional identifier.
            // Uniqueness is still enforced, ignoring this user's own row.
            'employee_number'    => ['nullable','string','max:50','unique:users,employee_number,'.$user->user_id.',user_id'],
            'student_number'     => ['nullable','string','max:50','unique:users,student_number,'.$user->user_id.',user_id'],
            'contact_number'     => ['nullable','string','max:30'],
            'job_title'          => ['nullable','string','max:100'],
            'department_id'      => ['nullable','integer','exists:departments,department_id'],
            'account_type'       => ['sometimes','in:Faculty,Staff,Student'],
            'classification_ids' => ['nullable','array'],
        ]);

        $before = $user->only(array_keys($data));
        $user->update(collect($data)->except(['classification_ids'])->all());
        if (isset($data['classification_ids'])) $user->classifications()->sync($data['classification_ids']);

        ActivityLogger::log('user.updated','User Management',"Updated {$user->email}",
            $request->user()->user_id,'User',$user->user_id,['before'=>$before,'after'=>$data]);

        return $this->ok(new UserResource($user->fresh(['roles','department'])));
    }

    public function changeStatus(Request $request, User $user)
    {
        $this->authorize('changeStatus', $user);
        $data = $request->validate([
            'account_status' => ['required','in:Active,Suspended,Deactivated,Archived'],
        ]);
        return $this->ok(new UserResource($this->users->changeStatus($user, $data['account_status'], $request->user())->load('roles')));
    }

    /** Issues a new one-time credential. Does NOT set or reveal a password. */
    /** S - reissue the one-time activation code for a Pending Activation account. */
    public function regenerateActivation(Request $request, User $user)
    {
        $code = $this->users->regenerateActivationCode($user, $request->user());

        // Issued first, then emailed. The previous code is already invalid at
        // this point, which is the existing rule and is unchanged; if delivery
        // fails the administrator presses this again and a fresh code is sent.
        $sent = $this->mail->send($user->email, VerificationCodeMail::ACTIVATION,
            $code, $user->first_name, '72 hours');

        return $this->ok([
            'email_sent'    => $sent,
            'message'       => $sent
                ? "A new activation code has been emailed to {$user->email}."
                : 'The activation code could not be emailed. Nothing was sent to the user; '
                  .'try again once email is working.',
            'delivery_hint' => $sent ? null : CodeDeliveryService::configurationHint(),
        ], [], $sent ? 200 : 503);
    }

    /**
     * ADMINISTRATOR RESET - a temporary password, shown once, never emailed.
     *
     * This is NOT the user's Forgot Password flow, which stays exactly as it
     * is at POST /auth/forgot-password and emails a one-time code to the
     * registered address. That flow is useless for the only case an
     * administrator is needed for: the user cannot reach that address.
     *
     * So this returns a temporary PASSWORD to the administrator, once, to be
     * handed over in person. It is deliberately the one credential in EUnify
     * that a response carries, because there is no other channel for it - and
     * it is useless on its own: the account can sign in with it and reach
     * nothing but the change-password screen until the user picks their own.
     */
    public function resetPassword(Request $request, User $user)
    {
        $this->authorize('update', $user);

        $temporary = $this->users->issueTemporaryPassword($user, $request->user());

        return $this->ok([
            'temporary_password' => $temporary,
            'must_change_password' => true,
            'message' => 'Give this temporary password to '.$user->first_name
                       .' in person or over the phone - it is shown once and is not emailed. '
                       .'They will be asked to choose their own password when they sign in.',
            'notice'  => 'Shown once. It cannot be retrieved again, and administrators never '
                       .'learn the password the user chooses.',
        ]);
    }

    public function syncRoles(Request $request, User $user)
    {
        $this->authorize('update', $user);
        $data = $request->validate([
            'role_ids'   => ['required','array','min:1'],
            'role_ids.*' => ['integer','exists:roles,role_id'],
        ]);

        $adminRoleId = Role::where('role_name', Role::ADMINISTRATOR)->value('role_id');
        if (in_array($adminRoleId, $data['role_ids']) && ! $request->user()->is_super_admin) {
            return $this->fail('SUPER_ADMIN_REQUIRED',
                'Only a super administrator may grant the Administrator role.', 403);
        }

        $user->roles()->sync(collect($data['role_ids'])
            ->mapWithKeys(fn ($id) => [$id => ['assigned_by' => $request->user()->user_id, 'assigned_at' => now()]]));

        ActivityLogger::log('user.roles_changed','User Management',
            "Roles updated for {$user->email}", $request->user()->user_id,'User',$user->user_id);

        return $this->ok(new UserResource($user->fresh('roles')));
    }

    public function destroy(Request $request, User $user)
    {
        $this->authorize('delete', $user);
        $this->users->delete($user, $request->user());
        return response()->noContent();
    }

    /** CSV bulk import. Every imported account lands in Pending Activation. */
    /**
     * DRY RUN. Validates the file and reports what WOULD happen. Writes nothing.
     *
     * The administrator sees the counts and the row-level reasons before any
     * account exists, which is the whole point: a bad column mapping is caught
     * while it is still free to fix.
     */
    public function importPreview(Request $request)
    {
        $this->authorize('create', User::class);
        $request->validate(['file' => ['required','file','mimes:csv,txt','max:5120']]);

        [$rows, $missing] = $this->parseCsv($request->file('file')->getRealPath());

        if ($missing) {
            return $this->fail('MISSING_COLUMNS',
                'The file is missing required column(s): ' . implode(', ', $missing) . '.', 422);
        }

        return $this->ok($this->users->previewRows($rows));
    }

    /**
     * Commit the import. Only rows that pass the same validation are created;
     * invalid rows are skipped and reported, never partially written.
     */
    public function import(Request $request)
    {
        $this->authorize('create', User::class);
        $request->validate(['file' => ['required','file','mimes:csv,txt','max:5120']]);

        [$rows, $missing] = $this->parseCsv($request->file('file')->getRealPath());

        if ($missing) {
            return $this->fail('MISSING_COLUMNS',
                'The file is missing required column(s): ' . implode(', ', $missing) . '.', 422);
        }

        return $this->ok($this->users->importRows($rows, $request->user()));
    }

    /**
     * Parse a CSV into associative rows against the canonical header.
     *
     * A row with the wrong number of cells is kept as a row with blanks rather
     * than silently dropped, so a malformed line is REPORTED as invalid instead
     * of vanishing from the counts. array_combine() alone would have discarded
     * it, and an administrator would never learn it existed.
     */
    protected function parseCsv(string $path): array
    {
        $lines  = array_map('str_getcsv', file($path));
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), array_shift($lines) ?: []);

        $missing = array_values(array_diff(\App\Services\UserService::REQUIRED_COLUMNS, $header));
        if ($missing) return [[], $missing];

        $rows = [];
        foreach ($lines as $cells) {
            // Skip a genuinely blank line; keep a malformed one.
            if (count($cells) === 1 && trim((string) $cells[0]) === '') continue;

            $cells = array_pad(array_slice($cells, 0, count($header)), count($header), '');
            $rows[] = array_combine($header, array_map(fn ($v) => is_string($v) ? trim($v) : $v, $cells));
        }

        return [$rows, []];
    }

    /** Users may edit only these fields. Everything else is administrator-managed. */
    public function updateProfile(Request $request)
    {
        $data = $request->validate([
            'contact_number' => ['nullable','string','max:30'],
        ]);

        $forbidden = array_intersect(array_keys($request->all()),
            ['first_name','last_name','email','department_id','account_type','account_status','role_ids']);
        if ($forbidden) {
            return $this->fail('FIELD_ADMIN_MANAGED',
                'These fields are managed by an administrator: '.implode(', ', $forbidden), 403);
        }

        $request->user()->update($data);
        return $this->ok(new UserResource($request->user()->fresh(['roles','department'])));
    }

    /**
     * Minimal user lookup for pickers (collaborators, invitations).
     *
     * Organizers cannot use GET /users - that is administrator-only and returns
     * full profiles. This returns the RESTRICTED participant view only: name,
     * department and classification. No email, no contact number, no employee or
     * student number. That is the same privacy boundary the roster already uses,
     * and it satisfies the Ethics requirement to expose only what is necessary.
     */
    public function lookup(Request $request)
    {
        $data = $request->validate([
            'search' => ['required','string','min:2','max:100'],
        ]);

        // #1 - an account created by an administrator starts in
        // 'Pending Activation'. Restricting the lookup to Active users therefore
        // hid every newly created Organizer, which is exactly the person a main
        // organizer wants to invite. Both states are invitable; a suspended or
        // deactivated account is not.
        $users = User::query()
            ->whereIn('account_status', ['Active', 'Pending Activation'])
            ->where(function ($q) use ($data) {
                $term = '%'.$data['search'].'%';
                $q->where('first_name', 'like', $term)
                  ->orWhere('last_name', 'like', $term)
                  ->orWhere('email', 'like', $term);
            })
            // Only users who could actually run part of an event.
            ->when($request->boolean('organizers_only', true), fn ($q) => $q
                ->whereHas('roles', fn ($r) => $r->whereIn('role_name', ['Organizer', 'Administrator'])))
            ->with('department', 'classifications', 'roles')
            ->orderBy('last_name')->orderBy('first_name')
            ->limit(20)->get();

        return $this->ok($users->map(fn ($u) => [
            'user_id'        => $u->user_id,
            'full_name'      => $u->full_name,
            'department'     => $u->department?->department_name,
            'roles'          => $u->roles->pluck('role_name'),
            'account_status' => $u->account_status,
        ]));
    }

    /**
     * Upload or replace a profile picture.
     *
     * Reuses the SAME private storage disk as event attachments: a generated
     * filename, no public URL, and the bytes are only served back through the
     * authenticated route below. No second image system.
     *
     * A user may set their own; an administrator may set anyone's.
     */
    public function uploadAvatar(Request $request, User $user)
    {
        $actor = $request->user();
        abort_unless($actor->user_id === $user->user_id || $actor->isAdministrator(), 403);

        $request->validate([
            'file' => ['required','file','image','mimes:jpg,jpeg,png','max:4096'],
        ]);

        // Replacing an avatar removes the previous file rather than orphaning it.
        if ($user->profile_picture_path) {
            Storage::disk('local')->delete($user->profile_picture_path);
        }

        $path = $request->file('file')->store('avatars', 'local');
        $user->update(['profile_picture_path' => $path]);

        ActivityLogger::log('user.avatar_updated','User Management',
            "Updated profile picture for {$user->email}", $actor->user_id, 'User', $user->user_id);

        return $this->ok(['has_avatar' => true]);
    }

    /** I - remove a profile picture; the UI falls back to the initial avatar. */
    public function deleteAvatar(Request $request, User $user)
    {
        $actor = $request->user();
        abort_unless($actor->user_id === $user->user_id || $actor->isAdministrator(), 403);

        if ($user->profile_picture_path) {
            Storage::disk('local')->delete($user->profile_picture_path);
            $user->update(['profile_picture_path' => null]);

            ActivityLogger::log('user.avatar_removed','User Management',
                "Removed profile picture for {$user->email}", $actor->user_id, 'User', $user->user_id);
        }

        return $this->ok(['has_avatar' => false]);
    }

    /** Stream the picture to any authenticated user (names and faces are shown on rosters). */
    public function avatar(Request $request, User $user)
    {
        abort_unless($user->profile_picture_path
            && Storage::disk('local')->exists($user->profile_picture_path), 404);

        /**
         * NOT CACHEABLE - THE URL IS FIXED AND THE IMAGE IS NOT.
         *
         * This address never changes for a given user, so a browser applying
         * its normal heuristic caching could keep serving the previous picture
         * after a replacement was uploaded. Storage::response() sets a content
         * type and a disposition and no cache directives at all, which leaves
         * that decision to the browser.
         *
         * `private` because this is one person's picture behind an authorization
         * check and must never be held by a shared cache; `no-store` because a
         * stale avatar is exactly the bug being fixed.
         */
        return Storage::disk('local')->response($user->profile_picture_path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function referenceData()
    {
        return $this->ok([
            'roles'           => Role::orderBy('role_id')->get(['role_id','role_name']),
            'departments'     => Department::where('is_active',true)->orderBy('department_name')->get(['department_id','department_name']),
            'classifications' => Classification::where('is_active',true)->orderBy('classification_name')->get(['classification_id','classification_name']),
        ]);
    }
}
