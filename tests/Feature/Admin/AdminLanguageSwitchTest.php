<?php

namespace Tests\Feature\Admin;

use App\Filament\UserMenu\LanguageItems;
use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueProduct;
use Filament\Facades\Filament;
use Filament\Livewire\Topbar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-672 (ADR 0041): a member of staff picks the panel's language; P-97's single language becomes
 * the default rather than the only option.
 *
 * What is tested here is the PANEL'S CHROME, not our own labels: Filament ships uk, en and de, so
 * «Per page» against «на сторінку» against «pro Seite» is a fact about the running application and
 * not about a translation file we would have to write first. Our own strings are P-673, and until
 * that card they stay Ukrainian in all three - which is why no test here looks at them.
 *
 * The switch is driven through Livewire, the way a person drives it. The items hang on the TOPBAR,
 * not on the page: `Filament\Livewire\Topbar` is the component that uses `HasUserMenu`, and it is
 * the one that caches them as its own actions (`getUserMenuItems` calls `cacheAction`). Calling
 * them on a resource page asserts «no such action» - which is how this was found.
 */
class AdminLanguageSwitchTest extends TestCase
{
    use RefreshDatabase;

    private function staff(?string $locale = null): User
    {
        $user = User::factory()->fullAccess()->create();

        if ($locale !== null) {
            $user->forceFill(['locale' => $locale])->save();
        }

        return $user;
    }

    /**
     * The user menu hangs on the topbar, and the topbar only builds it when a panel is CURRENT:
     * `bootHasUserMenu` asks `Filament::getCurrentPanel()`, which a Livewire test does not set
     * because it runs no panel middleware. Without this line the items do not exist and the
     * assertion reads «no such action», which says nothing about the switch.
     */
    private function topbarFor(User $user): Testable
    {
        Filament::setCurrentPanel('admin');

        return Livewire::actingAs($user)->test(Topbar::class);
    }

    private function productListFor(User $user): string
    {
        CatalogueProduct::firstOrCreate(['slug' => 'p672-product'], ['is_rentable' => true, 'servicing_days' => 1]);

        return $this->actingAs($user)->get(CatalogueProductResource::getUrl('index'))->assertOk()->getContent();
    }

    public function test_a_user_who_never_chose_gets_the_default_language(): void
    {
        $user = $this->staff();

        $this->assertSame('uk', $user->fresh()->locale, 'the column default, written by the migration');
        $this->assertSame('uk', $user->adminLocale(), 'and a model that has not read the column yet says the same');

        $html = $this->productListFor($user);

        $this->assertStringContainsString('lang="uk"', $html);
        $this->assertStringContainsString('на сторінку', $html);
    }

    public function test_choosing_english_is_remembered_and_the_panel_answers_in_english(): void
    {
        $user = $this->staff();

        $this->topbarFor($user)->callAction('language_en')->assertRedirect();

        $this->assertSame('en', $user->fresh()->locale, 'the choice is on the row, not in the session');

        $html = $this->productListFor($user->fresh());

        $this->assertStringContainsString('lang="en"', $html);
        $this->assertStringContainsString('Per page', $html);
        $this->assertStringNotContainsString('на сторінку', $html);
    }

    public function test_choosing_german_answers_in_german(): void
    {
        $user = $this->staff();

        $this->topbarFor($user)->callAction('language_de');

        $this->assertSame('de', $user->fresh()->locale);

        $html = $this->productListFor($user->fresh());

        $this->assertStringContainsString('lang="de"', $html);
        $this->assertStringContainsString('pro Seite', $html);
    }

    public function test_switching_back_to_ukrainian_works_the_same_way(): void
    {
        $user = $this->staff('de');

        $this->topbarFor($user)->callAction('language_uk');

        $this->assertSame('uk', $user->fresh()->locale);
        $this->assertStringContainsString('lang="uk"', $this->productListFor($user->fresh()));
    }

    /** A code the panel does not offer is not a language: it reads as «not chosen», it is not obeyed. */
    public function test_a_code_the_panel_does_not_offer_falls_back_to_the_default(): void
    {
        $user = $this->staff('ru');

        $this->assertSame('uk', $user->adminLocale(), 'ru is a language of the content, not of the panel');
        $this->assertStringContainsString('lang="uk"', $this->productListFor($user));

        $user->forceFill(['locale' => ''])->save();
        $this->assertSame('uk', $user->fresh()->adminLocale());
    }

    public function test_the_menu_offers_exactly_the_three_languages_of_the_decision(): void
    {
        $this->assertSame(['language_uk', 'language_en', 'language_de'], array_keys(LanguageItems::all()));
        $this->assertSame(array_keys(LanguageItems::names()), (array) config('locales.admin'));

        $labels = array_map(fn ($action) => $action->getLabel(), LanguageItems::all());

        $this->assertSame(['Українська', 'English', 'Deutsch'], array_values($labels));
        $this->assertNotContains('Русский', $labels);
    }

    /** The panel's language belongs to the panel: a storefront page is not dragged into it. */
    public function test_the_storefront_is_not_affected_by_the_choice(): void
    {
        $user = $this->staff('en');

        $this->productListFor($user);
        $this->assertSame('en', App::getLocale(), 'the admin request ran in English');

        $ukrainian = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('lang="uk"', $ukrainian, 'the storefront answers in its own language, not the panel\'s');
        $this->assertSame('en', App::getLocale(), 'and it leaves the process on whatever it found');
    }

    /** One choice, one write: a person who clicks the language they are already in changes nothing. */
    public function test_choosing_the_current_language_leaves_the_row_alone(): void
    {
        $user = $this->staff('en');
        $before = $user->fresh()->updated_at;

        $this->topbarFor($user)->callAction('language_en');

        $this->assertSame('en', $user->fresh()->locale);
        $this->assertEquals($before, $user->fresh()->updated_at, 'no needless write');
    }
}
