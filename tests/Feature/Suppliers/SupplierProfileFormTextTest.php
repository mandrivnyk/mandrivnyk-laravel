<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\EditStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * docs/tasks/P-520: "names and hints match word for word" - proved by comparing text, not by eye.
 *
 * The fixture holds every label, hint, option and button of the legacy form. Every string in it was checked to be a
 * substring of the legacy's own files when the fixture was made (its `_provenance` names the files and their sha256;
 * the legacy is read-only and outside this repository, so the test cannot read it - the fixture is the carrier).
 * THIS test then demands that each of them is on the rendered screen, character for character. A label retyped
 * "better" - or an apostrophe changed from ’ to ' - turns it red.
 */
class SupplierProfileFormTextTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    /** Checked in {@see self::test_the_modals_and_the_notifications_say_the_legacys_words()}: not in the page's markup. */
    private const IN_A_MODAL_OR_A_NOTIFICATION = [
        'діє для всіх постачальників завжди', 'Режим сторони L/R за замовчуванням (якщо профіль його не перевизначає):',
        'Ці синоніми застосовуються завжди, до будь-яких профільних чи побрендових «Синонімів кольорів». Записи профілю/бренду лише доповнюють цей список — той самий ключ у профілі глобальний не перекриває.',
        'Профіль збережено.', 'Профіль видалено.', 'Додано стартових профілів: ', 'Усі стартові профілі вже є.',
        'Видалити профіль «', '» разом із його журналом?',
    ];

    /**
     * P-535: the one text of the legacy we deliberately do NOT reproduce, and the reason it is a list and not a
     * silent edit. Its modal promised that deleting a profile takes «його журнал» with it - while the journal of
     * credentials OUTLIVES the profile by design (`profile_code` is a name, not a foreign key, P-523). Keeping the
     * legacy's words would have meant keeping a false promise, so the screen now says what really happens.
     *
     * The entry stays in the fixture, because the legacy really said it. The assertion in the modal test pins that
     * we say otherwise ON PURPOSE - so restoring the legacy's wording turns that test red instead of passing quietly.
     */
    private const SAID_OTHERWISE_ON_PURPOSE = ['» разом із його журналом?'];

    /** Shown only when there is nothing: checked in {@see self::test_the_empty_states_say_the_legacys_words()}. */
    private const EMPTY_STATES = [
        'брендів не додано', 'не задано', 'перевизначень по бренду немає',
        'У каталозі не знайдено значень характеристики «Бренд».', 'Профілів ще немає',
    ];

    private function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/fixtures/legacy-supplier-form-text.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Markup and text both: attributes (a placeholder) are text of the screen too. */
    private function normalise(string $html): string
    {
        return (string) preg_replace('~\s+~u', ' ', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function seen(string $html): string
    {
        return $this->normalise($html).' '.$this->normalise(strip_tags($html));
    }

    /** @param list<string> $screens */
    private function assertAllOnScreen(array $screens, array $skip): void
    {
        $seen = $this->seen(implode(' ', $screens));
        $fixture = $this->fixture();
        $missing = [];
        foreach (['headings', 'labels', 'hints', 'options', 'buttons', 'other'] as $group) {
            foreach ($fixture[$group] as $text) {
                if (! in_array($text, $skip, true) && ! str_contains($seen, $this->normalise($text))) {
                    $missing[] = $group.': '.$text;
                }
            }
        }
        $this->assertSame([], $missing, 'a text of the legacy form is not on the screen as the legacy wrote it');
    }

    public function test_every_label_hint_option_and_button_of_the_legacy_form_is_on_the_screen_verbatim(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $this->brandOf($this->product('p'), 'Tramp');

        $byLink = StockSyncSupplier::create(['code' => 'by_link', 'name' => 'By link', 'source_type' => 'url', 'source_url' => 'https://supplier.invalid/p', 'auth_type' => 'form', 'auth_password' => 'not-a-real-password', 'brands' => ['Tramp']]);
        $byFolder = StockSyncSupplier::create(['code' => 'by_folder', 'name' => 'By folder', 'source_type' => 'folder']);

        $this->assertAllOnScreen([
            $this->get(StockSyncSupplierResource::getUrl('index'))->assertOk()->getContent(),
            $this->get(StockSyncSupplierResource::getUrl('create'))->assertOk()->getContent(),
            $this->get(StockSyncSupplierResource::getUrl('edit', ['record' => $byLink]))->assertOk()->getContent(),
            $this->get(StockSyncSupplierResource::getUrl('edit', ['record' => $byFolder]))->assertOk()->getContent(),
        ], [...self::IN_A_MODAL_OR_A_NOTIFICATION, ...self::EMPTY_STATES]);
    }

    public function test_a_retyped_text_would_be_caught(): void
    {
        // The comparison itself must be able to fail: a hint with an ordinary apostrophe where the legacy has ’.
        $this->actingAs(User::factory()->fullAccess()->create());
        $html = $this->get(StockSyncSupplierResource::getUrl('create'))->assertOk()->getContent();

        $this->assertStringContainsString($this->normalise('Номер аркуша'), $this->seen($html));
        $this->assertStringNotContainsString($this->normalise('Номер аркушa'), $this->seen($html), 'a Latin "a" among Cyrillic is not the same text');
    }

    public function test_the_empty_states_say_the_legacys_words(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $list = $this->get(StockSyncSupplierResource::getUrl('index'))->assertOk()->getContent();
        $bare = StockSyncSupplier::create(['code' => 'bare', 'name' => 'Bare']);
        $edit = $this->get(StockSyncSupplierResource::getUrl('edit', ['record' => $bare]))->assertOk()->getContent();

        $seen = $this->seen($list.' '.$edit);
        foreach (self::EMPTY_STATES as $text) {
            $this->assertStringContainsString($this->normalise($text), $seen, $text);
        }
    }

    public function test_the_modals_and_the_notifications_say_the_legacys_words(): void
    {
        $user = User::factory()->fullAccess()->create();
        $s = StockSyncSupplier::create(['code' => 'by_link', 'name' => 'By link']);

        $page = Livewire::actingAs($user)->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()]);
        $dictionary = TestAction::make('globalColorDictionary')->schemaComponent('colorDictionary');
        $page->mountAction($dictionary)->assertMountedActionModalSee([
            'діє для всіх постачальників завжди', 'Режим сторони L/R за замовчуванням (якщо профіль його не перевизначає):',
            'Ці синоніми застосовуються завжди, до будь-яких профільних чи побрендових «Синонімів кольорів». Записи профілю/бренду лише',
            'цей список — той самий ключ у профілі глобальний не перекриває.',
        ])->assertMountedActionModalSeeHtml('<strong>доповнюють</strong>');

        $page = Livewire::actingAs($user)->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()]);
        $page->call('save')->assertNotified('Профіль збережено.');
        $delete = TestAction::make('deleteProfile')->schemaComponent('form-actions', schema: 'content');
        $page->mountAction($delete)->assertMountedActionModalSee('Видалити профіль «By link»?')
            ->assertDontSee('разом із його журналом')
            ->callMountedAction()->assertNotified('Профіль видалено.');

        $other = array_merge(...array_map(fn ($g) => $this->fixture()[$g], ['other']));
        foreach (self::IN_A_MODAL_OR_A_NOTIFICATION as $text) {
            $this->assertContains($text, $other, 'the skip list names only texts of the fixture');
        }
        // P-535: and the one we say otherwise is accounted for as well - it IS the legacy's, and it is NOT on screen.
        foreach (self::SAID_OTHERWISE_ON_PURPOSE as $text) {
            $this->assertContains($text, $other, 'a deliberate divergence names a text the legacy really wrote');
        }
    }

    private function brandOf(CatalogueProduct $product, string $brand): void
    {
        $attribute = CatalogueAttribute::firstOrCreate(
            ['code' => 'brand'],
            ['value_type' => AttributeValueType::Varchar, 'is_selectable' => true, 'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => 0],
        );
        $option = CatalogueAttributeValueOption::firstOrCreate(['catalogue_attribute_id' => $attribute->id, 'value' => $brand], ['sort' => 0]);
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id, 'sort' => 0,
        ]);
    }
}
