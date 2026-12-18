<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\RentalShopSetting;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-151-settings-layout.md: the thirteen fields (twelve since P-152) are grouped in five
 * blocks and not stretched across the page. Only placement and width: the fields,
 * their labels and the notes under them are the ones P-93, P-108 and P-149 wrote.
 */
class ShopSettingsLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    /** Every field with the label and the note it had before P-151 (copied from the P-149 version of the page). */
    private const FIELDS = [
        // P-674: one field per language of `config('locales.content')`, labelled «Назва · <мова>» -
        // the journal quotes the label, so it has to stand alone. Russian is the one that is required.
        'name_uk' => ['Назва · Українська', 'Порожня, доки не введена: з іншої мови не підставляється.'],
        'name_ru' => ['Назва · Русский', null],
        'name_de' => ['Назва · Deutsch', 'Порожня, доки не введена: з іншої мови не підставляється.'],
        'name_en' => ['Назва · English', 'Порожня, доки не введена: з іншої мови не підставляється.'],
        'phone' => ['Телефон', 'Показується на вітрині і в тексті листів так, як записано.'],
        'sender_email' => ['Пошта відправника', 'Лише налаштування: самі по собі листи від цього не розсилаються.'],
        'hours_mode' => ['Години роботи', null],
        'hours_days' => ['Дні', null],
        'hours_from' => ['З', null],
        'hours_to' => ['До', null],
        'order_number_format' => ['Формат номера замовлення', 'Лише показ: у базі номер лишається числом. Пошук знаходить і число, і номер із префіксом.'],
        'deposit_document_percent' => ['Застава: частка грішми, коли залишено документ, %', '50 — половина (чинне правило). Зміна діє на нові замовлення; створені лишаються, як були.'],
        'deposit_documents' => ['Застава: прийнятні документи', 'Кожен документ — окремий запис (Enter).'],
        'deposit_forms' => ['Застава: форми внеску', 'Готівка, переказ на рахунок тощо. Документ — не форма внеску, а те, що зменшує суму.'],
    ];

    /** P-153: the blocks of P-151 are the four tabs; a tab holds its block(s) or, alone, the fields of its block. */
    private function blocks(): array
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $form = Livewire::test(ShopSettings::class)->instance()->form;

        $top = $form->getComponents();
        $this->assertCount(1, $top);
        $this->assertInstanceOf(Tabs::class, $top[0]);

        $blocks = [];
        foreach ($top[0]->getChildComponents() as $tab) {
            $inner = $tab->getChildComponents();
            if ($inner !== [] && $inner[0] instanceof Section) {
                foreach ($inner as $section) {
                    $blocks[$section->getHeading()] = $section;
                }
            } else {
                $blocks[$tab->getLabel()] = $tab;
            }
        }

        return $blocks;
    }

    private function fieldNames(object $component): array
    {
        return collect($component->getChildComponents())
            ->flatMap(fn ($c) => $c instanceof Grid ? $this->fieldNames($c) : [$c->getName()])
            ->all();
    }

    public function test_the_fields_sit_in_the_same_blocks_inside_the_tabs(): void
    {
        $blocks = $this->blocks();

        $this->assertSame(['Назва', 'Умови в шапці вітрини', 'Контакти', 'Знак', 'Години роботи', 'Замовлення', 'Застава', 'Вигляд строку', 'Вигляд списків', 'Акція', 'Закриті дні'], array_keys($blocks)); // P-393: the eighth block is the tab "Акція", alone; P-285/P-286: the sixth and the seventh blocks are the tabs "Вигляд строку" and "Вигляд списків", alone
        $this->assertSame([
            // P-674: a field per content language, and the terms grouped by TERM, each term in every language.
            'Назва' => ['name_uk', 'name_ru', 'name_de', 'name_en'],
            'Умови в шапці вітрини' => [
                'terms_delivery_uk', 'terms_delivery_ru', 'terms_delivery_de', 'terms_delivery_en',
                'terms_payment_uk', 'terms_payment_ru', 'terms_payment_de', 'terms_payment_en',
            ], // P-549, P-674
            'Контакти' => ['phone', 'sender_email'],
            'Знак' => ['brand_mark'], // P-548
            'Години роботи' => ['hours_mode', 'hours_days', 'hours_from', 'hours_to'],
            'Замовлення' => ['order_number_format'],
            'Застава' => ['deposit_document_percent', 'deposit_documents', 'deposit_forms'],
            'Вигляд строку' => ['term_format', 'term_days_place', 'term_tones', 'term_repeat'], // P-287 adds the tick and the choice to this tab
            'Вигляд списків' => ['list_grid'],
            'Акція' => ['weekend_enabled'], // P-393
            'Закриті дні' => ['blocked_dates'], // P-404
        ], array_map(fn ($b) => $this->fieldNames($b), $blocks));
    }

    public function test_the_pairs_stand_side_by_side(): void
    {
        $blocks = $this->blocks();

        $this->assertSame(2, $blocks['Назва']->getColumns('lg'), 'the names two in a row');
        $this->assertSame(2, $blocks['Контакти']->getColumns('lg'), 'phone and e-mail in one row');

        $grids = collect($blocks['Години роботи']->getChildComponents())->filter(fn ($c) => $c instanceof Grid);
        $this->assertCount(1, $grids);
        $this->assertSame(2, $grids->first()->getColumns('lg') ?? $grids->first()->getColumns('default'));
        $this->assertSame(['hours_from', 'hours_to'], $this->fieldNames($grids->first()), 'З and До are the pair');
    }

    public function test_the_page_opens_over_http_with_the_blocks_and_every_field_as_before(): void
    {
        $html = $this->actingAs(User::factory()->fullAccess()->create())
            ->get(ShopSettings::getUrl())->assertOk()->getContent();

        // P-152: thirteen minus the base of the deposit, which is not a setting. P-674: the name is one
        // field per content language, so ten plus however many languages there are.
        $this->assertCount(10 + count((array) config('locales.content')), self::FIELDS);
        $this->assertStringNotContainsString('deposit_base', $html);
        foreach (['Назва', 'Контакти'] as $heading) {
            $this->assertMatchesRegularExpression('/<h2[^>]*>\s*'.preg_quote($heading, '/').'\s*<\/h2>/u', $html, "block heading {$heading}");
        }
        foreach (['Назва й контакти', 'Години роботи', 'Замовлення', 'Застава'] as $tab) {
            $this->assertStringContainsString($tab, $html, "tab {$tab}");
        }
        foreach (self::FIELDS as $name => [$label, $note]) {
            $this->assertStringContainsString('data.'.$name, $html, "{$name} is on the page");
            $this->assertStringContainsString($label, $html, "label of {$name}");
            if ($note !== null) {
                $this->assertStringContainsString(e($note), $html, "note under {$name}");
            }
        }
        $this->assertStringContainsString('<form class="adm-set fi-sc-form"', $html, 'the form carries the width class');
        $this->assertStringContainsString('adm-set-days', $html);
        $this->assertStringContainsString('adm-set-pair', $html);
        $this->assertStringContainsString('adm-set-narrow', $html);
    }

    public function test_the_width_is_the_one_of_the_order_form(): void
    {
        $max = function (string $file, string $selector): string {
            preg_match('/'.preg_quote($selector, '/').'\s*\{[^}]*?max-width:\s*([^;]+);/s', file_get_contents(resource_path($file)), $m);

            return $m[1] ?? 'none';
        };

        $order = $max('css/filament/orders/order-form.css', '.adm-ord-lines');
        $this->assertSame('48rem', $order, 'the pattern is still where the card says it is');
        $this->assertSame($order, $max('css/filament/rental/shop-settings.css', '.adm-set'));
    }

    public function test_the_days_are_a_row_and_not_seven_stretched_columns(): void
    {
        $css = file_get_contents(resource_path('css/filament/rental/shop-settings.css'));

        $this->assertMatchesRegularExpression('/\.adm-set-days \.fi-fo-checkbox-list \.fi-fo-checkbox-list-options\s*\{[^}]*display:\s*flex/s', $css);
        $this->assertStringNotContainsString('columns(7)', file_get_contents(app_path('Modules/Rental/Filament/Pages/ShopSettings.php')));
    }

    /** P-394: seven tabs do not fit in one row; the strip wraps under the page root instead of scrolling sideways. */
    public function test_the_tab_strip_wraps_under_the_page_root_and_the_global_rule_is_untouched(): void
    {
        $css = file_get_contents(resource_path('css/filament/rental/shop-settings.css'));

        $this->assertMatchesRegularExpression('/(?<![\w-])\.adm-set \.fi-tabs\s*\{[^}]*flex-wrap:\s*wrap/s', $css);
        $this->assertMatchesRegularExpression('/(?<![\w-])\.adm-set \.fi-tabs\s*\{[^}]*overflow-x:\s*visible/s', $css);
        $this->assertDoesNotMatchRegularExpression('/(^|\})\s*\.fi-tabs[\s,{]/', $css, 'no rule on the global .fi-tabs');
        $this->assertStringNotContainsString('vertical()', file_get_contents(app_path('Modules/Rental/Filament/Pages/ShopSettings.php')), 'vertical tabs are the owner decision');
    }

    public function test_every_field_is_saved_into_its_own_column(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)
            ->fillForm([
                'name_uk' => 'Назва укр', 'name_ru' => 'Название рус',
                'phone' => '111 22 33', 'sender_email' => 'a@b.example',
                'hours_mode' => 'days', 'hours_days' => ['2', '4', '7'],
                'hours_from' => '08:15', 'hours_to' => '21:45',
                'order_number_format' => 'Z-{$order.id}-X',
                'deposit_document_percent' => 37,
                'deposit_documents' => ['паспорт', 'права'],
                'deposit_forms' => ['готівка', 'картка'],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $row = RentalShopSetting::current();
        $this->assertSame('Назва укр', $row->nameIn('uk'));
        $this->assertSame('Название рус', $row->nameIn('ru'));
        $this->assertSame('111 22 33', $row->phone);
        $this->assertSame('a@b.example', $row->sender_email);
        $this->assertSame('days', $row->hours_mode);
        $this->assertSame([2, 4, 7], $row->hours_days);
        $this->assertSame('08:15', $row->hours_from);
        $this->assertSame('21:45', $row->hours_to);
        $this->assertSame('Z-{$order.id}-X', $row->order_number_format);
        $this->assertSame(37, (int) $row->deposit_document_percent);
        $this->assertSame(['паспорт', 'права'], $row->deposit_documents);
        $this->assertSame(['готівка', 'картка'], $row->deposit_forms);
    }
}
