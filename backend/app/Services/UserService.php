<?php
namespace App\Services;

use App\Models\{User, Role, AccountCredential};
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Http\Exceptions\HttpResponseException;

class UserService
{
    public function __construct(private AuthService $auth) {}

    /**
     * Create an institutional account.
     * The account is ALWAYS created in 'Pending Activation' with no password.
     * The administrator receives a one-time credential and never learns the
     * user's eventual permanent password.
     */
    public function create(array $data, User $actor): array
    {
        $this->assertInstitutionalDomain($data['email']);

        if (in_array(Role::ADMINISTRATOR, $this->roleNames($data['role_ids']), true) && ! $actor->is_super_admin) {
            $this->fail(403, 'SUPER_ADMIN_REQUIRED', 'Only a super administrator may grant the Administrator role.');
        }

        return DB::transaction(function () use ($data, $actor) {
            $user = User::create([
                'employee_number' => $data['employee_number'] ?? null,
                'student_number'  => $data['student_number'] ?? null,
                'first_name'      => $data['first_name'],
                'middle_name'     => $data['middle_name'] ?? null,
                'last_name'       => $data['last_name'],
                'suffix'          => $data['suffix'] ?? null,
                'email'           => $data['email'],
                'password_hash'   => null,              // set by the user at activation
                'contact_number'  => $data['contact_number'] ?? null,
                'job_title'       => $data['job_title'] ?? null,
                'department_id'   => $data['department_id'] ?? null,
                'account_type'    => $data['account_type'],
                'account_status'  => 'Pending Activation',
            ]);

            $user->roles()->attach($data['role_ids'], ['assigned_by' => $actor->user_id, 'assigned_at' => now()]);
            if (! empty($data['classification_ids'])) $user->classifications()->sync($data['classification_ids']);

            $credential = $this->auth->issueCredential($user, 'Activation', $actor->user_id);

            ActivityLogger::log('user.created', 'User Management',
                "Created account {$user->email}", $actor->user_id, 'User', $user->user_id);

            return ['user' => $user->fresh('roles'), 'activation_code' => $credential];
        });
    }

    /**
     * S - reissue an ACTIVATION code for an account still Pending Activation.
     *
     * Reuses the same credential architecture as account creation; issueCredential
     * invalidates any outstanding code of that type, so the previous one stops
     * working. No password is set or revealed.
     */
    public function regenerateActivationCode(User $user, User $actor): string
    {
        if ($user->account_status !== 'Pending Activation') {
            $this->fail(422, 'NOT_PENDING_ACTIVATION',
                'This account is already activated. Use Reset password instead.');
        }

        $credential = $this->auth->issueCredential($user, 'Activation', $actor->user_id);

        ActivityLogger::log('user.activation_reissued', 'User Management',
            "Reissued activation code for {$user->email}", $actor->user_id, 'User', $user->user_id);

        return $credential;
    }

    /**
     * ADMINISTRATOR RESET: A TEMPORARY PASSWORD, FOR SOMEONE WHO CANNOT REACH
     * THEIR EMAIL.
     *
     * This is a DIFFERENT workflow from the user's own Forgot Password, and
     * deliberately so. Forgot Password emails a one-time code to the registered
     * address and is the normal route. It is no use at all when the premise is
     * that the user has lost access to that address - which is the only reason
     * an administrator needs to intervene. So this issues a temporary PASSWORD,
     * returned once to the administrator to hand over in person, and never
     * emailed.
     *
     * The user can then sign in with it and do nothing else: must_change_password
     * blocks every other route until they choose their own password. Nobody is
     * silently left holding a permanent password an administrator knows.
     *
     * WHAT THIS DOES NOT DO: it does not read or reveal the existing password -
     * only its hash is stored and that is not reversible - and it does not
     * change account_status, so resetting a Suspended account does not quietly
     * re-enable it.
     *
     * @return string the temporary password, for the administrator's eyes once
     */
    public function issueTemporaryPassword(User $user, User $actor): string
    {
        $temporary = self::temporaryPassword();

        DB::transaction(function () use ($user, $temporary) {
            $user->update([
                'password_hash'        => Hash::make($temporary),
                'must_change_password' => true,
            ]);

            // Any outstanding emailed code is burned. Two live ways into one
            // account is one too many, and the administrator has just taken
            // responsibility for this one.
            AccountCredential::where('user_id', $user->user_id)
                ->whereIn('credential_type', ['PasswordReset', 'Activation'])
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            // Existing sessions stop working, exactly as the emailed reset did.
            $this->auth->revokeAllForUser($user->user_id);
            $user->tokens()->delete();
        });

        // WHO reset WHOSE account and WHEN. Never the password itself.
        ActivityLogger::log('user.temporary_password_issued', 'User Management',
            "Issued a temporary password for {$user->email}; the user must choose a new one at next sign-in",
            $actor->user_id, 'User', $user->user_id);

        return $temporary;
    }

