<?php

namespace Tests\Browser;

use App\Modules\Content\Models\Blog;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-649 (the owner, 03.12): the thumbnails P-631 gave the blog block were too small to read a post by.
 * 64x48 becomes 96x72 - his own figures, the same ratio.
 *
 * Why a browser: the size that matters is the DRAWN one, and it is written in two places that must agree -
 * the `width`/`height` attributes in the markup and the `.ct-sidebar-post img` rule. A test reading either
 * one alone would pass with the other still at 64. What else is measured is the shape the card must keep:
 * the row does not slide out of its block, and the title beside the picture is still drawn.
 *
 * The narrow sidebar of a PRODUCT page is the owner's aim; the three-column variant of a category page and
 * the phone are here because they must not break, and the guard of P-631 - no picture, no thumbnail - is
 * asked on a post he has left without one.
 */
class BlogThumbnailsTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const READ = <<<'JS'
        const block = document.querySelector('.ct-sidebar-blog');
        if (! block) { return [{block: null}]; }
        const rows = [...block.querySelectorAll('.ct-sidebar-post')];
        const box = block.getBoundingClientRect();
        return [{
            block: Math.round(box.width),
            rows: rows.length,
            thumbs: rows.map(row => {
                const img = row.querySelector('img');
                const name = row.querySelector('span');
                const r = img ? img.getBoundingClientRect() : null;
                return {
                    width: r ? Math.round(r.width) : null,
                    height: r ? Math.round(r.height) : null,
                    attrs: img ? img.getAttribute('width') + 'x' + img.getAttribute('height') : null,
                    nameWidth: name ? Math.round(name.getBoundingClientRect().width) : null,
                    nameShown: name ? name.checkVisibility() : null,
                    overflowRight: r ? Math.round(row.getBoundingClientRect().right - box.right) : null,
                };
            }),
        }];
    JS;

    private function content(): void
    {
        $category = $this->category('p649-tents', uk: 'Прокат наметів');
        $product = $this->product('p649-tent', uk: 'Намет двомісний');
        $product->categories()->attach($category->id);
        $product->update(['catalogue_category_id' => $category->id]);

        $blog = Blog::create(['locale' => 'uk', 'slug' => (string) config('sites.blogs.uk.blog'), 'name' => 'Журнал', 'status' => 'public', 'sort' => 0]);
        foreach ([
            ['p649-a', 'Що взяти в похід', 'blog/p649-a.jpg'],
            ['p649-b', 'Як обрати намет для двох', 'blog/p649-b.jpg'],
            ['p649-c', 'Пост без фотографії, який власник лишив без неї', null],
        ] as [$slug, $title, $image]) {
            $blog->posts()->create([
                'slug' => $slug, 'title' => $title, 'status' => 'published',
                'published_at' => '2026-10-01 10:00:00', 'body' => '<p>текст</p>', 'featured_image' => $image,
            ]);
        }
    }

    public function test_the_thumbnails_of_the_sidebar_blog_are_the_bigger_size_and_the_row_keeps_its_shape(): void
    {
        $this->content();

        $this->browse(function (Browser $browser) {
            foreach ([1600, 1280] as $width) {
                $this->viewport($browser, $width, 1000);
                $browser->visit('http://'.config('sites.prokat.host').':8000/product/p649-tent/')->assertPresent('.ct-sidebar .ct-sidebar-blog');
                $browser->script("document.querySelector('.ct-sidebar-blog').scrollIntoView({block: 'center'});");
                $browser->pause(400);
                $seen = $browser->script(self::READ)[0][0];
                $browser->screenshot("p649-blog-sidebar-{$width}");

                fwrite(STDERR, "\nP-649 sidebar at {$width} px: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");

                $this->assertSame(3, $seen['rows'], "{$width}: three posts, one of them with no picture");
                $withPictures = array_values(array_filter($seen['thumbs'], fn (array $t) => $t['width'] !== null));
                $this->assertCount(2, $withPictures, "{$width}: P-631 - the post the owner left without a picture has no thumbnail");

                foreach ($withPictures as $i => $thumb) {
                    $this->assertSame('96x72', $thumb['attrs'], "{$width} thumb {$i}: the markup carries the new intrinsic size");
                    $this->assertSame(96, $thumb['width'], "{$width} thumb {$i}: 96 px drawn, not 64");
                    $this->assertSame(72, $thumb['height'], "{$width} thumb {$i}: 72 px drawn");
                    $this->assertLessThanOrEqual(0, $thumb['overflowRight'], "{$width} thumb {$i}: the row stays inside the block");
                    $this->assertTrue($thumb['nameShown'], "{$width} thumb {$i}: the title beside the picture is still drawn");
                    $this->assertGreaterThan(60, $thumb['nameWidth'], "{$width} thumb {$i}: and has room to be read");
                }
            }
        });
    }

    public function test_the_wide_variant_of_a_category_and_the_phone_are_not_broken(): void
    {
        $this->content();

        $this->browse(function (Browser $browser) {
            foreach ([1600, 390] as $width) {
                $this->viewport($browser, $width, 1000);
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/p649-tents/')->assertPresent('.ct-sidebar-blog');
                $browser->script("document.querySelector('.ct-sidebar-blog').scrollIntoView({block: 'center'});");
                $browser->pause(400);
                $seen = $browser->script(self::READ)[0][0];
                $browser->screenshot("p649-blog-category-{$width}");

                fwrite(STDERR, "\nP-649 category at {$width} px: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");

                foreach ($seen['thumbs'] as $i => $thumb) {
                    if ($thumb['width'] === null) {
                        continue;
                    }
                    $this->assertSame(96, $thumb['width'], "{$width} thumb {$i}: the same size here");
                    $this->assertLessThanOrEqual(0, $thumb['overflowRight'], "{$width} thumb {$i}: inside the block");
                    $this->assertTrue($thumb['nameShown'], "{$width} thumb {$i}: the title is drawn");
                }
                $this->assertLessThanOrEqual($width, $browser->script('return [document.documentElement.scrollWidth];')[0][0], "{$width}: the page does not slide sideways");
            }
        });
    }
}
