<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderStatusLabel;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

/**
 * P-97: the admin speaks Ukrainian because the panel says so, not because
 * nothing else matched. app.locale stays en; the panel pins its own requests.
 */
class AdminLocaleTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function productList(): string
    {
        CatalogueProduct::create(['slug' => 'p97-product', 'is_rentable' => true, 'servicing_days' => 1]);

        return $this->actingAs($this->staff())->get(CatalogueProductResource::getUrl('index'))->assertOk()->getContent();
    }

    /** Text nodes plus the attributes a person reads; not Livewire's state, which has `tableColumns` in it. */
    private function whatTheEyeSees(string $html): string
    {
        $html = preg_replace('#<(script|style)\b.*?</\1>#su', '', $html);
        preg_match_all('/\b(?:aria-label|placeholder|title)="([^"]*)"/u', $html, $attributes);

        return html_entity_decode(strip_tags($html).' '.implode(' ', $attributes[1]), ENT_QUOTES);
    }

    public function test_the_product_list_has_no_english_filament_words_over_http(): void
    {
        $this->assertSame('en', config('app.locale'), 'the premise: the application default is still en');

        $html = $this->productList();
        $words = $this->whatTheEyeSees($html);

        // Filament's own words, in the language they are English in: none of them may reach the page.
        foreach (['Per page', 'Columns', 'Apply columns', 'Search', 'Reset', 'Toggle columns'] as $english) {
            $this->assertStringNotContainsString($english, $words, "'{$english}' is English Filament text on the product list");
        }
        // ...and their Ukrainian counterparts, taken from Filament's own uk files, are there.
        foreach (['на сторінку', 'Пошук', 'Стовпці'] as $ukrainian) {
            $this->assertStringContainsString($ukrainian, $words);
        }
        $this->assertSame('uk', App::getLocale());
        $this->assertStringContainsString('lang="uk"', $html);
    }

    public function test_order_status_captions_show_in_uk_with_no_fallback_even_when_the_app_says_en(): void
    {
        OrderStatusLabel::where('code', 'paid')->sole()->update(['name_uk' => 'Сплачено П97', 'name_ru' => 'Оплачено П97 ру']);
        $client = Client::create(['name' => 'Мова Клієнт', 'phone' => '+38 (050) 977-00-01', 'phone_key' => '509770001', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Paid, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        App::setLocale('en');

        $html = $this->actingAs($this->staff())->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();

        $this->assertStringContainsString('Сплачено П97', $html);
        $this->assertStringNotContainsString('Оплачено П97 ру', $html);
        $this->assertSame('uk', App::getLocale(), 'the request ran in uk, not in the en it started from');
    }

    /**
     * P-680: the panel's OWN words - not Filament's - now come from `lang/admin`, and this is the proof
     * that the translation reaches a screen rather than only the key files. The guard
     * `AdminStringsAreTranslatedTest` reads the three JSON files and says nothing about any page.
     *
     * Over HTTP `SetAdminLocale` pins the language from `users.locale`, so a user whose row says `en`
     * must get English labels where Ukrainian was hardcoded before this card - and no Ukrainian label
     * beside them. Product NAMES stay as they are: that is data, and data is not translated here.
     */
    public function test_a_screen_speaks_the_users_language_where_the_words_were_hardcoded_ukrainian(): void
    {
        $product = CatalogueProduct::create(['slug' => 'p680-product', 'is_rentable' => true, 'servicing_days' => 1]);

        $expected = [
            'en' => ['Article number', 'For rent', 'Category', 'Published on the site'],
            'de' => ['Artikelnummer', 'Zu vermieten', 'Kategorie', 'Auf der Website veröffentlicht'],
        ];

        foreach ($expected as $locale => $words) {
            $staff = $this->staff();
            $staff->forceFill(['locale' => $locale])->save();

            $html = $this->actingAs($staff)
                ->get(CatalogueProductResource::getUrl('edit', ['record' => $product]))
                ->assertOk()
                ->getContent();
            $seen = $this->whatTheEyeSees($html);

            $this->assertStringContainsString('lang="'.$locale.'"', $html);
            foreach ($words as $word) {
                $this->assertStringContainsString($word, $seen, "'{$word}' is missing from the product screen in {$locale}");
            }
            foreach (['Артикул', 'Здається в прокат', 'Опублікований на сайті'] as $ukrainian) {
                $this->assertStringNotContainsString($ukrainian, $seen, "'{$ukrainian}' is still Ukrainian on the product screen in {$locale}");
            }
        }

        // ...and the same screen in the default language is unchanged.
        $html = $this->actingAs($this->staff())->get(CatalogueProductResource::getUrl('edit', ['record' => $product]))->assertOk()->getContent();
        $this->assertStringContainsString('Артикул', $this->whatTheEyeSees($html));
    }

    public function test_the_storefront_locale_is_untouched(): void
    {
        $this->assertSame('en', App::getLocale());

        $this->get('/')->assertOk();

        $this->assertSame('en', App::getLocale(), 'a storefront request is not pinned to the admin language');
        $this->assertSame('en', config('app.locale'));
        $this->assertSame('en', config('app.fallback_locale'));
    }
}
