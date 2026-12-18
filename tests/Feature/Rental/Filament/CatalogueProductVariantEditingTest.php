<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Catalogue\VariantEditor;
use App\Modules\Rental\Catalogue\VariantPriceImpact;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use LogicException;
use Tests\Concerns\AssertsNotificationBody;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * docs/tasks/P-64-create-variant.md: create, edit and delete a variant from
 * the product card. The owner's choice, which these tests pin: only a variant
 * without `legacy_id` can be changed; an imported one is read-only — on the
 * screen (no buttons, a sentence instead) and in the action (refused).
 * Ends with the whole road a product made by a person has to travel to get a
 * price and an article.
 */
class CatalogueProductVariantEditingTest extends TestCase
{
    use AssertsNotificationBody;
    use CreatesRealOrder;
    use RefreshDatabase;

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        static $n = 0;
        $n++;

        return CatalogueProduct::create(array_merge([
            'slug' => "variant-edit-product-{$n}",
            'is_rentable' => true,
            'servicing_days' => 1,
        ], $overrides));
    }

    private function makeVariant(CatalogueProduct $product, VariantCondition $condition, array $overrides = []): CatalogueProductVariant
    {
        return CatalogueProductVariant::create(array_merge([
            'catalogue_product_id' => $product->id,
            'condition' => $condition,
        ], $overrides));
    }

    private function editPage(CatalogueProduct $product)
    {
        return Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()]);
    }

    private function formData(array $overrides = []): array
    {
        return array_replace_recursive([
            'condition' => 'used',
            'names' => ['uk' => 'Колір: хакі', 'ru' => 'Цвет: хаки'],
            'article' => 'TENT-BU',
            'barcode' => '4820000000123',
            'price' => 3800,
            'sort' => 0,
        ], $overrides);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->staff()->create());
    }

    public function test_a_variant_is_created_with_its_fields_and_its_names_and_without_a_legacy_id(): void
    {
        $product = $this->makeProduct();

        $this->editPage($product)
            ->callAction('createVariant', data: $this->formData())
            ->assertHasNoFormErrors();

        $variant = CatalogueProductVariant::where('catalogue_product_id', $product->id)->firstOrFail();
        $this->assertNull($variant->legacy_id);
        $this->assertSame(VariantCondition::Used, $variant->condition);
        $this->assertSame('TENT-BU', $variant->article);
        $this->assertSame('4820000000123', $variant->barcode);
        $this->assertSame('3800.00', $variant->price);
        $this->assertTrue($variant->is_available, 'availability is not on the form and keeps the column default');
        $this->assertEquals(
            ['uk' => 'Колір: хакі', 'ru' => 'Цвет: хаки'],
            $variant->translations()->pluck('name', 'locale')->all()
        );
    }

    public function test_an_empty_name_locale_creates_no_translation_row_and_blank_identifiers_become_null(): void
    {
        $product = $this->makeProduct();

        $this->editPage($product)->callAction('createVariant', data: $this->formData([
            'names' => ['uk' => '', 'ru' => 'Только русский'],
            'article' => '  ',
            'barcode' => '',
            'price' => null,
        ]));

        $variant = CatalogueProductVariant::where('catalogue_product_id', $product->id)->firstOrFail();
        $this->assertSame(['ru' => 'Только русский'], $variant->translations()->pluck('name', 'locale')->all());
        $this->assertNull($variant->article);
        $this->assertNull($variant->barcode);
        $this->assertNull($variant->price);
    }

    public function test_the_form_rejects_a_missing_condition_a_negative_price_and_a_negative_sort(): void
    {
        $product = $this->makeProduct();

        $this->editPage($product)
            ->callAction('createVariant', data: $this->formData(['condition' => null]))
            ->assertHasActionErrors(['condition' => 'required']);

        $this->editPage($product)
            ->callAction('createVariant', data: $this->formData(['price' => -5]))
            ->assertHasActionErrors(['price']);

        $this->editPage($product)
            ->callAction('createVariant', data: $this->formData(['sort' => -1]))
            ->assertHasActionErrors(['sort']);

        $this->assertSame(0, CatalogueProductVariant::count());
    }

    public function test_a_hand_made_variant_is_edited_and_its_names_follow(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['article' => 'OLD', 'price' => 100]);
        $variant->translations()->create(['locale' => 'uk', 'name' => 'Стара назва']);
        $variant->translations()->create(['locale' => 'ru', 'name' => 'Старое имя']);

        $this->editPage($product)
            ->callAction('editVariant', data: $this->formData([
                'condition' => 'new',
                'names' => ['uk' => '', 'ru' => 'Новое имя'],
                'article' => 'NEW-ART',
                'price' => 250,
                'sort' => 3,
            ]), arguments: ['variant' => $variant->id])
            ->assertHasNoFormErrors();

        $variant->refresh();
        $this->assertSame('NEW-ART', $variant->article);
        $this->assertSame('250.00', $variant->price);
        $this->assertSame(3, $variant->sort);
        $this->assertSame(['ru' => 'Новое имя'], $variant->translations()->pluck('name', 'locale')->all(), 'a cleared locale loses its row, the other is rewritten');
    }

    public function test_the_edit_form_is_filled_with_the_variants_current_values(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::Used, ['article' => 'FILLED', 'barcode' => '111', 'price' => 900, 'sort' => 4]);
        $variant->translations()->create(['locale' => 'ru', 'name' => 'Цвет: серый']);

        $this->editPage($product)
            ->mountAction('editVariant', arguments: ['variant' => $variant->id])
            ->assertActionDataSet(fn (array $data): bool => $data['condition'] === 'used'
                && $data['article'] === 'FILLED'
                && $data['barcode'] === '111'
                && $data['names']['ru'] === 'Цвет: серый'
                && (int) $data['sort'] === 4);
    }

    public function test_a_hand_made_variant_is_deleted_with_its_names(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New);
        $variant->translations()->create(['locale' => 'ru', 'name' => 'Имя']);

        $this->editPage($product)->callAction('deleteVariant', arguments: ['variant' => $variant->id]);

        $this->assertDatabaseMissing('catalogue_product_variants', ['id' => $variant->id]);
        $this->assertSame(0, CatalogueVariantTranslation::count());
    }

    public function test_a_variant_named_by_an_order_line_is_not_deleted_and_the_reason_is_said(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['price' => 500]);
        OrderItem::create([
            'order_id' => $this->realOrderId(),
            'catalogue_product_id' => $product->id,
            'catalogue_product_variant_id' => $variant->id,
            'kind' => OrderItemKind::Sale,
            'name_snapshot' => 'Tent',
            'unit_price' => '500', 'quantity' => '1', 'total_price' => '500',
        ]);

        $this->editPage($product)
            ->callAction('deleteVariant', arguments: ['variant' => $variant->id])
            ->assertNotified('Неможливо видалити варіант');

        $this->assertDatabaseHas('catalogue_product_variants', ['id' => $variant->id]);
    }

    public function test_an_imported_variant_cannot_be_edited_or_deleted_even_by_a_crafted_request(): void
    {
        $product = $this->makeProduct();
        $imported = $this->makeVariant($product, VariantCondition::Used, ['article' => 'FROM-ETL', 'price' => 3500, 'legacy_id' => 555]);

        $this->editPage($product)
            ->callAction('editVariant', data: $this->formData(['article' => 'HACKED', 'price' => 1]), arguments: ['variant' => $imported->id])
            ->assertNotified('Цей варіант не редагується');

        $this->editPage($product)
            ->callAction('deleteVariant', arguments: ['variant' => $imported->id])
            ->assertNotified('Цей варіант не редагується');

        $imported->refresh();
        $this->assertSame('FROM-ETL', $imported->article);
        $this->assertSame('3500.00', $imported->price);
    }

    public function test_a_variant_of_another_product_cannot_be_changed_through_this_card(): void
    {
        $product = $this->makeProduct();
        $other = $this->makeVariant($this->makeProduct(), VariantCondition::New, ['article' => 'ELSEWHERE']);

        $this->editPage($product)
            ->callAction('deleteVariant', arguments: ['variant' => $other->id]);

        $this->assertDatabaseHas('catalogue_product_variants', ['id' => $other->id, 'article' => 'ELSEWHERE']);
    }

    public function test_the_editor_itself_refuses_an_imported_variant(): void
    {
        $imported = $this->makeVariant($this->makeProduct(), VariantCondition::New, ['legacy_id' => 77]);

        $this->expectException(LogicException::class);

        (new VariantEditor)->update($imported, $this->formData());
    }

    public function test_a_real_http_request_gives_buttons_to_hand_made_rows_and_a_sentence_to_imported_ones(): void
    {
        $product = $this->makeProduct();
        $imported = $this->makeVariant($product, VariantCondition::Used, ['article' => 'IMPORTED-ART', 'legacy_id' => 901]);
        $manual = $this->makeVariant($product, VariantCondition::New, ['article' => 'MANUAL-ART', 'sort' => 5]);

        $response = $this->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString("wire:click=\"mountAction('createVariant')\"", $html);
        $this->assertStringContainsString("wire:click=\"mountAction('editVariant', { variant: {$manual->id} })\"", $html);
        $this->assertStringContainsString("wire:click=\"mountAction('deleteVariant', { variant: {$manual->id} })\"", $html);
        $this->assertStringNotContainsString("{ variant: {$imported->id} }", $html, 'no button may address an imported variant');
        $this->assertStringContainsString('з ETL, лише перегляд', $html);
        $this->assertStringContainsString('створено вручну', $html);
    }

    public function test_an_imported_row_explains_why_until_when_and_where_to_fix_it_now(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::Used, ['legacy_id' => 902]);

        $html = $this->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]))->assertOk()->getContent();

        $this->assertStringContainsString('з ETL, лише перегляд до перемикання', $html);
        $this->assertStringContainsString('Чому перенесені варіанти лише для перегляду', $html);
        $this->assertStringContainsString('Наступний імпорт перезаписує', $html);
        $this->assertStringContainsString('Так буде до перемикання', $html);
        $this->assertStringContainsString('Виправити зараз', $html);
        $this->assertStringContainsString('у старій адмінці', $html);
    }

    public function test_a_hand_made_row_carries_none_of_the_read_only_explanations(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::New, ['article' => 'ONLY-MANUAL']);

        $html = $this->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]))->assertOk()->getContent();

        $this->assertStringContainsString('створено вручну', $html);
        $this->assertStringNotContainsString('лише перегляд', $html);
        $this->assertStringNotContainsString('до перемикання', $html);
        $this->assertStringNotContainsString('Чому перенесені варіанти', $html);
        $this->assertStringNotContainsString('Виправити зараз', $html);
    }

    public function test_the_block_caption_no_longer_says_editing_is_not_foreseen_and_tells_the_two_kinds_apart(): void
    {
        $product = $this->makeProduct();

        $html = $this->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]))->assertOk()->getContent();

        $this->assertStringNotContainsString('редагування не передбачено', $html);
        $this->assertStringNotContainsString('цей екран нічого не записує', $html);
        $this->assertStringContainsString('Створені тут варіанти', $html);
        $this->assertStringContainsString('Перенесені з легасі приходять з ETL', $html);
    }

    public function test_the_edit_page_does_not_carry_the_create_pages_note(): void
    {
        $html = $this->get(EditCatalogueProduct::getUrl(['record' => $this->makeProduct()->getRouteKey()]))->assertOk()->getContent();

        $this->assertStringNotContainsString('не вводяться тут', $html);
    }

    public function test_the_create_page_opens_and_says_where_price_and_article_come_from(): void
    {
        $html = $this->get(CreateCatalogueProduct::getUrl())->assertOk()->getContent();

        $this->assertStringContainsString('Ціна й артикул товару на сайті не вводяться тут', $html);
        $this->assertStringContainsString('Спершу збережіть товар', $html);
        $this->assertStringContainsString('--col-span-default: 1 / -1', $html, 'the note spans the full width on the create page');
    }

    public function test_the_block_states_where_the_price_comes_from_right_now(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::New, ['article' => 'N-1', 'price' => 6000, 'sort' => 1]);

        $html = $this->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]))->assertOk()->getContent();

        $this->assertStringContainsString('Ціна товару на сайті: 6 000 грн з першого нового варіанта (б/в-варіанта немає), артикул N-1.', $html);
    }

    /**
     * `Livewire::test()->assertSee()` cannot see an action modal (same limit
     * `CatalogueCategoryDeletionGuardTest` documents), so this renders the
     * mounted action's own schema — the form as the person sees it, with the
     * live values typed into it.
     */
    public function test_the_form_says_beforehand_that_the_first_variant_sets_the_products_price(): void
    {
        $product = $this->makeProduct();

        $component = $this->editPage($product)
            ->mountAction('createVariant')
            ->setActionData($this->formData(['condition' => 'used', 'price' => 3800, 'article' => 'FIRST']));

        $html = (fn () => $this->getMountedActionSchema()->toHtml())->call($component->instance());

        $this->assertStringContainsString('Зараз: ціни немає (у товару немає жодного варіанта)', $html);
        $this->assertStringContainsString('Після збереження: 3 800 грн з б/в-варіанта, артикул FIRST', $html);
        $this->assertStringContainsString('Ціна товару на сайті зміниться одразу', $html);
    }

    public function test_the_preview_says_nothing_changes_for_a_new_variant_when_a_used_one_sets_the_price(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::Used, ['article' => 'BU', 'price' => 3800]);
        $product->load('variants');

        $sentence = VariantPriceImpact::previewSentence($product, null, ['condition' => 'new', 'price' => 5420, 'sort' => 1]);

        $this->assertStringContainsString('Ціна й артикул товару не зміняться', $sentence);
    }

    public function test_the_preview_sees_a_new_first_by_sort_variant_take_over_the_price_when_there_is_no_used_one(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product, VariantCondition::New, ['price' => 6000, 'sort' => 5]);
        $product->load('variants');

        $takesOver = VariantPriceImpact::previewSentence($product, null, ['condition' => 'new', 'price' => 5000, 'sort' => 1]);
        $behind = VariantPriceImpact::previewSentence($product, null, ['condition' => 'new', 'price' => 5000, 'sort' => 9]);

        $this->assertStringContainsString('Після збереження: 5 000 грн з першого нового варіанта', $takesOver);
        $this->assertStringContainsString('Ціна товару на сайті зміниться одразу', $takesOver);
        $this->assertStringContainsString('Ціна й артикул товару не зміняться', $behind);
    }

    public function test_a_used_variant_overrides_a_new_ones_price_and_deleting_it_gives_the_price_back(): void
    {
        $product = $this->makeProduct();
        $new = $this->makeVariant($product, VariantCondition::New, ['price' => 6000]);
        $used = $this->makeVariant($product, VariantCondition::Used, ['price' => 3800]);
        $product->load('variants');

        $this->assertStringContainsString('Після видалення: 6 000 грн з першого нового варіанта', VariantPriceImpact::deletionSentence($product, $used));
        $this->assertStringContainsString('Ціна й артикул товару не зміняться', VariantPriceImpact::deletionSentence($product, $new));
    }

    public function test_the_success_notice_and_the_products_form_fields_carry_the_new_price(): void
    {
        $product = $this->makeProduct();

        $this->editPage($product)
            ->callAction('createVariant', data: $this->formData())
            ->assertNotified('Варіант додано')
            ->assertSet('data.price', '3800.00')
            ->assertSet('data.article', 'TENT-BU');
    }

    /**
     * The card's own measure: a product a person makes from nothing must end
     * with a price and an article. Create the product through the form, open
     * its card over HTTP, add a б/в variant through the block, and read the
     * result everywhere a person would — the model, the card, the list.
     */
    public function test_a_product_made_by_a_person_from_nothing_ends_with_a_price_and_an_article(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm([
                'slug' => 'from-nothing',
                'is_rentable' => true,
                'servicing_days' => 1,
                'translations' => ['ru' => ['name' => 'Палатка с нуля']],
                'tariff' => ['currency' => 'UAH', 'price_next' => 60, 'tier_count' => 14],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = CatalogueProduct::where('slug', 'from-nothing')->firstOrFail();
        $this->assertNull($product->fresh()->load('variants')->price, 'before any variant: no price, not a zero');
        $this->assertNull($product->fresh()->load('variants')->article);

        $before = $this->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]))->assertOk()->getContent();
        $this->assertStringContainsString('ціни немає (у товару немає жодного варіанта)', $before);

        $this->editPage($product)
            ->callAction('createVariant', data: $this->formData(['article' => 'FROM-NOTHING-BU', 'price' => 4200]))
            ->assertHasNoFormErrors();

        $fresh = $product->fresh()->load('variants');
        $this->assertSame('4200.00', $fresh->price);
        $this->assertSame('FROM-NOTHING-BU', $fresh->article);

        $after = $this->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]))->assertOk()->getContent();
        $this->assertStringContainsString('Ціна товару на сайті: 4 200 грн з б/в-варіанта, артикул FROM-NOTHING-BU.', $after);
        $this->assertStringContainsString('створено вручну', $after);

        $this->get(ListCatalogueProducts::getUrl())->assertOk();
    }

    /** P-211: the notification of a refusal says why and what is allowed, not only that it is refused. */
    public function test_the_refusal_for_an_imported_variant_says_why_and_what_may_be_changed(): void
    {
        $product = $this->makeProduct();
        $imported = $this->makeVariant($product, VariantCondition::Used, ['article' => 'FROM-ETL', 'price' => 3500, 'legacy_id' => 556]);

        $this->editPage($product)
            ->callAction('editVariant', data: $this->formData(['article' => 'HACKED', 'price' => 1]), arguments: ['variant' => $imported->id]);

        $this->assertNotificationBody('Цей варіант не редагується', 'приходять з ETL і лише читаються', 'змінювати й видаляти можна тільки створені вручну');
    }

    public function test_the_refusal_to_delete_a_variant_in_an_order_names_the_blocker(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, VariantCondition::New, ['price' => 500]);
        OrderItem::create([
            'order_id' => $this->realOrderId(),
            'catalogue_product_id' => $product->id,
            'catalogue_product_variant_id' => $variant->id,
            'kind' => OrderItemKind::Sale,
            'name_snapshot' => 'Tent',
            'unit_price' => '500', 'quantity' => '1', 'total_price' => '500',
        ]);

        $this->editPage($product)->callAction('deleteVariant', arguments: ['variant' => $variant->id]);

        $this->assertNotificationBody('Неможливо видалити варіант', 'Позицій у замовленнях: 1');
    }

    /** P-211: after the change the person reads what the price of the product on the site now is. */
    public function test_the_notices_of_creating_saving_and_deleting_a_variant_say_the_price_on_the_site(): void
    {
        $product = $this->makeProduct();

        $page = $this->editPage($product)->callAction('createVariant', data: $this->formData());
        $this->assertNotificationBody('Варіант додано', 'Ціна товару на сайті: ');
        $variant = $product->variants()->firstOrFail();

        $page->callAction('editVariant', data: $this->formData(['price' => 4100]), arguments: ['variant' => $variant->id]);
        $this->assertNotificationBody('Варіант збережено', 'Ціна товару на сайті: ', '4 100');

        $page->callAction('deleteVariant', arguments: ['variant' => $variant->id]);
        $this->assertNotificationBody('Варіант видалено', 'Ціна товару на сайті: ');
    }
}
