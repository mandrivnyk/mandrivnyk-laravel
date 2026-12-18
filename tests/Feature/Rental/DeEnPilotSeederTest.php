<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Database\Seeders\CatalogueDeEnPilotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-678: the pilot of the German and English catalogue.
 *
 * What is worth guarding here is not the wording - a draft's wording is the native speaker's to
 * change - but the three promises that make it safe to run the seeder again and again:
 * it fills what is empty, it never argues with a word somebody has typed, and it does not touch
 * the languages that already had their texts.
 */
class DeEnPilotSeederTest extends TestCase
{
    use RefreshDatabase;

    private function category(string $slug): CatalogueCategory
    {
        $category = CatalogueCategory::create(['slug' => $slug, 'is_active' => true, 'sort' => 0]);
        $category->translations()->create(['locale' => 'uk', 'name' => 'Прокат наметів']);
        $category->translations()->create(['locale' => 'ru', 'name' => 'Прокат палаток']);

        return $category;
    }

    public function test_it_writes_the_two_languages_and_leaves_the_older_ones_alone(): void
    {
        $category = $this->category('prokat-arenda-palatok-kiev');

        $this->seed(CatalogueDeEnPilotSeeder::class);

        $category->load('translations');
        $this->assertSame('Zelte mieten', $category->translations->firstWhere('locale', 'de')?->name);
        $this->assertSame('Tent rental', $category->translations->firstWhere('locale', 'en')?->name);
        $this->assertSame('Прокат наметів', $category->translations->firstWhere('locale', 'uk')?->name);
        $this->assertSame('Прокат палаток', $category->translations->firstWhere('locale', 'ru')?->name);
    }

    public function test_it_does_not_argue_with_a_word_somebody_has_already_typed(): void
    {
        $category = $this->category('prokat-koshek-Kiev');
        // The native speaker's correction, or the owner's: either way it is a decision, and the whole
        // point of the pilot is to invite such corrections.
        $category->translations()->create(['locale' => 'de', 'name' => 'Steigeisen für Bergtouren mieten']);

        $this->seed(CatalogueDeEnPilotSeeder::class);

        $category->load('translations');
        $this->assertSame('Steigeisen für Bergtouren mieten', $category->translations->firstWhere('locale', 'de')?->name);
        $this->assertSame('Crampon rental', $category->translations->firstWhere('locale', 'en')?->name, 'the language nobody touched is still filled');
    }

    public function test_a_blank_row_counts_as_empty_and_is_filled(): void
    {
        $category = $this->category('prokat-gorelok');
        $category->translations()->create(['locale' => 'de', 'name' => '   ']);

        $this->seed(CatalogueDeEnPilotSeeder::class);

        $this->assertSame('Kocher mieten', $category->fresh()->translations->firstWhere('locale', 'de')?->name);
    }

    public function test_running_it_twice_changes_nothing_the_second_time(): void
    {
        $category = $this->category('prokat-arenda-palatok-kiev');

        $this->seed(CatalogueDeEnPilotSeeder::class);
        $before = $category->fresh()->translations->map->only(['locale', 'name'])->sortBy('locale')->values()->all();

        $this->seed(CatalogueDeEnPilotSeeder::class);
        $after = $category->fresh()->translations->map->only(['locale', 'name'])->sortBy('locale')->values()->all();

        $this->assertSame($before, $after);
    }

    public function test_a_product_of_the_pilot_keeps_its_brand_and_gains_both_languages(): void
    {
        $product = CatalogueProduct::create([
            'slug' => 'snegostupy-tramp-Wide-tra-001', 'is_rentable' => true,
            'servicing_days' => 1, 'is_published' => true,
        ]);
        $product->translations()->create(['locale' => 'uk', 'name' => 'Снігоступи Tramp Wide на прокат']);

        $this->seed(CatalogueDeEnPilotSeeder::class);

        $product->load('translations');
        $this->assertSame('Schneeschuhe Tramp Wide mieten', $product->translations->firstWhere('locale', 'de')?->name);
        $this->assertSame('Snowshoes Tramp Wide for hire', $product->translations->firstWhere('locale', 'en')?->name);
    }

    public function test_every_drafted_name_is_in_the_language_it_claims_to_be(): void
    {
        $sets = [CatalogueDeEnPilotSeeder::CATEGORIES, CatalogueDeEnPilotSeeder::PRODUCTS];

        foreach ($sets as $set) {
            foreach ($set as $slug => $names) {
                $this->assertSame(['de', 'en'], array_keys($names), "{$slug} must name both languages");
                foreach ($names as $locale => $name) {
                    $this->assertNotSame('', trim($name), "{$slug}/{$locale} is blank");
                    // A Cyrillic letter here means the draft was never written - the row would say
                    // «Прокат наметів» under /de/ and the screen of P-675 would count it as done.
                    $this->assertDoesNotMatchRegularExpression('~\p{Cyrillic}~u', $name, "{$slug}/{$locale} is still Cyrillic");
                }
            }
        }
    }

    public function test_the_pilot_is_the_size_the_card_says(): void
    {
        $this->assertCount(55, CatalogueDeEnPilotSeeder::CATEGORIES, 'every active section on dev, measured 18.12');
        $this->assertCount(12, CatalogueDeEnPilotSeeder::PRODUCTS, 'the first twelve published products by legacy_id');
        $this->assertSame(
            array_unique(array_keys(CatalogueDeEnPilotSeeder::CATEGORIES)),
            array_keys(CatalogueDeEnPilotSeeder::CATEGORIES),
            'a slug twice would mean one section silently lost its draft'
        );
    }
}
