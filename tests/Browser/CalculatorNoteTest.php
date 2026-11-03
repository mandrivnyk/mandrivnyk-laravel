<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-594: the calculator's note says WHICH of two things it is.
 *
 * One node carried both an alarm («the return cannot be earlier than the pickup», which blocks the add) and a
 * courtesy («we moved your dates to the nearest working ones»), both in the same pale grey - so the visitor saw a
 * grey line, a dead button, and no connection between them.
 *
 * Only a browser can answer this: the colours are computed by the stylesheet, the role is read off the live node,
 * and «is it in the view» is the viewport's question. The TEXTS are not this card's business and are not asserted
 * word for word - what is held here is the dress and the role.
 */
class CalculatorNoteTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $product = $this->product('p594-tent', uk: 'Намет P-594');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 10]);
        for ($day = 1; $day <= 10; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '12182', 'is_available' => true, 'sort' => 0]);
    }

    private const READ = <<<'JS'
        const note = document.querySelector('[data-calculator-note]');
        const style = getComputedStyle(note);
        const box = note.getBoundingClientRect();
        const button = document.querySelector('[data-cart-add] button[type="submit"]');
        return [{
            text: note.textContent.trim(),
            hidden: note.hidden,
            seen: note.checkVisibility(),
            role: note.getAttribute('role'),
            live: note.getAttribute('aria-live'),
            alert: note.classList.contains('is-alert'),
            info: note.classList.contains('is-info'),
            ink: style.color,
            paper: style.backgroundColor,
            weight: style.fontWeight,
            size: style.fontSize,
            height: Math.round(box.height),
            // The sign in front of the sentence is a mask, as every other icon of this sheet is - a glyph would be
            // read out on top of a sentence the reader already hears through role=alert.
            sign: getComputedStyle(note, '::before').maskImage || getComputedStyle(note, '::before').webkitMaskImage,
            inView: box.top >= 0 && box.bottom <= window.innerHeight,
            buttonOff: button ? button.disabled : null,
        }];
    JS;

    private function set(Browser $browser, string $from, string $to): void
    {
        $browser->script(<<<JS
            const set = (name, value) => {
                const el = document.querySelector(`[data-calculator] input[name="\${name}"]`);
                el.value = value;
                el.dispatchEvent(new Event('input', {bubbles: true}));
                el.dispatchEvent(new Event('change', {bubbles: true}));
            };
            set('from', '{$from}');
            set('to', '{$to}');
        JS);
        $browser->pause(900);
    }

    public function test_a_blocking_message_is_an_alarm_and_a_correction_is_not(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p594-tent/')->pause(300);

            // The pair the calculator refuses on its own (P-569): the return before the pickup.
            $this->set($browser, '2031-03-07', '2031-03-04');
            $alarm = $browser->driver->executeScript(self::READ)[0];

            $this->assertNotSame('', $alarm['text'], 'the reason is said');
            $this->assertTrue($alarm['seen']);
            $this->assertTrue($alarm['alert'], 'and it is dressed as an alarm');
            $this->assertFalse($alarm['info']);
            $this->assertSame('alert', $alarm['role'], 'a screen reader is interrupted by it');
            $this->assertSame('assertive', $alarm['live']);
            // The owner's reopening of 02.11: the red is the FILL, not a tint. White on #8a1c1c is 9.28:1.
            $this->assertSame('rgb(255, 255, 255)', $alarm['ink']);
            $this->assertSame('rgb(138, 28, 28)', $alarm['paper'], 'filled, not the pale pink he did not stop at');
            $this->assertSame('700', $alarm['weight']);
            $this->assertSame('16px', $alarm['size'], 'bigger than the note it used to be');
            $this->assertStringContainsString('svg', (string) $alarm['sign'], 'the sign of attention stands in front of it');
            $this->assertTrue($alarm['inView'], 'and it is on the screen, not below it');
            // P-569 is untouched: the button still waits while the pair is wrong.
            $this->assertTrue($alarm['buttonOff'], 'the button is still dumb - it is simply no longer the only signal');
            $browser->screenshot('p594-alarm');

            // A correction: a pickup in the past, which the calculator moves to the nearest working day.
            $this->set($browser, '2020-01-02', '2020-01-06');
            $calm = $browser->driver->executeScript(self::READ)[0];

            $this->assertNotSame('', $calm['text']);
            $this->assertTrue($calm['info'], 'a courtesy is not an alarm');
            $this->assertFalse($calm['alert']);
            $this->assertSame('status', $calm['role'], 'it waits its turn instead of interrupting');
            $this->assertSame('polite', $calm['live']);
            $this->assertSame('rgb(38, 95, 44)', $calm['ink'], 'the sheet\'s own green');
            $this->assertNotSame($alarm['paper'], $calm['paper'], 'the two are told apart before a word is read');
            $this->assertSame('none', (string) $calm['sign'], 'a courtesy carries no sign of attention');
            // P-623: the calculator stands in the NARROW column of the owner's design now (about 420 px at
            // 1280), and there a two-line courtesy is taller than a one-line banner - this fixture's
            // courtesy measured 81 px against the alarm's 67. Height was a proxy; what P-594 actually asked
            // is that the two are told apart BEFORE a word is read, and that is the paper, the weight and
            // the sign, each of which is asserted above and below this line.
            $this->assertNotSame($alarm['sign'], $calm['sign'], 'the alarm carries a sign of attention and the courtesy does not');
            $this->assertNotSame($alarm['weight'], $calm['weight']);
            $browser->screenshot('p594-correction');

            // A good pair says nothing at all, and the node goes away rather than standing empty.
            $this->set($browser, '2031-03-04', '2031-03-07');
            $quiet = $browser->driver->executeScript(self::READ)[0];
            $this->assertTrue($quiet['hidden']);
            $this->assertFalse($quiet['alert']);
            $this->assertFalse($quiet['info']);
            $this->assertFalse((bool) $quiet['buttonOff'], 'and the button is alive again');
        });
    }

    /**
     * The one beat it gives as it appears, and the silence it keeps for a visitor who asked for no motion. Both are
     * read in the SAME breath as the event that starts them: an animation of 420 ms is over and gone by the time a
     * second script could ask, so `getAnimations()` is called in the handler's own turn.
     */
    public function test_the_alarm_beats_once_and_not_at_all_under_reduced_motion(): void
    {
        $count = <<<'JS'
            const set = (name, value) => {
                const el = document.querySelector(`[data-calculator] input[name="${name}"]`);
                el.value = value;
                el.dispatchEvent(new Event('input', {bubbles: true}));
                el.dispatchEvent(new Event('change', {bubbles: true}));
            };
            set('from', '2031-03-07');
            set('to', '2031-03-04');
            return [document.querySelector('[data-calculator-note]').getAnimations().length];
        JS;

        $this->browse(function (Browser $browser) use ($count) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p594-tent/')->pause(300);
            // At least one: the fixture dispatches `input` AND `change` for the same field, as a browser does, so the
            // handler runs twice and the beat is restarted - which is the point of starting it from the script
            // rather than from a class (a class already on the node starts nothing).
            $this->assertGreaterThanOrEqual(1, $browser->driver->executeScript($count)[0], 'it beats as it appears');

            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Emulation.setEmulatedMedia',
                'params' => ['features' => [['name' => 'prefers-reduced-motion', 'value' => 'reduce']]],
            ]);
            $browser->visit($this->origin().'/product/p594-tent/')->pause(300);
            $this->assertSame(0, $browser->driver->executeScript($count)[0], 'and not at all when no motion was asked for');

            // The signal is then the fill and the sign alone, which is why they had to be enough on their own.
            $seen = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('rgb(138, 28, 28)', $seen['paper']);
            $this->assertStringContainsString('svg', (string) $seen['sign']);

            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Emulation.setEmulatedMedia', 'params' => ['features' => []],
            ]);
        });
    }

    /** An alarm below the fold is brought into the view: a colour cannot be seen if it is off the screen. */
    public function test_an_alarm_out_of_the_view_is_brought_into_it(): void
    {
        $this->browse(function (Browser $browser) {
            // A short window, so the note really is below the fold once the page is at the top.
            $this->viewport($browser, 1280, 400);
            $browser->visit($this->origin().'/product/p594-tent/')->pause(300);
            $browser->script('window.scrollTo(0, 0);');

            $before = $browser->driver->executeScript('return document.querySelector("[data-calculator-note]").getBoundingClientRect().top > window.innerHeight;')[0] ?? null;
            $this->set($browser, '2031-03-07', '2031-03-04');
            $browser->pause(700);
            $after = $browser->driver->executeScript(self::READ)[0];

            $this->assertTrue($after['alert']);
            $this->assertTrue($after['inView'], 'the alarm was scrolled into the view');
            $browser->screenshot('p594-alarm-scrolled');
        });
    }
}
