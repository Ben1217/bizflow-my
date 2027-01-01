<?php

use App\Http\Middleware\RejectCrossSiteWrites;
use App\Http\Middleware\SetCurrentCompany;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The login page belongs to the web app, which opens it when it gets a 401.
        $middleware->redirectGuestsTo(fn () => null);

        // Only the proxy can reach the app. Without its word every visitor has the same address, and shares one login limit.
        $middleware->trustProxies(at: 'PRIVATE_SUBNETS', headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        // Gives requests from the web app a session, and checks that no other site sent them.
        $middleware->statefulApi();
        $middleware->api(prepend: [RejectCrossSiteWrites::class]);

        $middleware->alias(['company' => SetCurrentCompany::class]);

        // Records in the address are looked up by SubstituteBindings, so the company must be set first.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: SetCurrentCompany::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
