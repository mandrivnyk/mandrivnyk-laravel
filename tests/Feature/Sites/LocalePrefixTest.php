<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Support\Hreflang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-304 / ADR 0009: Ukrainian with no prefix, Russian under `/ru/`, the slug shared.
 */
class LocalePrefixTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    public function test_the_same_product_answers_in_both_languages_with_each_languages_own_canonical(): void
    {
        $this->product('tent-a', uk: 'Намет А', ru: 'Палатка А');

        $uk = $this->get($this->at('/product/tent-a/'))->assertOk();
        $ru = $this->get($this->at('/ru/product/tent-a/'))->assertOk();

        // P-590 put the product's id on its heading (`data-product`, legacy's own hook for the guest lists), so
        // the heading is read with its attributes - and the hook is pinned here rather than passed over.
        $uk->assertSee('<html lang="uk">', false);
        $ru->assertSee('<html lang="ru">', false);
        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Намет А</h1>~u', $uk->getContent());
        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Палатка А</h1>~u', $ru->getContent());

        $root = 'http://'.config('sites.prokat.host');
        $uk->assertSee('<link rel="canonical" href="'.$root.'/product/tent-a/">', false);
        $ru->assertSee('<link rel="canonical" href="'.$root.'/ru/product/tent-a/">', false);

        foreach ([$uk, $ru] as $page) {
            $page->assertSee('<link rel="alternate" hreflang="uk" href="'.$root.'/product/tent-a/">', false)
                ->assertSee('<link rel="alternate" hreflang="ru" href="'.$root.'/ru/product/tent-a/">', false)
                ->assertSee('<link rel="alternate" hreflang="x-default" href="'.$root.'/product/tent-a/">', false);
        }
    }

    public function test_the_home_page_and_a_category_answer_in_both_languages(): void
    {
        $this->category('namioty', uk: 'Намети', ru: 'Палатки');

        $this->get($this->at('/'))->assertOk()->assertSee('<html lang="uk">', false);
        $this->get($this->at('/ru/'))->assertOk()->assertSee('<html lang="ru">', false)->assertSee('Туристический прокат');
        $this->get($this->at('/category/namioty/'))->assertOk()->assertSee('<h1>Намети</h1>', false);
        $this->get($this->at('/ru/category/namioty/'))->assertOk()->assertSee('<h1>Палатки</h1>', false);
    }

    public function test_the_language_comes_from_the_prefix_and_not_from_the_browser(): void
    {
        $this->get($this->at('/'), ['Accept-Language' => 'ru-RU,ru;q=0.9'])->assertSee('<html lang="uk">', false);
        $this->get($this->at('/ru/'), ['Accept-Language' => 'uk'])->assertSee('<html lang="ru">', false);
    }

    public function test_a_record_with_no_translation_in_the_asked_language_still_answers_in_the_other_name(): void
    {
        $product = $this->product('tent-b');
        $product->translations()->where('locale', 'uk')->delete();

        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Товар ru tent-b</h1>~u', $this->get($this->at('/product/tent-b/'))->assertOk()->getContent());
    }

    public function test_the_three_pages_without_hreflang_get_none_and_every_other_page_gets_all_three(): void
    {
        // The list is not taken on trust: it must be exactly the 200-pages of the production snapshot that print none.
        $snapshot = Snapshot::fromJson((string) file_get_contents(base_path('docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json')));
        $without = [];
        foreach ($snapshot->pages as $page) {
            if ($page->status === 200 && $page->hreflang === []) {
                $without[] = substr($page->url, strlen('https://prokat.mandrivnyk.kiev.ua'));
            }
        }
        sort($without);
        $listed = Hreflang::OMITTED_ON;
        sort($listed);
        $this->assertCount(3, $without);
        $this->assertSame($without, $listed);

        foreach (Hreflang::OMITTED_ON as $path) {
            $this->assertNull(Hreflang::for(['uk' => $path, 'ru' => '/ru'.$path], 'https://x.test'), $path);
        }

        $set = Hreflang::for(['uk' => '/faq/', 'ru' => '/ru/faq/'], 'https://x.test');
        $this->assertSame(['uk', 'ru', 'x-default'], array_keys($set));
        $this->assertSame('https://x.test/faq/', $set['x-default']);
    }

    public function test_the_old_ua_prefix_goes_to_the_root_form_and_ua_without_the_slash_in_one_hop(): void
    {
        $this->get($this->at('/ua/'))->assertStatus(301)->assertRedirect($this->at('/'));
        $this->get($this->at('/ua/faq/'))->assertStatus(301)->assertRedirect($this->at('/faq/'));
        $this->get($this->at('/ua/category/a-b/?page=2'))->assertStatus(301)->assertRedirect($this->at('/category/a-b/?page=2'));
        $this->get($this->at('/ua'))->assertStatus(301)->assertRedirect($this->at('/'));
    }

    public function test_an_unknown_address_is_a_404_page_in_the_frame_with_no_canonical_and_noindex(): void
    {
        $response = $this->get($this->at('/seo-baseline-check-nonexistent-page/'))->assertStatus(404);

        $response->assertSee('<meta name="robots" content="noindex">', false)
            ->assertSee('<header>', false)->assertSee('<footer>', false)
            ->assertDontSee('rel="canonical"', false)->assertDontSee('rel="alternate"', false);
    }

    public function test_other_hosts_are_not_the_storefront(): void
    {
        $this->get('http://elsewhere.test/category/namioty/')->assertStatus(404);
        $this->get('http://elsewhere.test/')->assertOk()->assertDontSee('<h1>Туристичний', false);
    }
}
