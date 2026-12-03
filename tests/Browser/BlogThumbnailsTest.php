<?php

namespace Tests\Browser;

use App\Modules\Content\Models\Blog;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * The picture of the blog block, in a real Chrome. Two chapters of the same question.
 *
 * P-649 (the owner, 03.12) made the thumbnails P-631 gave the block bigger - 64x48 to 96x72 - because they
 * were too small to read a post by. P-653, the same day and his own word again, says the row was the wrong
 * shape to begin with: the picture takes the WHOLE width of the block and the title stands under it, a card
 * instead of a row with a thumbnail beside it. The 96x72 is therefore gone, superseded on his say-so, and
 * what is asked here is the new shape.
 *
 * Why a browser. What must be true is a RELATION between two drawn boxes - the picture as wide as the block
 * holding it, the title below the picture rather than beside it - and neither the stylesheet nor the markup
 * can be read for it: the width is 100% of a box whose size only the layout knows, and the height comes from
 * `aspect-ratio`, which is the browser's arithmetic and not a number anybody wrote. A test reading the file
 * would pass with the picture still floated left.
 *
 * The narrow sidebar of a PRODUCT page is the owner's aim; the three-column variant of a category page is
 * here because the card asks for the same shape inside a cell, the phone because it must not break, and the
 * guard of P-631 - no picture, no element at all - because this card must not quietly undo it.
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
                const rowBox = row.getBoundingClientRect();
                const rowStyle = getComputedStyle(row);
                // The width the picture is ALLOWED, which is the row's content box: in the sidebar the row
                // has no padding, in the wide grid it has 10 px of it, and "the whole width of the block"
                // means this number either way.
                const inner = Math.round(rowBox.width - parseFloat(rowStyle.paddingLeft) - parseFloat(rowStyle.paddingRight));
                const r = img ? img.getBoundingClientRect() : null;
                const n = name ? name.getBoundingClientRect() : null;
                return {
                    inner: inner,
                    width: r ? Math.round(r.width) : null,
                    height: r ? Math.round(r.height) : null,
                    attrs: img ? img.getAttribute('width') + 'x' + img.getAttribute('height') : null,
                    fit: img ? getComputedStyle(img).objectFit : null,
                    radius: img ? getComputedStyle(img).borderTopLeftRadius : null,
                    // The title's top against the picture's bottom: positive means it stands UNDER it.
                    titleBelow: (r && n) ? Math.round(n.top - r.bottom) : null,
                    nameShown: name ? name.checkVisibility() : null,
                    overflowRight: Math.round(rowBox.right - box.right),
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

    /** The shape the card asks for, asserted on whatever width the block happens to have. */
    private function assertCard(array $seen, string $where): void
    {
        $withPictures = array_values(array_filter($seen['thumbs'], fn (array $t) => $t['width'] !== null));

        foreach ($withPictures as $i => $thumb) {
            $this->assertSame('400x300', $thumb['attrs'], "{$where} photo {$i}: the markup reserves the 4:3 box before the file arrives");
            $this->assertEqualsWithDelta($thumb['inner'], $thumb['width'], 1, "{$where} photo {$i}: the photo is as wide as the block, not a thumbnail beside the title");
            $this->assertGreaterThan(120, $thumb['width'], "{$where} photo {$i}: and that width is a real one, not a collapsed box");
            $this->assertEqualsWithDelta($thumb['width'] * 3 / 4, $thumb['height'], 1.5, "{$where} photo {$i}: 4:3 kept, the photo is not stretched");
            $this->assertSame('cover', $thumb['fit'], "{$where} photo {$i}: filled by cropping, never by distorting");
            $this->assertNotSame('0px', $thumb['radius'], "{$where} photo {$i}: the rounded corner stays");
            $this->assertGreaterThanOrEqual(0, $thumb['titleBelow'], "{$where} photo {$i}: the title stands UNDER the photo");
            $this->assertLessThanOrEqual(0, $thumb['overflowRight'], "{$where} photo {$i}: the card stays inside the block");
            $this->assertTrue($thumb['nameShown'], "{$where} photo {$i}: and the title is still drawn");
        }

        $this->assertCount(2, $withPictures, "{$where}: P-631 - the post the owner left without a picture has no element at all");
    }

    public function test_the_photo_of_a_post_takes_the_whole_width_of_the_sidebar_block_with_the_title_under_it(): void
    {
        $this->content();

        $this->browse(function (Browser $browser) {
            foreach ([1600, 1280] as $width) {
                $this->viewport($browser, $width, 1000);
                $browser->visit('http://'.config('sites.prokat.host').':8000/product/p649-tent/')->assertPresent('.ct-sidebar .ct-sidebar-blog');
                $browser->script("document.querySelector('.ct-sidebar-blog').scrollIntoView({block: 'center'});");
                $browser->pause(400);
                $seen = $browser->script(self::READ)[0][0];
                $browser->screenshot("p653-blog-sidebar-{$width}");

                fwrite(STDERR, "\nP-653 sidebar at {$width} px: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");

                $this->assertSame(3, $seen['rows'], "{$width}: three posts, one of them with no picture");
                $this->assertCard($seen, "sidebar {$width}");
            }
        });
    }

    public function test_the_wide_grid_of_a_category_shows_the_same_card_and_the_phone_is_not_broken(): void
    {
        $this->content();

        $this->browse(function (Browser $browser) {
            foreach ([1600, 390] as $width) {
                $this->viewport($browser, $width, 1000);
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/p649-tents/')->assertPresent('.ct-sidebar-blog');
                $browser->script("document.querySelector('.ct-sidebar-blog').scrollIntoView({block: 'center'});");
                $browser->pause(400);
                $seen = $browser->script(self::READ)[0][0];
                $browser->screenshot("p653-blog-category-{$width}");

                fwrite(STDERR, "\nP-653 category at {$width} px: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");

                $this->assertCard($seen, "category {$width}");
                $this->assertLessThanOrEqual($width, $browser->script('return [document.documentElement.scrollWidth];')[0][0], "{$width}: the page does not slide sideways");
            }
        });
    }
}
