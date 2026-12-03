<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * docs/tasks/P-290-the-grid-stops-at-our-own-lists.md: the choice of the lines (P-286) reaches EVERY list, not the fourteen
 * that carried a class of ours.
 *
 * THE GUARD, the grid's twin of EveryListLightsTheRowTest. A list is seen by the grid when it is a table of Filament
 * (`.fi-ta-table`) or carries one of the classes the grid rules name, and the rules really draw on the element where the
 * line of that kind of list lies. A table that is neither, and is not named in EXEMPT with a reason, is a list the grid
 * cannot see: the owner clicks the setting and that screen does not move.
 *
 * What a test CANNOT hold here: that the line is drawn, and in which colour. That was measured in Chromium (computed
 * style and pixels) over the rendered pages; the numbers are in the report of the card. This file holds the shape that
 * made P-286 miss sixteen screens: a rule for `th, td` written against tables that draw their line on the ROW.
 */
class EveryListGetsTheGridTest extends TestCase
{
    use RefreshDatabase;

    /** The classes the grid rules name. A table must carry one of them (or its wrapper must) unless it is in EXEMPT. */
    private const SEEN_CLASSES = ['adm-rows', 'adm-cap-table', 'fi-orders-group', 'fi-ta-table'];

    /**
     * A table of the views that is not a list of records. view file => [marker found in the table's tag => reason].
     * Checked for rot: a name that matches no table fails.
     *
     * @var array<string, array<string, string>>
     */
    private const EXEMPT = [
        'filament/rental/how-rental-works.blade.php' => ['adm-how-table' => 'a reference table in the manual of the rental, not records'],
        'filament/pages/how-it-is-built.blade.php' => ['adm-arch-table' => 'reference tables of the page that explains the project (P-380): connections, places, agents, commands; facts to read, not records to open'],
        'filament/rental/fleet/occupancy-board.blade.php' => ['occ-board' => 'the occupancy grid: a cell is the crossing of two axes, and it draws its own cell borders'],
        'filament/orders/items.blade.php' => ['fi-orders-table' => 'WRAPPER: the group `div.fi-orders-group` wraps the table (too far above it for the scan), and the grid names `.fi-orders-group`'],
    ];

    /**
     * (P-534 added the two pages of the sync runs; P-550 the static pages.) The 17 `table()` declarations of the admin (16 screens: ListOrders overrides the table of OrderResource), counted on
     * 2026-10-16 by `grep "function table("` over app/. A new one fails here: look at the screen under every choice of the
     * setting, then add it. It needs no CSS of its own, `.fi-ta-table` is the one class of all of them.
     *
     * @var list<string>
     */
    private const FILAMENT_TABLES = [
        'Filament/Resources/Roles/RoleResource.php',
        'Filament/Resources/Users/UserResource.php',
        'Modules/Content/Filament/Resources/BlogPosts/BlogPostResource.php',
        'Modules/Content/Filament/Resources/StaticPages/StaticPageResource.php',
        'Modules/Customers/Filament/Resources/Clients/ClientResource.php',
        'Modules/Orders/Filament/Resources/OrderStatusLabels/OrderStatusLabelResource.php',
        'Modules/Orders/Filament/Resources/Orders/OrderResource.php',
        'Modules/Orders/Filament/Resources/Orders/Pages/ListOrders.php',
        'Modules/Rental/Filament/Pages/RentalCatalogue.php',
        'Modules/Rental/Filament/Resources/BoardGroups/BoardGroupResource.php',
        'Modules/Rental/Filament/Resources/BoardGroups/Pages/BoardModelOrder.php',
        'Modules/Rental/Filament/Resources/BoardMarks/BoardMarkResource.php',
        'Modules/Rental/Filament/Resources/Bookings/BookingIssuanceResource.php',
        'Modules/Rental/Filament/Resources/CatalogueCategories/CatalogueCategoryResource.php',
        'Modules/Rental/Filament/Resources/CatalogueProducts/CatalogueProductResource.php',
        'Modules/Rental/Filament/Resources/Deposits/DepositResource.php',
        'Modules/Rental/Filament/Resources/FleetUnits/FleetUnitResource.php',
        'Modules/Rental/Filament/Resources/FleetUnits/RelationManagers/EventsRelationManager.php',
        'Modules/Rental/Filament/Resources/Locations/LocationResource.php',
        'Modules/Suppliers/Filament/Resources/StockSyncSuppliers/Pages/ListStockSyncRuns.php',
        'Modules/Suppliers/Filament/Resources/StockSyncSuppliers/Pages/ViewStockSyncRun.php',
        'Modules/Suppliers/Filament/Resources/StockSyncSuppliers/StockSyncSupplierResource.php',
    ];

