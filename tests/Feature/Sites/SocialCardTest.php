<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-337: the `og:` and `twitter:` tags, through real HTTP requests. The oracle is the production
 * theme (`head.html:71-102`, `:166-190`; ADR 0034), not the snapshot - it does not record them.
 * The product page prints five `og:` tags the theme does not: a named departure, see SocialCard.
 */
class SocialCardTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const ALWAYS = ['og:locale', 'og:site_name', 'og:locale:alternate', 'twitter:card', 'twitter:title', 'twitter:description'];

    /** @return list<array{string, string}> [key, content] in page order */
    private function cards(string $html): array
    {
        preg_match_all('~<meta (?:property|name)="((?:og|twitter):[a-z:_]+)" content="([^"]*)">~', $html, $m, PREG_SET_ORDER);

        return array_map(fn (array $row) => [$row[1], html_entity_decode($row[2])], $m);
    }

    /** @return list<string> */
    private function keys(string $html): array
    {
        $keys = array_column($this->cards($html), 0);
        sort($keys);

        return $keys;
    }

    private function value(string $html, string $key): ?string
    {
        foreach ($this->cards($html) as [$k, $v]) {
            if ($k === $key) {
                return $v;
            }
        }

        return null;
    }

    private function get200(string $path): string
    {
        return $this->get($this->at($path))->assertOk()->getContent();
    }

    private function photo(CatalogueProduct $product): void
    {
        CatalogueImage::create([
            'catalogue_product_id' => $product->id, 'path' => "catalogue/{$product->id}/tent.jpg", 'original_filename' => 'tent.jpg',
            'ext' => 'jpg', 'width' => 1000, 'height' => 500, 'sort' => 1,
        ]);
    }

    private function expected(array $names): array
    {
        sort($names);

        return $names;
    }

    private function titleOf(string $html): string
    {
        preg_match('~<title>(.*?)</title>~s', $html, $m);

        return html_entity_decode($m[1]);
    }

    private function metaDescriptionOf(string $html): string
    {
        preg_match('~<meta name="description" content="([^"]*)">~', $html, $m);

        return html_entity_decode($m[1] ?? '');
    }

    private function canonicalOf(string $html): string
    {
        preg_match('~<link rel="canonical" href="([^"]*)">~', $html, $m);

        return html_entity_decode($m[1]);
    }

    public function test_a_product_with_a_photo_prints_twelve_tags_five_of_them_the_named_departure(): void
    {
        $product = $this->product('tent-one', uk: 'Намет', ru: 'Палатка');
        $this->photo($product);

        $html = $this->get200('/product/tent-one/');

        $this->assertSame(
            $this->expected([...self::ALWAYS, 'twitter:image', 'og:title', 'og:description', 'og:url', 'og:type', 'og:image']),
            $this->keys($html),
            'twelve tags: the seven the theme prints on a product with a photo, plus five og: it does not (the named departure)',
        );
    }

    public function test_the_values_are_the_ones_the_page_already_prints(): void
    {
        $product = $this->product('tent-one', uk: 'Намет "Альфа"', ru: 'Палатка');
        $this->photo($product);

        $html = $this->get200('/product/tent-one/');

        $this->assertSame($this->titleOf($html), $this->value($html, 'og:title'));
        $this->assertSame($this->titleOf($html), $this->value($html, 'twitter:title'));
        $this->assertNotSame('', $this->metaDescriptionOf($html));
        $this->assertSame($this->metaDescriptionOf($html), $this->value($html, 'og:description'));
        $this->assertSame($this->metaDescriptionOf($html), $this->value($html, 'twitter:description'));
        $this->assertSame($this->canonicalOf($html), $this->value($html, 'og:url'));
        $this->assertSame('website', $this->value($html, 'og:type'));
        $this->assertSame('summary_large_image', $this->value($html, 'twitter:card'));
        $this->assertSame('Mandrivnyk', $this->value($html, 'og:site_name'));
        $this->assertSame($this->value($html, 'og:image'), $this->value($html, 'twitter:image'));
        $this->assertSame('http://'.config('sites.prokat.host').'/storage/catalogue/'.$product->id.'/tent-800.jpg', $this->value($html, 'og:image'));
    }

    public function test_a_product_without_a_photo_has_no_image_tag_at_all(): void
    {
        $this->product('tent-bare');

        $html = $this->get200('/product/tent-bare/');

        $this->assertSame($this->expected([...self::ALWAYS, 'og:title', 'og:description', 'og:url', 'og:type']), $this->keys($html));
        $this->assertNull($this->value($html, 'og:image'));
        $this->assertNull($this->value($html, 'twitter:image'));
        $this->assertStringNotContainsString('og:image', $html);
        $this->assertStringNotContainsString('content=""', $html);
    }

    public function test_each_language_has_its_own_locale_and_the_other_as_alternate(): void
    {
        $this->product('tent-one');

        $uk = $this->get200('/product/tent-one/');
        $ru = $this->get200('/ru/product/tent-one/');

        $this->assertSame('uk_UA', $this->value($uk, 'og:locale'));
        $this->assertSame('ru_RU', $this->value($uk, 'og:locale:alternate'));
        $this->assertSame('ru_RU', $this->value($ru, 'og:locale'));
        $this->assertSame('uk_UA', $this->value($ru, 'og:locale:alternate'));
        $this->assertSame(1, substr_count($ru, 'og:locale:alternate'));
        // The hreflang set the same page prints names the same two languages.
        $this->assertStringContainsString('hreflang="uk"', $ru);
        $this->assertStringContainsString('hreflang="ru"', $ru);
    }

    public function test_a_category_prints_title_and_image_but_neither_url_nor_type(): void
    {
        $category = $this->category('tents');
        CatalogueCategoryImage::create([
            'catalogue_category_id' => $category->id, 'path' => 'categories/tents.jpg', 'original_filename' => 'tents.jpg',
            'ext' => 'jpg', 'width' => 400, 'height' => 200, 'source' => 'original',
        ]);

        $html = $this->get200('/category/tents/');

        $this->assertSame($this->expected([...self::ALWAYS, 'twitter:image', 'og:title', 'og:description', 'og:image']), $this->keys($html));
        $this->assertSame($this->titleOf($html), $this->value($html, 'og:title'));
        $this->assertSame('http://'.config('sites.prokat.host').'/storage/categories/tents-400.jpg', $this->value($html, 'og:image'));
    }

    public function test_a_category_without_a_picture_prints_no_image_tag(): void
    {
        $this->category('tents');

        $this->assertSame($this->expected([...self::ALWAYS, 'og:title', 'og:description']), $this->keys($this->get200('/category/tents/')));
    }

    public function test_the_home_page_prints_the_theme_set_and_takes_its_description_from_the_page(): void
    {
        $html = $this->get200('/');

        $this->assertSame(
            $this->expected(['og:locale', 'og:site_name', 'og:locale:alternate', 'twitter:card', 'twitter:title', 'twitter:description', 'og:title', 'og:description', 'og:url', 'og:type']),
            $this->keys($html),
            'the logo fallback for the image is not reproduced: there is no logo file in public/',
        );
        preg_match('~<meta name="description" content="([^"]*)">~', $html, $m);
        $this->assertSame(html_entity_decode($m[1]), $this->value($html, 'og:description'));
        $this->assertSame($this->value($html, 'og:description'), $this->value($html, 'twitter:description'));
        $this->assertSame($this->canonicalOf($html), $this->value($html, 'og:url'));
        $this->assertSame($this->titleOf($html), $this->value($html, 'og:title'));
    }

    public function test_the_not_found_page_prints_only_what_the_theme_prints_everywhere(): void
    {
        $html = $this->get($this->at('/no-such-page/'))->assertNotFound()->getContent();

        $this->assertSame($this->expected(['og:locale', 'og:site_name', 'og:locale:alternate', 'twitter:card', 'twitter:title']), $this->keys($html));
    }
}
