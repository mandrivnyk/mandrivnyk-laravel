<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Seo\Baseline\HtmlPageParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-314: what a real request to a category or a product page prints in `<title>` and in the
 * description meta tag. The rules themselves are in `Tests\Unit\Sites\PageMetaTest`; here the
 * point is that the controller feeds them the right data: the page's own language, the own SEO
 * fields of that language only, and the two-day price of the tariff.
 */
class PageMetaPagesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @return array{title: ?string, meta_description: ?string} */
    private function meta(string $path): array
    {
        $parsed = (new HtmlPageParser)->parse($this->get($this->at($path))->assertOk()->getContent());

        return ['title' => $parsed['title'], 'meta_description' => $parsed['meta_description']];
    }

    private function tariff($product, array $prices): void
    {
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14]);
        foreach ($prices as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    public function test_a_category_with_its_own_title_prints_it_and_one_without_prints_the_mask(): void
    {
        $own = $this->category('own-category', uk: 'Намети', ru: 'Палатки');
        $own->translations()->where('locale', 'uk')->update([
            'seo_title' => 'Оренда наметів (палаток) у Києві — ціни за добу | Mandrivnyk',
            'seo_description' => 'Оренда туристичних наметів і палаток у Києві: моделі для походів, кемпінгу та Карпат. Ціни за добу, Weekend, доставка Новою поштою.',
        ]);
        $this->category('bare-category', uk: 'Рюкзаки', ru: 'Рюкзаки ru');

        $this->assertSame([
            'title' => 'Оренда наметів (палаток) у Києві — ціни за добу | Mandrivnyk',
            'meta_description' => 'Оренда туристичних наметів і палаток у Києві: моделі для походів, кемпінгу та Карпат. Ціни за добу, Weekend, доставка Новою поштою.',
        ], $this->meta('/category/own-category/'));

        $this->assertSame([
            'title' => 'Рюкзаки — оренда у Києві | Mandrivnyk',
            'meta_description' => 'Рюкзаки в оренду у Києві. Актуальні ціни за 1–14 днів, акція Weekend, доставка по Україні та онлайн-бронювання.',
        ], $this->meta('/category/bare-category/'));

        // The Russian page of the first category has no own value of its own language: mask, not the uk text.
        $this->assertSame('Палатки — аренда в Киеве | Mandrivnyk', $this->meta('/ru/category/own-category/')['title']);
    }

    public function test_a_product_takes_the_mask_and_the_price_of_its_two_day_tier(): void
    {
        $product = $this->product('tent-one', uk: 'Намет Alpha', ru: 'Палатка Alpha');
        $this->tariff($product, [1 => 300, 2 => 450, 3 => 600]);

        $this->assertSame([
            'title' => 'Намет Alpha у Києві | Mandrivnyk',
            'meta_description' => 'Оренда Намет Alpha. Акція Weekend — прокат з п’ятниці до понеділка за 450 грн. Бронюйте онлайн або телефоном.',
        ], $this->meta('/product/tent-one/'));

        $this->assertSame([
            'title' => 'Палатка Alpha в Киеве | Mandrivnyk',
            'meta_description' => 'Аренда Палатка Alpha. Акция Weekend — прокат с пятницы до понедельника за 450 грн. Бронируйте онлайн или по телефону.',
        ], $this->meta('/ru/product/tent-one/'));
    }

    public function test_the_price_is_whole_hryvnias_and_comes_from_the_tariff_not_from_the_text(): void
    {
        $product = $this->product('priced', uk: 'Намет Beta', ru: 'Палатка Beta');
        $this->tariff($product, [2 => '600.4000']);
        $this->assertStringContainsString('за 600 грн.', (string) $this->meta('/product/priced/')['meta_description']);

        $product->tariff->tiers()->where('day', 2)->update(['price' => '1250.00']);
        $this->assertStringContainsString('за 1250 грн.', (string) $this->meta('/product/priced/')['meta_description']);
    }

    public function test_a_tariff_without_a_two_day_tier_prints_zero_and_no_tariff_prints_no_price(): void
    {
        $zero = $this->product('zero-price', uk: 'Намет Gamma', ru: 'Палатка Gamma');
        $this->tariff($zero, [1 => 300, 3 => 600]);
        $this->product('no-tariff', uk: 'Намет Delta', ru: 'Палатка Delta');

        $this->assertStringContainsString('за 0 грн.', (string) $this->meta('/product/zero-price/')['meta_description']);
        $this->assertSame(
            'Намет Delta у Києві з доставкою по Україні. Актуальна ціна, замовлення онлайн або телефоном.',
            $this->meta('/product/no-tariff/')['meta_description'],
        );
    }

    public function test_a_russian_own_value_on_a_ukrainian_page_gives_way_to_the_mask(): void
    {
        $category = $this->category('winter', uk: 'Зимові спальники', ru: 'Зимние спальники');
        foreach (['uk', 'ru'] as $locale) {
            $category->translations()->where('locale', $locale)->update([
                'seo_title' => 'Аренда зимних спальников в Киеве для походов | Mandrivnyk',
                'seo_description' => 'Зимние спальники напрокат: сравнение по температуре комфорта и весу, паровая очистка после каждой аренды, цены за сутки.',
            ]);
        }

        $uk = $this->meta('/category/winter/');
        $this->assertSame('Зимові спальники — оренда у Києві | Mandrivnyk', $uk['title']);
        $this->assertStringStartsWith('Зимові спальники в оренду у Києві.', (string) $uk['meta_description']);

        $this->assertSame('Аренда зимних спальников в Киеве для походов | Mandrivnyk', $this->meta('/ru/category/winter/')['title']);
    }

    public function test_page_two_of_a_category_says_so_in_its_description(): void
    {
        config(['sites.prokat.per_page' => 1]);
        $category = $this->category('paged', uk: 'Чохли', ru: 'Чехлы');
        $category->update(['includes_subcategory_products' => true]);
        foreach (['a', 'b'] as $slug) {
            $category->products()->attach($this->product("paged-{$slug}")->id, ['sort' => 0]);
        }

        $this->assertStringEndsNotWith('Сторінка 2.', (string) $this->meta('/category/paged/')['meta_description']);
        $this->assertStringEndsWith(' — Сторінка 2.', (string) $this->meta('/category/paged/?page=2')['meta_description']);
        $this->assertStringEndsWith(' — Страница 2.', (string) $this->meta('/ru/category/paged/?page=2')['meta_description']);
    }
}
