<?php

use App\Console\Commands\MigrarDriveALocal;
use App\Console\Commands\MigrarLocalADrive;
use App\Console\Commands\ReescribirUrlFotos;
use App\Http\Middleware\AuditLogMiddleware;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\CheckModuloAccess;
use App\Http\Middleware\EnsureSelfOrSuperAdmin;
use App\Http\Middleware\EnsureSuperAdmin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Auditoría automática de escritura (POST/PUT/PATCH/DELETE).
        $middleware->api(append: [
            AuditLogMiddleware::class,
        ]);
        $middleware->alias([
            'superadmin' => EnsureSuperAdmin::class,
            'auth.jwt' => AuthenticateJwt::class,
            'modulo' => CheckModuloAccess::class,
            'self_or_superadmin' => EnsureSelfOrSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // POST supera post_max_size: PHP vacía $_FILES y Laravel lanza
        // PostTooLargeException antes de llegar a ArchivoController.
        // Devolver JSON claro en vez de "The POST data is too large.".
        $exceptions->render(function (PostTooLargeException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo subir: el archivo supera el límite del servidor (máximo 2 GB).',
                ], 413);
            }

            return null;
        });
    })
    ->withCommands([
        MigrarDriveALocal::class,
        MigrarLocalADrive::class,
        ReescribirUrlFotos::class,
    ])->create();
