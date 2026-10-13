<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\{User, RefreshToken, EventExternalParticipant, Event};
use App\Mail\VerificationCodeMail;
use App\Services\AuthService;
use App\Services\Mail\CodeDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(
        private AuthService $auth,
        private CodeDeliveryService $mail,
    ) {}

    public function login(Request $request)
    {
        $data = $request->validate([
            'email'        => ['required','email'],
            'password'     => ['required','string'],
            'device_label' => ['nullable','string','max:120'],
        ]);

        $result = $this->auth->login($data['email'], $data['password'],
            $data['device_label'] ?? null, $request->ip());

        return $this->ok([
            'access_token'  => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'expires_in'    => $result['expires_in'],
            'user'          => new UserResource($result['user']->load('roles','department')),
        ]);
    }

    public function refresh(Request $request)
    {
        $data = $request->validate(['refresh_token' => ['required','string']]);
        $result = $this->auth->refresh($data['refresh_token'], $request->ip());

        return $this->ok([
            'access_token'  => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'expires_in'    => $result['expires_in'],
            'user'          => new UserResource($result['user']->load('roles','department')),
        ]);
    }

    public function logout(Request $request)
    {
        $this->auth->logout($request->user(), $request->input('refresh_token'));
        return $this->ok(['message' => 'Logged out.']);
    }

    public function logoutAll(Request $request)
    {
        $this->auth->logoutAll($request->user());
        return $this->ok(['message' => 'All device sessions have been revoked.']);
    }

    public function activate(Request $request)
    {
        $data = $request->validate([
            'token'    => ['required','string'],
            'password' => ['required','string','min:8','confirmed','regex:/[a-z]/','regex:/[A-Z]/','regex:/[0-9]/'],
        ], [
            'password.regex' => 'Password must contain upper case, lower case, and a digit.',
        ]);

        $this->auth->activate($data['token'], $data['password']);
        return $this->ok(['message' => 'Account activated. You can now sign in.']);
    }

    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['email' => ['required','email']]);
        $user = User::where('email', $data['email'])->first();

        if ($user && $user->account_status === 'Active') {
            $code = $this->auth->issueCredential($user, 'PasswordReset', null, 1);

            $this->mail->send($user->email, VerificationCodeMail::PASSWORD_RESET,
                $code, $user->first_name, '1 hour');
        }

        return $this->ok([
            'message' => 'If that account exists, a password reset code has been sent to its '
                       . 'email address. Please check your inbox, including your spam folder.',
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token'    => ['required','string'],
            'password' => ['required','string','min:8','confirmed','regex:/[a-z]/','regex:/[A-Z]/','regex:/[0-9]/'],
        ]);
        $this->auth->resetPassword($data['token'], $data['password']);
        return $this->ok(['message' => 'Password updated. Please sign in again.']);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required','string'],
            'password'         => ['required','string','min:8','confirmed','regex:/[a-z]/','regex:/[A-Z]/','regex:/[0-9]/'],
        ]);

        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password_hash)) {
            return $this->fail('INVALID_CREDENTIALS', 'Your current password is incorrect.', 401);
        }

        $user->update([
            'password_hash'        => Hash::make($data['password']),
            'must_change_password' => false,
        ]);
        $this->auth->revokeAllForUser($user->user_id);

        return $this->ok(['message' => 'Password changed. Other devices have been signed out.']);
    }

    public function me(Request $request)
    {
        return $this->ok(new UserResource(
            $request->user()->load('roles','department','classifications')
        ));
    }

    public function sessions(Request $request)
    {
        $sessions = RefreshToken::where('user_id', $request->user()->user_id)
            ->whereNull('revoked_at')->where('expires_at','>',now())
            ->get(['refresh_token_id','device_label','ip_address','issued_at','expires_at']);
        return $this->ok($sessions);
    }

    public function revokeSession(Request $request, int $id)
    {
        RefreshToken::where('refresh_token_id',$id)
            ->where('user_id',$request->user()->user_id)
            ->update(['revoked_at' => now()]);
        return $this->ok(['message' => 'Session revoked.']);
    }

    public function guestAccess(Request $request)
    {
        return $this->fail('GUEST_ACCESS_REMOVED',
            'This guest access method is no longer supported. '
          . 'Please continue as a guest from the sign-in page.', 410);
    }
}
