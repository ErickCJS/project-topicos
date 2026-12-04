<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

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

        $middleware->appendToGroup('web', App\\Http\\Middleware\\PreventAuthPageCaching::class);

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
        // Si el formulario de acceso llega con una sesión/CSRF caducada,
        // volver a emitir el formulario en vez de mostrar la pantalla 419.
        $exceptions->render(function (
            \\Illuminate\\Session\\TokenMismatchException $exception,
            Request $request
        ) {
            if ($request->isMethod('POST') && $request->is('login')) {
                return redirect()->route('login')
                    ->with('login_csrf_expired', 'El formulario de acceso había caducado. Vuelve a ingresar tus credenciales.');
            }

            return null;
        });
    })->create();
