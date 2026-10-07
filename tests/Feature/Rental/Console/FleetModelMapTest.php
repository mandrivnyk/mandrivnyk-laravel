<?php

namespace Tests\Feature\Rental\Console;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * P-126: the model map file. Everything is generated per test in a temp directory; the real
 * docs/migration/fleet-model-map.tsv is never read (config `fleet.model_map` is redirected).
 */
class FleetModelMapTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/p126-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['fleet.model_map' => $this->dir.'/default-map.tsv']);
        Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function product(string $slug, string $name, array $attrs = []): CatalogueProduct
    {
        $p = CatalogueProduct::create($attrs + ['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => false]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'uk', 'name' => $name]);

        return $p;
    }

    /** @param list<array{0:string,1:?int}> $rows model, units */
    private function proposal(array $rows): string
    {
        $out = "sheet\tgroup\tmodel\tunits\tblocks\tfirst_block\tlast_block\n";
        foreach ($rows as [$model, $units]) {
            $out .= "Палатки\tg\t{$model}\t".($units ?? '')."\t1\t#1\t#1\n";
        }
        file_put_contents($path = $this->dir.'/p.tsv', $out);

        return $path;
    }

    private function map(string $body): string
    {
        file_put_contents($path = $this->dir.'/map.tsv', "sheet\tmodel\tproduct_id\tcandidate\n".$body);

        return $path;
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('rental:fleet:apply-sheet', $args);

        return [$code, Artisan::output()];
    }

    private function world(): array
    {
        return [
            'alfa' => $this->product('alfa3', 'Прокат трехместной палатки Terra Incognita Alfa 3+1'),
            'fisher' => $this->product('fisher', 'Прокат палатки SOL FISHER'),
            'other' => $this->product('other', 'Прокат палатки Terra Incognita Alfa 2 1'),
        ];
    }

    public function test_a_filled_product_id_is_applied_and_units_are_created(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Alfa 3', 3]]);
        $map = $this->map("Палатки\tAlfa 3\t{$w['alfa']->id}\t\n");

        [$code, $out] = $this->run_(['file' => $file, '--map' => $map, '--apply' => true, '--location' => 'main']);

        $this->assertSame(0, $code, $out);
        $this->assertSame(['Alfa 3 №1', 'Alfa 3 №2', 'Alfa 3 №3'], $w['alfa']->fleetUnits()->orderBy('id')->pluck('inventory_no')->all());
        $this->assertStringContainsString('1 decided by the owner', $out);
        $this->assertStringContainsString('RECONCILE units: sheet side 3, database side 3 OK', $out);
    }

    public function test_an_empty_product_id_creates_nothing_and_is_named(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Alfa 2', 2]]);
        $map = $this->map("Палатки\tAlfa 2\t\t{$w['other']->id}\n");

        [, $out] = $this->run_(['file' => $file, '--map' => $map, '--apply' => true, '--location' => 'main']);

        $this->assertSame(0, FleetUnit::count());
        $this->assertStringContainsString('Alfa 2', $out);
        $this->assertStringContainsString('no confident product', $out);
        $this->assertStringContainsString('left unassigned 1', $out);
        $this->assertFalse($w['other']->fresh()->tracks_units);
    }

    public function test_the_candidate_goes_to_its_own_column_and_matches_nothing_by_itself(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Alfa 2', 2]]);
        $path = $this->dir.'/new-map.tsv';

        [, $out] = $this->run_(['file' => $file, '--map' => $path, '--sync-map' => true, '--apply' => true, '--location' => 'main']);

        $this->assertStringContainsString('MAP SYNC: 1 rows appended', $out);
        $cells = explode("\t", rtrim(explode("\n", trim(file_get_contents($path)))[1], "\n"));
        $this->assertSame(['Палатки', 'Alfa 2', '', (string) $w['other']->id], $cells);
        $this->assertSame(0, FleetUnit::count(), 'the candidate was not applied');

        // A second run reads the file back: the candidate is still not a decision.
        [, $again] = $this->run_(['file' => $file, '--map' => $path, '--apply' => true, '--location' => 'main']);
        $this->assertSame(0, FleetUnit::count());
        $this->assertStringContainsString('0 decided by the owner', $again);
    }

    public function test_a_rerun_leaves_filled_rows_and_existing_units_alone(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Alfa 3', 2]]);
        $map = $this->map("Палатки\tAlfa 3\t{$w['alfa']->id}\t\n");
        $args = ['file' => $file, '--map' => $map, '--sync-map' => true, '--apply' => true, '--location' => 'main'];
        $this->run_($args);
        $mapBytes = file_get_contents($map);
        $units = FleetUnit::orderBy('id')->get(['id', 'inventory_no'])->toJson();

        [$code, $out] = $this->run_($args);

        $this->assertSame(0, $code, $out);
        $this->assertSame($mapBytes, file_get_contents($map));
        $this->assertSame($units, FleetUnit::orderBy('id')->get(['id', 'inventory_no'])->toJson());
        $this->assertStringContainsString('SKIPPED ROW: Alfa 3: model already has units', $out);
        $this->assertStringContainsString('MAP SYNC: 0 rows appended', $out);
    }

    public function test_new_models_are_appended_at_the_end_and_existing_rows_are_byte_stable(): void
    {
        $w = $this->world();
        $original = "# comment kept\nsheet\tmodel\tproduct_id\tcandidate\nПалатки\tZ last\t\t\nПалатки\tAlfa 3\t{$w['alfa']->id}\t\nПалатки\tA first\t\t999\n";
        file_put_contents($map = $this->dir.'/map.tsv', $original);
        $file = $this->proposal([['A first', 1], ['Alfa 3', 1], ['Brand new', 1], ['Another new', 1], ['Z last', 1]]);

        $this->run_(['file' => $file, '--map' => $map, '--sync-map' => true]);

        $after = file_get_contents($map);
        $this->assertStringStartsWith($original, $after, 'existing bytes are not rewritten or reordered');
        $this->assertSame("Палатки\tBrand new\t\t\nПалатки\tAnother new\t\t\n", substr($after, strlen($original)));
    }

    public function test_assign_still_works_and_wins_over_the_map(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Hunter 2', 2], ['Alfa 3', 1]]);
        file_put_contents($assign = $this->dir.'/assign.tsv', "model\tproduct_id\nHunter 2\t{$w['other']->id}\n");
        $map = $this->map("Палатки\tHunter 2\t{$w['fisher']->id}\t\nПалатки\tAlfa 3\t{$w['alfa']->id}\t\n");

        $this->run_(['file' => $file, '--map' => $map, '--assign' => $assign, '--apply' => true, '--location' => 'main']);

        $this->assertSame(2, $w['other']->fleetUnits()->count(), '--assign decided');
        $this->assertSame(0, $w['fisher']->fleetUnits()->count());
        $this->assertSame(1, $w['alfa']->fleetUnits()->count(), 'the map decided the rest');
    }

    public function test_several_models_on_one_product_add_up(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Fisher 1', 1], ['Fisher 2', 1]]);
        $map = $this->map("Палатки\tFisher 1\t{$w['fisher']->id}\t\nПалатки\tFisher 2\t{$w['fisher']->id}\t\n");

        [$code, $out] = $this->run_(['file' => $file, '--map' => $map, '--apply' => true, '--location' => 'main']);

        $this->assertSame(0, $code, $out);
        $this->assertSame(['Fisher 1 №1', 'Fisher 2 №1'], $w['fisher']->fleetUnits()->orderBy('id')->pluck('inventory_no')->all());
        $this->assertTrue($w['fisher']->fresh()->tracks_units);
        $this->assertStringContainsString('Units to create: 2 on 2 models', $out);
        $this->assertStringContainsString('Products receiving units: 1', $out);
        $this->assertStringContainsString('RECONCILE units: sheet side 2, database side 2 OK', $out);
        $this->assertStringContainsString('(LIKE BINARY): 0 OK', $out);
    }

    public function test_such_a_product_gets_no_short_name_and_the_conflict_is_named(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Fisher 1', 1], ['Fisher 2', 1]]);
        $map = $this->map("Палатки\tFisher 1\t{$w['fisher']->id}\t\nПалатки\tFisher 2\t{$w['fisher']->id}\t\n");

        [, $out] = $this->run_(['file' => $file, '--map' => $map, '--apply' => true, '--location' => 'main']);

        $this->assertNull($w['fisher']->fresh()->short_name);
        $this->assertStringContainsString("SEVERAL MODELS, ONE PRODUCT: product {$w['fisher']->id} <- Fisher 1 + Fisher 2  SHORT NAME CONFLICT", $out);
        $this->assertStringContainsString('Short names to set: 0', $out);
    }

    public function test_a_hand_entered_name_on_a_shared_product_is_kept_and_numbers_run_on(): void
    {
        $w = $this->world();
        $w['fisher']->update(['short_name' => 'Fisher']);
        $file = $this->proposal([['Fisher 1', 1], ['Fisher 2', 1]]);
        $map = $this->map("Палатки\tFisher 1\t{$w['fisher']->id}\t\nПалатки\tFisher 2\t{$w['fisher']->id}\t\n");

        [, $out] = $this->run_(['file' => $file, '--map' => $map, '--apply' => true, '--location' => 'main']);

        $this->assertSame('Fisher', $w['fisher']->fresh()->short_name);
        $this->assertSame(['Fisher №1', 'Fisher №2'], $w['fisher']->fleetUnits()->orderBy('id')->pluck('inventory_no')->all());
        $this->assertStringNotContainsString('SHORT NAME CONFLICT', $out);
    }

    public function test_dry_run_with_a_filled_map_shows_the_units_as_a_number_and_writes_nothing(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Alfa 3', 18], ['Fisher 1', 1], ['Fisher 2', 1], ['Ghost', 4]]);
        $map = $this->map("Палатки\tAlfa 3\t{$w['alfa']->id}\t\nПалатки\tFisher 1\t{$w['fisher']->id}\t\nПалатки\tFisher 2\t{$w['fisher']->id}\t\n");
        $bytes = file_get_contents($map);

        [, $without] = $this->run_(['file' => $file, '--map' => $this->dir.'/empty.tsv'] + $this->emptyMap());
        [$code, $out] = $this->run_(['file' => $file, '--map' => $map]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Units to create: 0 on 0 models', $without);
        $this->assertStringContainsString('Units to create: 20 on 3 models', $out);
        $this->assertSame(0, FleetUnit::count());
        $this->assertSame($bytes, file_get_contents($map), 'a dry run without --sync-map does not touch the file');
        $this->assertStringContainsString('left unassigned 1', $out);
    }

    private function emptyMap(): array
    {
        file_put_contents($this->dir.'/empty.tsv', "sheet\tmodel\tproduct_id\tcandidate\n");

        return [];
    }

    public function test_a_product_that_does_not_exist_and_a_stray_map_row_are_named(): void
    {
        $this->world();
        $file = $this->proposal([['Alfa 3', 2]]);
        $map = $this->map("Палатки\tAlfa 3\t99999\t\nПалатки\tNot in sheet\t\t\n");

        [, $out] = $this->run_(['file' => $file, '--map' => $map, '--apply' => true, '--location' => 'main']);

        $this->assertSame(0, FleetUnit::count());
        $this->assertStringContainsString('NOT FOUND: Alfa 3', $out);
        $this->assertStringContainsString('MAP ROW NOT IN PROPOSAL: Палатки / Not in sheet', $out);
    }

    public function test_a_duplicate_or_malformed_map_fails_instead_of_guessing(): void
    {
        $w = $this->world();
        $file = $this->proposal([['Alfa 3', 2]]);

        [$code, $out] = $this->run_(['file' => $file, '--map' => $this->map("Палатки\tAlfa 3\t{$w['alfa']->id}\t\nПалатки\tAlfa 3\t{$w['fisher']->id}\t\n")]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('appears twice', $out);

        [$code, $out] = $this->run_(['file' => $file, '--map' => $this->map("Палатки\tAlfa 3\tabc\t\n")]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not a product id', $out);

        [$code] = $this->run_(['file' => $file, '--map' => $this->dir.'/missing.tsv']);
        $this->assertSame(1, $code);
    }

    public function test_two_guessed_rows_claiming_one_product_are_still_neither_believed(): void
    {
        $this->product('alfa', 'Прокат намету Alfa 3');
        $file = $this->proposal([['Alfa 3', 1], ['ALFA 3', 1]]);

        [, $out] = $this->run_(['file' => $file, '--map' => $this->map('')]);

        $this->assertStringContainsString('Units to create: 0', $out);
        $this->assertStringContainsString('left unassigned 2', $out);
    }
}