    /** @return array<string, string> selector => body of the P-286 block of admin-base.css, comments stripped, whitespace folded */
    private function gridRules(): array
    {
        $css = file_get_contents(resource_path('css/filament/admin-base.css'));
        $block = preg_replace('!/\*.*?\*/!s', '', substr($css, (int) strpos($css, ':root { --adm-grid-line')));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $block, $m, PREG_SET_ORDER);
        $rules = [];
        foreach ($m as $rule) {
            $rules[trim(preg_replace('/\s+/', ' ', $rule[1]))] = trim(preg_replace('/\s+/', ' ', $rule[2]));
        }

        return $rules;
    }

    /** @return list<string> the selectors of the rules whose body holds $needle, split on the commas of the list (not those inside `:is()`) */
    private function selectorsOf(string $needle): array
    {
        $found = [];
        foreach ($this->gridRules() as $selector => $body) {
            if (str_contains($body, $needle)) {
                foreach (preg_split('/,(?![^(]*\))/', $selector) as $one) {
                    $found[] = trim($one);
                }
            }
        }

        return $found;
    }

    public function test_both_rules_name_every_kind_of_list_the_grid_serves(): void
    {
        $vertical = implode(' | ', $this->selectorsOf('border-left'));
        $horizontal = implode(' | ', $this->selectorsOf('border-bottom-color'));

        foreach (self::SEEN_CLASSES as $class) {
            $this->assertStringContainsString('.'.$class, $vertical, "the vertical rule does not see `.{$class}`");
            $this->assertStringContainsString('.'.$class, $horizontal, "the horizontal rule does not see `.{$class}`");
        }
    }

    /**
     * The cause P-286 missed: Filament draws its line on the ROW (and on the head and the body as groups), its cells have
     * `border: 0`. The horizontal rule for `.fi-ta-table` must therefore name those elements and NOT th/td, otherwise it
     * finds nothing and "no horizontal" does nothing on sixteen screens.
     */
    public function test_the_horizontal_rule_for_filament_names_the_rows_and_the_groups_not_the_cells(): void
    {
        $filament = array_values(array_filter($this->selectorsOf('border-bottom-color'), fn ($s) => str_contains($s, '.fi-ta-table')));

        $this->assertCount(2, $filament, 'the head and the body as groups, and the rows in them');
        $this->assertTrue(collect($filament)->contains(fn ($s) => str_ends_with($s, '.fi-ta-table > :is(thead, tbody)')), 'the groups');
        $this->assertTrue(collect($filament)->contains(fn ($s) => str_ends_with($s, '.fi-ta-table > :is(thead, tbody) > tr')), 'the rows');
        foreach ($filament as $selector) {
            $this->assertDoesNotMatchRegularExpression('/\b(th|td)\b/', $selector, 'Filament cells have border: 0, a rule on them finds nothing');
        }

        // And the ground truth it stands on, read from Filament's own published stylesheet.
        $css = file_get_contents(public_path('css/filament/filament/app.css'));
        $this->assertStringContainsString(':where(.fi-ta-table>tbody>:not(:last-child)){', $css, 'the line of Filament lies on the rows of the body');
        $this->assertStringContainsString(':where(.fi-ta-table>thead>:not(:last-child)){', $css, 'and on the rows of the head');
        $this->assertStringContainsString(':where(.fi-ta-table>:not(:last-child)){', $css, 'and on the head and the body as groups');
    }

    public function test_the_filament_rules_keep_the_width_of_the_line_and_paint_nothing_else(): void
    {
        foreach ($this->gridRules() as $selector => $body) {
            if (str_contains($selector, '.fi-ta-table') && ! str_starts_with($body, '--adm-grid-line')) {
                $this->assertContains($body, ['border-left: 1px solid var(--adm-grid-line);', 'border-bottom-color: transparent;'], $selector);
            }
            $this->assertStringNotContainsString('background', $body);
        }
    }

    /**
     * ONE colour for every list. The line of each list of ours is read from the variable, so the vertical line can never be
     * another shade than the horizontal one; the lists that keep their own value are named, with the reason.
     */
    public function test_one_colour_for_every_list_and_the_exceptions_are_named(): void
    {
        $rules = $this->gridRules();
        $this->assertSame('--adm-grid-line: var(--gray-200);', $rules[':root'], 'the light line of the lists is the one Filament draws');
        $this->assertSame('--adm-grid-line: var(--gray-700);', $rules['.dark'], 'the dark line of our lists was not touched by P-290');
        $this->assertSame('--adm-grid-line: color-mix(in oklab, white 5%, transparent);', $rules['.dark .fi-ta-table'], 'the dark line Filament draws');
        $this->assertSame('--adm-grid-line: rgba(128, 128, 128, 0.35);', $rules['.adm-cap-table'], 'EXCEPTION: the capacity table lies on stripes of its own');
        $this->assertSame('--adm-grid-line: var(--gray-200);', $rules['.dev-table'], 'EXCEPTION: the Розробка tables were gray-200 in both themes');

        // The light line of Filament is that same gray-200, read from its published sheet.
        $filament = file_get_contents(public_path('css/filament/filament/app.css'));
        $this->assertStringContainsString(':where(.fi-ta-table>tbody>:not(:last-child)){--tw-divide-y-reverse:0;border-bottom-style:var(--tw-border-style);border-top-style:var(--tw-border-style);border-top-width:calc(1px * var(--tw-divide-y-reverse));border-bottom-width:calc(1px * calc(1 - var(--tw-divide-y-reverse)));border-color:var(--gray-200)}', $filament);

        // Every horizontal line of a cell in our styles reads the variable, or is one of the named exceptions.
        $files = (new ReflectionClassConstant(AppServiceProvider::class, 'ADMIN_STYLESHEETS'))->getValue();
        $named = [
            'css/filament/rental/model-capacity.css' => 'rgba(128, 128, 128, 0.35)',
            'css/filament/development.css' => 'var(--gray-200)',
            'css/filament/rental/occupancy-board.css' => 'var(--gray-200)',
        ];
        $loose = [];
        $checked = 0;
        foreach ($files as $file) {
            $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path($file)));
            preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $css, $m, PREG_SET_ORDER);
            foreach ($m as $rule) {
                $selector = trim(preg_replace('/\s+/', ' ', $rule[1]));
                if (! preg_match('/\b(td|th)\b/', $selector) || ! preg_match('/border-bottom:\s*1px solid ([^;]+);/', $rule[2], $line)) {
                    continue;
                }
                $checked++;
                if (trim($line[1]) !== 'var(--adm-grid-line)' && ($named[$file] ?? null) !== trim($line[1])) {
                    $loose[] = "{$file}: {$selector} draws {$line[1]}";
                }
            }
        }
        $this->assertGreaterThanOrEqual(6, $checked, 'the scan found the lines');
        $this->assertSame([], $loose, 'a list that draws its own shade: a fourth colour (P-290)');
    }

    /** @return list<array{file: string, tag: string, before: string}> */
    private function tables(): array
    {
        $found = [];
        $root = resource_path('views');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (! str_ends_with($path, '.blade.php') || str_starts_with($path, 'sites/')) {
                continue;
            }
            $text = preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents($file->getPathname()));
            preg_match_all('/<table\b[^>]*>/', $text, $m, PREG_OFFSET_CAPTURE);
            $last = 0;
            foreach ($m[0] as [$tag, $offset]) {
                $found[] = ['file' => $path, 'tag' => $tag, 'before' => substr($text, max($last, $offset - 300), $offset - max($last, $offset - 300))];
                $last = $offset;
            }
        }

        return $found;
    }

    /** @param array{file: string, tag: string, before: string} $table */
    private function seen(array $table): bool
    {
        foreach (self::SEEN_CLASSES as $class) {
            $pattern = '/class="[^"]*\b'.preg_quote($class, '/').'\b[^"]*"/';
            if (preg_match($pattern, $table['tag']) || preg_match($pattern, $table['before'])) {
                return true;
            }
        }

        return false;
    }

    /** @param array{file: string, tag: string, before: string} $table */
    private function exempt(array $table): bool
    {
        foreach (self::EXEMPT[$table['file']] ?? [] as $marker => $reason) {
            if (str_contains($table['tag'], $marker)) {
                return true;
            }
        }

        return false;
    }

    public function test_every_table_of_the_views_is_seen_by_the_grid_or_named_as_an_exception(): void
    {
        $tables = $this->tables();
        $this->assertGreaterThan(14, count($tables), 'the scan found the views');

        $blind = [];
        foreach ($tables as $table) {
            if (! $this->seen($table) && ! $this->exempt($table)) {
                $blind[] = $table['file'].'  '.$table['tag'];
            }
        }
        $this->assertSame([], $blind, 'a table the grid cannot see: give it `adm-rows` (ADR 0032) or name it in EXEMPT with a reason');
    }

    public function test_the_exceptions_have_a_reason_and_still_match_a_table(): void
    {
        $tables = $this->tables();
        foreach (self::EXEMPT as $file => $markers) {
            foreach ($markers as $marker => $reason) {
                $this->assertNotSame('', trim($reason), "{$file}: {$marker} has no reason");
                if (str_starts_with($reason, 'WRAPPER')) {
                    $this->assertStringContainsString('class="fi-orders-group adm-rows"', file_get_contents(resource_path('views/'.$file)), "{$file}: the wrapper the exception stands on is gone");
                }
                $this->assertTrue(
                    collect($tables)->contains(fn ($t) => $t['file'] === $file && str_contains($t['tag'], $marker)),
                    "{$file}: the exception '{$marker}' matches no table any more; remove it",
                );
            }
        }
    }

    /** The tables of Filament are one class, in Filament's own view, and none of ours replaces that view. */
    public function test_every_filament_table_is_the_one_class_the_grid_names(): void
    {
        $found = [];
        $root = app_path();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getPathname(), '.php') && preg_match('/function table\(Table \$table\)/', file_get_contents($file->getPathname()))) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($found);
        $expected = self::FILAMENT_TABLES;
        sort($expected);
        $this->assertSame($expected, $found, 'a new Filament table (or one gone): look at it under the four choices, then change the list');

        // Filament 5.12 (03.12): the table is no longer drawn by a Blade view - `resources/views/index.blade.php`
        // is gone and the markup is built in PHP. The claim is unchanged (the class the grid names is still
        // Filament's own), only its home moved, so the source files are read instead of the view.
        $class = collect(['vendor/filament/tables/src/Table/Concerns/HasRecords.php', 'vendor/filament/tables/src/Table/Concerns/HasContent.php'])
            ->filter(fn (string $path): bool => is_file(base_path($path)))
            ->map(fn (string $path): string => file_get_contents(base_path($path)))
            ->implode("\n");
        $this->assertNotSame('', $class, 'the table source of Filament is where it is expected');
        $this->assertStringContainsString("'fi-ta-table',", $class);
        $this->assertFileDoesNotExist(base_path('vendor/filament/tables/resources/views/index.blade.php'), 'if the view is back, read it again instead of the PHP');
        $this->assertDirectoryDoesNotExist(resource_path('views/vendor/filament-tables'), 'a table view of ours would drop the class the grid names');
        $this->assertDirectoryDoesNotExist(resource_path('views/vendor/tables'));
    }

    /** Over real HTTP: a real Filament list, drawn by the real panel, carries the class and the marker reaches it. */
    public function test_a_real_filament_list_carries_the_class_and_the_choice_reaches_it_over_http(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        foreach (['rows', 'both', 'cols', 'none'] as $grid) {
            RentalShopSetting::fetch()->update(['list_grid' => $grid]);
            $page = $this->get('/admin/users')->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<table[^>]*class="[^"]*\bfi-ta-table\b/', $page, 'the list of users is a table of Filament');
            $this->assertSame($grid === 'rows' ? 0 : 1, substr_count($page, 'data-adm-grid="'), $grid);
            $this->assertStringContainsString('/css/app/admin-base.css', $page, 'the sheet that holds the rules is on the page');
        }

        $this->assertStringContainsString('.fi-ta-table > :is(thead, tbody) > tr', file_get_contents(public_path('css/app/admin-base.css')), 'published (artisan filament:assets, M-19)');
    }
}
