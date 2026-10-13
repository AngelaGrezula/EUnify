<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\{Exceptions, Middleware};
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )

    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['auth:sanctum', \App\Http\Middleware\BroadcastAuthGuard::class]],
    )
    ->withMiddleware(function (Middleware $middleware) {

        $middleware->alias([
            'role'           => \App\Http\Middleware\RoleGate::class,
            'account.active' => \App\Http\Middleware\EnsureAccountActive::class,

            'guest.active'   => \App\Http\Middleware\EnsureGuestActive::class,

            'password.changed' => \App\Http\Middleware\EnsurePasswordChanged::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) return null;

            $map = [
                \Illuminate\Validation\ValidationException::class          => [422,'VALIDATION_FAILED'],
                \Illuminate\Auth\AuthenticationException::class            => [401,'UNAUTHENTICATED'],
                \Illuminate\Auth\Access\AuthorizationException::class      => [403,'FORBIDDEN'],
                \Illuminate\Database\Eloquent\ModelNotFoundException::class=> [404,'NOT_FOUND'],
                \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class => [404,'NOT_FOUND'],
            ];

            foreach ($map as $class => [$status,$code]) {
                if ($e instanceof $class) {
                    return response()->json([
                        'success' => false,
                        'error'   => [
                            'code'    => $code,
                            'message' => $e->getMessage() ?: $code,
                            'details' => $e instanceof \Illuminate\Validation\ValidationException ? $e->errors() : null,
                        ],
                    ], $status);
                }
            }


            if ($e instanceof \Illuminate\Http\Exceptions\ThrottleRequestsException
                || $e instanceof \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException) {

                $seconds = (int) ($e->getHeaders()['Retry-After'] ?? 0);
                $wait    = match (true) {
                    $seconds <= 0   => null,
                    $seconds < 60   => $seconds.' second'.($seconds === 1 ? '' : 's'),
                    default         => ($m = (int) ceil($seconds / 60)).' minute'.($m === 1 ? '' : 's'),
                };

                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'TOO_MANY_ATTEMPTS',
                        'message' => $wait
                            ? "Too many attempts. Please try again in {$wait}."
                            : 'Too many attempts. Please try again shortly.',
                        'details' => ['retry_after_seconds' => $seconds ?: null],
                    ],
                ], 429, ['Retry-After' => $seconds ?: 60]);
            }

            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code'=>'HTTP_ERROR','message'=>$e->getMessage()],
                ], $e->getStatusCode());
            }

            return null;
        });
    })->create();