    /**
     * A temporary password that survives being read aloud.
     *
     * Four groups of four from an alphabet with the look-alikes removed (no
     * O/0, I/1/l), because this is spoken or written down and typed back by
     * hand. 16 characters from a 30-character alphabet is around 78 bits - it
     * is a credential, not a convenience - and the format guarantees the upper,
     * lower and digit that changePassword() will demand of the replacement.
     */
    public static function temporaryPassword(): string
    {
        $upper = 'ABCDEFGHJKMNPQRSTUVWXYZ';
        $lower = 'abcdefghjkmnpqrstuvwxyz';
        $digit = '23456789';

        $pick = fn (string $set) => $set[random_int(0, strlen($set) - 1)];
        $pool = $upper.$lower.$digit;

        // One of each class first, so the result always satisfies the password
        // rules, then fill the rest at random and shuffle.
        $chars = [$pick($upper), $pick($lower), $pick($digit)];
        while (count($chars) < 16) $chars[] = $pick($pool);

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('-', str_split(implode('', $chars), 4));
    }

    /**
     * `resetPasswordFor()` USED TO SIT HERE and has been removed.
     *
     * It issued an emailed PasswordReset credential on an administrator's
     * behalf - the same mechanism as the user's own Forgot Password, which is
     * precisely the case an administrator reset has to cover: the user cannot
     * reach that address any more. Its only caller, UserController::
     * resetPassword(), now calls issueTemporaryPassword() above, so the method
     * was unreachable; leaving a second, divergent administrator reset path in
     * this service is how one gets wired back in by mistake.
     *
     * The user's own Forgot Password flow is UNTOUCHED - it lives in
     * AuthController::forgotPassword() and still emails a one-time code.
     *
     * 'user.password_reset_issued' stays registered in ActivityLogger so the
     * Activity Log can still label the entries this method wrote in the past.
     */

    public function changeStatus(User $user, string $status, User $actor): User
    {
        $previous = $user->account_status;
        $user->update(['account_status' => $status]);

        // A suspended user's live sessions stop working immediately.
        if (in_array($status, ['Suspended','Deactivated','Archived'], true)) {
            $this->auth->revokeAllForUser($user->user_id);
            $user->tokens()->delete();
        }

        ActivityLogger::log('user.status_changed', 'User Management',
            "Status {$previous} -> {$status} for {$user->email}", $actor->user_id, 'User', $user->user_id,
            ['previous' => $previous, 'new' => $status]);

        return $user->fresh();
    }

    /** Hard delete is permitted ONLY for a row with no history at all. */
    public function delete(User $user, User $actor): void
    {
        $hasHistory = $user->organizedEvents()->exists()
            || DB::table('attendance_records')->where('user_id', $user->user_id)->exists()
            || DB::table('survey_submissions')->where('user_id', $user->user_id)->exists();

        if ($hasHistory) {
            $this->fail(409, 'USER_HAS_HISTORY',
                'This account has activity history and cannot be deleted. Deactivate it instead.');
        }
        if ($user->user_id === $actor->user_id) {
            $this->fail(403, 'CANNOT_DELETE_SELF', 'You cannot delete your own account.');
        }

        ActivityLogger::log('user.deleted', 'User Management',
            "Deleted account {$user->email}", $actor->user_id, 'User', $user->user_id);
        $user->forceDelete();
    }

    /** Bulk import. Every imported account lands in Pending Activation. */
    /** Canonical CSV columns. Required first, then optional. */
    public const REQUIRED_COLUMNS = ['first_name', 'last_name', 'email'];
    public const OPTIONAL_COLUMNS = ['employee_number', 'student_number', 'account_type', 'department_id'];

