<?php
/**
 * EUnify uses Sanctum in TOKEN mode only.
 *
 * The 'stateful' list below is what Sanctum's EnsureFrontendRequestsAreStateful
 * middleware consults for cookie/session SPA authentication. EUnify does NOT
 * register that middleware (see bootstrap/app.php), so this list is inert and is
 * kept empty to make that explicit. Both clients authenticate with
 * `Authorization: Bearer <access token>`.
 *
 * Listing the API's own host here previously caused browser logins to be treated
 * as session requests, which triggered CSRF token mismatch errors.
 */
return [
    'stateful' => [],
    'guard' => ['web'],
    // Access tokens are short-lived; a rotating refresh token (our own table)
    // is what keeps a session alive. See AuthService.
    'expiration' => 15,
    'middleware' => [
        'authenticate_session' => Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        'encrypt_cookies'      => Illuminate\Cookie\Middleware\EncryptCookies::class,
        'validate_csrf_token'  => Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ],
];
