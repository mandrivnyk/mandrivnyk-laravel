<?php

use App\Support\Migrations\PendingMigrations;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // P-442: WHOM to believe comes from config/trustedproxy.php (the framework reads
        // `trustedproxy.proxies` itself, so it survives `config:cache`; an empty list trusts nobody).
        // WHICH headers is fixed here - the config is not loaded yet at this point.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // P-209: a screen whose table does not exist yet (its migration waits) says so in words.
        // Only this one error, only in the admin; it is still reported, and any other database
        // error keeps the usual page.
        $exceptions->render(function (Throwable $thrown, Request $request) {
            // Raised while a Blade view renders, the query error arrives wrapped in a ViewException.
            for ($e = $thrown; $e !== null && ! $e instanceof QueryException; $e = $e->getPrevious());
            if ($e === null || ! ($request->is('admin', 'admin/*') || $request->hasHeader('X-Livewire'))
                || ($e->errorInfo[1] ?? null) !== 1146
                || ! preg_match("/Table '(?:[^']*\\.)?([^'.]+)' doesn't exist/", $e->getMessage(), $m)) {
                return null;
            }

            return response()->view('errors.missing-table', [
                'table' => $m[1],
                'pending' => app(PendingMigrations::class)->names(),
            ], 503);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
