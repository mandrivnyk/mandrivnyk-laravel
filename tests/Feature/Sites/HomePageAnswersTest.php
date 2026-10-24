<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * P-332: the four answers the home page owed. One test group per answer, so that each can fail alone.
 */
class HomePageAnswersTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: list<string>, 2: list<string>}> */
    public static function services(): array
    {
        return [
            'uk' => ['/', [
                'Правила прокату', 'Ціле, чисте, сухе', 'Способи оплати', 'Готівкою, на картку',
                'Часті питання', 'Як працює прокат? Які способи оплати? Правила повернення?', 'Всі відповіді',
            ], ['/pravila-prokatu-ta-kompensatsya/', '/dostavka-ta-oplata/', '/faq/']],
            'ru' => ['/ru/', [
                'Правила проката', 'Целое, чистое, сухое', 'Способы оплаты', 'Наличкой, на карту',
                'Частые вопросы', 'Как работает прокат? Какие способы оплаты? Правила возврата?', 'Все ответы',
            ], ['/ru/pravila-prokata-i-kompensatsiya/', '/ru/dostavka-i-oplata/', '/ru/faq/']],
        ];
    }

    #[DataProvider('services')]
    public function test_the_three_service_blocks_carry_their_six_texts_and_links(string $path, array $texts, array $links): void
    {
        $html = $this->get($this->at($path))->assertOk()->getContent();
        $blocks = substr($html, strpos($html, 'home-services'), strpos($html, 'home-intents') - strpos($html, 'home-services'));

        $this->assertSame(3, substr_count($blocks, '<figure'));
        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $blocks);
        }
        $positions = array_map(fn (string $link) => strpos($blocks, 'href="'.$link.'"'), $links);
        $this->assertNotContains(false, $positions, 'each block leads where production leads');
        $this->assertSame($positions, collect($positions)->sort()->values()->all(), 'rules, payment, FAQ - in this order');
    }

    public function test_the_ukrainian_page_has_no_russian_words_in_the_blocks_and_takes_the_template_over_the_locale_file(): void
    {
        $html = $this->get($this->at('/'))->getContent();
        $blocks = substr($html, strpos($html, 'home-services'), strpos($html, 'home-intents') - strpos($html, 'home-services'));

        $this->assertSame(0, preg_match('~[ыэъё]~u', strip_tags($blocks)), 'no Russian letters in the Ukrainian blocks');
        // theme.xml <locales> says "на карту"; home.html assigns "на картку" later, and production shows that.
        $this->assertStringNotContainsString('на карту', $blocks);
    }

    public function test_bestsellers_is_a_deliberate_gap_with_no_ukrainian_heading_and_no_russian_one_in_the_ukrainian_file(): void
    {
        $this->assertFalse(array_key_exists('bestsellers', (array) __('home.collections', [], 'uk')), 'the theme has no Ukrainian heading for it');
        $this->assertSame(0, preg_match('~[ыэъё]~u', implode(' ', (array) __('home.collections', [], 'uk'))), 'no Russian word among the Ukrainian headings');

        // Even if a set of that name appeared, the Ukrainian page does not print it under no (or a foreign) heading.
        $product = $this->product('bs-product');
        $set = CatalogueCollection::create(['legacy_id' => 'bestsellers', 'slug' => 'bestsellers', 'sort' => 0]);
        $set->entries()->create(['catalogue_product_id' => $product->id, 'sort' => 0, 'legacy_id' => 'bestsellers:x']);
        $this->assertStringNotContainsString('data-collection="bestsellers"', $this->get($this->at('/'))->getContent());
    }

    public function test_the_categories_follow_the_tree_order_then_sort_then_id_with_the_unplaced_ones_last(): void
    {
        $roots = [
            'c-unplaced' => [null, 0],
            'c-third' => [30, 0],
            'c-first' => [10, 9],
            'c-second' => [20, 1],
        ];
        foreach ($roots as $slug => [$order, $sort]) {
            $this->category($slug)->update(['tree_order' => $order, 'sort' => $sort]);
        }
        $parent = CatalogueCategory::where('slug', 'c-first')->first();
        foreach (['p-b' => 6, 'p-a' => 5] as $slug => $order) {
            $this->category($slug)->update(['parent_id' => $parent->id, 'show_on_homepage' => true, 'tree_order' => $order, 'sort' => $order === 5 ? 9 : 1]);
        }

        foreach (['/', '/ru/'] as $path) {
            preg_match_all('~/category/(c-[a-z]+)/~', $this->get($this->at($path))->getContent(), $found);
            $this->assertSame(['c-first', 'c-second', 'c-third', 'c-unplaced'], array_values(array_unique($found[1])), $path);
        }
        // P-451: the page's own block (<main>); the catalogue beside it lists these categories again, by design.
        preg_match('~<main>.*?</main>~s', $this->get($this->at('/'))->getContent(), $main);
        preg_match_all('~/category/(p-[a-z]+)/~', $main[0], $found);
        $this->assertSame(['p-a', 'p-b'], $found[1], 'popular: tree_order wins over sort');
    }

    public function test_the_importer_carries_left_key_into_tree_order(): void
    {
        $source = (new FakeLegacyCatalogueSource)
            ->addCategory(1, 0, 'Корінь', true, null, null, 93)
            ->addCategory(2, 1, 'Дитина', true, null, null, 94);
        (new CatalogueImporter($source))->import();

        $this->assertSame(93, CatalogueCategory::where('legacy_id', 1)->value('tree_order'));
        $this->assertSame(94, CatalogueCategory::where('legacy_id', 2)->value('tree_order'));

        // A later run with a moved category follows the source (it is an update, not a one-time fill).
        (new CatalogueImporter((new FakeLegacyCatalogueSource)->addCategory(1, 0, 'Корінь', true, null, null, 7)))->import();
        $this->assertSame(7, CatalogueCategory::where('legacy_id', 1)->value('tree_order'));
    }

    public function test_a_set_lists_its_products_by_entry_sort_then_entry_id_and_says_so_in_its_query(): void
    {
        $promo = CatalogueCollection::create(['legacy_id' => 'promo', 'slug' => 'promo', 'sort' => 0]);
        foreach (['s-a', 's-b', 's-c', 's-d'] as $i => $slug) {
            $product = $this->product($slug);
            // Entries 2 and 3 tie on sort 0; the last one is the lowest in sort.
            $promo->entries()->create(['catalogue_product_id' => $product->id, 'sort' => [5, 0, 0, 9][$i], 'legacy_id' => "promo:{$slug}"]);
        }

        DB::enableQueryLog();
        $html = $this->get($this->at('/'))->getContent();
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'catalogue_collection_products'));
        $this->assertTrue($queries->contains(fn ($q) => str_contains($q, 'order by `sort` asc, `id` asc')), 'the entries query names both fields');

        preg_match_all('~/product/(s-[a-z])/~', $html, $found);
        $this->assertSame(['s-b', 's-c', 's-a', 's-d'], array_values(array_unique($found[1])));
        $again = $this->get($this->at('/'))->getContent();
        preg_match_all('~/product/(s-[a-z])/~', $again, $second);
        $this->assertSame($found[1], $second[1], 'two requests, one sequence');
    }
}
