<?php

namespace Tests;

use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Laravel\Dusk\Browser;
use Laravel\Dusk\TestCase as BaseTestCase;
use RuntimeException;

/**
 * P-395: the base of the browser tests (tests/Browser). Run by tools/browser.sh with phpunit.dusk.xml,
 * never by `artisan test`: phpunit.xml does not list tests/Browser.
 *
 * Two processes share one database here, and that is the whole difference from tests/Feature: the test
 * writes its rows, the application under the browser (a separate `artisan serve`, started by the script
 * with the same environment) reads them. So `RefreshDatabase`, which wraps a test in a transaction the
 * other process cannot see, cannot work; every test starts with `migrate:fresh` instead, and the database is
 * the in-memory `mariadb-test`, where that takes seconds.
 *
 * The refusal to start comes BEFORE the first migration: `migrate:fresh` on the wrong database is the one
 * mistake that cannot be taken back, so the guard reads the process environment, not the booted
 * configuration, and runs ahead of `parent::setUp()`.
 */
abstract class DuskTestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        $host = (string) getenv('DB_HOST');
        $database = (string) getenv('DB_DATABASE');

        if ($host !== 'mariadb-test' || ! str_starts_with($database, 'mandrivnyk_app_test')) {
            throw new RuntimeException(
                "Browser tests run only on the in-memory test server: DB_HOST must be `mariadb-test` and DB_DATABASE must begin with `mandrivnyk_app_test`; got host `{$host}`, database `{$database}`. Use tools/browser.sh."
            );
        }

        parent::setUp();

        // Dusk's own setUp has just pointed these at tests/Browser/...; what a browser test leaves is not a test.
        Browser::$storeScreenshotsAt = storage_path('browser/screenshots');
        Browser::$storeConsoleLogAt = storage_path('browser/console');
        Browser::$storeSourceAt = storage_path('browser/source');

        // `migrate:fresh`, once per test, and NOTHING after it. Laravel's DatabaseMigrations trait does the
        // same and then runs `migrate:rollback` when the test ends; the `down()` of a migration of ours
        // (2026_09_23_000002) refuses to run over rows, so the first test that wrote anything failed in its
        // teardown, not in its body. The data stays until the next test's `migrate:fresh`, which is what
        // RefreshDatabase of a plain run does first anyway.
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    /**
     * The viewport, set the way the developer tools set it. `resize()` asks the WINDOW: Chrome keeps a window at
     * ~500 px at least (a first try at 375 came back `innerWidth` 500) and the window's frame eats 8 px of the
     * rest (1280 came back 1272), so a width measured against it would not be the width asked for.
     */
    protected function viewport(Browser $browser, int $width, int $height): void
    {
        $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
            'cmd' => 'Emulation.setDeviceMetricsOverride',
            'params' => ['width' => $width, 'height' => $height, 'deviceScaleFactor' => 1, 'mobile' => false],
        ]);
    }

    protected function driver(): RemoteWebDriver
    {
        $options = (new ChromeOptions)->addArguments([
            '--window-size=1280,900',
            '--disable-search-engine-choice-screen',
            '--disable-smooth-scrolling',
        ]);

        return RemoteWebDriver::create(
            (string) (getenv('DUSK_DRIVER_URL') ?: 'http://chrome:4444/wd/hub'),
            DesiredCapabilities::chrome()->setCapability(ChromeOptions::CAPABILITY, $options)
        );
    }
}
