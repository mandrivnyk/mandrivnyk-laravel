<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Database\Seeders\CategoryShortNamesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-620, the owner's review of 04.11, finding 1. His mockup draws a compact tree of short names - «Намети»,
 * «Рюкзаки», «Спальники» - and ours was a column of «Прокат наметів», «Прокат рюкзаків». The SHAPE of the
 * tree was already his (a `details` per section, the visitor's branch the only one open); what was long were
 * the names.
 *
 * A short name cannot be worked out from the full one: «Прокат наметів» without its first word is «наметів»,
 * the genitive, which is not what anybody calls them. So it is a word of the shop - typed in the admin,
 * seeded for the seven sections the owner himself named - exactly as the products' short names were in P-257.
 *
 * Two claims here. The side catalogue says the short name where there is one and the full name where there
 * is not; and NOTHING else on the page does - the heading and the breadcrumbs keep the full name, because
 * that is what the page is about and what a search engine reads.
 */
class CategoryShortNamesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function short(CatalogueCategory $category, string $locale, string $name): void
    {
        CatalogueCategoryTranslation::query()
            ->where('catalogue_category_id', $category->id)->where('locale', $locale)
            ->update(['short_name' => $name]);
    }

    /** @return list<string> the names the side catalogue prints, in its own order */
    private function catalogue(string $path): array
    {
        $html = $this->get($this->at($path))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<aside class="ct-sidebar".*?</aside>~s', $html, $aside), 'the side catalogue is on the page');
        preg_match_all('~<a href="/(?:ru/)?category/[^"]+"[^>]*>([^<]+)</a>~', $aside[0], $m);

        return $m[1];
    }

    public function test_the_side_catalogue_says_the_short_name_where_there_is_one(): void
    {
        $tents = $this->category('shn-tents', uk: 'Прокат наметів', ru: 'Прокат палаток');
        $bags = $this->category('shn-bags', uk: 'Прокат спальників', ru: 'Прокат спальников');
        $this->category('shn-child', uk: 'Двомісні', ru: 'Двухместные')->update(['parent_id' => $tents->id]);
        $this->short($tents, 'uk', 'Намети');
        $this->short($tents, 'ru', 'Палатки');
        // The sleeping bags have no short name: the full one stands, in the same list.
        $this->assertNull(CatalogueCategoryTranslation::query()->where('catalogue_category_id', $bags->id)->where('locale', 'uk')->value('short_name'));

        $uk = $this->catalogue('/category/shn-bags/');
        $this->assertContains('Намети', $uk);
        $this->assertNotContains('Прокат наметів', $uk, 'the long name is still in the list beside the short one');
        $this->assertContains('Прокат спальників', $uk);
        $this->assertContains('Двомісні', $uk, 'a child with no short name of its own keeps its name');

        $ru = $this->catalogue('/ru/category/shn-bags/');
        $this->assertContains('Палатки', $ru);
        $this->assertContains('Прокат спальников', $ru);
    }

    public function test_the_heading_and_the_breadcrumbs_keep_the_full_name(): void
    {
        $tents = $this->category('shn-only', uk: 'Прокат наметів', ru: 'Прокат палаток');
        $this->short($tents, 'uk', 'Намети');

        $html = $this->get($this->at('/category/shn-only/'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('~<h1>Прокат наметів</h1>~', $html), 'the page is about the section, under its own name');
        $this->assertSame(1, preg_match('~<nav class="trail".*?Прокат наметів.*?</nav>~s', $html), 'the trail says the full name');
    }

    /**
     * The seven names are the owner's, written once, in the seeder. Restoring dev must bring them back, so
     * what is asked is the seeder's own behaviour: it fills an EMPTY name, it never overwrites a typed one,
     * it leaves a section it does not name alone, and running it twice changes nothing the second time.
     */
    public function test_the_seeder_writes_the_owners_seven_names_without_overwriting_anything(): void
    {
        $this->assertCount(7, CategoryShortNamesSeeder::NAMES);
        $this->assertSame('uk', CategoryShortNamesSeeder::LOCALE);

        $slugs = array_keys(CategoryShortNamesSeeder::NAMES);
        foreach ($slugs as $slug) {
            $this->category($slug, uk: "Прокат {$slug}");
        }
        $untouched = $this->category('shn-other', uk: 'Прокат іншого');
        $typed = CatalogueCategory::query()->where('slug', $slugs[0])->firstOrFail();
        $this->short($typed, 'uk', 'Моя назва');

        $this->assertSame(6, CategoryShortNamesSeeder::apply(), 'the six that were empty');
        $this->assertSame(0, CategoryShortNamesSeeder::apply(), 'and nothing the second time');

        $stored = CategoryShortNamesSeeder::current();
        $this->assertSame('Моя назва', $stored[$slugs[0]], 'a name a person typed is not overwritten');
        $this->assertSame('Рюкзаки', $stored['arenda-prokat-ryukzakov-kiev']);
        $this->assertSame('Ремонт', $stored['remont-turisticheskogo-snaryazheniya']);
        $this->assertNull(CatalogueCategoryTranslation::query()->where('catalogue_category_id', $untouched->id)->where('locale', 'uk')->value('short_name'));

        // The Russian side is the owner's to type: the seeder says nothing in it, so the Russian catalogue
        // shows the full name until he does.
        $this->assertNull(CatalogueCategoryTranslation::query()
            ->where('catalogue_category_id', CatalogueCategory::query()->where('slug', $slugs[1])->value('id'))
            ->where('locale', 'ru')->value('short_name'));
    }

    public function test_a_section_the_seeder_names_but_the_catalogue_has_not_is_passed_over(): void
    {
        $this->assertSame(0, CategoryShortNamesSeeder::apply(), 'an empty catalogue is not an error');
    }
}
