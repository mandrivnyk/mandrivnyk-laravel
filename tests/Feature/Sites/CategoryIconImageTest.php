<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Sites\Support\StorefrontMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-643 (the owner, 08.11): a picture he uploads for a section is shown INSTEAD of the built-in glyph.
 *
 * The two fields are separate on purpose, and that is what is held here: a section with both shows the
 * upload, and emptying the upload hands it back to the glyph with nothing else to put back. Read off a real
 * HTTP answer, because what matters is the markup the buyer gets.
 */
class CategoryIconImageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    public function test_an_uploaded_icon_is_drawn_instead_of_the_glyph_and_clearing_it_gives_the_glyph_back(): void
    {
        $category = $this->category('p643-tents', uk: 'Прокат наметів');
        CatalogueCategory::whereKey($category->id)->update(['icon' => 'cat-tent']);

        // With the glyph alone the row is the `<use>` of the sprite P-632 drew.
        $html = $this->get($this->at('/category/p643-tents/'))->assertOk()->getContent();
        $this->assertStringContainsString('<use href="/images/solar/v3/category-icons.svg#cat-tent">', $html);
        $this->assertStringNotContainsString('catalogue-icons/', $html);

        CatalogueCategory::whereKey($category->id)->update(['icon_image' => 'catalogue-icons/tent.svg']);

        $html = $this->get($this->at('/category/p643-tents/'))->assertOk()->getContent();
        $this->assertStringContainsString('<img class="ct-icon" src="/storage/catalogue-icons/tent.svg"', $html, 'the upload is what the row draws');
        $this->assertStringNotContainsString('#cat-tent', $html, 'and the glyph steps aside while it is there');

        CatalogueCategory::whereKey($category->id)->update(['icon_image' => null]);

        $html = $this->get($this->at('/category/p643-tents/'))->assertOk()->getContent();
        $this->assertStringContainsString('<use href="/images/solar/v3/category-icons.svg#cat-tent">', $html, 'clearing the upload gives the glyph back');
    }

    public function test_the_uploaded_icon_says_nothing_to_a_reader_that_hears_the_page(): void
    {
        $category = $this->category('p643-tents', uk: 'Прокат наметів');
        CatalogueCategory::whereKey($category->id)->update(['icon_image' => 'catalogue-icons/tent.svg']);

        $html = $this->get($this->at('/category/p643-tents/'))->assertOk()->getContent();

        // Decoration, exactly like the glyph: the name beside it carries the meaning (P-632).
        $this->assertSame(1, preg_match('~<img class="ct-icon"[^>]*alt=""[^>]*aria-hidden="true"~', $html));
    }

    public function test_the_menu_carries_both_so_the_view_can_choose(): void
    {
        $category = $this->category('p643-tents', uk: 'Прокат наметів');
        CatalogueCategory::whereKey($category->id)->update(['icon' => 'cat-tent', 'icon_image' => 'catalogue-icons/tent.svg']);

        $node = collect(StorefrontMenu::for('uk')['tree'])->firstWhere('slug', 'p643-tents');

        $this->assertSame('/images/solar/v3/category-icons.svg#cat-tent', $node['icon']);
        $this->assertSame('/storage/catalogue-icons/tent.svg', $node['iconImage']);
    }
}
