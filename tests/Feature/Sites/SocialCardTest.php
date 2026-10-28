<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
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
        preg_match_all('~<meta (?:property|name)="((?:og|twitter|product):[a-z:_]+)" content="([^"]*)">~', $html, $m, PREG_SET_ORDER);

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

        // P-448: og:title is the name of the thing, here the page's own name (the product has no plain one); twitter:title stays the <title>.
        $this->assertSame('Намет "Альфа"', $this->value($html, 'og:title'));
        $this->assertSame($this->titleOf($html), $this->value($html, 'twitter:title'));
        $this->assertNotSame('', $this->metaDescriptionOf($html));
        $this->assertSame($this->metaDescriptionOf($html), $this->value($html, 'og:description'));
        $this->assertSame($this->metaDescriptionOf($html), $this->value($html, 'twitter:description'));
        $this->assertSame($this->canonicalOf($html), $this->value($html, 'og:url'));
        $this->assertSame('og:product', $this->value($html, 'og:type'));
        $this->assertSame('summary_large_image', $this->value($html, 'twitter:card'));
        $this->assertSame('Mandrivnyk', $this->value($html, 'og:site_name'));
        $this->assertSame($this->value($html, 'og:image'), $this->value($html, 'twitter:image'));
        $this->assertSame('http://'.config('sites.prokat.host').'/storage/catalogue/'.$product->id.'/tent-800.jpg', $this->value($html, 'og:image'));
    }

    private function priced(string $slug, ?string $itemUk, ?string $itemRu, array $variants = [], ?string $video = null): CatalogueProduct
    {
        $product = $this->product($slug, uk: "Оренда {$slug} на прокат", ru: "Аренда {$slug} на прокат");
        $product->translations()->where('locale', 'uk')->update(['item_name' => $itemUk]);
        $product->translations()->where('locale', 'ru')->update(['item_name' => $itemRu]);
        $product->update(['video_url' => $video]);
        foreach ($variants as $sort => [$condition, $price]) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => $condition, 'price' => $price, 'is_available' => true, 'sort' => $sort]);
        }

        return $product;
    }

    public function test_og_title_is_the_name_of_the_thing_and_the_visible_names_do_not_move(): void
    {
        $this->priced('bag', 'Чохол на коліщатках', 'Чехол на колесиках');

        $uk = $this->get200('/product/bag/');
        $ru = $this->get200('/ru/product/bag/');

        $this->assertSame('Чохол на коліщатках', $this->value($uk, 'og:title'));
        $this->assertSame('Чехол на колесиках', $this->value($ru, 'og:title'));
        // What the page says stays rental: <title>, h1 and the twitter title.
        $this->assertStringContainsString('Оренда bag на прокат', $this->titleOf($uk));
        $this->assertStringContainsString('<h1', $uk);
        $this->assertMatchesRegularExpression('~<h1[^>]*>\s*Оренда bag на прокат\s*</h1>~u', $uk);
        $this->assertSame($this->titleOf($uk), $this->value($uk, 'twitter:title'));
        $this->assertNotSame($this->titleOf($uk), $this->value($uk, 'og:title'));
    }

    public function test_a_hand_written_meta_title_wins_and_a_uk_page_without_one_takes_the_ru_one(): void
    {
        $product = $this->priced('seo', 'Намет', 'Палатка');
        $product->translations()->where('locale', 'ru')->update(['seo_title' => 'Прокат палатки в Киеве | Mandrivnyk']);

        $this->assertSame('Прокат палатки в Киеве | Mandrivnyk', $this->value($this->get200('/ru/product/seo/'), 'og:title'));
        $this->assertSame('Прокат палатки в Киеве | Mandrivnyk', $this->value($this->get200('/product/seo/'), 'og:title'), 'production prints the ru title on the uk page');

        $product->translations()->where('locale', 'uk')->update(['seo_title' => 'Оренда намету | Mandrivnyk']);
        $this->assertSame('Оренда намету | Mandrivnyk', $this->value($this->get200('/product/seo/'), 'og:title'));

        $product->translations()->where('locale', 'ru')->update(['seo_title' => null]);
        $this->assertSame('Палатка', $this->value($this->get200('/ru/product/seo/'), 'og:title'), 'a ru page never takes the uk title');
    }

    public function test_a_product_without_a_plain_name_names_its_stand_in_the_page_name_not_the_title(): void
    {
        $this->priced('hand-made', null, null);

        $html = $this->get200('/product/hand-made/');

        $this->assertSame('Оренда hand-made на прокат', $this->value($html, 'og:title'), 'the plain name of the page, without the mask of <title>');
        $this->assertNotSame($this->titleOf($html), $this->value($html, 'og:title'));
    }

    public function test_a_language_without_a_plain_name_prints_the_other_one_as_production_does(): void
    {
        $this->priced('half', null, 'Чехол русский');

        $this->assertSame('Чехол русский', $this->value($this->get200('/product/half/'), 'og:title'));
    }

    public function test_the_price_is_the_used_one_in_whole_hryvnias_and_the_new_one_is_not_taken(): void
    {
        $this->priced('chekhol', 'Чохол', 'Чехол', [0 => ['used', '3600.00'], 1 => ['new', '5130.00']]);

        $html = $this->get200('/product/chekhol/');

        $this->assertSame('3600', $this->value($html, 'product:price:amount'));
        $this->assertSame('UAH', $this->value($html, 'product:price:currency'));
        $this->assertSame('og:product', $this->value($html, 'og:type'));
    }

    public function test_a_product_with_only_a_new_variant_prints_the_price_the_page_shows(): void
    {
        $this->priced('fresh', 'Новий', 'Новый', [0 => ['new', '789.00']]);

        $this->assertSame('789', $this->value($this->get200('/product/fresh/'), 'product:price:amount'));
    }

    public function test_a_product_without_a_price_prints_no_price_tag_at_all(): void
    {
        $this->priced('free', 'Без ціни', 'Без цены', [0 => ['new', null]]);

        $html = $this->get200('/product/free/');

        $this->assertNull($this->value($html, 'product:price:amount'));
        $this->assertNull($this->value($html, 'product:price:currency'), 'a currency with no amount says nothing');
        $this->assertSame('og:product', $this->value($html, 'og:type'));
    }

    public function test_the_video_is_printed_only_when_the_product_has_one(): void
    {
        $this->priced('with-video', 'А', 'А', video: 'https://www.youtube.com/watch?v=abc');
        $this->priced('no-video', 'Б', 'Б');

        $this->assertSame('https://www.youtube.com/watch?v=abc', $this->value($this->get200('/product/with-video/'), 'og:video'));
        $this->assertNull($this->value($this->get200('/product/no-video/'), 'og:video'));
    }

    public function test_the_other_pages_keep_their_type_and_get_no_product_tags(): void
    {
        $this->priced('chekhol', 'Чохол', 'Чехол', [0 => ['used', '3600.00']]);

        $home = $this->get200('/');

        $this->assertSame('website', $this->value($home, 'og:type'));
        $this->assertNull($this->value($home, 'product:price:amount'));
        $this->assertNull($this->value($home, 'og:video'));
    }

    public function test_a_product_without_a_photo_shares_the_stand_in_picture(): void
    {
        $this->product('tent-bare');

        $html = $this->get200('/product/tent-bare/');

        $this->assertSame($this->expected([...self::ALWAYS, 'twitter:image', 'og:title', 'og:description', 'og:url', 'og:type', 'og:image']), $this->keys($html));
        $this->assertSame($this->fallback(), $this->value($html, 'og:image'));
        $this->assertSame($this->fallback(), $this->value($html, 'twitter:image'));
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

    /**
     * P-350: production had five descriptions ending in the `\r\n` of an Enter pressed in the Webasyst admin. The edges
     * are trimmed once, in the layout, for the meta description and both social tags; a break inside the text stays.
     */
    public function test_a_description_is_printed_without_its_edges_and_with_its_inside_untouched(): void
    {
        $text = 'Оренда наметів у Києві: двомісні, чотиримісні та сімейні моделі.'."\r\n".'Ціни за добу, акція Weekend, доставка по Україні та онлайн-бронювання.';
        $category = $this->category('tents');
        $category->translations()->where('locale', 'uk')->update(['seo_description' => "\r\n  ".$text."\r\n"]);

        $html = $this->get200('/category/tents/');

        $this->assertSame($text, $this->metaDescriptionOf($html));
        $this->assertSame($text, $this->value($html, 'og:description'));
        $this->assertSame($text, $this->value($html, 'twitter:description'));
    }

    public function test_a_category_without_a_picture_shares_the_stand_in_picture(): void
    {
        $this->category('tents');

        $html = $this->get200('/category/tents/');

        $this->assertSame($this->expected([...self::ALWAYS, 'twitter:image', 'og:title', 'og:description', 'og:image']), $this->keys($html));
        $this->assertSame($this->fallback(), $this->value($html, 'og:image'));
        $this->assertSame($this->fallback(), $this->value($html, 'twitter:image'));
    }

    public function test_the_home_page_prints_the_theme_set_and_takes_its_description_from_the_page(): void
    {
        $html = $this->get200('/');

        $this->assertSame(
            $this->expected(['og:locale', 'og:site_name', 'og:locale:alternate', 'twitter:card', 'twitter:title', 'twitter:description', 'og:title', 'og:description', 'og:url', 'og:type', 'og:image', 'twitter:image']),
            $this->keys($html),
        );
        $this->assertSame($this->fallback(), $this->value($html, 'og:image'));
        $this->assertSame($this->fallback(), $this->value($html, 'twitter:image'));
        preg_match('~<meta name="description" content="([^"]*)">~', $html, $m);
        $this->assertSame(html_entity_decode($m[1]), $this->value($html, 'og:description'));
        $this->assertSame($this->value($html, 'og:description'), $this->value($html, 'twitter:description'));
        $this->assertSame($this->canonicalOf($html), $this->value($html, 'og:url'));
        $this->assertSame($this->titleOf($html), $this->value($html, 'og:title'));
    }

    public function test_the_not_found_page_prints_only_what_the_theme_prints_everywhere(): void
    {
        $html = $this->get($this->at('/no-such-page/'))->assertNotFound()->getContent();

        $this->assertSame($this->expected(['og:locale', 'og:site_name', 'og:locale:alternate', 'twitter:card', 'twitter:title', 'twitter:image']), $this->keys($html));
        $this->assertSame($this->fallback(), $this->value($html, 'twitter:image'));
    }

    private function fallback(): string
    {
        return 'http://'.config('sites.prokat.host').'/images/social-card.png';
    }

    public function test_the_stand_in_picture_is_a_real_file_of_the_size_a_large_card_asks_for(): void
    {
        $shared = (string) $this->value($this->get200('/'), 'twitter:image');
        $file = public_path(parse_url($shared, PHP_URL_PATH));

        $this->assertFileExists($file, 'the address the page prints leads to a file in public/');
        $size = getimagesize($file);
        $this->assertSame([1200, 630], [$size[0], $size[1]]);
    }

    public function test_a_category_picture_of_200_by_200_is_shared_as_the_original_not_the_160_derivative(): void
    {
        $category = $this->category('tents');
        CatalogueCategoryImage::create([
            'catalogue_category_id' => $category->id, 'path' => 'catalogue/categories/2/image_104.jpg', 'original_filename' => 'image_104.jpg',
            'ext' => 'jpg', 'width' => 200, 'height' => 200, 'source' => 'original',
        ]);

        $html = $this->get200('/category/tents/');

        $this->assertSame('http://'.config('sites.prokat.host').'/storage/catalogue/categories/2/image_104.jpg', $this->value($html, 'og:image'));
        $this->assertSame($this->value($html, 'og:image'), $this->value($html, 'twitter:image'));
    }

    public function test_a_narrower_category_picture_keeps_the_derivative_path_it_had(): void
    {
        $category = $this->category('tents');
        CatalogueCategoryImage::create([
            'catalogue_category_id' => $category->id, 'path' => 'categories/small.jpg', 'original_filename' => 'small.jpg',
            'ext' => 'jpg', 'width' => 120, 'height' => 120, 'source' => 'original',
        ]);

        $this->assertSame('http://'.config('sites.prokat.host').'/storage/categories/small-120.jpg', $this->value($this->get200('/category/tents/'), 'og:image'));
    }

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return [
            'home' => ['/'], 'category' => ['/category/tents/'], 'product' => ['/product/tent-one/'], 'tag' => ['/tag/%D0%BD%D0%B0%D0%BC%D0%B5%D1%82%D0%B8/'],
            'static' => ['/kontakti/'], 'blog index' => ['/news/'], 'blog post' => ['/news/a-post/'], 'landing' => ['/prokat-na-vykhidni/'], 'cart' => ['/cart/'],
            'checkout success' => ['/checkout/success/'], 'checkout error' => ['/checkout/error/'], 'not found' => ['/no-such-page/'],
        ];
    }

    #[DataProvider('pages')]
    public function test_every_class_of_page_prints_exactly_one_twitter_image_and_never_an_empty_tag(string $path): void
    {
        $this->category('tents');
        $this->product('tent-one');
        $tag = CatalogueTag::create([]);
        $tag->translations()->create(['locale' => 'uk', 'name' => 'намети']);
        $tag->products()->attach([$this->product('tent-two')->id]);
        $blog = Blog::create(['locale' => 'ru', 'slug' => 'ekipirovochnyy-tsentr-mandrivnyk', 'name' => 'Блог', 'status' => 'public', 'sort' => 0]);
        $blog->posts()->create(['slug' => 'a-post', 'title' => 'T', 'status' => 'published', 'published_at' => '2024-02-18 14:35:29', 'body' => '<p>text</p>']);
        $page = StaticPage::create(['is_published' => true, 'sort' => 0]);
        $page->translations()->create(['locale' => 'uk', 'slug' => 'kontakti/', 'name' => 'Контакти', 'title' => '', 'content' => '<p>x</p>']);
        $page->translations()->create(['locale' => 'ru', 'slug' => 'contact/', 'name' => 'Контакты', 'title' => '', 'content' => '<p>x</p>']);

        $response = $this->get($this->at($path));
        $html = $response->getContent();

        $this->assertSame($path === '/no-such-page/' ? 404 : 200, $response->getStatusCode(), $path);
        $this->assertSame(1, substr_count($html, 'name="twitter:image"'), $path);
        $this->assertNotSame('', (string) $this->value($html, 'twitter:image'), $path);
        $this->assertStringNotContainsString('content=""', $html);
    }
}
