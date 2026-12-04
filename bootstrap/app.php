<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function(){
            Route::middleware(['web', 'auth', 'active.user', 'admin.permission'])
            ->prefix('admin')
            ->group(base_path('routes/admin.php'));
        }
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Render termina HTTPS en su proxy; confiar en sus cabeceras evita
        // que Laravel interprete la petición pública como HTTP.
        $middleware->trustProxies(at: '*');

        $middleware->appendToGroup('web', App\Http\Middleware\PreventAuthPageCaching::class);

        $middleware->alias([
            'active.user' => App\Http\Middleware\EnsureActiveUser::class,
            'admin.permission' => App\Http\Middleware\AuthorizeAdminRoute::class,
        ]);
        $middleware->redirectGuestsTo(fn (Request $request) =>
            $request->is('employee/*') || $request->is('employee')
                ? route('employee.login')
                : route('login')
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isProgrammingDiagnosticEndpoint = static function (Request $request): bool {
            $routeName = $request->route()?->getName();

            return in_array($routeName, [
                'programming.bulk.context',
                'programming.bulk.check',
                'programming.bulk.generate',
            ], true) || ($routeName === 'programming.index' && $request->expectsJson());
        };
        $isExpectedClientError = static function (Throwable $exception): bool {
            if ($exception instanceof ValidationException
                || $exception instanceof AuthenticationException
                || $exception instanceof AuthorizationException) {
                return true;
            }

            return $exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500;
        };

        $exceptions->report(static function (Throwable $exception) use ($isProgrammingDiagnosticEndpoint, $isExpectedClientError) {
            $request = request();
            if (! $request instanceof Request || ! $isProgrammingDiagnosticEndpoint($request) || $isExpectedClientError($exception)) {
                return null;
            }

            $requestId = $request->attributes->get('programming_request_id') ?? (string) Str::uuid();
            $request->attributes->set('programming_request_id', $requestId);
            Log::error('Unexpected exception in programming JSON endpoint', [
                'request_id' => $requestId,
                'operation' => $request->route()?->getName(),
                'endpoint' => $request->getPathInfo(),
                'method' => $request->method(),
                'exception' => $exception,
            ]);

            return false;
        });

        $exceptions->render(static function (Throwable $exception, Request $request) use ($isProgrammingDiagnosticEndpoint, $isExpectedClientError) {
            if (! $isProgrammingDiagnosticEndpoint($request) || $isExpectedClientError($exception)) {
                return null;
            }

            $requestId = $request->attributes->get('programming_request_id') ?? (string) Str::uuid();
            $operation = match ($request->route()?->getName()) {
                'programming.bulk.context' => 'consultar los grupos y recursos',
                'programming.bulk.check' => 'validar la disponibilidad',
                'programming.bulk.generate' => 'generar las programaciones',
                default => 'consultar la lista de programaciones',
            };

            return response()->json([
                'message' => 'Ocurrió un error interno al '.$operation.'.',
                'request_id' => $requestId,
            ], 500, ['X-Request-ID' => $requestId]);
        });

        // Si el formulario de acceso llega con una sesión/CSRF caducada,
        // volver a emitir el formulario en vez de mostrar la pantalla 419.
        $exceptions->render(function (
            \Illuminate\Session\TokenMismatchException $exception,
            Request $request
        ) {
            if ($request->isMethod('POST') && $request->is('login')) {
                return redirect()->route('login')
                    ->with('login_csrf_expired', 'El formulario de acceso había caducado. Vuelve a ingresar tus credenciales.');
            }

            return null;
        });
    })->create();
