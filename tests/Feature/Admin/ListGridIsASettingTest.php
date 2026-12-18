<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\CurrentShopSetting;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use App\Modules\Rental\Settings\ShopSettingsJournal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-286-the-grid-of-a-list-is-a-setting.md: which lines the lists draw is one choice of the owner.
 *
 * What a test CAN hold here: the setting (column, default, closed list, journal, redirect), the marker the layout writes
 * for each choice over real HTTP, and the shape of the CSS block that reads the marker (which lists, 1px, one colour
 * variable, no background, no `nth-child`). What it cannot: that a line is DRAWN, in which colour, and how it sits on a
 * tone. Those were measured in Chromium (computed styles and pixels) and the numbers are in the report of the card.
 */
class ListGridIsASettingTest extends TestCase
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

    private function css(): string
    {
        return file_get_contents(resource_path('css/filament/admin-base.css'));
    }

    /** @return array<string, string> selector (one per line of the block) => body, of the P-286 block only */
    private function gridRules(): array
    {
        $css = $this->css();
        $block = substr($css, (int) strpos($css, ':root { --adm-grid-line'));
        $block = preg_replace('!/\*.*?\*/!s', '', $block);
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $block, $m, PREG_SET_ORDER);
        $rules = [];
        foreach ($m as $rule) {
            $rules[trim(preg_replace('/\s+/', ' ', $rule[1]))] = trim(preg_replace('/\s+/', ' ', $rule[2]));
        }

        return $rules;
    }

    public function test_the_column_is_a_short_word_and_the_default_is_the_lines_in_force_before_the_card(): void
    {
        $column = collect(Schema::getColumns('rental_shop_settings'))->firstWhere('name', 'list_grid');

        $this->assertSame('varchar(16)', $column['type'], 'a short word, no enum');
        $this->assertFalse($column['nullable']);
        $this->assertSame("'rows'", $column['default']);
        $this->assertSame('rows', RentalShopSetting::fetch()->list_grid);
        $this->assertSame(['rows', 'both', 'cols', 'none'], RentalShopSetting::GRIDS);
    }

    public function test_the_screen_offers_the_four_states_over_http(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $page = $this->get(ShopSettings::getUrl())->assertOk()->getContent();

        foreach (['Вигляд списків', 'Лінії в списках', 'Між рядками', 'Між рядками й стовпцями', 'Лише між стовпцями', 'Без ліній'] as $word) {
            $this->assertStringContainsString($word, $page);
        }
        $this->assertSame(4, preg_match_all('/wire:model="data\.list_grid"/', $page), 'four radio buttons, one value');
        $this->assertSame('rows', Livewire::test(ShopSettings::class)->get('data.list_grid'), 'the screen starts at the stored default');
    }

    public function test_saving_writes_the_old_to_new_line_in_the_journal_and_reads_the_page_again(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)->fillForm(['list_grid' => 'both'])->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(ShopSettings::getUrl());

        $this->assertSame(['Лінії в списках: «Між рядками» → «Між рядками й стовпцями»'], RentalShopSettingEvent::query()->pluck('note')->all());
        $this->assertSame('both', RentalShopSetting::fetch()->list_grid);
        $this->assertContains('list_grid', ShopSettingsJournal::fields());
    }

    public function test_a_save_that_leaves_the_lines_alone_does_not_reload_and_writes_no_line(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)->fillForm(['phone' => '+38 (044) 286-00-00'])->call('save')
            ->assertHasNoFormErrors()
            ->assertNoRedirect();

        $this->assertSame(['Телефон:'], array_map(fn ($n) => mb_substr($n, 0, 8), RentalShopSettingEvent::query()->pluck('note')->all()));
    }

    public function test_the_list_is_closed_and_an_empty_choice_leaves_what_is_stored(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)->fillForm(['list_grid' => 'diagonal'])->call('save')->assertHasFormErrors(['list_grid']);
        $this->assertSame('rows', RentalShopSetting::fetch()->list_grid);

        RentalShopSetting::fetch()->update(['list_grid' => 'cols']);
        Livewire::test(ShopSettings::class)->fillForm(['list_grid' => null])->call('save');
        $this->assertSame('cols', RentalShopSetting::fetch()->list_grid, 'never a hole in a NOT NULL column');
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function states(): array
    {
        return ['rows' => ['rows', false], 'both' => ['both', true], 'cols' => ['cols', true], 'none' => ['none', true]];
    }

    #[DataProvider('states')]
    public function test_the_layout_writes_the_marker_for_the_three_choices_and_nothing_for_the_default(string $grid, bool $marked): void
    {
        RentalShopSetting::fetch()->update(['list_grid' => $grid]);
        $this->actingAs(User::factory()->fullAccess()->create());

        // Two different screens: the choice is the panel's, not a screen's.
        foreach ([ShopSettings::getUrl(), url('/admin/journal')] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertSame($marked ? 1 : 0, substr_count($html, 'data-adm-grid="'), $url);
            if ($marked) {
                $this->assertStringContainsString('<div hidden data-adm-grid="'.$grid.'"></div>', $html, $url);
            }
        }
    }

    public function test_the_published_style_is_the_source_one(): void
    {
        $published = public_path('css/app/admin-base.css');
        $this->assertFileExists($published, 'artisan filament:assets was not run (M-19)');
        $this->assertSame(file_get_contents(resource_path('css/filament/admin-base.css')), file_get_contents($published));
    }

    public function test_the_block_reads_the_marker_for_the_right_states_and_the_right_lists(): void
    {
        $rules = $this->gridRules();
        $vertical = collect($rules)->filter(fn ($b, $s) => str_contains($b, 'border-left'))->keys()->all();
        $horizontal = collect($rules)->filter(fn ($b, $s) => str_contains($b, 'border-bottom-color'))->keys()->all();

        $this->assertCount(1, $vertical);
        $this->assertCount(1, $horizontal);
        $this->assertStringContainsString('[data-adm-grid="both"]', $vertical[0]);
        $this->assertStringContainsString('[data-adm-grid="cols"]', $vertical[0]);
        $this->assertStringNotContainsString('"none"', $vertical[0], 'no vertical lines in "none"');
        $this->assertStringNotContainsString('"rows"', $vertical[0].$horizontal[0], 'the default is the absence of a marker, not a marker');
        $this->assertStringContainsString('[data-adm-grid="cols"]', $horizontal[0]);
        $this->assertStringContainsString('[data-adm-grid="none"]', $horizontal[0]);
        $this->assertStringNotContainsString('"both"', $horizontal[0], 'both keeps the horizontal lines');

        // The twelve lists of ADR 0032 and the two that have a hover of their own.
        foreach ([$vertical[0], $horizontal[0]] as $selector) {
            foreach (['.adm-rows', '.adm-cap-table', '.fi-orders-group'] as $list) {
                $this->assertStringContainsString($list, $selector);
            }
        }
    }

    public function test_the_line_is_one_pixel_of_one_variable_and_the_block_paints_no_background(): void
    {
        $rules = $this->gridRules();
        $vertical = collect($rules)->first(fn ($b) => str_contains($b, 'border-left'));
        $horizontal = collect($rules)->first(fn ($b) => str_contains($b, 'border-bottom-color'));

        $this->assertSame('border-left: 1px solid var(--adm-grid-line);', $vertical, '1px, never thicker; the colour is the list\'s own');
        $this->assertSame('border-bottom-color: transparent;', $horizontal, 'only the colour of the line that is there; no width, nothing is moved');
        foreach ($rules as $selector => $body) {
            $this->assertStringNotContainsString('background', $body, 'the stencil, the pointer and the tones are backgrounds: this block never paints one');
            $this->assertStringNotContainsString('nth-child', $selector, 'and never names the stripe');
            $this->assertStringNotContainsString('tfoot', $selector, 'the closing row is a part of the same table');
        }
    }

    public function test_the_variable_is_the_colour_of_the_horizontal_line_of_each_list(): void
    {
        $rules = $this->gridRules();
        // P-290: the light line is gray-200 (it was gray-100 for our lists), the one Filament has always drawn.
        $this->assertSame('--adm-grid-line: var(--gray-200);', $rules[':root']);
        $this->assertSame('--adm-grid-line: var(--gray-700);', $rules['.dark']);

        // Each list's own horizontal line, read from the styles that draw it.
        $card = file_get_contents(resource_path('css/filament/orders/order-card.css'));
        $clients = file_get_contents(resource_path('css/filament/customers/client-card.css'));
        $variants = file_get_contents(resource_path('css/filament/rental/catalogue-variants.css'));
        foreach ([$card, $clients, $variants] as $css) {
            // P-290: the list draws its line with the variable itself, and the dark value is the variable's (`.dark`, above).
            $this->assertMatchesRegularExpression('/border-bottom: 1px solid var\(--adm-grid-line\);/', $css);
            $this->assertDoesNotMatchRegularExpression('/border-bottom-color: var\(--gray-700\);/', $css);
        }
        $this->assertSame('--adm-grid-line: rgba(128, 128, 128, 0.35);', $rules['.adm-cap-table']);
        $this->assertStringContainsString('border-bottom: 1px solid rgba(128, 128, 128, 0.35);', file_get_contents(resource_path('css/filament/rental/model-capacity.css')));
        $this->assertSame('--adm-grid-line: var(--gray-200);', $rules['.dev-table']);
        $this->assertStringContainsString('border-bottom: 1px solid var(--gray-200);', file_get_contents(resource_path('css/filament/development.css')));
    }

    public function test_the_stencil_of_the_journal_is_a_rule_of_its_own_that_no_choice_gates(): void
    {
        $card = file_get_contents(resource_path('css/filament/orders/order-card.css'));

        $this->assertStringContainsString('.adm-ord-journal .fi-orders-table tbody tr:nth-child(even) {', $card);
        $this->assertStringContainsString('background: color-mix(in srgb, var(--gray-500) 6%, transparent);', $card);
        $this->assertStringNotContainsString('data-adm-grid', $card, '"none" removes lines; the stencil is the background of the row and stays');
    }

    public function test_the_layout_asks_one_narrow_query_and_none_when_the_row_is_already_held(): void
    {
        RentalShopSetting::fetch()->update(['list_grid' => 'cols']);
        $held = app(CurrentShopSetting::class);

        $held->forget();
        \DB::flushQueryLog();
        \DB::enableQueryLog();
        $this->assertSame('cols', $held->listGrid());
        $this->assertSame('cols', $held->listGrid());
        $this->assertCount(1, \DB::getQueryLog(), 'one query for the word, not the row with its translations, and once');

        $held->forget();
        $held->get();
        \DB::flushQueryLog();
        $this->assertSame('cols', $held->listGrid());
        $this->assertCount(0, \DB::getQueryLog(), 'the row is already held: nothing to ask');
        \DB::disableQueryLog();
    }
}
