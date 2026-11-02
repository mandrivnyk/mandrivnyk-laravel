<?php

use App\Modules\Sites\Support\GuestLists;
use App\Support\Migrations\PendingMigrations;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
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

        // P-589: the three guest lists of the storefront are written by a script in the visitor's browser
        // (GuestLists), so they arrive as plain text. EncryptCookies would try to decrypt them, fail, and hand
        // the page a null - and it does run on a catalogue page as soon as the visitor has a session cookie
        // (StartSessionWhereCookieIs), so the counters would read right for one visitor and zero for another.
        // There is nothing in these to hide: a list of ids of our own published products.
        $middleware->encryptCookies(except: GuestLists::COOKIES);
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

/*
 * P-457: a run under tests gets its OWN storage, named after its database prefix.
 *
 * `Storage::fake()` roots the fake disk at `storage_path('framework/testing/disks/<disk>')` plus the
 * PARALLEL TOKEN - the worker number, 1..6 in every run - and calls `cleanDirectory()` on it at every
 * call, that is in the setUp of every such test. Inside one run that separates the workers; between two
 * runs it does not, because the numbers are the same in both. A second run therefore wiped the first
 * one's files MID-TEST, and the failure read "rows in the database, nothing on disk" - measured 2026-10-25,
 * reproduced on demand (the same file, two runs at once, red in both; alone, green).
 *
 * The database prefix (`M-11`) never reached this: the token is not the prefix. Now the same knob moves
 * both - the storage path becomes `storage/framework/testing/runs/<DB_DATABASE>`, which the tooling
 * already passes per run, and the file side separates with the databases.
 *
 * The browser tests are deliberately NOT touched: `.env.dusk.local` keeps `APP_ENV=local`, so a Dusk run
 * stays on the real storage, the one `public/storage` points at. Only `APP_ENV=testing` moves.
 */
if (($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? null) === 'testing') {
    $run = (string) ($_SERVER['DB_DATABASE'] ?? $_ENV['DB_DATABASE'] ?? 'mandrivnyk_app_test');
    $path = dirname(__DIR__).'/storage/framework/testing/runs/'.preg_replace('/[^A-Za-z0-9_]/', '', $run);

    // The framework creates some of these on demand and not others; six mkdir calls cost nothing and
    // remove the question. `storage/framework/testing` is ignored by git whole, so nothing here is seen
    // by `git status` or by the tree check of tools/verify.sh.
    foreach (['app/public', 'app/private', 'framework/cache/data', 'framework/sessions', 'framework/testing/disks', 'framework/views', 'logs'] as $dir) {
        is_dir($path.'/'.$dir) || @mkdir($path.'/'.$dir, 0775, true);
    }

    $app->useStoragePath($path);
}

return $app;
