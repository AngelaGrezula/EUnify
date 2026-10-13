<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Department};
use Illuminate\Support\Facades\Hash;

/** The user accounts list: server-side search, filters, sorting and paging. */
class UserListPaginationTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $first, string $last, array $roles = [], string $type = 'Student',
                          ?Department $dept = null, string $status = 'Active'): User
    {
        $email = strtolower($first.'.'.$last).'.'.uniqid().'@mseuf.edu.ph';
        $u = User::create([
            'first_name' => $first, 'last_name' => $last, 'email' => $email,
            'employee_number' => 'U'.substr(md5($email), 0, 8),
            'password_hash' => Hash::make('Password123'),
            'account_type' => $type, 'account_status' => $status, 'department_id' => $dept?->department_id,
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function list(User $as, array $params)
    {
        return $this->actingAs($as, 'sanctum')->getJson('/api/v1/users?'.http_build_query($params));
    }

    public function test_search_filters_sort_and_pages_work_together(): void
    {
        $admin = $this->user('Ada', 'Admin', ['Administrator'], 'Staff');
        $cea = Department::firstOrCreate(['department_code' => 'CEA'], ['department_name' => 'College of Engineering and Architecture']);
        $tag = 'Zq'.substr(uniqid(), -5);   // isolates this test's users from seeded ones
        for ($i = 1; $i <= 12; $i++) {
            $this->user("{$tag}{$i}", sprintf('Person%02d', $i), ['Participant'],
                        $i % 3 === 0 ? 'Faculty' : 'Student', $i <= 4 ? $cea : null,
                        $i === 12 ? 'Suspended' : 'Active');
        }

        $p1 = $this->list($admin, ['search' => $tag, 'per_page' => 5, 'sort' => 'name'])->assertOk();
        $this->assertSame(12, $p1->json('meta.total'));
        $this->assertSame(3, $p1->json('meta.last_page'));
        $this->assertSame(5, $p1->json('meta.per_page'));
        $this->assertCount(5, $p1->json('data'));
        $this->assertStringContainsString('Person01', $p1->json('data.0.last_name'));

        // A user on the last page is found by search from page 1.
        $found = $this->list($admin, ['search' => "{$tag}12"])->assertOk();
        $this->assertSame(1, $found->json('meta.total'));

        $desc = $this->list($admin, ['search' => $tag, 'sort' => 'name', 'direction' => 'desc', 'per_page' => 1])->assertOk();
        $this->assertSame('Person12', $desc->json('data.0.last_name'));

        $this->assertSame(4, $this->list($admin, ['search' => $tag, 'account_type' => 'Faculty'])->json('meta.total'));
        $this->assertSame(4, $this->list($admin, ['search' => $tag, 'department_id' => $cea->department_id])->json('meta.total'));
        $this->assertSame(1, $this->list($admin, ['search' => $tag, 'account_status' => 'Suspended'])->json('meta.total'));
        $this->assertSame(1, $this->list($admin, ['search' => $tag, 'account_type' => 'Faculty',
            'department_id' => $cea->department_id])->json('meta.total'), 'filters combine');

        $byDept = $this->list($admin, ['search' => $tag, 'sort' => 'department', 'direction' => 'desc', 'per_page' => 1])->assertOk();
        $this->assertSame('College of Engineering and Architecture', $byDept->json('data.0.department.department_name'));
        $this->assertArrayHasKey('created_at', $byDept->json('data.0'));
    }

    public function test_page_size_and_parameters_are_validated(): void
    {
        $admin = $this->user('Bea', 'Admin', ['Administrator'], 'Staff');
        $this->list($admin, ['per_page' => 1000])->assertStatus(422);
        $this->list($admin, ['sort' => 'password_hash'])->assertStatus(422);
        $this->list($admin, ['account_type' => 'Alien'])->assertStatus(422);
    }

    public function test_non_administrators_cannot_list_users(): void
    {
        $org = $this->user('Ola', 'Organizer', ['Organizer', 'Participant'], 'Faculty');
        $this->list($org, ['search' => 'a'])->assertForbidden();
    }
}
