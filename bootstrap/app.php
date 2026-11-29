<?php

use App\Http\Middleware\EnsureArea;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Guests go to the web app login; Filament panels redirect to their own login pages.
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->alias(['area' => EnsureArea::class]);
        // Check the area before route-model binding touches the database.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureArea::class);
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
