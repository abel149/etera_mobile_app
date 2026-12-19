<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use App\Mail\ServerErrorMail;
use App\Models\AppError;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function () {
            // Versioned mobile API: /api/v1/...
            Route::middleware('api')
                ->prefix('api/v1')
                ->group(base_path('routes/api_v1.php'));
        },
    )

    // =========================
    // MIDDLEWARE
    // =========================
    ->withMiddleware(function (Middleware $middleware) {
        // No login page exists: unauthenticated requests get a JSON 401, never a redirect.
        $middleware->redirectGuestsTo(fn () => null);

        $middleware->alias([
            'role' => \App\Http\Middleware\CheckRole::class,
            'not.employee' => \App\Http\Middleware\DenyEmployee::class,
        ]);
    })

    // =========================
    // EXCEPTIONS (JSON only)
    // =========================
    ->withExceptions(function (Exceptions $exceptions) {

        // This is a pure API backend: every response is JSON.
        $exceptions->shouldRenderJsonWhen(fn () => true);

        $developers = [
            ['name' => 'Abel Ashenafi dev', 'email' => 'ashenafiabel@gmail.com'],
            ['name' => 'Husni owner',       'email' => 'hsherif77@gmail.com'],
        ];

        // Report server errors (5xx): log, store in DB, email developers (de-duplicated by hash).
        $exceptions->report(function (\Throwable $e) use ($developers) {
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

            if ($status < 500 || app()->runningInConsole()) {
                return;
            }

            try {
                \Log::error('500 ERROR DETECTED', [
                    'exception' => $e->getMessage(),
                    'user'      => auth()->user()?->email ?? 'Guest',
                    'url'       => request()->fullUrl(),
                ]);

                $hash = md5($e->getMessage() . $e->getFile() . $e->getLine());

                if (AppError::where('hash', $hash)->where('fixed', false)->exists()) {
                    return;
                }

                AppError::create([
                    'user_id'     => auth()->id(),
                    'url'         => request()->fullUrl(),
                    'method'      => request()->method(),
                    'status_code' => $status,
                    'message'     => $e->getMessage(),
                    'trace'       => $e->getTraceAsString(),
                    'hash'        => $hash,
                    'fixed'       => false,
                ]);

                foreach ($developers as $dev) {
                    try {
                        Mail::to($dev['email'])->send(new ServerErrorMail([
                            'errorMessage' => (string) $e->getMessage(),
                            'status'       => $status,
                            'url'          => request()->fullUrl(),
                            'method'       => request()->method(),
                            'trace'        => (string) $e->getTraceAsString(),
                            'user'         => ['email' => auth()->user()?->email ?? 'Guest'],
                        ]));
                    } catch (\Throwable $mailError) {
                        \Log::error('Failed to send server error email', [
                            'original_exception' => $e->getMessage(),
                            'mail_exception'     => $mailError->getMessage(),
                            'developer_email'    => $dev['email'],
                        ]);
                    }
                }
            } catch (\Throwable $reportErr) {
                // Never let error reporting break the response
                try {
                    \Log::error('AppError reporting failed: ' . $reportErr->getMessage());
                } catch (\Throwable $ignored) {}
            }
        });

        // Uniform JSON error envelope. Validation errors keep Laravel's default 422 payload.
        $exceptions->render(function (\Throwable $e, $request) {
            if ($e instanceof ValidationException) {
                return null;
            }

            $status = match (true) {
                $e instanceof AuthenticationException => 401,
                $e instanceof HttpExceptionInterface  => $e->getStatusCode(),
                default                               => 500,
            };

            $message = match (true) {
                $e instanceof AuthenticationException => 'Unauthenticated.',
                $e instanceof HttpExceptionInterface  => $e->getMessage() ?: 'Error',
                default                               => 'Server error',
            };

            return response()->json([
                'success' => false,
                'message' => $message,
                'errors'  => config('app.debug') ? ['exception' => $e->getMessage()] : [],
            ], $status);
        });
    })

    ->create();
