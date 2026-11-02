<?php

namespace Tests\Browser;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-593 / ADR 0039: pressing «Взяти в оренду» leaves the visitor where he is.
 *
 * This is the card the owner asked to see with his own eyes, and it is the one thing the build cannot answer: that
 * the page does NOT change, that the photo really travels to the cart of the bottom bar, that the two numbers grow
 * in the bar and in the header at once, and that `prefers-reduced-motion` takes the flight away and leaves the rest.
 *
 * The refusals are not walked here - a browser's own `required` stops most of them before the server is asked, and
 * the two branches of every refusal are held by `CartAnswersAScriptTest`, which can make each one on purpose.
 */
class AddingStaysOnThePageTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const DIR = 'catalogue/p593-browser';

    private bool $madeLink = false;

    protected function setUp(): void
    {
        parent::setUp();
        $link = public_path('storage');
        if (! file_exists($link) && ! is_link($link)) {
            symlink(storage_path('app/public'), $link);
            $this->madeLink = true;
        }
    }

    protected function tearDown(): void
    {
        Storage::disk('public')->deleteDirectory(self::DIR);
        if ($this->madeLink) {
            @unlink(public_path('storage'));
        }
        parent::tearDown();
    }

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    /**
     * A visitor who has never been here. Dusk keeps ONE browser for the class, so the cart a previous test filled
     * would still be in the session cookie - and the counts of this test would be the sum of two stories.
     */
    private function arrive(Browser $browser, string $path): void
    {
        $browser->visit($this->origin().$path);
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit($this->origin().$path);
    }

    private function photo(CatalogueProduct $product): void
    {
        $canvas = imagecreatetruecolor(600, 400);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 210, 230, 210));
        imagesetthickness($canvas, 6);
        imageline($canvas, 0, 400, 600, 0, imagecolorallocate($canvas, 40, 90, 40));
        $path = self::DIR.'/'.$product->slug.'.jpg';
        ob_start();
        imagejpeg($canvas, null, 80);
        Storage::disk('public')->put($path, (string) ob_get_clean());
        imagedestroy($canvas);
        CatalogueImage::create(['catalogue_product_id' => $product->id, 'path' => $path, 'original_filename' => basename($path), 'ext' => 'jpg', 'width' => 600, 'height' => 400, 'sort' => 0]);
        app(ImageDerivativeService::class)->generate($path);
    }

    private function tent(): CatalogueProduct
    {
        $product = $this->product('p593-tent', uk: 'Намет P-593');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '12182', 'is_available' => true, 'sort' => 0]);
        $this->photo($product);

        return $product;
    }

    /**
     * Press a button the way a visitor does - with it in the middle of the screen.
     *
     * Not a nicety: a sticky strip 46 px tall covers the foot of the window, and WebDriver's own «scroll into
     * view» puts an element at the very BOTTOM edge, under it, where the click lands on the bar instead (measured:
     * the button at y=929 of a 950 px window). `scroll-padding-bottom` in the stylesheet fixes that for anchors and
     * the keyboard, which is the visitor's case, but WebDriver does not honour it - so the view is set here.
     */
    private function press(Browser $browser, string $selector): void
    {
        $browser->script("document.querySelector('{$selector}').scrollIntoView({block: 'center'});");
        $browser->pause(150)->click($selector);
    }

    private const DATES = <<<'JS'
        const set = (name, value) => {
            const el = document.querySelector(`[data-calculator] input[name="${name}"]`);
            el.value = value;
            el.dispatchEvent(new Event('input', {bubbles: true}));
            el.dispatchEvent(new Event('change', {bubbles: true}));
        };
        set('from', '2031-03-04');
        set('to', '2031-03-07');
    JS;

    private const READ = <<<'JS'
        const cell = document.querySelector('[data-bar-node="cart"]');
        const toast = document.querySelector('.cart-toast');
        return [{
            url: location.pathname,
            count: cell.querySelector('[data-bar-count]').textContent,
            sum: cell.querySelector('[data-bar-sum]').textContent,
            lit: cell.classList.contains('is-added'),
            header: document.querySelector('[data-cart-link]').textContent.trim(),
            toast: toast ? toast.textContent : null,
            toastSeen: toast ? toast.classList.contains('is-visible') : false,
        }];
    JS;

    public function test_renting_leaves_the_visitor_on_the_product_and_the_photo_flies_into_the_cart(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $this->arrive($browser, '/product/p593-tent/');
            $browser->assertPresent('[data-gallery] img');
            $browser->script(self::DATES);
            $browser->pause(400);

            $this->press($browser, '[data-cart-add] button');

            // The clone is a real element for the length of the flight (legacy's 850 ms), so it can be caught.
            $browser->waitFor('.cart-fly', 3);
            $flier = $browser->driver->executeScript(<<<'JS'
                const fly = document.querySelector('.cart-fly');
                const box = fly.getBoundingClientRect();
                return [{position: getComputedStyle(fly).position, has: !!fly.querySelector('img'), width: Math.round(box.width)}];
            JS)[0];
            $this->assertSame('fixed', $flier['position'], 'it flies over the page, not inside it');
            $this->assertTrue($flier['has'], 'and what flies is the photo of the thing');
            $this->assertGreaterThan(24, $flier['width'], 'it starts the size of the photo and shrinks to legacy\'s 24 px');

            $browser->waitUntilMissing('.cart-fly', 5);
            $seen = $browser->driver->executeScript(self::READ)[0];

            $this->assertSame('/product/p593-tent/', $seen['url'], 'the visitor stayed on the product page');
            $this->assertSame('1', $seen['count'], 'the cart of the bar grew');
            $this->assertSame('300 грн', $seen['sum']);
            $this->assertTrue($seen['lit'], 'and the cart cell is lit, as legacy lights #ft_cart');
            $this->assertSame('Кошик (1) на суму 300 грн', $seen['header'], 'the header grew with it - one source, two places');
            $this->assertTrue($seen['toastSeen']);
            $this->assertSame('Спорядження додано в кошик для оформлення оренди.', $seen['toast']);

            $browser->screenshot('p593-added-stays');

            /*
             * A second press of the SAME thing on the same dates. The cart merges it into the line that is already
             * there, so there is still ONE line and twice the money - and that is the whole point of taking the two
             * numbers from CartSummary: a script counting its own clicks would be showing «2» here, and the cart
             * page would then say something else. The visitor is still on the product page.
             */
            $this->press($browser, '[data-cart-add] button');
            $browser->pause(1400);
            $again = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('/product/p593-tent/', $again['url']);
            $this->assertSame('1', $again['count'], 'one line, as the cart page counts it');
            $this->assertSame('600 грн', $again['sum'], 'and twice the money');
        });
    }

    /** Legacy honours it and so do we: no flight, everything else the same (prokat-v2.js `flyProductToCart`). */
    public function test_with_reduced_motion_there_is_no_flight_and_the_cart_still_grows(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Emulation.setEmulatedMedia',
                'params' => ['features' => [['name' => 'prefers-reduced-motion', 'value' => 'reduce']]],
            ]);
            $this->arrive($browser, '/product/p593-tent/');
            $browser->script(self::DATES);
            $browser->pause(400);

            $this->press($browser, '[data-cart-add] button');
            $browser->pause(1200);
            $seen = $browser->driver->executeScript(self::READ)[0];
            $flew = $browser->driver->executeScript('return document.querySelectorAll(".cart-fly").length;');

            $this->assertSame(0, (int) $flew, 'nothing flew');
            $this->assertSame('1', $seen['count'], 'and the thing still went in');
            $this->assertTrue($seen['lit'], 'with the flash, which is what legacy leaves in its place');
            $this->assertSame('/product/p593-tent/', $seen['url']);

            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Emulation.setEmulatedMedia', 'params' => ['features' => []],
            ]);
            $browser->screenshot('p593-reduced-motion');
        });
    }

    /** P-507: buying behaves the same way - its own sentence, the same staying put. */
    public function test_buying_a_piece_also_leaves_the_visitor_where_he_is(): void
    {
        $product = $this->tent();
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => '2500', 'is_available' => true, 'sort' => 1]);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $this->arrive($browser, '/product/p593-tent/');
            $browser->assertPresent('[data-sale-offers]');

            $this->press($browser, '[data-sale-offers] button');
            $browser->pause(1600);
            $seen = $browser->driver->executeScript(self::READ)[0];

            $this->assertSame('/product/p593-tent/', $seen['url'], 'buying did not throw him into the cart either');
            $this->assertSame('1', $seen['count']);
            $this->assertSame('Товар додано в кошик.', $seen['toast']);

            $browser->screenshot('p593-bought-stays');
        });
    }

    /** ADR 0033: with the script taken away the form is a form again, and the cart page answers as it always did. */
    public function test_without_the_script_the_form_posts_and_the_cart_answers(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $this->arrive($browser, '/product/p593-tent/');
            // The handler is attached by cart-add.js; replacing the form with its own clone drops every listener
            // on it, which is the nearest honest thing to a browser that never ran the file.
            $browser->script(<<<'JS'
                const form = document.querySelector('[data-cart-add]');
                form.replaceWith(form.cloneNode(true));
                const set = (name, value) => { document.querySelector(`[data-cart-add] input[name="${name}"]`).value = value; };
                set('from', '2031-03-04');
                set('to', '2031-03-07');
                set('quantity', '1');
            JS);
            $this->press($browser, '[data-cart-add] button');
            $browser->pause(1200);

            $this->assertStringContainsString('/cart/', $browser->driver->getCurrentURL(), 'the old road still leads to the cart page');
            $browser->assertSee('Кошик');
        });
    }
}
