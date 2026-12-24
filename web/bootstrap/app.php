<?php

use App\Http\Middleware\Branding;
use App\Http\Middleware\ChooseLanguage;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [ChooseLanguage::class, Branding::class]);
        // Spaces are part of a mailbox password.
        $middleware->trimStrings(except: ['source_password', 'dest_password', 'admin_password', 'password', 'password_confirmation']);
        $middleware->redirectGuestsTo('/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Never kept in the session after a mistake in a form.
        $exceptions->dontFlash(['source_password', 'dest_password', 'admin_password', 'secret', 'code']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
