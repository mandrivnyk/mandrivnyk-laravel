<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\ReadsJsonLd;
use Tests\TestCase;

/**
 * P-458: the trail a person sees above the title of a category and of a product. It is made from the same
 * list as the BreadcrumbList (CatalogueJsonLd::crumbs), and this file proves it on the printed page: the
 * visible links and the structured-data items are the same, link for link, and every link answers 200.
 * Every request is a real HTTP one.
 *
 * P-651 (the owner, 03.12): the page ITSELF is no longer printed among the visible crumbs - it had no link and
 * repeated the H1 one line below it. So the two lists are no longer identical, and that is the point of the
 * card: the visible trail is the BreadcrumbList WITHOUT its last item, and the BreadcrumbList itself still
 * carries every level, the page included. Both halves are asserted on every page here, because dropping the
 * crumb from the structured data too would cost the chain Google reads.
 */
class VisibleTrailTest extends TestCase
{
    use CreatesStorefrontRecords;
    use ReadsJsonLd;
    use RefreshDatabase;

    private function tree(): void
    {
        $top = $this->category('top', uk: 'Верх', ru: 'Верх ru');
        $middle = $this->category('middle', uk: 'Середина', ru: 'Середина ru');
        $middle->update(['parent_id' => $top->id]);
        $product = $this->product('crumbs', uk: 'Намет', ru: 'Палатка');
        $product->categories()->attach($middle->id);
        $product->update(['catalogue_category_id' => $middle->id]);
    }

    /** @return list<array{0: string, 1: string|null}> the visible trail: text and href, null for the page itself */
    private function visible(string $html): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//nav[contains(@class,"trail")]')->length, 'one trail on the page');
        $items = [];
        foreach ($xpath->query('//nav[contains(@class,"trail")]//li') as $li) {
            $link = $xpath->query('.//a', $li)->item(0);
            $items[] = [trim($li->textContent), $link?->getAttribute('href')];
        }

        return $items;
    }

    /** @return list<array{0: string, 1: string|null}> the BreadcrumbList of the same page, addresses cut to paths */
    private function structured(string $html): array
    {
        $root = 'http://'.config('sites.prokat.host');
        $list = $this->jsonLdObjects($this->jsonLdBlocks($html), 'BreadcrumbList')[0]['itemListElement'];

        return array_map(fn (array $item) => [$item['name'], isset($item['item']) ? substr($item['item'], strlen($root)) : null], $list);
    }

    /**
     * P-651: the two lists in one claim - the visible trail is the structured chain without its last item,
     * and nothing visible is a crumb without a link (that was the repeat of the H1).
     */
    private function assertTrail(string $html): void
    {
        $structured = $this->structured($html);
        $this->assertSame(array_slice($structured, 0, -1), $this->visible($html), 'visible = the BreadcrumbList minus the page itself');
        $this->assertNull(end($structured)[1], 'the last item of the structured chain is the page, and it carries no address');
        foreach ($this->visible($html) as [$name, $href]) {
            $this->assertNotNull($href, "a visible crumb is a link: {$name}");
        }
    }

    public function test_a_product_shows_the_chain_the_breadcrumb_list_carries_link_for_link(): void
    {
        $this->tree();
        $html = $this->get($this->at('/product/crumbs/'))->assertOk()->getContent();

        $this->assertSame([['Головна', '/'], ['Верх', '/category/top/'], ['Середина', '/category/middle/']], $this->visible($html));
        $this->assertSame([['Головна', '/'], ['Верх', '/category/top/'], ['Середина', '/category/middle/'], ['Намет', null]], $this->structured($html), 'the structured data keeps the page');
        $this->assertTrail($html);
    }

    public function test_a_category_shows_its_ancestors_and_itself_without_a_link(): void
    {
        $this->tree();
        $html = $this->get($this->at('/category/middle/'))->assertOk()->getContent();

        $this->assertSame([['Головна', '/'], ['Верх', '/category/top/']], $this->visible($html));
        $this->assertSame([['Головна', '/'], ['Верх', '/category/top/'], ['Середина', null]], $this->structured($html), 'the category itself is still in the structured data');
        $this->assertTrail($html);
    }

    public function test_a_top_level_category_has_home_and_itself(): void
    {
        $this->tree();
        $html = $this->get($this->at('/category/top/'))->assertOk()->getContent();

        $this->assertSame([['Головна', '/']], $this->visible($html));
        $this->assertSame([['Головна', '/'], ['Верх', null]], $this->structured($html));
        $this->assertTrail($html);
    }

    public function test_the_russian_page_has_the_russian_names_and_addresses(): void
    {
        $this->tree();
        $html = $this->get($this->at('/ru/product/crumbs/'))->assertOk()->getContent();

        $this->assertSame([['Главная', '/ru/'], ['Верх ru', '/ru/category/top/'], ['Середина ru', '/ru/category/middle/']], $this->visible($html));
        $this->assertSame([['Главная', '/ru/'], ['Верх ru', '/ru/category/top/'], ['Середина ru', '/ru/category/middle/'], ['Палатка', null]], $this->structured($html));
        $this->assertTrail($html);
    }

    public function test_every_link_of_the_trail_answers_200(): void
    {
        $this->tree();
        foreach (['/product/crumbs/', '/category/middle/', '/ru/product/crumbs/'] as $page) {
            $links = array_filter(array_column($this->visible($this->get($this->at($page))->getContent()), 1));
            $this->assertNotEmpty($links);
            foreach ($links as $href) {
                $this->get($this->at($href))->assertOk();
            }
        }
    }

    public function test_a_product_without_a_category_shows_home_and_itself(): void
    {
        $this->product('lonely', uk: 'Сам');
        $html = $this->get($this->at('/product/lonely/'))->assertOk()->getContent();

        $this->assertSame([['Головна', '/']], $this->visible($html), 'only home is left to show, and the H1 says the name');
        $this->assertSame([['Головна', '/'], ['Сам', null]], $this->structured($html));
        $this->assertTrail($html);
    }
}
