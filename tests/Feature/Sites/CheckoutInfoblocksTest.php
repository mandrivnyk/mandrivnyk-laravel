<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Seo\OrganizationJsonLd;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-390: the delivery step says where the gear is collected and when it is handed over, and the town it names is
 * read from the address of the location `shop` - the one value, shared with the organisation's structured data.
 * Every request is a real HTTP request. What a browser then shows or hides (the stylesheet's `:has` rules) is NOT
 * walked here: the test holds that both blocks and the rules exist, not that the screen hides one.
 */
class CheckoutInfoblocksTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const PICKUP = [
        '' => ['м. Буча (самовивіз за домовленністю)', 'Заберіть спорядження в пункті самовивозу у вибраний робочий день.'],
        '/ru' => ['г. Буча (самовывоз по договоренности)', 'Заберите снаряжение в пункте самовывоза в выбранный рабочий день.'],
    ];

    private const DELIVERY = [
        '' => 'Спорядження можна отримати за день до початку строку прокату, а після походу у вас буде ще один день, щоб відправити його назад.',
        '/ru' => 'Снаряжение можно получить за день до начала срока проката, а после похода у вас будет ещё один день, чтобы отправить его обратно.',
    ];

    private const SUBTITLE = [
        '' => 'Виберіть дати отримання та повернення',
        '/ru' => 'Выберите даты получения и возврата',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product('ib-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
    }

    private function deliveryStep(string $prefix): string
    {
        $this->flushSession();
        $this->post($this->at($prefix.'/cart/add/'), ['product' => 'ib-tent', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])->assertRedirect();
        $this->post($this->at($prefix.'/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);

        return $this->get($this->at($prefix.'/checkout/delivery/'))->assertOk()->getContent();
    }

    private function block(string $html, string $way): string
    {
        $this->assertSame(1, preg_match('/<p class="checkout__note checkout__info" data-info="'.$way.'">(.*?)<\/p>/s', $html, $m), "no $way block");

        return trim(preg_replace('/\s+/', ' ', str_replace('<br>', ' ', $m[1])));
    }

    public function test_each_way_has_its_own_block_in_both_languages(): void
    {
        foreach (['', '/ru'] as $prefix) {
            $html = $this->deliveryStep($prefix);

            $this->assertSame(implode(' ', self::PICKUP[$prefix]), html_entity_decode($this->block($html, 'pickup'), ENT_QUOTES), "pickup $prefix");
            $this->assertSame(self::DELIVERY[$prefix], html_entity_decode($this->block($html, 'delivery'), ENT_QUOTES), "delivery $prefix");
        }
    }

    public function test_the_town_follows_the_address_of_the_shop_location(): void
    {
        Location::where('code', 'shop')->update(['address' => 'Ірпінь']);

        $uk = $this->deliveryStep('');
        $ru = $this->deliveryStep('/ru');

        $this->assertStringContainsString('м. Ірпінь (самовивіз за домовленністю)', $uk);
        $this->assertStringContainsString('г. Ірпінь (самовывоз по договоренности)', $ru);
        $this->assertStringNotContainsString('Буча', $uk.$ru);

        $json = OrganizationJsonLd::json('https://prokat.example');
        $this->assertStringContainsString('Ірпінь', $json);
        $this->assertStringNotContainsString('Буч', $json);
    }

    public function test_a_bare_name_and_a_russian_prefix_in_the_value_give_the_same_town(): void
    {
        foreach (['Буча', 'г. Буча', 'м. Буча', ' м.Буча '] as $typed) {
            Location::where('code', 'shop')->update(['address' => $typed]);

            $this->assertStringContainsString('м. Буча (самовивіз', $this->deliveryStep(''), $typed);
            $this->assertStringContainsString('г. Буча (самовывоз', $this->deliveryStep('/ru'), $typed);
        }
    }

    public function test_without_the_location_the_step_still_explains_the_ways_and_names_no_place(): void
    {
        Location::where('code', 'shop')->delete();

        $html = $this->deliveryStep('');

        $this->assertSame(self::PICKUP['']['1'], html_entity_decode($this->block($html, 'pickup'), ENT_QUOTES));
        $this->assertStringContainsString(self::DELIVERY[''], html_entity_decode($html, ENT_QUOTES));

        $data = OrganizationJsonLd::data('https://prokat.example');
        $this->assertArrayNotHasKey('addressLocality', $data['address']);
        $this->assertStringNotContainsString('у місті', $data['description']);
    }

    public function test_the_structured_data_still_names_the_town_it_named_before(): void
    {
        $data = OrganizationJsonLd::data('https://prokat.example');

        $this->assertSame(['@type', 'addressLocality', 'addressRegion', 'addressCountry'], array_keys($data['address']));
        $this->assertSame('Буча', $data['address']['addressLocality']);
        $this->assertSame(['Київ', 'Буча', 'Україна'], array_column($data['areaServed'], 'name'));
        $this->assertStringContainsString('самовивозом у місті Буча.', $data['description']);
    }

    public function test_the_calculator_subtitle_is_the_production_sentence_in_both_languages(): void
    {
        foreach (['', '/ru'] as $prefix) {
            $html = $this->get($this->at($prefix.'/product/ib-tent/'))->assertOk()->getContent();

            $this->assertStringContainsString('<p class="calculator__subtitle">'.self::SUBTITLE[$prefix].'</p>', $html, $prefix);
        }
    }

    public function test_the_stylesheet_hides_only_the_block_of_the_other_way(): void
    {
        $css = file_get_contents(base_path('public/css/storefront.css'));

        $this->assertStringContainsString('input[name="method"][value="pickup"]:checked) .checkout__info[data-info="delivery"] { display: none; }', $css);
        $this->assertStringContainsString('input[name="method"][value="nova_poshta"]:checked) .checkout__info[data-info="pickup"] { display: none; }', $css);
        $this->assertStringContainsString('input[name="method"][value="address"]:checked) .checkout__info[data-info="pickup"] { display: none; }', $css);
    }

    /**
     * P-398: every field stays in the markup, tied to its way; only the stylesheet's `:has` rules hide, so a browser
     * without `:has` shows them all. Read, not walked: the screen is CheckoutDeliveryBlocksTest.
     */
    public function test_every_field_stays_in_the_markup_and_only_has_rules_hide_it(): void
    {
        $html = $this->deliveryStep('');

        foreach (['city' => 'nova_poshta', 'branch-name' => 'nova_poshta', 'branch-address' => 'nova_poshta', 'address' => 'address'] as $id => $way) {
            $this->assertMatchesRegularExpression('/<p class="checkout__field" data-way="'.$way.'">\s*<label for="checkout-'.$id.'">/', $html, $id);
        }
        $this->assertStringNotContainsString('data-way="pickup"', $html);

        $rules = array_filter(explode("\n", file_get_contents(base_path('public/css/storefront.css'))), fn ($l) => str_contains($l, '.checkout__field[data-way'));
        $this->assertCount(3, $rules);
        foreach ($rules as $rule) {
            $this->assertMatchesRegularExpression('/^\.checkout__form:has\(input\[name="method"\]\[value="[a-z_]+"\]:checked\) \.checkout__field\[data-way(="[a-z_]+")?\] \{ display: none; \}$/', $rule);
        }
    }

    /**
     * P-402: the sentence over the fields stays in the markup, with its text, and is hidden by one `:has` rule only
     * (the pickup), so a browser without `:has` shows it, and there the fields are on the screen. Read, not walked.
     */
    public function test_the_caption_of_the_fields_stays_in_the_markup_and_only_a_has_rule_hides_it(): void
    {
        $html = $this->deliveryStep('');

        $this->assertStringContainsString('<p class="checkout__note" data-hint="fields">'.__('sites.checkout.delivery_hint', [], 'uk').'</p>', $html);

        $rules = array_filter(explode("\n", file_get_contents(base_path('public/css/storefront.css'))), fn ($l) => str_contains($l, '[data-hint'));
        $this->assertSame(['.checkout__form:has(input[name="method"][value="pickup"]:checked) .checkout__note[data-hint="fields"] { display: none; }'], array_values($rules));
    }

    public function test_the_texts_say_nothing_about_availability(): void
    {
        $forbidden = ['брон', 'наявн', 'зайнят', 'вільн', 'свободн', 'доступн', 'залишил', 'осталос', 'налич', 'занят', 'свобод', 'доступ', 'вільні', 'в наявності'];
        $texts = [];
        foreach (['uk', 'ru'] as $locale) {
            $texts[] = __('sites.checkout.pickup_place', ['town' => ''], $locale);
            $texts[] = __('sites.checkout.pickup_info', [], $locale);
            $texts[] = __('sites.checkout.delivery_info', [], $locale);
            $texts[] = __('sites.calculator.subtitle', [], $locale);
        }

        $this->assertCount(8, array_filter($texts));
        foreach ($texts as $text) {
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsString($word, mb_strtolower($text), $text);
            }
        }
    }

    public function test_no_literal_of_the_town_is_left_in_the_code_the_views_or_the_config(): void
    {
        $found = [];
        foreach ([app_path(), config_path(), resource_path()] as $dir) {
            foreach ((new Finder)->files()->in($dir) as $file) {
                if (preg_match('/Буч/u', $file->getContents())) {
                    $found[] = $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $found);
    }
}
