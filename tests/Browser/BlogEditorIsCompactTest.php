<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Content\Filament\Resources\BlogPosts\BlogPostResource;
use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * P-638, the owner's review of 08.11: the editor of a post laid its four SHORT sections down the left and
 * its two TALL ones down the right, so the left column ran out and left a hole the height of a body.
 *
 * Only a browser can say this. Nothing in the markup or in any one declaration states how tall a section
 * comes out: that is the grid's answer, and it depends on the fields inside, the width of the window and
 * the panel's own stylesheet. What is measured is the thing the owner saw - how far the bottom of the
 * shorter column sits above the bottom of the taller one.
 *
 * Entry is `loginAs()`: Dusk's own route signs the user in, so no password is typed, kept or exists.
 */
class BlogEditorIsCompactTest extends DuskTestCase
{
    public function test_the_sections_of_the_editor_leave_no_hole_under_the_shorter_column(): void
    {
        $blog = Blog::create(['legacy_id' => 1, 'locale' => 'uk', 'slug' => 'blog-uk', 'name' => 'Блог', 'status' => 'public', 'sort' => 0]);
        $post = BlogPost::create([
            'legacy_id' => 2, 'blog_id' => $blog->id, 'slug' => 'skis', 'title' => 'Як підібрати бігові лижі та палиці за зростом',
            'status' => 'published', 'published_at' => '2026-01-09 10:00:00', 'body' => str_repeat('<p>Тіло статті, що робить блок високим.</p>', 12),
            'body_before_cut' => '<p>Тизер</p>', 'cut_link_label' => 'Читати далі', 'comments_allowed' => true,
            'meta_title' => 'Лижі', 'meta_keywords' => 'лижі', 'meta_description' => 'Опис', 'legacy_author_id' => 1, 'author_name' => 'Власник',
        ]);
        $user = User::factory()->fullAccess()->create(['name' => 'Власниця Олена']);

        $this->browse(function (Browser $browser) use ($user, $post) {
            $this->viewport($browser, 1600, 1100);
            $browser->loginAs($user)
                ->visit(BlogPostResource::getUrl('edit', ['record' => $post->getKey()]))
                ->waitForText('Тіло статті');

            [$seen] = $browser->script(<<<'JS'
                // The sections as the grid laid them out: their boxes, and which column each starts in.
                const sections = [...document.querySelectorAll('form section')]
                    .map(s => {
                        const r = s.getBoundingClientRect();
                        const heading = s.querySelector('h3, h2');
                        return {name: heading ? heading.textContent.trim() : '', left: Math.round(r.left), width: Math.round(r.width), bottom: Math.round(r.bottom), height: Math.round(r.height)};
                    })
                    .filter(s => s.height > 0);
                // A section that spans the WHOLE form belongs to no column - it starts at the left edge like
                // the left column does, and counting it there turned a dense layout into a 1180 px «hole»
                // that was only the body's own height. The columns are the sections that share the grid.
                const widest = Math.max(...sections.map(s => s.width));
                const inTheGrid = sections.filter(s => s.width < widest - 1);
                const lefts = [...new Set(inTheGrid.map(s => s.left))].sort((a, b) => a - b);
                // The bottom of each column: the lowest edge of anything that starts in it.
                const columns = lefts.map(l => Math.max(...inTheGrid.filter(s => s.left === l).map(s => s.bottom)));
                return [{
                    sections: sections.map(s => s.name + ' ' + s.height + (s.width < widest - 1 ? '' : ' (на всю ширину)')),
                    columns: columns,
                    hole: columns.length < 2 ? 0 : Math.max(...columns) - Math.min(...columns),
                }];
            JS)[0];
            fwrite(STDERR, "\nP-638 editor layout: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");
            $browser->screenshot('p638-editor-1600');

            $this->assertNotEmpty($seen['sections'], 'the editor drew its sections');
            $this->assertCount(2, $seen['columns'], 'the short sections are laid two to a row');
            // The hole the owner saw was the height of a body. What is left is the last row being uneven -
            // «SEO» has three fields and «Фото» one - and measured 192 px on 08.11, about one field. The
            // threshold is set above that with room, because a sixth section would move it a little and
            // that is not the fault this guards against.
            $this->assertLessThan(250, $seen['hole'], 'the columns end together: no empty place the height of a body under the shorter one');

            // P-638, доробка 2 (08.11): the tall blocks fold, so a page the owner is not editing right now
            // can be put away. Asked of the BUTTON the panel draws, because `collapsible()` is a promise
            // only if something on the screen can be pressed - and then pressed and measured.
            [$folding] = $browser->script(<<<'JS'
                const of = name => [...document.querySelectorAll('form section')]
                    .find(s => (s.querySelector('h3, h2')?.textContent || '').trim() === name);
                const text = of('Текст');
                return [{
                    hasAButton: !!text.querySelector('button, [role="button"]'),
                    height: Math.round(text.getBoundingClientRect().height),
                }];
            JS)[0];
            $this->assertTrue($folding['hasAButton'], 'the «Текст» block has something to press');

            // Pressed through the DOM rather than by a selector: the panel's own markup decides where the
            // button sits inside the header, and a selector that guesses that is a test about Filament.
            $browser->script(<<<'JS'
                const text = [...document.querySelectorAll('form section')]
                    .find(s => (s.querySelector('h3, h2')?.textContent || '').trim() === 'Текст');
                (text.querySelector('button, [role="button"]') || text.querySelector('h3')).click();
            JS);
            $browser->pause(600);
            $after = $browser->script("return [Math.round([...document.querySelectorAll('form section')].find(s => (s.querySelector('h3, h2')?.textContent || '').trim() === 'Текст').getBoundingClientRect().height)];")[0][0];
            fwrite(STDERR, "P-638 fold: {$folding['height']} -> {$after}".PHP_EOL);

            $this->assertLessThan($folding['height'] / 2, $after, 'and pressing it folds the block away');
        });
    }
}
