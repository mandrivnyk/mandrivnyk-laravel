<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-345: the old catalogue addresses that production answers with a 301 from PHP, not from
 * `.htaccess` - the plugin `prokat` (`shopProkat.plugin.php`, `shopProkatLegacyRedirect.class.php`):
 * the tag and brand archives (25 + 8 values), the hidden products, the two closed categories.
 *
 * The expected pairs are typed from the legacy class and the legacy dump (the real tag names and
 * brand values), NOT derived from the code under test. Every address is checked in both languages,
 * and every redirect is followed to a 200.
 */
class RetiredCatalogueAddressesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** real tag name (legacy dump, 2026-10-18) => category */
    private const TAGS = [
        'лыжи беговые на прокат' => 'prokat-begovykh-lyzh-Kiev',
        'покат беговых лыж в Киеве' => 'prokat-begovykh-lyzh-Kiev',
        'аренда беговых лыж' => 'prokat-begovykh-lyzh-Kiev',
        'снаряжение для альпинизма на прокат' => 'prokat-alpinistskogo-snaryazheniya-Kiev',
        'прокат снаряжения для альпинизма' => 'prokat-alpinistskogo-snaryazheniya-Kiev',
        'казанок на прокат' => 'prokat-kotelkov-Kiev',
        'тент туристический' => 'prokat-tentov-Kiev',
        'тент от дождя' => 'prokat-tentov-Kiev',
        'прокат тентов Киев' => 'prokat-tentov-Kiev',
        'кошки для альпинизма на прокат' => 'prokat-koshek-Kiev',
        'аренда кошек Киев' => 'prokat-koshek-Kiev',
        'прокат легкой палатки Киев' => 'prokat-arenda-palatok-kiev',
        'палатки Tramp' => 'prokat-arenda-palatok-kiev',
        'прокат каремата Киев' => 'arenda-prokat-kovrikov-kiev',
        'прокат ковриков туристических' => 'arenda-prokat-kovrikov-kiev',
        'сумка-холодильник на прокат' => 'prokat-termosumok-kiev',
        'прокат мангала Киев' => 'prokat-mangala-s-shampurami',
        'прокат каски для альпинизма' => 'prokat-shlemov-kasok',
        'рюкзаки Osprey на прокат' => 'arenda-prokat-ryukzakov-kiev',
        'рюкзак Osprey прокат' => 'arenda-prokat-ryukzakov-kiev',
        'зимний спальник на прокат' => 'arenda-zimnego-spalnika-Kiev',
        'рюкзак для переноски детей прокат' => 'ryukzaki-na-prokat-dlya-perenoski-detey',
        'прокат палаток и спальных мешков' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'прокат гамаш туристических' => 'prokat-bakhil',
        'рюкзак велоштаны на прокат' => 'prokat-veloryukzakov-kiev',
    ];

    /** real brand value (feature 2 of the legacy dump) => category; 7 names of legacy's `$brands`, 8 values */
    private const BRANDS = [
        'FJORD NANSEN (Польша)' => 'prokat-arenda-palatok-kiev',
        'Osprey' => 'arenda-prokat-ryukzakov-kiev',
        'Osprey (США)' => 'arenda-prokat-ryukzakov-kiev',
        'Turbat (Украина)' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Terra Incognita (Украина)' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Alprine Pro (Чехия)' => 'prokat-gornolyzhnogo-snaryazheniya-Kiev',
        'Mandrivnyk' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Tramp (Украина)' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
    ];

    private function categoriesOf(array ...$maps): void
    {
        foreach (array_unique(array_merge(...array_map('array_values', $maps))) as $slug) {
            $this->category($slug);
        }
    }

    private function segment(string $name): string
    {
        return str_replace('%20', '+', rawurlencode($name));
    }

    public function test_all_25_tags_answer_one_301_to_their_category_in_both_languages_and_it_answers_200(): void
    {
        $this->categoriesOf(self::TAGS);
        $checked = 0;

        foreach (self::TAGS as $name => $slug) {
            foreach (['' => 'uk', '/ru' => 'ru'] as $prefix => $lang) {
                $this->get($this->at($prefix.'/tag/'.$this->segment($name).'/'))->assertStatus(301)->assertRedirect($this->at($prefix.'/category/'.$slug.'/'));
                $this->get($this->at($prefix.'/category/'.$slug.'/'))->assertOk()->assertSee('<html lang="'.$lang.'"', false);
                $checked++;
            }
        }

        $this->assertSame(50, $checked);
    }

    public function test_all_8_brand_values_answer_one_301_to_their_category_in_both_languages_and_it_answers_200(): void
    {
        $this->categoriesOf(self::BRANDS);
        $checked = 0;

        foreach (self::BRANDS as $name => $slug) {
            foreach (['', '/ru'] as $prefix) {
                $this->get($this->at($prefix.'/brand/'.$this->segment($name).'/'))->assertStatus(301)->assertRedirect($this->at($prefix.'/category/'.$slug.'/'));
                $this->get($this->at($prefix.'/category/'.$slug.'/'))->assertOk();
                $checked++;
            }
        }

        $this->assertSame(16, $checked);
    }

    public function test_a_tag_is_matched_the_way_legacy_looks_it_up_case_folded_plus_as_space_and_nothing_else(): void
    {
        $this->categoriesOf(self::TAGS);
        $to = $this->at('/category/prokat-begovykh-lyzh-Kiev/');

        // `+` is a space and case is ignored (legacy: `name LIKE`, an `ai_ci` column).
        $this->get($this->at('/tag/%D0%BB%D1%8B%D0%B6%D0%B8+%D0%B1%D0%B5%D0%B3%D0%BE%D0%B2%D1%8B%D0%B5+%D0%BD%D0%B0+%D0%BF%D1%80%D0%BE%D0%BA%D0%B0%D1%82/'))->assertStatus(301)->assertRedirect($to);
        $this->get($this->at('/tag/'.rawurlencode('ЛЫЖИ БЕГОВЫЕ НА ПРОКАТ').'/'))->assertStatus(301)->assertRedirect($to);
        $this->get($this->at('/tag/'.rawurlencode('Аренда беговых лыж').'/'))->assertStatus(301)->assertRedirect($to);

        // Not a tag of the list: legacy finds no such tag and answers 404 before its handler runs.
        $this->get($this->at('/tag/'.rawurlencode('сумка холодильник на прокат').'/'))->assertNotFound();
        $this->get($this->at('/tag/'.rawurlencode('двухместная палатка на прокат').'/'))->assertNotFound();
        $this->get($this->at('/tag/'.rawurlencode('лыжи беговые на прокат ').'/'))->assertNotFound();
        $this->get($this->at('/ru/tag/nothing/'))->assertNotFound();
    }

    public function test_a_brand_needs_the_whole_value_not_its_stem(): void
    {
        $this->categoriesOf(self::BRANDS);

        // `tramp` is a key of legacy's map, but the value is `Tramp (Украина)`: `getValueId('tramp')` finds nothing, 404.
        $this->get($this->at('/brand/tramp/'))->assertNotFound();
        $this->get($this->at('/brand/'.rawurlencode('Tramp Lite (Украина)').'/'))->assertNotFound();
        $this->get($this->at('/brand/'.rawurlencode('Tatonka (Германия)').'/'))->assertNotFound();
        $this->get($this->at('/brand/'.$this->segment('fjord nansen (польша)').'/'))->assertStatus(301);
    }

    public function test_the_query_does_not_travel_and_a_category_that_is_not_active_is_not_a_target(): void
    {
        $this->category('prokat-begovykh-lyzh-Kiev');
        $this->get($this->at('/tag/'.$this->segment('лыжи беговые на прокат').'/?utm=x'))->assertStatus(301)->assertRedirect($this->at('/category/prokat-begovykh-lyzh-Kiev/'));

        CatalogueCategory::where('slug', 'prokat-begovykh-lyzh-Kiev')->update(['is_active' => false]);
        $this->get($this->at('/tag/'.$this->segment('лыжи беговые на прокат').'/'))->assertNotFound();
    }

    public function test_a_hidden_product_goes_to_its_own_category_in_the_language_asked_and_a_published_one_stays_a_page(): void
    {
        $category = $this->category('prokat-4-mestnih-palatok');
        $this->category('prokat-turisticheskogo-snaryazheniya-Kiev');
        $hidden = $this->product('prokat-palatki-zeta-4-mestnaya', published: false);
        $category->products()->syncWithoutDetaching([$hidden->id]);
        $hidden->update(['catalogue_category_id' => $category->id]);
        $this->product('live-one');

        $this->get($this->at('/product/prokat-palatki-zeta-4-mestnaya/'))->assertStatus(301)->assertRedirect($this->at('/category/prokat-4-mestnih-palatok/'));
        $this->get($this->at('/ru/product/prokat-palatki-zeta-4-mestnaya/'))->assertStatus(301)->assertRedirect($this->at('/ru/category/prokat-4-mestnih-palatok/'));
        // The query does not travel, as in legacy.
        $this->get($this->at('/product/prokat-palatki-zeta-4-mestnaya/?utm=x'))->assertStatus(301)->assertRedirect($this->at('/category/prokat-4-mestnih-palatok/'));
        $this->get($this->at('/product/live-one/'))->assertOk();
        $this->get($this->at('/product/never-existed/'))->assertNotFound();
    }

    public function test_a_hidden_product_without_an_active_category_goes_to_the_catalogue_root(): void
    {
        $this->category('prokat-turisticheskogo-snaryazheniya-Kiev');
        $off = $this->category('off-cat', active: false);
        $withoutCategory = $this->product('snegostupy-tsl-305-na-prokat', published: false);
        $inInactive = $this->product('in-inactive', published: false);
        $off->products()->syncWithoutDetaching([$inInactive->id]);
        $inInactive->update(['catalogue_category_id' => $off->id]);

        foreach (['snegostupy-tsl-305-na-prokat', 'in-inactive'] as $slug) {
            $this->get($this->at('/product/'.$slug.'/'))->assertStatus(301)->assertRedirect($this->at('/category/prokat-turisticheskogo-snaryazheniya-Kiev/'));
            $this->get($this->at('/ru/product/'.$slug.'/'))->assertStatus(301)->assertRedirect($this->at('/ru/category/prokat-turisticheskogo-snaryazheniya-Kiev/'));
        }

        // The root itself not active: legacy gives no address, the product is a 404 here.
        CatalogueCategory::where('slug', 'prokat-turisticheskogo-snaryazheniya-Kiev')->update(['is_active' => false]);
        $this->get($this->at('/product/snegostupy-tsl-305-na-prokat/'))->assertNotFound();
        $this->assertNotNull($withoutCategory);
    }

    public function test_the_two_closed_categories_as_production_keeps_them_inactive_answer_301_to_the_parent(): void
    {
        $skis = $this->category('prokat-gornolyzhnogo-snaryazheniya-Kiev');
        $climb = $this->category('prokat-alpinistskogo-snaryazheniya-Kiev');
        $this->category('arenda-odezhdy-dlya-lyzh-i-snouborda-Kiev', active: false)->update(['parent_id' => $skis->id]);
        $this->category('prokat-ledorubov-Kiev', active: false)->update(['parent_id' => $climb->id]);

        $this->get($this->at('/category/arenda-odezhdy-dlya-lyzh-i-snouborda-Kiev/'))->assertStatus(301)->assertRedirect($this->at('/category/prokat-gornolyzhnogo-snaryazheniya-Kiev/'));
        $this->get($this->at('/ru/category/prokat-ledorubov-Kiev/'))->assertStatus(301)->assertRedirect($this->at('/ru/category/prokat-alpinistskogo-snaryazheniya-Kiev/'));
        $this->get($this->at('/ru/category/prokat-gornolyzhnogo-snaryazheniya-Kiev/'))->assertOk();

        // Another inactive category is a plain 404; a closed one under an inactive parent has nowhere to go.
        $this->category('some-off', active: false)->update(['parent_id' => $skis->id]);
        $this->get($this->at('/category/some-off/'))->assertNotFound();
        $climb->update(['is_active' => false]);
        $this->get($this->at('/category/prokat-ledorubov-Kiev/'))->assertNotFound();
    }

    public function test_a_page_past_the_end_goes_to_the_first_page_and_page_zero_or_text_is_page_one(): void
    {
        config(['sites.prokat.per_page' => 2]);
        $category = $this->category('big');
        foreach (range(1, 5) as $n) {
            $category->products()->attach($this->product("p{$n}")->id);
        }
        // 5 products, 2 per page: three pages.

        $this->get($this->at('/category/big/?page=3'))->assertOk();
        $this->get($this->at('/category/big/?page=4'))->assertStatus(301)->assertRedirect($this->at('/category/big/'));
        $this->get($this->at('/ru/category/big/?page=99&sort=price'))->assertStatus(301)->assertRedirect($this->at('/ru/category/big/?sort=price'));
        $this->get($this->at('/category/big/?page=0'))->assertOk();
        $this->get($this->at('/category/big/?page=abc'))->assertOk();
    }

    /** @param list<CatalogueProduct> $products */
    private function tagOf(?string $uk, ?string $ru, array $products): void
    {
        $tag = CatalogueTag::create([]);
        foreach (['uk' => $uk, 'ru' => $ru] as $locale => $name) {
            if ($name !== null) {
                $tag->translations()->create(['locale' => $locale, 'name' => $name]);
            }
        }
        $tag->products()->attach(array_map(fn ($p) => $p->id, $products));
    }

    public function test_a_tag_of_the_list_goes_to_its_category_and_a_tag_off_the_list_is_the_page_of_p344_in_both_languages(): void
    {
        $this->category('prokat-tentov-Kiev');
        $product = $this->product('a-tent');
        $this->tagOf('Тент від дощу', 'тент от дождя', [$product]);   // in the list (ru name)
        $this->tagOf('намети', 'палатки', [$product]);               // not in the list

        // The old Russian name goes to the category, under either language's prefix.
        $this->get($this->at('/ru/tag/'.rawurlencode('тент от дождя').'/'))->assertStatus(301)->assertRedirect($this->at('/ru/category/prokat-tentov-Kiev/'));
        $this->get($this->at('/tag/'.rawurlencode('тент от дождя').'/'))->assertStatus(301)->assertRedirect($this->at('/category/prokat-tentov-Kiev/'));

        // A tag off the list stays the page, 200, in both languages.
        $this->get($this->at('/tag/'.rawurlencode('намети').'/'))->assertOk()->assertSee('a-tent', false);
        $this->get($this->at('/ru/tag/'.rawurlencode('палатки').'/'))->assertOk()->assertSee('a-tent', false);
        // The Ukrainian name of the listed tag is not listed: the page.
        $this->get($this->at('/tag/'.rawurlencode('Тент від дощу').'/'))->assertOk();

        // The target not active: legacy gives no address and the archive renders.
        CatalogueCategory::where('slug', 'prokat-tentov-Kiev')->update(['is_active' => false]);
        $this->get($this->at('/ru/tag/'.rawurlencode('тент от дождя').'/'))->assertOk();
    }
}
