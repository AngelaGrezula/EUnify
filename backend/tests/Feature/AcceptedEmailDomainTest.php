<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, AcceptedEmailDomain};
use App\Services\EmailDomainService;
use Illuminate\Support\Facades\Hash;

/**
 * CONFIGURABLE ACCEPTED EMAIL DOMAINS.
 *
 * No domain is hardcoded in application logic any more. The administrator owns
 * the list, and an EMPTY list means no restriction - so EUnify is deployable at
 * an institution that does not want a domain rule at all.
 */
class AcceptedEmailDomainTest extends TestCase
{
    use UsesEunifySchema;

    /**
     * Ensure a domain exists and is active, without assuming it does not.
     *
     * The canonical SQL seed ships 'mseuf.edu.ph', so a plain create() collided
     * with uq_accepted_domain. updateOrCreate keeps the test deterministic
     * whether or not the row was seeded, and leaves the production unique
     * constraint and the seeded default exactly as they are.
     */
    private function domain(string $domain, bool $active = true): AcceptedEmailDomain
    {
        return AcceptedEmailDomain::updateOrCreate(
            ['domain' => $domain],
            ['is_active' => $active]
        );
    }

    private function admin(): User
    {
        $u = User::create([
            'first_name' => 'A', 'last_name' => 'Admin', 'email' => 'adm.dom@mseuf.edu.ph',
            'employee_number' => 'EADM01', 'password_hash' => Hash::make('Password123'),
            'account_type' => 'Staff', 'account_status' => 'Active', 'is_super_admin' => true,
        ]);
        $u->roles()->attach(Role::firstOrCreate(['role_name' => 'Administrator'])->role_id,
            ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    private function svc(): EmailDomainService { return app(EmailDomainService::class); }

    public function test_an_email_on_a_configured_domain_is_accepted(): void
    {
        $this->domain('mseuf.edu.ph');
        $this->assertTrue($this->svc()->isAllowed('someone@mseuf.edu.ph'));
    }

    public function test_an_email_outside_every_configured_domain_is_refused(): void
    {
        $this->domain('mseuf.edu.ph');
        $this->assertFalse($this->svc()->isAllowed('someone@gmail.com'));
    }

    /** A second institution can be added without touching code. */
    public function test_multiple_domains_are_all_accepted(): void
    {
        $this->domain('mseuf.edu.ph');
        $this->domain('anotherschool.edu.ph');

        $this->assertTrue($this->svc()->isAllowed('a@mseuf.edu.ph'));
        $this->assertTrue($this->svc()->isAllowed('b@anotherschool.edu.ph'));
        $this->assertFalse($this->svc()->isAllowed('c@elsewhere.com'));
    }

    /** THE FLEXIBILITY RULE: no configured domains means no restriction. */
    public function test_an_empty_list_imposes_no_restriction(): void
    {
        AcceptedEmailDomain::query()->delete();

        $this->assertTrue($this->svc()->isAllowed('anyone@anywhere.com'));
        $this->assertTrue($this->svc()->isAllowed('someone@mseuf.edu.ph'));
    }

    public function test_a_deactivated_domain_stops_being_accepted(): void
    {
        $d = $this->domain('old.edu.ph');
        $this->domain('current.edu.ph');

        $this->assertTrue($this->svc()->isAllowed('x@old.edu.ph'));
        $d->update(['is_active' => false]);
        $this->assertFalse($this->svc()->isAllowed('x@old.edu.ph'));
    }

    public function test_manual_user_creation_uses_the_configured_domains(): void
    {
        AcceptedEmailDomain::query()->delete();
        $this->domain('newschool.edu');

        $admin = $this->admin();
        $participant = Role::firstOrCreate(['role_name' => 'Participant'])->role_id;

        // On the configured domain: accepted.
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'New', 'last_name' => 'Person',
            'email' => 'new.person@newschool.edu', 'account_type' => 'Student',
            // Required by UserController::store - an account must carry an
            // employee or student number. Omitting it produced a 422 that had
            // nothing to do with the domain rule under test.
            'student_number' => 'S-2026-0001',
            'role_ids' => [$participant],
        ])->assertCreated();

        // The formerly hardcoded domain is no longer special.
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/users', [
            'first_name' => 'Old', 'last_name' => 'Person',
            'email' => 'old.person@mseuf.edu.ph', 'account_type' => 'Student',
            'student_number' => 'S-2026-0002',
            'role_ids' => [$participant],
        ])->assertStatus(422);
    }

    public function test_csv_import_uses_the_same_configured_domains(): void
    {
        AcceptedEmailDomain::query()->delete();
        $this->domain('newschool.edu');

        $admin = $this->admin();
        $path = tempnam(sys_get_temp_dir(), 'csv') . '.csv';
        file_put_contents($path, implode("\n", [
            'first_name,last_name,email,student_number',
            'Ok,Person,ok@newschool.edu,S-7001',
            'Bad,Person,bad@mseuf.edu.ph,S-7002',
        ]));
        $file = new \Illuminate\Http\UploadedFile($path, 'u.csv', 'text/csv', null, true);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.valid_count', 1)
            ->assertJsonPath('data.invalid_count', 1);
    }

    public function test_an_administrator_can_manage_the_domain_list(): void
    {
        $admin = $this->admin();

        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/presets/email-domains', ['domain' => '@Example.EDU'])
            ->assertCreated()->json('data.id');

        // Stored normalised: lowercased, no leading '@'.
        $this->assertTrue(AcceptedEmailDomain::where('domain', 'example.edu')->exists());

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/presets/email-domains/{$id}")
            ->assertSuccessful();
    }

    public function test_a_malformed_domain_is_refused(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/presets/email-domains', ['domain' => 'not a domain'])
            ->assertStatus(422);
    }
}
