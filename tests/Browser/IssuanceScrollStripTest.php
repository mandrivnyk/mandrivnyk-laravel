<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DuskTestCase;

/**
 * P-420. The issuance list has the most columns of the panel and on 1280 the eleventh ran past the edge with
 * nothing saying so. It was never cut: Filament wraps the table in `.fi-ta-content-ctn { overflow-x: auto }`,
 * so the columns could always be scrolled to - what was missing was the SIGN, because a desktop Chrome draws
 * an overlay scrollbar that stays invisible until the first movement.
 *
 * A stylesheet test can only read that the rule was written. Whether the browser then draws a strip is a fact
 * about the browser, and this is where it is asked: a classic scrollbar takes its own space, so the box becomes
 * taller than its content box, and `offsetHeight - clientHeight` is that strip. An overlay one takes none and
 * the difference stays 0 - which is exactly the state this card was opened about.
 *
 * The widths are printed, not asserted: where the table fits and where it starts to scroll is a property of
 * the data and the columns, and the card asks for them to be NAMED.
 */
class IssuanceScrollStripTest extends DuskTestCase
{
    /** @return array<string, array{int}> */
    public static function widths(): array
    {
        return ['1280 px' => [1280], '1440 px' => [1440], '1560 px' => [1560], '1600 px' => [1600], '1680 px' => [1680], '1920 px' => [1920]];
    }

    #[DataProvider('widths')]
    public function test_while_the_table_runs_past_the_edge_the_strip_takes_its_own_space(int $width): void
    {
        $user = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($user, $width) {
            $this->viewport($browser, $width, 900);
            $browser->loginAs($user)
                ->visit(BookingIssuanceResource::getUrl())
                ->waitFor('.fi-ta-content-ctn');

            [[$scrollWidth, $clientWidth, $strip, $columns, $viewport]] = $browser->script(<<<'JS'
                const box = document.querySelector('.fi-ta-content-ctn');
                return [
                    box.scrollWidth,
                    box.clientWidth,
                    box.offsetHeight - box.clientHeight,
                    box.querySelectorAll('.fi-ta-header-cell').length,
                    window.innerWidth,
                ];
            JS);

            $browser->screenshot("issuance-scroll-{$width}");

            $over = $scrollWidth - $clientWidth;
            fwrite(STDERR, sprintf(
                "\n[P-420] %d px: вміст %d, коробка %d, %s; смуга займає %d px; стовпців-заголовків %d\n",
                $viewport, $scrollWidth, $clientWidth,
                $over > 0 ? "за краєм {$over} px" : 'вміщається',
                $strip, $columns
            ));

            $this->assertSame($width, $viewport, 'вікно справді тієї ширини, про яку йдеться');
            $this->assertGreaterThan(0, $columns, 'таблиця з заголовками на екрані, інакше міряти нічого');

            if ($over <= 0) {
                return;
            }

            $this->assertGreaterThanOrEqual(10, $strip, sprintf(
                'на %d px таблиця йде за край на %d px, а смуга прокрутки не займає власного місця (%d px): '
                .'ознаки немає, і стовпці знову губляться мовчки (docs/tasks/P-420)',
                $viewport, $over, $strip
            ));
        });
    }
}
