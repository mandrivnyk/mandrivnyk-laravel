<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\CreateCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\ListCatalogueCategories;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueEvent;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\ShopTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use LogicException;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * P-279: what a person does to a product or a category in the admin leaves a line in words (the labels
 * of the form), "old → new"; a save that changes nothing leaves none; the import leaves none at all.
 */
class CatalogueJournalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->owner = User::factory()->fullAccess()->create(['name' => 'Артем Власник']);
        $this->actingAs($this->owner);
    }

    private function category(string $slug = 'tents', string $name = 'Намети'): CatalogueCategory
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => $slug]);
        $category->translations()->create(['locale' => 'ru', 'name' => $name]);

        return $category;
    }

    /** A product made the way the screen makes it, so its tariff, translations and pivot exist. */
    private function product(string $slug = 'hunter', ?CatalogueCategory $category = null): CatalogueProduct
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm([
                'slug' => $slug, 'tracks_units' => true, 'catalogue_category_id' => $category?->id, 'servicing_days' => 1,
                'translations' => ['ru' => ['name' => 'Охотник'], 'uk' => ['name' => 'Мисливець']],
                'tariff' => ['currency' => 'UAH', 'price_next' => 60, 'tier_count' => 3],
                'tariff_tiers' => [1 => 100, 2 => 90],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        return CatalogueProduct::where('slug', $slug)->firstOrFail();
    }

    private function edit(CatalogueProduct $product, array $state)
    {
        return Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm($state)->call('save')->assertHasNoFormErrors();
    }

    private function editCategory(CatalogueCategory $category, array $state)
    {
        return Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm($state)->call('save')->assertHasNoFormErrors();
    }

    /**
     * P-673: the journal keeps the DEFAULT language even when the person saving works in another.
     *
     * The words of a line are read from the form (P-279), and since P-673 every label is
     * `fn () => __('…')` - it answers in the language it is asked in. So a member of staff who chose
     * German would have written «Adresse (Slug): …» into a record that sits for ever beside Ukrainian
     * ones, and no test would have reddened: a journal line is data, and data has no language switch.
     * `JournalsCatalogueChanges::inTheDefaultLanguage()` is what holds it, and this is what would
     * notice if it went.
     */
    public function test_a_line_saved_by_a_german_speaking_member_of_staff_is_still_ukrainian(): void
    {
        $this->owner->forceFill(['locale' => 'de'])->save();
        $this->actingAs($this->owner->fresh());

        $category = $this->category('tents-de', 'Намети');
        $this->editCategory($category, ['slug' => 'tents-de-2']);

        $this->assertSame(['Адреса (slug): «tents-de» → «tents-de-2»'], $this->notes(CatalogueEvent::CATEGORY));
    }

    /** @return list<string> the sentences of the updates, in the order written */
    private function notes(string $subject = CatalogueEvent::PRODUCT): array
    {
        return CatalogueEvent::query()->where('subject', $subject)->where('type', CatalogueEvent::UPDATED)->orderBy('id')->get()
            ->map(fn (CatalogueEvent $e) => $e->sentence())->all();
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    private function productWindow(CatalogueProduct $product): string
    {
        $test = Livewire::test(ListCatalogueProducts::class)->mountTableAction('journal', $product);

        return $test->instance()->getMountedAction()->getModalContent()->render();
    }

    public function test_a_changed_product_leaves_one_line_per_field_with_actor_time_label_and_old_to_new(): void
    {
        $product = $this->product();
        $this->assertSame(1, CatalogueEvent::count());

        $this->edit($product, ['slug' => 'hunter-2', 'deposit_amount' => 3700, 'is_published' => true]);

        $this->assertSame([
            'Slug: «hunter» → «hunter-2»',
            'Опублікований на сайті: «ні» → «так»',
            'Застава, грн: порожньо → «3700»',
        ], $this->notes());
        $line = CatalogueEvent::where('field', 'slug')->first();
        $this->assertSame($this->owner->id, $line->actor_id);
        $this->assertSame($product->id, $line->subject_id);
        $this->assertEqualsWithDelta(now()->timestamp, $line->occurred_at->timestamp, 5);
    }

    public function test_the_save_without_changes_writes_nothing_even_twice(): void
    {
        $product = $this->product();
        $before = CatalogueEvent::count();

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])->call('save')->assertHasNoFormErrors();
        $this->edit($product, ['slug' => 'hunter']);
        $this->edit($product, ['deposit_amount' => '']);
        $this->edit($product, ['tariff' => ['price_next' => '60.00']]);

        $this->assertSame($before, CatalogueEvent::count());
    }

    public function test_a_choice_is_said_by_the_option_of_the_screen_not_by_its_id(): void
    {
        $tents = $this->category('tents', 'Намети');
        $bags = $this->category('bags', 'Рюкзаки');
        $product = $this->product('hunter', $tents);

        $this->edit($product, ['catalogue_category_id' => $bags->id, 'tariff' => ['weekend_mode' => 'disabled']]);

        $this->assertSame([
            'Категорія: «Намети» → «Рюкзаки»',
            'Акція вихідних: порожньо → «Вимкнена для цього товару»',
        ], $this->notes());
    }

    public function test_translations_say_which_language_and_the_tariff_tiers_say_which_day(): void
    {
        $product = $this->product();

        $this->edit($product, [
            'translations' => ['uk' => ['name' => 'Мисливець 2'], 'ru' => ['extra_info' => 'Тент и колышки']],
            'tariff' => ['tier_count' => 5],
            'tariff_tiers' => [1 => 100, 2 => 95, 3 => 80],
        ]);

        $this->assertSame([
            'Назва (українська): «Мисливець» → «Мисливець 2»',
            'Прокатна довідка (русский): порожньо → «Тент и колышки»',
            'Довжина сходів (днів): «3» → «5»',
            'Сходинки тарифу, день 2: «90» → «95»',
            'Сходинки тарифу, день 3: порожньо → «80»',
        ], $this->notes());
    }

    public function test_a_day_that_the_form_no_longer_renders_is_still_said_in_words(): void
    {
        $product = $this->product();

        // Day 2 is gone from the screen (one day is rendered), and its line borrows the words of day 1.
        $this->edit($product, ['tariff' => ['tier_count' => 1]]);

        $this->assertSame([
            'Довжина сходів (днів): «3» → «1»',
            'Сходинки тарифу, день 2: «90» → порожньо',
        ], $this->notes());
    }

    public function test_with_no_day_on_the_screen_at_all_the_line_still_has_words(): void
    {
        // The form always renders at least day 1 (range(1, 0) is [1, 0], a quirk of the screen, see the report),
        // so the last-resort wording is reached through the journal itself.
        CatalogueJournal::record($this->owner, CatalogueEvent::PRODUCT, 1, 'Х', ['tariff_tiers.4' => '10'], ['tariff_tiers.4' => null], []);

        $this->assertSame(['Сходинки тарифу, день 4: «10» → порожньо'], $this->notes());
    }

    public function test_a_vanished_day_borrows_the_words_of_a_day_that_is_on_the_screen(): void
    {
        $fields = ['tariff_tiers.1' => ['label' => 'Сходи, день 1', 'options' => []]];

        CatalogueJournal::record($this->owner, CatalogueEvent::PRODUCT, 1, 'Х', ['tariff_tiers.14' => '10'], ['tariff_tiers.14' => null], $fields);

        $this->assertSame(['Сходи, день 14: «10» → порожньо'], $this->notes());
    }

    public function test_the_journal_says_the_label_it_is_handed_not_one_of_its_own(): void
    {
        $fields = ['slug' => ['label' => 'Адреса товару', 'options' => []], 'is_published' => ['label' => 'Видно на сайті', 'options' => []]];

        CatalogueJournal::record($this->owner, CatalogueEvent::PRODUCT, 1, 'Х', ['slug' => 'a', 'is_published' => false], ['slug' => 'b', 'is_published' => true], $fields);

        $this->assertSame(['Адреса товару: «a» → «b»', 'Видно на сайті: «ні» → «так»'], $this->notes());
    }

    public function test_a_changed_key_with_no_label_on_the_form_stops_the_save(): void
    {
        $this->expectException(LogicException::class);
        CatalogueJournal::record($this->owner, CatalogueEvent::PRODUCT, 1, 'Х', ['slug' => 'a'], ['slug' => 'b'], []);
    }

    public function test_a_product_made_on_the_screen_leaves_a_created_line_and_no_field_lines(): void
    {
        $this->product('hunter');

        $this->assertSame(['Товар створено'], CatalogueEvent::all()->map->sentence()->all());
        // P-670: the admin says a thing by its Ukrainian name; «Охотник» is this product's Russian one.
        $this->assertSame('Мисливець', CatalogueEvent::first()->subject_label, 'the line is headed by the name');
        $this->assertSame($this->owner->id, CatalogueEvent::first()->actor_id);
    }

    public function test_a_product_deleted_on_its_own_page_and_in_a_bulk_leaves_a_line(): void
    {
        $one = $this->product('one');
        $two = $this->product('two');
        $three = $this->product('three');

        Livewire::test(EditCatalogueProduct::class, ['record' => $one->getRouteKey()])->callAction('delete');
        Livewire::test(ListCatalogueProducts::class)->callTableBulkAction('delete', [$two, $three]);

        $this->assertDatabaseMissing('catalogue_products', ['slug' => 'one']);
        $lines = CatalogueEvent::where('type', CatalogueEvent::DELETED)->orderBy('id')->get();
        $this->assertSame([$one->id, $two->id, $three->id], $lines->pluck('subject_id')->all());
        $this->assertSame(['Товар видалено'], $lines->map->sentence()->unique()->values()->all());
        $this->assertSame('Мисливець', $lines->first()->subject_label);
    }

    public function test_every_field_of_the_product_form_is_covered_or_is_derived(): void
    {
        $product = $this->product();
        $fields = Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])->instance()->journalFields();
        $page = Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])->instance();
        $snapshot = array_keys(CatalogueJournal::productSnapshot($product, $page->journalColumns()));

        // Not in the journal on purpose: derived from variants (article, price), the id in legacy, and
        // P-668's «Категорії» - membership in the pivot, which is not a column of the row at all and is
        // written through `CategoryMembership` (the mass actions of P-09 leave no line for it either).
        // P-687's `supplier_description` is read-only and never dehydrated, like `article`: the form cannot change it.
        $derived = ['article', 'price', 'legacy_id', 'categories', 'supplier_description'];
        $form = array_values(array_diff(array_keys($fields), $derived));

        $tiers = fn (array $keys) => array_values(array_filter($keys, fn ($k) => str_starts_with($k, 'tariff_tiers.')));
        $plain = fn (array $keys) => array_values(array_diff($keys, $tiers($keys)));

        $this->assertSame([], array_values(array_diff($plain($form), $snapshot)), 'a field of the form the journal does not compare');
        $this->assertSame([], array_values(array_diff($snapshot, $form)), 'a compared key the form has no label for');
        // P-655 added «Комплектація», one per language: twelve texts became fourteen. P-674 opened two
        // more languages (de, en), and seven text fields each is what turned fourteen into twenty-eight.
        // Counted, not spelled: the languages are `config('locales.content')` and the next one added
        // there must move this number, which is the whole point of its being here.
        $texts = 7 * count((array) config('locales.content'));
        $this->assertSame(28, $texts, 'seven text fields in each of the four languages');
        $this->assertCount(10 + $texts + 4, $plain($form), 'ten columns, the texts of every language and four tariff fields');
        $this->assertSame(['tariff_tiers.1', 'tariff_tiers.2', 'tariff_tiers.3'], $tiers($form), 'and the days of the tariff the screen shows');
    }

    public function test_the_words_come_from_the_form_not_from_a_copy(): void
    {
        $product = $this->product();
        $page = html_entity_decode($this->get(CatalogueProductResource::getUrl('edit', ['record' => $product]))->assertOk()->getContent());
        $fields = Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])->instance()->journalFields();

        foreach (['slug', 'short_name', 'is_rentable', 'is_published', 'catalogue_category_id', 'servicing_days', 'deposit_amount', 'tariff.price_next'] as $key) {
            $this->assertNotSame('', $fields[$key]['label'], $key);
            $this->assertStringContainsString(preg_replace('/ \(.*\)$/u', '', $fields[$key]['label']), $page, "«{$fields[$key]['label']}» ({$key}) is not on the screen");
        }
        $this->assertSame('Застава, грн', $fields['deposit_amount']['label']);
        $this->assertSame('Здається в прокат', $fields['is_rentable']['label']);
    }

    public function test_the_journal_opens_from_the_list_and_reads_without_codes(): void
    {
        // P-457: the line carries the MINUTE of the moment it was written, and the assertion at the end asks the clock again. Left running, the minute
        // can turn between the two (the window is a few tenths of a second wide, measured with a probe that waited for the edge). A frozen clock makes both the same minute.
        $this->freezeTime();
        $product = $this->product();
        $this->get(CatalogueProductResource::getUrl('index'))->assertOk()->assertSee('Журнал');

        $this->edit($product, ['short_name' => 'Hunter 2+1', 'servicing_days' => 4]);
        $words = $this->text($this->productWindow($product));

        $this->assertStringContainsString('Артем Власник', $words);
        $this->assertStringContainsString('Коротка назва для дошки: порожньо → «Hunter 2+1»', $words);
        $this->assertStringContainsString('Днів на обслуговування: «1» → «4»', $words);
        $this->assertStringNotContainsString('short_name', $words);
        $this->assertStringNotContainsString('servicing_days', $words);
        // The moment is the point's, not UTC (P-237).
        $this->assertStringContainsString(ShopTime::format(now()), $words);
    }

    public function test_the_window_of_one_product_does_not_show_another_and_the_list_window_names_the_subject(): void
    {
        $one = $this->product('one');
        $two = $this->product('two');
        $this->edit($one, ['servicing_days' => 5]);

        $this->assertStringContainsString('Днів на обслуговування', $this->text($this->productWindow($one)));
        $this->assertStringNotContainsString('Днів на обслуговування', $this->text($this->productWindow($two)));

        Livewire::test(EditCatalogueProduct::class, ['record' => $two->getRouteKey()])->callAction('delete');
        $list = Livewire::test(ListCatalogueProducts::class)->mountAction('journal');
        $all = $this->text($list->instance()->getMountedAction()->getModalContent()->render());
        $this->assertStringContainsString('Товар видалено', $all, 'a deleted product has no row to open, so the list window keeps its line');
        $this->assertStringContainsString('Мисливець', $all);
    }

    public function test_a_long_text_is_cut_in_the_sentence_but_kept_whole_in_the_line(): void
    {
        $product = $this->product();
        $long = str_repeat('Опис ', 80);

        $this->edit($product, ['translations' => ['ru' => ['description' => $long]]]);

        $line = CatalogueEvent::where('field', 'translations.ru.description')->firstOrFail();
        $this->assertSame($long, $line->new_value);
        $this->assertStringContainsString('…', $line->sentence());
        $this->assertLessThan(300, mb_strlen($line->sentence()));
    }

    public function test_a_category_changed_deleted_and_made_on_the_screen_leaves_lines(): void
    {
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => 'tents', 'is_active' => true, 'translations' => ['ru' => ['name' => 'Палатки']]])
            ->call('create')->assertHasNoFormErrors();
        $category = CatalogueCategory::where('slug', 'tents')->firstOrFail();
        $this->assertSame(['Категорія створена'], CatalogueEvent::where('subject', 'category')->get()->map->sentence()->all());

        $parent = $this->category('gear', 'Снаряжение');
        $this->editCategory($category, ['slug' => 'tents-2', 'is_active' => false, 'parent_id' => $parent->id, 'translations' => ['uk' => ['name' => 'Намети'], 'ru' => ['seo_keywords' => 'палатка']]]);

        $this->assertSame([
            'Батьківська категорія: порожньо → «Снаряжение»',
            'Адреса (slug): «tents» → «tents-2»',
            'Активна: «так» → «ні»',
            'Назва (українська): порожньо → «Намети»',
            'SEO-ключові слова (русский): порожньо → «палатка»',
        ], $this->notes(CatalogueEvent::CATEGORY));

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])->callAction('delete');
        $gone = CatalogueEvent::where('type', 'deleted')->firstOrFail();
        $this->assertSame('Категорія видалена', $gone->sentence());
        // P-670: by the time it is deleted the category has a Ukrainian name, so the line carries it.
        $this->assertSame('Намети', $gone->subject_label);
    }

    public function test_a_category_save_without_changes_writes_nothing_and_its_journal_opens(): void
    {
        $category = $this->category();
        $this->editCategory($category, ['slug' => 'tents']);
        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])->call('save');
        $this->assertSame(0, CatalogueEvent::count());

        $this->editCategory($category, ['slug' => 'tents-x']);
        $this->get(CatalogueCategoryResource::getUrl('index'))->assertOk()->assertSee('Журнал');
        $test = Livewire::test(ListCatalogueCategories::class)->mountTableAction('journal', $category);
        $this->assertStringContainsString('Адреса (slug): «tents» → «tents-x»', $this->text($test->instance()->getMountedAction()->getModalContent()->render()));
    }

    public function test_bulk_delete_of_categories_writes_a_line_only_for_those_that_went(): void
    {
        $free = $this->category('free', 'Свободная');
        $held = $this->category('held', 'Занятая');
        $product = $this->product('p', $held);

        Livewire::test(ListCatalogueCategories::class)->callTableBulkAction('delete', [$free, $held]);

        $this->assertDatabaseHas('catalogue_categories', ['id' => $held->id]);
        $lines = CatalogueEvent::where('type', 'deleted')->get();
        $this->assertSame([$free->id], $lines->pluck('subject_id')->all());
        $this->assertSame('Свободная', $lines->first()->subject_label);
    }

    public function test_a_line_is_neither_edited_nor_deleted_and_may_have_no_actor(): void
    {
        $line = CatalogueEvent::create(['subject' => 'product', 'subject_id' => 1, 'type' => 'updated', 'actor_id' => null, 'field' => 'slug', 'label' => 'Slug', 'old_value' => 'a', 'new_value' => 'b', 'occurred_at' => now()]);
        $this->assertSame('з оболонки сервера', $line->actorLabel());

        try {
            $line->update(['label' => 'x']);
            $this->fail('edited');
        } catch (LogicException) {
        }
        $this->expectException(LogicException::class);
        $line->delete();
    }

    private function legacy(int $count, string $suffix): FakeLegacyCatalogueSource
    {
        $source = (new FakeLegacyCatalogueSource)->addCategory(1, 0, 'Палатки'.$suffix, true, 'Намети');
        for ($i = 1; $i <= $count; $i++) {
            $source->addProduct(
                productId: 100 + $i, prokatId: 900 + $i, categoryId: 1, url: "tent-{$i}",
                enabled: true,
                prokatName: "Название {$i}{$suffix}", productName: "База {$i}",
                prokatDescription: 'Описание', productDescription: null,
                productSummary: null, prokatExtraInfo: null,
                depositPrice: 100.0 * $i, minimumRentalDaysOverride: 0, weekendMode: -1,
                maximumQuantity: 2, bufferDays: 1,
                prices: [1 => 100, 2 => 90], priceNext: 50,
            );
        }

        return $source;
    }

    /**
     * The trap of the card: the import writes the catalogue too, and a line per product on every run
     * would bury the lines of people. A first run creates 40 products, a second changes every one of
     * them; the journal does not move by a single line either time, while a person's edit of an
     * imported product still writes its one.
     */
    public function test_an_import_run_leaves_no_line_on_the_journal_while_an_edit_of_an_imported_product_does(): void
    {
        $before = CatalogueEvent::count();

        (new CatalogueImporter($this->legacy(40, '')))->import();
        $this->assertSame(40, CatalogueProduct::count());
        $this->assertSame($before, CatalogueEvent::count(), 'creating 40 products wrote lines');

        (new CatalogueImporter($this->legacy(40, ' v2')))->import();
        $this->assertSame('Название 7 v2', CatalogueProduct::where('legacy_id', 107)->firstOrFail()->translations->firstWhere('locale', 'ru')->name, 'the second run did change the products');
        $this->assertSame($before, CatalogueEvent::count(), 'updating 40 products wrote lines');

        $this->edit(CatalogueProduct::where('legacy_id', 107)->firstOrFail(), ['servicing_days' => 9]);
        $this->assertSame($before + 1, CatalogueEvent::count(), 'the person\'s edit is exactly one line');
    }

    public function test_the_numbers_of_the_catalogue_reconciliation_do_not_move_because_of_the_journal(): void
    {
        $source = $this->legacy(5, '');
        (new CatalogueImporter($source))->import();
        $before = (new CatalogueReconciler($source))->run();

        // A person looks at it and saves it unchanged, and opens the journal: the figures are the same.
        $product = CatalogueProduct::where('legacy_id', 103)->firstOrFail();
        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])->call('save');
        $this->productWindow($product);
        $after = (new CatalogueReconciler($source))->run();

        $this->assertTrue($before->ok, implode("\n", $before->lines));
        $this->assertSame($before->lines, $after->lines);
        $this->assertSame(0, CatalogueEvent::count());
    }
}
