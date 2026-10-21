<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\SentenceCaseResource;
use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\Client;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\Locations\LocationResource;
use App\Modules\Rental\Models\Location;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * docs/tasks/P-419-the-admin-headings-are-written-as-in-english.md: a heading is written as Ukrainian is, with a capital
 * only where the language asks for one, never as English Title Case ("Видача Й Повернення", "Парк Одиниць").
 *
 * THE GUARD. Filament builds a resource's page heading and breadcrumb from Str::ucwords() of the model label while
 * HasLabels::$hasTitleCaseModelLabel is true. App\Filament\Resources\SentenceCaseResource turns it off once. This file
 * walks the resources and pages REGISTERED on the admin panel (not a list of its own, which would go stale the day the
 * next screen is added) and fails on:
 *   - a resource that is not a SentenceCaseResource, or whose title-cased label differs from the label as written;
 *   - a resource label, breadcrumb or page `$title` with a capital inside it (PROPER_NAMES excepted).
 *
 * What it does NOT see: a heading a page builds at run time in getTitle() (the order, category, role and group edit
 * screens put the record's own name there; the record is data, not a label), a heading in a Blade view, and a
 * page registered on no panel. The words of the label are not judged either, only their capitals.
 */
class EveryHeadingReadsAsUkrainianTest extends TestCase
{
    use RefreshDatabase;

    /** Words that carry a capital in the middle of a heading because they are names. */
    private const PROPER_NAMES = ['Нової', 'Mandrivnyk'];

    private function panel(): Panel
    {
        return Filament::getPanel('admin');
    }

    /** True when a word after the first one starts with a capital letter and is not a proper name. */
    public static function looksLikeTitleCase(string $heading): bool
    {
        $words = preg_split('/\s+/u', trim($heading), -1, PREG_SPLIT_NO_EMPTY);
        foreach (array_slice($words, 1) as $word) {
            $word = trim($word, '«»"“”()');
            if ($word !== '' && preg_match('/^\p{Lu}/u', $word) === 1 && ! in_array($word, self::PROPER_NAMES, true)) {
                return true;
            }
        }

        return false;
    }

    public function test_the_detector_reads_the_headings_the_tour_found(): void
    {
        foreach (['Видача Й Повернення', 'Перегляд Клієнт', 'Змінити Позначку Дошки', 'Парк Одиниць', 'Статуси Замовлень'] as $bad) {
            $this->assertTrue(self::looksLikeTitleCase($bad), $bad);
        }
        foreach (['Видача й повернення', 'Перегляд клієнта', 'Довідник Нової пошти', 'Журнал'] as $good) {
            $this->assertFalse(self::looksLikeTitleCase($good), $good);
        }
    }

    public function test_every_registered_resource_shows_its_labels_as_written(): void
    {
        $resources = $this->panel()->getResources();
        $this->assertGreaterThanOrEqual(13, count($resources));

        foreach ($resources as $resource) {
            $this->assertTrue(is_subclass_of($resource, SentenceCaseResource::class), "{$resource} must extend SentenceCaseResource");
            $this->assertSame($resource::getModelLabel(), $resource::getTitleCaseModelLabel(), $resource);
            $this->assertSame(Str::ucfirst($resource::getPluralModelLabel()), $resource::getTitleCasePluralModelLabel(), $resource);
            $this->assertSame($resource::getTitleCasePluralModelLabel(), $resource::getBreadcrumb(), "{$resource} breadcrumb");

            foreach ([$resource::getModelLabel(), $resource::getTitleCasePluralModelLabel(), $resource::getNavigationLabel()] as $label) {
                $this->assertFalse(self::looksLikeTitleCase($label), "{$resource}: \"{$label}\" is written as in English");
            }
        }
    }

    public function test_every_registered_page_has_a_ukrainian_title(): void
    {
        $pages = $this->panel()->getPages();
        $this->assertNotEmpty($pages);

        foreach ($pages as $page) {
            if (! is_subclass_of($page, Page::class)) {
                continue;
            }
            $title = (new \ReflectionClass($page))->getProperty('title');
            $title->setAccessible(true);
            $value = $title->getValue();
            if (is_string($value)) {
                $this->assertFalse(self::looksLikeTitleCase($value), "{$page}: \"{$value}\" is written as in English");
            }
        }
    }

    /**
     * The real request: the h1 of the two screens whose case was wrong, and the breadcrumb that carries the same label.
     */
    public function test_the_screens_print_the_grammatical_heading_and_the_same_breadcrumb(): void
    {
        $user = User::factory()->fullAccess()->create();
        $location = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $client = Client::create(['name' => 'Іван Тестовий', 'phone' => '+38 (050) 000-00-01', 'phone_key' => '500000001', 'source_site' => 'prokat']);

        $this->actingAs($user);
        $screens = [
            [ClientResource::getUrl('view', ['record' => $client]), 'Перегляд клієнта', 'Клієнти'],
            [LocationResource::getUrl('edit', ['record' => $location]), 'Змінити локацію', 'Локації'],
            [LocationResource::getUrl('index'), 'Локації', null],
            [FleetUnitResource::getUrl('create'), 'Створити одиницю парку', 'Парк одиниць'],
        ];
        foreach ($screens as [$url, $heading, $crumb]) {
            $html = $this->get($url)->assertOk()->getContent();
            preg_match('~<h1[^>]*>(.*?)</h1>~su', $html, $h1);
            $this->assertSame($heading, trim(preg_replace('/\s+/u', ' ', strip_tags($h1[1] ?? ''))), $url);
            if ($crumb !== null) {
                $this->assertMatchesRegularExpression('~fi-breadcrumbs-item-label[^>]*>\\s*'.preg_quote($crumb, '~').'\\s*<~su', $html, "{$url} breadcrumb");
            }
        }
    }
}
