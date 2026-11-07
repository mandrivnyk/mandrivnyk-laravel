<?php

namespace Tests\Feature\Sites;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-634 (the owner, 07.11): the block «Популярні категорії» of the home page is the shop's choice, and the
 * choice is a field in the admin.
 *
 * The rule itself is P-326's and is not touched: a published category with the flag, under a published
 * parent, in the catalogue's own order, the first six. What was missing was the FIELD - the column had been
 * there from the start, so the only way to change the set was the database.
 *
 * The tile of the block carries no arrow either. That began here and became a policy of its own the same
 * day (P-635): the arrow stays on the kit tiles and «Увесь каталог», and goes from everything else.
 */
class HomepageCategoryToggleTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /**
     * The BLOCK, not the page. Since P-633 the whole catalogue hangs in the header of EVERY page, so a
     * search over the whole document finds a category whether it is in the block or not - the first
     * version of this test did that and said the opposite of the truth.
     */
    private function block(): string
    {
        $html = $this->get($this->at('/'))->assertOk()->getContent();

        return preg_match('~<section class="section" id="categories">.*?</section>~s', $html, $m) === 1 ? $m[0] : '';
    }

    public function test_the_editor_of_a_category_holds_the_flag_of_the_home_page(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $category = $this->category('toggle-form', uk: 'Прокат наметів');
        $category->update(['show_on_homepage' => true]);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->assertFormSet(['show_on_homepage' => true])
            ->fillForm(['show_on_homepage' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse((bool) $category->fresh()->show_on_homepage, 'what the editor turns off is turned off');
    }

    public function test_turning_the_flag_on_and_off_puts_the_category_in_the_block_and_takes_it_out(): void
    {
        $category = $this->category('toggle-tents', uk: 'Прокат наметів', ru: 'Прокат палаток');

        $this->assertStringNotContainsString('/category/toggle-tents/', $this->block(), 'without the flag it is not in the block');

        $category->update(['show_on_homepage' => true]);
        $this->assertStringContainsString('/category/toggle-tents/', $this->block(), 'with the flag it is');

        $category->update(['show_on_homepage' => false]);
        $this->assertStringNotContainsString('/category/toggle-tents/', $this->block(), 'and off again it is gone');
    }

    /** P-635 took the arrows over as a policy of its own; this tile is one of the places it names. */
    public function test_a_tile_of_the_block_carries_no_arrow(): void
    {
        $this->category('toggle-arrow', uk: 'Прокат наметів')->update(['show_on_homepage' => true]);

        $this->assertSame(1, preg_match('~<a class="category" href="[^"]*/category/toggle-arrow/">(.*?)</a>~s', $this->block(), $tile), 'the tile is in the block');
        $this->assertStringNotContainsString('mn-arrow', $tile[1], 'and carries no arrow: the whole tile is the link');
        $this->assertStringContainsString('Прокат наметів', $tile[1]);
    }
}
