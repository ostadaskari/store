<?php

use App\Http\Middleware\UserMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\Adminmiddleware;
use App\Services\DatabaseConnectionFailure;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => Adminmiddleware::class,
            'user' => Usermiddleware::class,
        ]);

        // استثنا کردن روت بازگشت بانک ملت از بررسی CSRF Token
        $middleware->validateCsrfTokens(except: [
            'payment/behpardasht/callback',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (PDOException $exception) {
            $code = DatabaseConnectionFailure::code($exception);
            if ($code === null) return null;

            logger()->warning('Database connection unavailable.', ['driver_code' => $code]);
            return false;
        });

        $exceptions->render(function (PDOException $exception, Request $request) {
            if (DatabaseConnectionFailure::code($exception) === null) return null;

            $message = 'Service temporarily unavailable. Please try again later.';
            return $request->expectsJson()
                ? response()->json(['message' => $message], 503)
                : response($message, 503);
        });
    })->create();
