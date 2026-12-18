<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * P-680: the heavy screens of the panel, in German and in English, in a real Chrome.
 *
 * What only a browser says here: the PHP tests of this card read ONE screen each and they read the
 * server's HTML. This one walks the menu the owner walks - orders, issuance, suppliers, products,
 * clients - with a user whose row says `de`, and leaves a screenshot of every screen, because the
 * card's owner check is a walk, and a walk is what a screenshot shows.
 *
 * It asserts words, not the absence of Cyrillic: product names, client names and the captions of
 * order statuses are DATA, and data stays in the language it was typed in. Each screen therefore
 * names one word that was hardcoded Ukrainian before this card and must now be the chosen language's,
 * and the Ukrainian spelling of that same word, which must be gone.
 */
class AdminScreensSpeakTheChosenLanguageTest extends DuskTestCase
{
    /**
     * Screen, then the word per language. Spelled out on purpose: a test that asked `__()` for the
     * word would agree with any answer, a wrong one included.
     *
     * @return array<string, array{url: string, uk: string, de: string, en: string}>
     */
    private function screens(): array
    {
        return [
            'orders' => ['url' => OrderResource::getUrl('index'), 'uk' => 'Замовлення', 'de' => 'Bestellung', 'en' => 'Order'],
            'issuance' => ['url' => BookingIssuanceResource::getUrl('index'), 'uk' => 'Видача й повернення', 'de' => 'Ausgabe und Rückgabe', 'en' => 'Issue and return'],
            'suppliers' => ['url' => StockSyncSupplierResource::getUrl('index'), 'uk' => 'Постачальники', 'de' => 'Lieferanten', 'en' => 'Suppliers'],
            'products' => ['url' => CatalogueProductResource::getUrl('index'), 'uk' => 'Товари', 'de' => 'Produkte', 'en' => 'Products'],
            'clients' => ['url' => ClientResource::getUrl('index'), 'uk' => 'Клієнти', 'de' => 'Kunden', 'en' => 'Customers'],
            'journal' => ['url' => '/admin/journal', 'uk' => 'Журнал', 'de' => 'Journal', 'en' => 'Journal'],
            'how-it-is-built' => ['url' => '/admin/how-it-is-built', 'uk' => 'Як влаштований проєкт', 'de' => 'Wie das Projekt aufgebaut ist', 'en' => 'How the project is built'],
        ];
    }

    public function test_the_heavy_screens_are_german_for_a_german_user_and_english_for_an_english_one(): void
    {
        $user = User::factory()->fullAccess()->create();

        foreach (['de', 'en'] as $locale) {
            $user->forceFill(['locale' => $locale])->save();

            $this->browse(function (Browser $browser) use ($user, $locale) {
                $browser->resize(1400, 1000);
                $browser->loginAs($user);

                foreach ($this->screens() as $name => $screen) {
                    $browser->visit($screen['url']);
                    $browser->pause(900);

                    $browser->assertSourceHas('lang="'.$locale.'"');
                    $browser->assertSee($screen[$locale]);
                    $browser->assertDontSee($screen['uk']);
                    $browser->screenshot('p680-'.$locale.'-'.$name);
                }
            });
        }
    }
}
