<?php

namespace Tests\Feature\Sites;

use App\Modules\Sites\Support\CategoryIcons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-632 (the owner, 07.11): a section of the catalogue may wear a sign beside its name, and the shop chooses
 * which one in the admin.
 *
 * Three things are held here, and the first is the one that would rot silently. The LIST the admin offers
 * (`CategoryIcons`) and the FILE the page draws from (`category-icons.svg`) are two halves of one contract:
 * a drawing added to the file and not to the list is invisible to an editor, and an id named in the list
 * and not drawn is an empty square on the page. Nothing but a test can keep them equal.
 *
 * The other two are the page itself: a section with a sign prints it, a section without one prints nothing
 * at all - no empty element, no placeholder - so the row keeps the shape P-620 gave it.
 */
class CategoryIconsTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function sprite(): string
    {
        return (string) file_get_contents(public_path(ltrim(CategoryIcons::SPRITE, '/')));
    }

    public function test_every_sign_the_admin_offers_is_drawn_in_the_sprite(): void
    {
        $sprite = $this->sprite();

        foreach (array_keys(CategoryIcons::ICONS) as $id) {
            $this->assertSame(1, preg_match('~<symbol id="'.preg_quote($id, '~').'" viewBox="0 0 24 24">~', $sprite), "the list offers «{$id}» and the sprite does not draw it");
        }
    }

    public function test_every_sign_the_sprite_draws_is_offered_by_the_admin(): void
    {
        preg_match_all('~<symbol id="([^"]+)"~', $this->sprite(), $found);

        $this->assertSame(array_keys(CategoryIcons::ICONS), $found[1], 'the sprite and the list hold the same signs, in the same order');
    }

    public function test_an_unknown_value_prints_nothing_rather_than_a_hole(): void
    {
        $this->assertNull(CategoryIcons::href(null));
        $this->assertNull(CategoryIcons::href('cat-what-we-removed'));
        $this->assertSame('/images/solar/v3/category-icons.svg#cat-tent', CategoryIcons::href('cat-tent'));
    }

    public function test_a_section_with_a_sign_shows_it_beside_its_name_and_one_without_shows_none(): void
    {
        $withIcon = $this->category('icon-tents', uk: 'Прокат наметів', ru: 'Прокат палаток');
        $withIcon->update(['icon' => 'cat-tent']);
        $withIcon->translations()->where('locale', 'uk')->update(['short_name' => 'Намети']);
        $this->category('icon-bare', uk: 'Прокат ліхтариків', ru: 'Прокат фонариков');

        $html = $this->get($this->at('/category/icon-bare/'))->assertOk()->getContent();

        // The sign of the one that has it, before the link, and the name still the link.
        $this->assertSame(1, preg_match('~<svg class="ct-icon" aria-hidden="true"><use href="/images/solar/v3/category-icons\.svg#cat-tent"></use></svg>\s*<a href="[^"]*/category/icon-tents/"[^>]*>Намети</a>~', $html), 'the section with a sign shows it before its name');

        // And the one without carries no empty element: `ct-icon` appears exactly once on the page.
        $this->assertSame(1, substr_count($html, 'ct-icon'), 'a section without a sign prints nothing at all');
        // P-632 (second review): every row is wrapped in `.ct-row` now - it is what the pill of the current
        // section sits on, so that the pill stops at the line instead of swallowing a branch's children.
        // A row WITHOUT a sign is still the plain one: the wrapper, then the link, and nothing between.
        $this->assertSame(1, preg_match('~<li><span class="ct-row"><a href="[^"]*/category/icon-bare/"~', $html), 'and its row is the plain one P-620 drew');
    }

    public function test_the_sign_is_decoration_and_the_name_carries_the_meaning(): void
    {
        $category = $this->category('icon-aria', uk: 'Прокат наметів', ru: 'Прокат палаток');
        $category->update(['icon' => 'cat-tent']);

        $html = $this->get($this->at('/category/icon-aria/'))->assertOk()->getContent();

        $this->assertStringContainsString('<svg class="ct-icon" aria-hidden="true">', $html);
        $this->assertSame(0, preg_match('~<svg class="ct-icon"[^>]*aria-label~', $html), 'the sign says nothing to a reader that hears the page');
    }
}
