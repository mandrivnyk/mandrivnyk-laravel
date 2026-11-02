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

        $this->storefrontSteps();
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

    /**
     * P-599: the two steps every storefront test repeats, in ONE place.
     *
     * `clickClearOfTheBar` exists because of P-589: a sticky bar 37-46 px tall stands at the foot of every
     * storefront window, and WebDriver's own «scroll into view» puts the element at the very BOTTOM edge - under
     * it. The click then lands on a cell of the bar («Вибране», «Переглянуті», «Кошик»), and the error names the
     * bar, not the test. `scroll-padding-bottom` in the stylesheet answers this for anchors and the keyboard,
     * which is the visitor's case; WebDriver does not honour it, so the view is set here. Measured 02.11 on the
     * full run: 26 of 28 errors were this one thing.
     *
     * `pressClearOfTheBar` is the same step for a button named by its text, which is how a form's submit is
     * pressed here.
     *
     * `addToTheCart` exists because of P-593: pressing «Взяти в оренду» no longer leaves the page, so
     * `waitForLocation('/cart/')` after it waits for something that will never happen. What DOES happen is the
     * line cart-add.js prints - a status when the thing went in, an alert when it was refused - and that is what
     * is waited for; a test that wants the cart page asks for it itself.
     *
     * The cart's own NUMBER was the first thing tried here and it is the wrong signal: two of the same thing
     * merge into one row, so the number does not move, and the browser of a class carries its cookie from one
     * test to the next. Measured 02.11: six tests timed out waiting for a count that was never going to change.
     */
    private function storefrontSteps(): void
    {
        if (Browser::hasMacro('clickClearOfTheBar')) {
            return;
        }

        // Dusk's own resolver, not a `querySelector` of our own: it honours the prefix of `with()` and the names,
        // ids and texts a `press()` accepts, so the element scrolled is the element pressed.
        Browser::macro('clickClearOfTheBar', function (string $selector) {
            $this->driver->executeScript('arguments[0].scrollIntoView({block: "center"});', [$this->resolver->findOrFail($selector)]);

            return $this->pause(150)->click($selector);
        });

        Browser::macro('pressClearOfTheBar', function (string $button) {
            $this->driver->executeScript('arguments[0].scrollIntoView({block: "center"});', [$this->resolver->resolveForButtonPress($button)]);

            return $this->pause(150)->press($button);
        });

        Browser::macro('addToTheCart', function (string $selector = '[data-cart-add] button') {
            // The line of the PREVIOUS add stands for four seconds (cart-add.js), and a wait that finds it would
            // measure nothing. It is taken away first, so what is waited for is this add's own answer.
            $this->script("var t = document.querySelector('.cart-toast'); if (t) { t.classList.remove('is-visible'); }");

            $this->clickClearOfTheBar($selector);

            return $this->waitFor('.cart-toast.is-visible', 10)
                ->assertMissing('.cart-toast--bad');
        });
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
