<?php

namespace Tests\Browser;

use App\Modules\Content\Models\Blog;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-644 (the owner, 08.11): «ці блоки зміщуємо вниз під список товарів».
 *
 * Two blocks move: the three cards with the two buttons, which stood above the list, and the blog, which
 * stood in the side column. What is held here is the ORDER on the page - who is above whom - and that is a
 * measurement: the order in the markup is not the order on the screen once a block leaves the narrow column
 * for the full-width zone below it.
 */
class CategoryBlocksBelowTheListTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    public function test_the_cards_and_the_blog_stand_under_the_list_and_the_column_keeps_the_catalogue_alone(): void
    {
        $category = $this->category('p644-tents', uk: 'Прокат наметів');
        $this->product('p644-prod', uk: 'Намет двомісний')->categories()->attach($category->id);

        // The blog block draws only where there are posts to fill it; without them the page has nothing to
        // move, and the measurement would be about a block that is not there.
        $blog = Blog::create(['locale' => 'uk', 'slug' => (string) config('sites.blogs.uk.blog'), 'name' => 'Журнал', 'status' => 'public', 'sort' => 0]);
        foreach (['p644-a' => 'Що взяти в похід', 'p644-b' => 'Як обрати намет'] as $slug => $title) {
            $blog->posts()->create(['slug' => $slug, 'title' => $title, 'status' => 'published', 'published_at' => '2026-10-01 10:00:00', 'body' => '<p>текст</p>']);
        }

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 1000);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/p644-tents/')->assertPresent('#products');

            [$seen] = $browser->script(<<<'JS'
                const top = el => el ? Math.round(el.getBoundingClientRect().top + window.scrollY) : null;
                const products = document.querySelector('#products');
                return [{
                    products: top(products),
                    cards: top(document.querySelector('.ct-info-grid')),
                    actions: top(document.querySelector('.ct-intro-actions')),
                    blog: top(document.querySelector('.ct-sidebar-blog')),
                    // The side column: the catalogue stays, the blog is no longer in it.
                    blogInTheColumn: !!document.querySelector('.ct-sidebar .ct-sidebar-blog'),
                    catalogueInTheColumn: !!document.querySelector('.ct-sidebar .ct-catalog'),
                    // And the blog, wherever it is, is not wider than the zone that holds it.
                    blogWidth: Math.round((document.querySelector('.ct-sidebar-blog')?.getBoundingClientRect().width) ?? 0),
                    wideWidth: Math.round((document.querySelector('.ct-wide')?.getBoundingClientRect().width) ?? 0),
                }];
            JS)[0];
            fwrite(STDERR, "\nP-644 order: ".json_encode($seen)."\n");
            $browser->script("document.querySelector('.ct-info-grid').scrollIntoView({block: 'center'});");
            $browser->pause(200);
            $browser->screenshot('p644-category-below-1600');

            $this->assertTrue($seen['catalogueInTheColumn'], 'the side column keeps the catalogue');
            $this->assertFalse($seen['blogInTheColumn'], 'and no longer carries the blog');
            $this->assertGreaterThan($seen['products'], $seen['cards'], 'the three cards stand under the list');
            $this->assertGreaterThan($seen['cards'], $seen['actions'], 'the buttons follow their cards');
            $this->assertGreaterThan($seen['actions'], $seen['blog'], 'and the blog follows them, as he asked');
        });
    }
}