    /**
     * Validate every row WITHOUT writing anything.
     *
     * Shares its rules with importRows() through validateRow(), so the preview
     * an administrator approves is produced by the same checks that run at
     * import. A dry run that used its own rules would eventually disagree with
     * the real import, which is worse than having no preview at all.
     *
     * Duplicates are counted separately from other invalid rows because they are
     * a different decision: an invalid row is a mistake to fix, a duplicate is
     * usually an account that already exists and can be ignored.
     */
    public function previewRows(array $rows): array
    {
        $valid = []; $invalid = []; $duplicates = [];
        $seenEmails = [];

        foreach ($rows as $i => $row) {
            $line   = $i + 2;                       // +1 for header, +1 for 1-based
            $reason = $this->validateRow($row);

            $email = strtolower(trim($row['email'] ?? ''));

            // A duplicate INSIDE the file is still a duplicate, even though
            // neither row exists in the database yet.
            if ($reason === null && $email !== '' && isset($seenEmails[$email])) {
                $duplicates[] = ['row' => $line, 'email' => $email,
                                 'reason' => 'Duplicated within this file (row ' . $seenEmails[$email] . ').'];
                continue;
            }

            if ($reason === self::DUPLICATE_EMAIL) {
                $duplicates[] = ['row' => $line, 'email' => $email, 'reason' => 'Email already exists.'];
                continue;
            }

            if ($reason !== null) {
                $invalid[] = ['row' => $line, 'email' => $email, 'reason' => $reason];
                continue;
            }

            $seenEmails[$email] = $line;
            $valid[] = ['row' => $line, 'email' => $email,
                        'name' => trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))];
        }

        return [
            'total_rows'      => count($rows),
            'valid_count'     => count($valid),
            'invalid_count'   => count($invalid),
            'duplicate_count' => count($duplicates),
            'valid'           => $valid,
            'invalid'         => $invalid,
            'duplicates'      => $duplicates,
        ];
    }

    protected const DUPLICATE_EMAIL = '__duplicate_email__';

    /** One row's rules. Returns null when the row is importable. */
    protected function validateRow(array $row): ?string
    {
        foreach (self::REQUIRED_COLUMNS as $col) {
            if (trim((string) ($row[$col] ?? '')) === '') {
                return 'Missing required column (first_name, last_name, email).';
            }
        }

        if (! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            return 'That is not a valid email address.';
        }

        try {
            $this->assertInstitutionalDomain($row['email']);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        if (! empty($row['account_type'])
            && ! in_array($row['account_type'], ['Student','Faculty','Staff'], true)) {
            // Must match the users.account_type ENUM exactly. Accepting a value
            // the column rejects would turn a clean validation message into a
            // database error halfway through an import.
            return 'Unknown account_type. Use Student, Faculty or Staff.';
        }

        if (! empty($row['department_id'])
            && ! \App\Models\Department::where('department_id', $row['department_id'])->exists()) {
            return 'Unknown department_id.';
        }

        // AT LEAST ONE IDENTIFIER IS REQUIRED.
        //
        // users carries CHECK ck_users_identifier (employee_number IS NOT NULL
        // OR student_number IS NOT NULL), and UserController enforces the same
        // rule for manual creation. Without this check the preview reported a
        // row as valid and the commit then failed on the constraint - the
        // administrator approved an import that could not happen. Preview and
        // commit must apply the same rules, so the rule lives here, where both
        // paths already run.
        //
        // The two columns are individually optional; it is the PAIR that is
        // required, which is why this is not a per-column 'required' rule.
        if (trim((string) ($row['employee_number'] ?? '')) === ''
            && trim((string) ($row['student_number'] ?? '')) === '') {
            return 'Each account needs an employee_number or a student_number.';
        }

        foreach (['employee_number','student_number'] as $idCol) {
            if (! empty($row[$idCol]) && User::where($idCol, $row[$idCol])->exists()) {
                return ucfirst(str_replace('_',' ',$idCol)) . ' already exists.';
            }
        }

        if (User::where('email', $row['email'])->exists()) {
            return self::DUPLICATE_EMAIL;
        }

        return null;
    }

    public function importRows(array $rows, User $actor): array
    {
        $created = 0; $errors = [];
        foreach ($rows as $i => $row) {
            $line = $i + 2; // account for the header row
            try {
                $reason = $this->validateRow($row);
                if ($reason === self::DUPLICATE_EMAIL) {
                    throw new \RuntimeException('Email already exists.');
                }
                if ($reason !== null) {
                    throw new \RuntimeException($reason);
                }

                $this->create([
                    'first_name'      => $row['first_name'],
                    'last_name'       => $row['last_name'],
                    'email'           => $row['email'],
                    'employee_number' => $row['employee_number'] ?? null,
                    'student_number'  => $row['student_number'] ?? null,
                    'account_type'    => $row['account_type'] ?? 'Student',
                    'department_id'   => $row['department_id'] ?? null,
                    'role_ids'        => [Role::where('role_name', Role::PARTICIPANT)->value('role_id')],
                ], $actor);
                $created++;
            } catch (\Throwable $e) {
                $errors[] = ['row' => $line, 'reason' => $e->getMessage()];
            }
        }
        return ['created_count' => $created, 'skipped_count' => count($errors), 'errors' => $errors];
    }

    /**
     * The domain restriction that SSO used to enforce.
     * Removing SSO removed the mechanism, not the requirement.
     */
    /**
     * Delegated to EmailDomainService, which reads the administrator-managed
     * list. No domain is written into this class, so manual creation and CSV
     * import share one rule and an institution can change it without a deploy.
     * An empty list means no restriction.
     */
    protected function assertInstitutionalDomain(string $email): void
    {
        $domains = app(\App\Services\EmailDomainService::class);

        if (! $domains->isAllowed($email)) {
            $this->fail(422, 'INVALID_INSTITUTIONAL_DOMAIN', $domains->rejectionMessage());
        }
    }

    protected function roleNames(array $roleIds): array
    {
        return Role::whereIn('role_id', $roleIds)->pluck('role_name')->all();
    }

    protected function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
