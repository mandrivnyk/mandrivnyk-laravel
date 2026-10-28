<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\StaticPage;
use App\Modules\Seo\Baseline\HtmlPageParser;
use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\SnapshotParity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-312: the static pages of the rental storefront. The slug is the language's own - `kontakti/`
 * and `contact/` are one page - and the addresses, canonical and hreflang are held against the
 * production snapshot (docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json), from which the pairs
 * below are also derived, not typed in by hand.
 */
class StaticPageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const SNAPSHOT = 'docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json';

    /** In the snapshot and on the site, but not in `shop_page`: pages of their own (see the card's report). */
    private const LANDINGS = ['prokat-sporyadzhennya-dlya-pokhodu', 'prokat-na-vykhidni', 'prokat-sporyadzhennya-dlya-grup'];

    /**
     * The hidden addresses (P-308 data, dev, 2026-10-17) that answer 404: the snapshot says nothing
     * of them. The fourth, `/ru/sposoby-oplaty/`, is a 301 since P-317 - legacy's .htaccess takes it
     * before PHP (RetiredPageAddressesTest).
     */
    private const HIDDEN = [
        '/sposobi-oplati/',
        '/kak-vzyat-naprokat-snaryazhenie-dlya-turizma-i-otdykha-na-prirode/', '/ru/kak-vzyat-naprokat-snaryazhenie-dlya-turizma-i-otdykha-na-prirode/',
    ];

    private Snapshot $snapshot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->snapshot = Snapshot::fromJson((string) file_get_contents(base_path(self::SNAPSHOT)));
    }

    private function page(string $uk, ?string $ru, string $content = '<p>text</p>', bool $published = true, ?string $ukName = null, ?string $ruName = null, string $title = ''): StaticPage
    {
        $page = StaticPage::create(['is_published' => $published, 'sort' => 0]);
        $page->translations()->create(['locale' => 'uk', 'slug' => $uk, 'name' => $ukName ?? "Сторінка {$uk}", 'title' => $title, 'content' => $content]);
        if ($ru !== null) {
            $page->translations()->create(['locale' => 'ru', 'slug' => $ru, 'name' => $ruName ?? "Страница {$ru}", 'title' => '', 'content' => $content]);
        }

        return $page;
    }

    /**
     * The snapshot's static pages: a Ukrainian address at the root with a Russian pair (or none) -
     * not the home page, the blog, the landings or the probe.
     *
     * @return list<array{uk: string, ru: ?string, name: string, ruName: ?string}> slugs written with their trailing slash, as stored
     */
    private function snapshotPages(): array
    {
        $pages = $this->snapshot->pagesByUrl();
        $found = [];
        foreach ($pages as $url => $record) {
            if ($record->status !== 200 || preg_match('~^https://[^/]+/([^/]+)/$~', $url, $m) !== 1) {
                continue;
            }
            $slug = $m[1];
            if (in_array($slug, ['ru', 'news', 'turistichniy-prokat-mandrivnyk'], true) || in_array($slug, self::LANDINGS, true)) {
                continue;
            }
            $ruUrl = $record->hreflang['ru'] ?? null;
            $ruRecord = $ruUrl === null ? null : ($pages[$ruUrl] ?? null);
            $found[] = [
                'uk' => $slug.'/',
                'ru' => $ruUrl === null ? null : basename(rtrim($ruUrl, '/')).'/',
                'name' => (string) $record->h1,
                'ruName' => $ruRecord?->h1,
            ];
        }

        return $found;
    }

    private function seedFromTheSnapshot(): void
    {
        foreach ($this->snapshotPages() as $p) {
            $this->page($p['uk'], $p['ru'], ukName: $p['name'], ruName: $p['ruName']);
        }
    }

    public function test_the_snapshot_holds_the_numbers_the_card_relies_on(): void
    {
        $pages = $this->snapshotPages();

        $this->assertCount(8, $pages, 'eight pages at the root: seven with a Russian pair, one - privacy-policy - without');
        $this->assertCount(7, array_filter($pages, fn ($p) => $p['ru'] !== null));
        $this->assertSame(['privacy-policy/'], array_values(array_map(fn ($p) => $p['uk'], array_filter($pages, fn ($p) => $p['ru'] === null))));
        // `faq/` has one slug in both languages; the other six pairs differ.
        $same = array_filter($pages, fn ($p) => $p['uk'] === $p['ru']);
        $this->assertSame(['faq/'], array_values(array_map(fn ($p) => $p['uk'], $same)));
        $this->assertCount(6, array_filter($pages, fn ($p) => $p['ru'] !== null && $p['uk'] !== $p['ru']), 'six of the seven pairs have different slugs');
    }

    public function test_every_published_page_opens_at_the_slug_of_its_own_language_fifteen_addresses(): void
    {
        $this->seedFromTheSnapshot();
        $pages = $this->snapshotPages();
        $opened = 0;

        foreach ($pages as $p) {
            $this->get($this->at('/'.$p['uk']))->assertOk()->assertSee('<h1>'.e($p['name']).'</h1>', false);
            $opened++;
            if ($p['ru'] !== null) {
                $this->get($this->at('/ru/'.$p['ru']))->assertOk()->assertSee('<h1>'.e($p['ruName']).'</h1>', false);
                $opened++;
            }
        }

        $this->assertSame(15, $opened);
    }

    public function test_a_russian_address_is_never_built_from_the_ukrainian_slug_and_the_other_way_round(): void
    {
        $this->seedFromTheSnapshot();
        $invented = 0;

        foreach ($this->snapshotPages() as $p) {
            if ($p['ru'] === null || $p['ru'] === $p['uk']) {
                continue;
            }
            // `kontakti/` is not a Russian slug and `contact/` is not a Ukrainian one: neither serves
            // the page. Since P-317 legacy's named rules send both to the right address (301), so
            // nothing is shown at the wrong one.
            $this->get($this->at('/ru/'.$p['uk']))->assertStatus(301);
            $this->get($this->at('/'.$p['ru']))->assertStatus(301);
            $invented += 2;
        }

        $this->assertSame(12, $invented, 'six pairs with different slugs, two wrong addresses each');
    }

    public function test_the_hreflang_of_a_pair_points_at_the_slug_of_the_other_language(): void
    {
        $this->page('kontakti/', 'contact/');
        $root = 'http://'.config('sites.prokat.host');

        foreach (['/kontakti/', '/ru/contact/'] as $path) {
            $this->get($this->at($path))
                ->assertSee('<link rel="alternate" hreflang="uk" href="'.$root.'/kontakti/">', false)
                ->assertSee('<link rel="alternate" hreflang="ru" href="'.$root.'/ru/contact/">', false)
                ->assertSee('<link rel="alternate" hreflang="x-default" href="'.$root.'/kontakti/">', false);
        }
        $this->get($this->at('/ru/contact/'))->assertSee('<link rel="canonical" href="'.$root.'/ru/contact/">', false);
        // The language switch of the Ukrainian page leads to the Russian slug.
        $this->get($this->at('/kontakti/'))->assertSee('href="'.$root.'/ru/contact/" hreflang="ru"', false);
    }

    public function test_the_page_without_a_russian_pair_prints_no_hreflang_and_has_no_russian_address(): void
    {
        $this->page('privacy-policy/', null);

        $response = $this->get($this->at('/privacy-policy/'))->assertOk();
        $response->assertDontSee('hreflang=', false);
        $response->assertSee('<link rel="canonical" href="http://'.config('sites.prokat.host').'/privacy-policy/">', false);
        // No link to a Russian version: there is none.
        $response->assertDontSee('/ru/privacy-policy/', false);

        $this->get($this->at('/ru/privacy-policy/'))->assertNotFound();
    }

    public function test_the_three_hidden_addresses_answer_404_and_so_does_a_published_slug_once_hidden(): void
    {
        $this->page('sposobi-oplati/', 'sposoby-oplaty/', published: false);
        $this->page('kak-vzyat-naprokat-snaryazhenie-dlya-turizma-i-otdykha-na-prirode/', 'kak-vzyat-naprokat-snaryazhenie-dlya-turizma-i-otdykha-na-prirode/', published: false);

        foreach (self::HIDDEN as $path) {
            $this->get($this->at($path))->assertNotFound()->assertSee('noindex', false);
        }

        $shown = $this->page('garantya/', 'garantiya/');
        $this->get($this->at('/garantya/'))->assertOk();
        $shown->update(['is_published' => false]);
        $this->get($this->at('/garantya/'))->assertNotFound();
        $this->get($this->at('/ru/garantiya/'))->assertNotFound();
    }

    public function test_the_snapshot_finds_no_difference_on_the_fifteen_pages_and_the_six_landings_and_leaves_none_unanswered(): void
    {
        $this->seedFromTheSnapshot();

        $statics = array_values(array_filter($this->snapshot->pages, function ($record) {
            if (preg_match('~^https://[^/]+/(?:ru/)?([^/]+)/$~', $record->url, $m) !== 1) {
                return false;
            }

            return ! in_array($m[1], ['category', 'product', 'ru', 'news', 'turistichniy-prokat-mandrivnyk', 'ua'], true) && $record->status === 200;
        }));
        $this->assertCount(21, $statics, '21 addresses: 15 pages and 6 landings');

        $root = 'http://'.config('sites.prokat.host');
        $fetch = function (string $path): array {
            $response = $this->get($this->at($path));

            return ['status' => $response->getStatusCode(), 'location' => $response->headers->get('Location'), 'body' => (string) $response->getContent()];
        };
        $result = (new SnapshotParity($fetch))->run(new Snapshot($this->snapshot->sourceUrl, $this->snapshot->capturedAt, null, $statics), $root);

        $this->assertSame([], $result->mismatches, 'status, canonical and hreflang agree with the snapshot');
        // P-321: the six landings, unanswered when this test was written (P-312), are served now.
        $this->assertSame(21, $result->checked);
        $this->assertSame([], $result->unanswered);
    }

    public function test_the_text_comes_out_exactly_as_stored(): void
    {
        $text = "<p>Київ, пр-т&nbsp;Перемоги, 5 &mdash; «Мандрівник»</p>\n<p><a href=\"/dostavka-ta-oplata/?a=1&amp;b=2\">Доставка</a> & ще <b>ʼ</b></p>\n\t<ul><li>раз</li></ul>\n";
        $this->page('kontakti/', 'contact/', content: $text);

        foreach (['/kontakti/', '/ru/contact/'] as $path) {
            $body = $this->get($this->at($path))->assertOk()->getContent();
            $this->assertStringContainsString('<div id="page">'.$text.'</div>', $body, "{$path} prints the stored bytes");
        }
    }

    public function test_an_inner_h1_becomes_an_h2_as_in_the_legacy_theme_and_the_name_is_the_only_h1(): void
    {
        $this->page('faq/', 'faq/', content: '<h1 class="x">Питання</h1><p>a</p>', ukName: 'Часті питання');

        $body = $this->get($this->at('/faq/'))->assertOk()->getContent();

        $this->assertStringContainsString('<h2 class="x">Питання</h2>', $body);
        $this->assertSame(1, substr_count($body, '<h1'));
        // One slug in both languages: two addresses, two canonicals.
        $this->get($this->at('/ru/faq/'))->assertOk()->assertSee('href="http://'.config('sites.prokat.host').'/ru/faq/"', false);
    }

    public function test_the_title_is_the_pages_own_or_the_page_mask_when_it_has_none(): void
    {
        $this->page('a/', null, ukName: 'Назва А', title: 'Заголовок А');
        $this->page('b/', null, ukName: 'Назва Б');

        $this->get($this->at('/a/'))->assertSee('<title>Заголовок А</title>', false);
        // P-346: no own title is the plugin's `page` mask, no longer the bare name (P-312).
        $this->get($this->at('/b/'))->assertSee('<title>Назва Б | Mandrivnyk</title>', false);
    }

    public function test_the_title_and_description_of_the_fifteen_pages_are_the_snapshots_character_for_character(): void
    {
        foreach ($this->snapshotPages() as $p) {
            $this->page($p['uk'], $p['ru'], ukName: $p['name'], ruName: $p['ruName']);
        }

        $parser = new HtmlPageParser;
        $compared = 0;
        foreach ($this->snapshotPages() as $p) {
            foreach (array_filter(['/'.$p['uk'], $p['ru'] === null ? null : '/ru/'.$p['ru']]) as $path) {
                // /faq/ is left out on purpose: it is the one page with a title and a description of its own
                // (legacy shop_page 19), so the only source of its expected text is the snapshot itself - writing
                // it into the database from the snapshot and comparing it back would prove nothing (P-347). The
                // parity command (sites:snapshot:parity) compares it against the real data. /ru/faq/ has no
                // own text and is still compared: name -> mask -> snapshot.
                if (in_array($path, ['/faq/'], true)) {
                    continue;
                }
                $got = $parser->parse((string) $this->get($this->at($path))->assertOk()->getContent());
                $expected = $this->snapshot->pagesByUrl()['https://prokat.mandrivnyk.kiev.ua'.$path];
                $this->assertSame($expected->title, $got['title'], $path);
                $this->assertSame($expected->metaDescription, $got['meta_description'], $path);
                $compared++;
            }
        }
        $this->assertSame(14, $compared, 'fifteen addresses less /faq/');
    }

    public function test_another_spelling_of_the_slug_is_a_301_to_the_stored_one_and_no_slash_is_a_301_too(): void
    {
        $this->page('kontakti/', 'contact/');

        $this->get($this->at('/Kontakti/?x=1'))->assertStatus(301)->assertRedirect($this->at('/kontakti/?x=1'));
        $this->get($this->at('/ru/CONTACT/'))->assertStatus(301)->assertRedirect($this->at('/ru/contact/'));
        $this->get($this->at('/kontakti'))->assertStatus(301)->assertRedirect($this->at('/kontakti/'));
    }

    public function test_a_page_does_not_swallow_the_names_that_belong_to_something_else(): void
    {
        // Even a page that took such a slug would not be reachable: the router never offers it.
        foreach (['ua', 'ru', 'admin'] as $slug) {
            $this->page($slug.'/', null, ukName: "ZZ-page-{$slug}");
        }

        $this->get($this->at('/ua/'))->assertStatus(301)->assertRedirect($this->at('/'));
        $this->get($this->at('/ru/'))->assertOk()->assertSee('<html lang="ru">', false);
        $this->assertStringNotContainsString('ZZ-page-ru', (string) $this->get($this->at('/ru/'))->getContent());
        // The admin's first segment is not a storefront page, whatever the data holds.
        $this->assertStringNotContainsString('ZZ-page-admin', (string) $this->get($this->at('/admin/'))->getContent());
    }
}
