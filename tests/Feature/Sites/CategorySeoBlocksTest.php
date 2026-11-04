<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\CategorySeo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-335: the theme's text blocks of nine categories, bound by legacy_id. Every page goes through a real HTTP request.
 */
class CategorySeoBlocksTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** legacy_id => the title of the block that stands ahead of the list, Ukrainian and Russian. */
    private const INTRO = [
        63 => ['Оренда туристичного спорядження для вашої подорожі', 'Аренда туристического снаряжения для вашей поездки'],
        40 => ['Прокат наметів у Києві для походу, кемпінгу та Карпат', 'Прокат палаток в Киеве для похода, кемпинга и Карпат'],
        41 => ['Оренда туристичних рюкзаків у Києві', 'Аренда туристических рюкзаков в Киеве'],
        42 => ['Оренда спальників для походу та відпочинку', 'Аренда спальников для похода и отдыха'],
        59 => ['Оренда снігоступів для зимових походів і Карпат', 'Аренда снегоступов для зимних походов и Карпат'],
        61 => ['Прокат бігових лиж у Києві: комплект або лише лижі', 'Прокат беговых лыж в Киеве: комплект или только лыжи'],
        62 => ['Кішки для альпінізму й зимового трекінгу в оренду', 'Кошки для альпинизма и зимнего треккинга напрокат'],
        103 => ['Оренда зимових спальників для ночівлі в мороз', 'Аренда зимних спальников для ночёвки в мороз'],
        105 => ['Прокат зимових наметів (палаток) для снігу й вітру', 'Прокат зимних палаток для снега и ветра'],
    ];

    private function withLegacyId(string $slug, ?int $legacyId): CatalogueCategory
    {
        $category = $this->category($slug);
        $category->update(['legacy_id' => $legacyId]);

        return $category;
    }

    private function priced(CatalogueCategory $category, string $slug, array $tiers): void
    {
        $product = $this->product($slug);
        $category->products()->attach($product->id, ['sort' => 0]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 25, 'tier_count' => 14]);
        foreach ($tiers as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    public function test_each_of_the_nine_legacy_ids_shows_its_own_block_in_both_languages_and_no_other_one_does(): void
    {
        foreach (self::INTRO as $legacyId => [$uk, $ru]) {
            $this->withLegacyId("cat-{$legacyId}", $legacyId);
        }

        foreach (self::INTRO as $legacyId => [$uk, $ru]) {
            $ukHtml = html_entity_decode($this->get($this->at("/category/cat-{$legacyId}/"))->assertOk()->getContent());
            $ruHtml = html_entity_decode($this->get($this->at("/ru/category/cat-{$legacyId}/"))->assertOk()->getContent());
            $this->assertStringContainsString($uk, $ukHtml, "category {$legacyId}, uk");
            $this->assertStringContainsString($ru, $ruHtml, "category {$legacyId}, ru");
            foreach (self::INTRO as $other => [$otherUk, $otherRu]) {
                if ($other !== $legacyId) {
                    $this->assertStringNotContainsString($otherUk, $ukHtml, "category {$legacyId} must not carry the block of {$other}");
                    $this->assertStringNotContainsString($otherRu, $ruHtml, "category {$legacyId} must not carry the block of {$other}");
                }
            }
        }
    }

    public function test_the_binding_is_the_legacy_id_and_nothing_else(): void
    {
        // The slug of a block's category with another legacy id, and no legacy id at all: no block.
        $this->withLegacyId('prokat-arenda-palatok-kiev', 999);
        $this->withLegacyId('arenda-prokat-ryukzakov-kiev', null);
        // A name the theme never saw, with a legacy id it binds: the block.
        $this->withLegacyId('anything-at-all', 42);

        $tents = $this->get($this->at('/category/prokat-arenda-palatok-kiev/'))->assertOk()->getContent();
        $bags = $this->get($this->at('/category/arenda-prokat-ryukzakov-kiev/'))->assertOk()->getContent();
        $own = html_entity_decode($this->get($this->at('/category/anything-at-all/'))->assertOk()->getContent());

        $this->assertStringNotContainsString('seo-landing', $tents);
        $this->assertStringNotContainsString('seo-landing', $bags);
        $this->assertStringContainsString(self::INTRO[42][0], $own);
        $this->assertSame([40, 41, 42, 59, 61, 62, 63, 103, 105], collect(CategorySeo::categories())->sort()->values()->all());
    }

    public function test_the_blocks_are_for_the_first_page_only_and_stand_around_the_list(): void
    {
        $category = $this->withLegacyId('bags', 42);
        for ($i = 1; $i <= 31; $i++) {
            $this->priced($category, "bag-{$i}", [1 => 100, 2 => 150]);
        }

        $first = html_entity_decode($this->get($this->at('/category/bags/'))->assertOk()->getContent());
        $second = html_entity_decode($this->get($this->at('/category/bags/?page=2'))->assertOk()->getContent());

        $this->assertStringNotContainsString('seo-landing', $second);
        $intro = strpos($first, self::INTRO[42][0]);
        $list = strpos($first, 'id="product-list"');
        $support = strpos($first, 'Як вибрати спальник у прокат');
        $this->assertNotFalse($intro);
        $this->assertTrue($intro < $list && $list < $support, 'intro, then the list, then the advice');
        $this->assertStringContainsString('href="#product-list"', $first);
    }

    public function test_the_description_from_the_database_stays_beside_the_block(): void
    {
        $category = $this->withLegacyId('tents', 40);
        $category->translations()->where('locale', 'uk')->update(['description' => '<p>Опис із бази</p>']);
        $this->priced($category, 'tent', [1 => 100]);

        $html = html_entity_decode($this->get($this->at('/category/tents/'))->assertOk()->getContent());

        $this->assertStringContainsString('Опис із бази', $html);
        $this->assertStringContainsString(self::INTRO[40][0], $html);
    }

    public function test_the_hub_questions_of_tents_and_sleeping_bags_are_ukrainian_only_as_in_production(): void
    {
        $this->withLegacyId('tents', 40);
        $this->withLegacyId('bags', 42);

        $uk = html_entity_decode($this->get($this->at('/category/tents/'))->getContent());
        $ru = html_entity_decode($this->get($this->at('/ru/category/tents/'))->getContent());
        $ukBags = html_entity_decode($this->get($this->at('/category/bags/'))->getContent());
        $ruBags = html_entity_decode($this->get($this->at('/ru/category/bags/'))->getContent());

        $this->assertStringContainsString('Питання про оренду наметів', $uk);
        $this->assertStringContainsString('Питання про оренду спальників', $ukBags);
        $this->assertStringNotContainsString('Питання про оренду', $ru);
        $this->assertStringNotContainsString('Питання про оренду', $ruBags);
        $this->assertStringNotContainsString('Вопросы об аренде', $ru, 'production prints no Russian hub: none is made up');
    }

    public function test_the_gear_category_titles_its_subcategories_and_the_winter_one_carries_its_table_of_conditions(): void
    {
        $gear = $this->withLegacyId('gear', 63);
        $sub = $this->category('child');
        $sub->update(['parent_id' => $gear->id]);
        $crampons = $this->withLegacyId('crampons', 62);

        $this->assertStringContainsString('Оберіть категорію спорядження', html_entity_decode($this->get($this->at('/category/gear/'))->getContent()));
        $this->assertStringContainsString('Выберите категорию снаряжения', html_entity_decode($this->get($this->at('/ru/category/gear/'))->getContent()));
        $table = html_entity_decode($this->get($this->at('/category/crampons/'))->getContent());
        $this->assertStringContainsString('Кішки чи снігоступи: що потрібно на маршруті', $table);
        preg_match('~seo-hub__table--decision.*?</table>~s', $table, $decision);
        $this->assertSame(5, substr_count($decision[0], '<tr>'), 'the head row and four rows');
    }

    public function test_the_figures_come_from_the_tariffs_of_the_pages_products_and_vanish_with_them(): void
    {
        $snowshoes = $this->withLegacyId('snowshoes', 59);
        $this->priced($snowshoes, 'a', [1 => 120, 2 => 200]);
        $this->priced($snowshoes, 'b', [1 => 90, 2 => 160]);
        $bare = $this->withLegacyId('empty-snowshoes', 59);

        $uk = html_entity_decode($this->get($this->at('/category/snowshoes/'))->getContent());
        $ru = html_entity_decode($this->get($this->at('/ru/category/snowshoes/'))->getContent());
        $none = html_entity_decode($this->get($this->at('/category/empty-snowshoes/'))->getContent());

        $this->assertStringContainsString('Зараз у прокаті 2 моделі — від 90 грн за добу.', $uk);
        $this->assertStringContainsString('Сейчас в прокате 2 модели — от 90 грн в сутки.', $ru);
        $this->assertStringContainsString('Зараз на вихідні — від 160 грн, за одну добу — від 90 грн.', $uk);
        $this->assertStringContainsString('Сейчас на выходные — от 160 грн, за одни сутки — от 90 грн.', $ru);
        $this->assertStringNotContainsString('Зараз у прокаті', $none);
        $this->assertStringNotContainsString('Зараз на вихідні', $none);
        $this->assertStringContainsString('Оренда снігоступів для зимових походів і Карпат', $none, 'the block itself does not need a priced model');
    }

    public function test_the_questions_carry_the_phone_the_pickup_address_and_a_link_to_a_category_in_the_page_language(): void
    {
        $this->withLegacyId('crampons', 62);
        $this->withLegacyId('bags', 103);
        $uk = html_entity_decode($this->get($this->at('/category/bags/'))->getContent());
        $ru = html_entity_decode($this->get($this->at('/ru/category/bags/'))->getContent());

        $this->assertStringContainsString('<a href="tel:+380936624936">093-662-49-36</a>', $uk);
        $this->assertStringContainsString('Також можна забрати самостійно: м. Буча (самовивіз за домовленністю).', $uk);
        $this->assertStringContainsString('Также можно забрать самостоятельно: г. Буча (самовывоз по договоренности).', $ru);
        $this->assertStringContainsString('<a href="/category/arenda-prokat-kovrikov-kiev/">Килимки</a>', $uk);
        $this->assertStringContainsString('<a href="/ru/category/arenda-prokat-kovrikov-kiev/">Коврики</a>', $ru);
        $this->assertStringContainsString('Яка застава за спальник?', $uk);
        $this->assertStringContainsString('Какой залог за спальник?', $ru);

        config(['sites.landings.pickup' => false]);
        $this->assertStringNotContainsString('самовивіз', html_entity_decode($this->get($this->at('/category/bags/'))->getContent()));
    }

    public function test_the_advice_block_carries_the_phone_from_the_settings_and_its_five_links_in_the_page_language(): void
    {
        $this->withLegacyId('tents', 40);
        RentalShopSetting::fetch()->update(['phone' => 'тел. 050 111 22 33']);

        $uk = html_entity_decode($this->get($this->at('/category/tents/'))->getContent());
        $ru = html_entity_decode($this->get($this->at('/ru/category/tents/'))->getContent());

        $this->assertStringContainsString('<div class="seo-landing__contact">', $uk);
        // P-421: the header and the footer of every page carry the same telephone; what is counted here is
        // the page's OWN content. It is told apart by the SHAPE of the link and not by where it sits:
        // the frame writes `<a href="tel:…" class="sn-phone">`, the text writes a bare `<a href="tel:…">`.
        // P-620 (04.11) is why that matters here - the blocks below the list now stand beside the grid that
        // holds the side catalogue, at the full width of the page, so they are no longer inside `<main>`.
        $this->assertSame(2, substr_count($uk, '<a href="tel:+380501112233">050-111-22-33</a>'), 'the advice block and the booking question');
        $this->assertStringContainsString('<a href="/prokat-na-vykhidni/">Прокат на вихідні та 3–7 днів</a>', $uk);
        $this->assertStringContainsString('<a href="/ru/prokat-na-vykhodnye/">Прокат на выходные и 3–7 дней</a>', $ru);
        preg_match('~<nav class="seo-landing__links".*?</nav>~s', $ru, $nav);
        $this->assertSame(5, substr_count($nav[0], '<a href="/ru/'), 'five links, every one with the language prefix');
    }

    public function test_every_block_has_a_text_in_each_language_it_is_shown_in_and_the_russian_is_not_a_copy_of_the_ukrainian(): void
    {
        foreach (CategorySeo::BLOCKS as $legacyId => $blocks) {
            foreach ($blocks as [$slot, $key, $locales, $file]) {
                $this->assertContains($slot, ['before', 'below-list', 'after']);
                $this->assertStringStartsWith('seo-', $file);
                $texts = [];
                foreach ($locales as $locale) {
                    $data = trans("category_seo.{$key}", [], $locale);
                    $this->assertIsArray($data, "{$key} in {$locale}");
                    $texts[$locale] = json_encode($data, JSON_UNESCAPED_UNICODE);
                }
                if (count($texts) === 2) {
                    $this->assertNotSame($texts['uk'], $texts['ru'], "{$key}: the Russian is a copy of the Ukrainian");
                    $this->assertNotSame(
                        trans("category_seo.{$key}.title", [], 'uk'),
                        trans("category_seo.{$key}.title", [], 'ru'),
                        "{$key}: same title in both languages",
                    );
                }
            }
        }
    }

    public function test_the_views_hold_no_word_of_the_texts(): void
    {
        foreach (['partials/category-seo.blade.php', 'category.blade.php'] as $view) {
            $source = (string) file_get_contents(resource_path("views/sites/prokat/{$view}"));
            $this->assertSame(0, preg_match('/[А-Яа-яІіЇїЄєҐґ]/u', preg_replace('/\{\{--.*?--\}\}/s', '', $source)), "{$view} holds Cyrillic outside a comment");
        }
    }
}
