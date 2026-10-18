<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\StaticPage;
use App\Modules\Sites\Seo\Sitemap;
use App\Modules\Sites\Support\Hreflang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-364: a static page a manager saved in one language only. Production has none (the data holds no such page),
 * so the code that read the Ukrainian address of the set fell over on it - a Russian-only page answered 500.
 * The pages here are made by the test itself, in its own tree; none is created in the data.
 */
class OneLanguagePageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function onlyRussian(): void
    {
        $page = StaticPage::create(['is_published' => true, 'sort' => 0]);
        $page->translations()->create(['locale' => 'ru', 'slug' => 'tolko-po-russki/', 'name' => 'Только по-русски', 'title' => '', 'content' => '<p>text</p>']);
    }

    public function test_a_page_with_only_a_russian_translation_answers_200_and_names_only_russian(): void
    {
        $this->onlyRussian();
        $root = 'http://'.config('sites.prokat.host');

        $response = $this->get($this->at('/ru/tolko-po-russki/'))->assertOk();
        $html = $response->getContent();

        $this->assertSame(1, preg_match_all('~<link rel="alternate" hreflang="~', $html), 'exactly one hreflang link: the language that exists');
        $response->assertSee('<link rel="alternate" hreflang="ru" href="'.$root.'/ru/tolko-po-russki/">', false);
        $response->assertDontSee('hreflang="uk"', false);
        $response->assertDontSee('hreflang="x-default"', false);
        $response->assertSee('<link rel="canonical" href="'.$root.'/ru/tolko-po-russki/">', false);

        $this->get($this->at('/tolko-po-russki/'))->assertNotFound();
    }

    public function test_the_set_of_a_russian_only_page_is_not_given_a_default_taken_from_another_language(): void
    {
        $this->assertSame(
            ['ru' => 'https://x.test/ru/a/'],
            Hreflang::for(['ru' => '/ru/a/'], 'https://x.test'),
        );
    }

    public function test_the_sitemap_lists_the_russian_only_page_with_its_one_language(): void
    {
        $this->onlyRussian();

        $entry = collect(Sitemap::entries())->firstWhere('path', '/ru/tolko-po-russki/');

        $this->assertNotNull($entry);
        $this->assertSame(['ru' => '/ru/tolko-po-russki/'], $entry['alternates']);
    }

    public function test_a_pair_keeps_its_three_links(): void
    {
        $page = StaticPage::create(['is_published' => true, 'sort' => 0]);
        $page->translations()->create(['locale' => 'uk', 'slug' => 'para/', 'name' => 'Пара', 'title' => '', 'content' => '<p>t</p>']);
        $page->translations()->create(['locale' => 'ru', 'slug' => 'para-ru/', 'name' => 'Пара', 'title' => '', 'content' => '<p>t</p>']);

        $this->assertSame(3, preg_match_all('~<link rel="alternate" hreflang="~', $this->get($this->at('/para/'))->assertOk()->getContent()));
    }
}
