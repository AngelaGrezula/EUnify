<?php
namespace Tests\Feature;

use Tests\TestCase;
use App\Models\{User, Role, RefreshToken};
use Tests\Support\UsesEunifySchema;
use Illuminate\Support\Facades\Hash;

class AuthenticationTest extends TestCase
{
    use UsesEunifySchema;

    private function makeUser(string $status = 'Active'): User
    {
        $role = Role::firstOrCreate(['role_name'=>'Participant']);
        $user = User::create([
            'first_name'=>'Test','last_name'=>'User','email'=>'test.user@mseuf.edu.ph',
            'employee_number'=>'EMP-TEST-1','password_hash'=>Hash::make('Password123'),
            'account_type'=>'Staff','account_status'=>$status,
        ]);
        $user->roles()->attach($role->role_id, ['assigned_at'=>now()]);
        return $user;
    }

    public function test_active_user_can_log_in(): void
    {
        $this->makeUser();
        $this->postJson('/api/v1/auth/login', [
            'email'=>'test.user@mseuf.edu.ph','password'=>'Password123',
        ])->assertOk()->assertJsonStructure(['success','data'=>['access_token','refresh_token','user']]);
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->makeUser();
        $this->postJson('/api/v1/auth/login', [
            'email'=>'test.user@mseuf.edu.ph','password'=>'WrongPassword1',
        ])->assertStatus(422);
    }

    public function test_pending_activation_account_cannot_log_in(): void
    {
        $this->makeUser('Pending Activation');
        $this->postJson('/api/v1/auth/login', [
            'email'=>'test.user@mseuf.edu.ph','password'=>'Password123',
        ])->assertStatus(403);
    }

    public function test_suspended_account_cannot_log_in(): void
    {
        $this->makeUser('Suspended');
        $this->postJson('/api/v1/auth/login', [
            'email'=>'test.user@mseuf.edu.ph','password'=>'Password123',
        ])->assertStatus(403);
    }

    /** Rotation: the old refresh token must stop working after use. */
    public function test_refresh_rotates_the_token(): void
    {
        $this->makeUser();
        $first = $this->postJson('/api/v1/auth/login', [
            'email'=>'test.user@mseuf.edu.ph','password'=>'Password123',
        ])->json('data.refresh_token');

        $second = $this->postJson('/api/v1/auth/refresh', ['refresh_token'=>$first])
            ->assertOk()->json('data.refresh_token');

        $this->assertNotEquals($first, $second);
    }

    /**
     * REUSE DETECTION: presenting an already-revoked refresh token implies
     * theft, so every session for that user is revoked.
     */
    public function test_reusing_a_revoked_refresh_token_revokes_all_sessions(): void
    {
        $user = $this->makeUser();
        $first = $this->postJson('/api/v1/auth/login', [
            'email'=>'test.user@mseuf.edu.ph','password'=>'Password123',
        ])->json('data.refresh_token');

        $this->postJson('/api/v1/auth/refresh', ['refresh_token'=>$first])->assertOk();

        // Present the old one a second time.
        $this->postJson('/api/v1/auth/refresh', ['refresh_token'=>$first])->assertStatus(401);

        $this->assertSame(0, RefreshToken::where('user_id',$user->user_id)->whereNull('revoked_at')->count());
    }

    /** The response must not reveal whether an email is registered. */
    public function test_forgot_password_response_is_identical_for_unknown_email(): void
    {
        $this->makeUser();
        $known   = $this->postJson('/api/v1/auth/forgot-password', ['email'=>'test.user@mseuf.edu.ph']);
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email'=>'nobody@mseuf.edu.ph']);

        $this->assertSame($known->json('data.message'), $unknown->json('data.message'));
    }
}
