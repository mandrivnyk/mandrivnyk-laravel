<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Models\CatalogueCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Feature\Sites\CategoryIconGuessTest;
use Tests\TestCase;

/**
 * P-642: the command that gives the catalogue its signs.
 *
 * What is held here is not the guess - that is {@see CategoryIconGuessTest} - but what
 * the command DOES with it: it writes nothing without `--apply`, it never touches a sign a person chose
 * unless `--overwrite` says so, and running it twice changes nothing the second time.
 */
class CatalogueIconsAssignCommandTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function named(string $slug, string $uk): CatalogueCategory
    {
        $category = $this->category($slug, uk: $uk);
        CatalogueCategory::whereKey($category->id)->update(['icon' => null]);

        return $category->fresh();
    }

    public function test_without_apply_it_writes_nothing(): void
    {
        $tents = $this->named('p642-tents', 'Прокат наметів');

        $this->artisan('rental:catalogue:icons:assign')
            ->expectsOutputToContain('ПЛАН')
            ->assertSuccessful();

        $this->assertNull($tents->fresh()->icon, 'a plan is a plan');
    }

    public function test_with_apply_every_section_the_words_reach_gets_its_sign(): void
    {
        $tents = $this->named('p642-tents', 'Прокат наметів');
        $kayaks = $this->named('p642-kayaks', 'Прокат байдарок');

        $this->artisan('rental:catalogue:icons:assign --apply')->assertSuccessful();

        $this->assertSame('cat-tent', $tents->fresh()->icon);
        $this->assertNull($kayaks->fresh()->icon, 'and one the words miss is left plain, not given a wrong sign');
    }

    public function test_a_sign_chosen_by_hand_is_kept_and_only_overwrite_replaces_it(): void
    {
        $tents = $this->named('p642-tents', 'Прокат наметів');
        CatalogueCategory::whereKey($tents->id)->update(['icon' => 'cat-lantern']);

        $this->artisan('rental:catalogue:icons:assign --apply')
            ->expectsOutputToContain('не перезаписується')
            ->assertSuccessful();
        $this->assertSame('cat-lantern', $tents->fresh()->icon, 'the automatic pass does not undo the manual one');

        $this->artisan('rental:catalogue:icons:assign --apply --overwrite')->assertSuccessful();
        $this->assertSame('cat-tent', $tents->fresh()->icon, 'and --overwrite is what says to');
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->named('p642-tents', 'Прокат наметів');
        $this->named('p642-skis', 'Прокат гірських лиж');

        $this->artisan('rental:catalogue:icons:assign --apply')->assertSuccessful();
        $after = CatalogueCategory::orderBy('id')->pluck('icon', 'id')->all();

        $this->artisan('rental:catalogue:icons:assign --apply')
            ->expectsOutputToContain('записати 0')
            ->assertSuccessful();

        $this->assertSame($after, CatalogueCategory::orderBy('id')->pluck('icon', 'id')->all());
    }
}
