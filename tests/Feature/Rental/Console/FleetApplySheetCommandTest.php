<?php

namespace Tests\Feature\Rental\Console;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-123: `rental:fleet:apply-sheet`. The proposal TSV is generated per test in a temp directory.
 */
class FleetApplySheetCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/p123-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['fleet.model_map' => $this->dir.'/no-map.tsv']);
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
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

    /** @param list<array{0:string,1:string,2:?int}> $rows sheet, model, units */
    private function tsv(array $rows): string
    {
        $out = "sheet\tgroup\tmodel\tunits\tblocks\tfirst_block\tlast_block\n";
        foreach ($rows as [$sheet, $model, $units]) {
            $out .= "{$sheet}\tg\t{$model}\t".($units ?? '')."\t1\t#1\t#1\n";
        }
        file_put_contents($path = $this->dir.'/p.tsv', $out);

        return $path;
    }

    private function run_(string $file, array $opts = []): array
    {
        $code = Artisan::call('rental:fleet:apply-sheet', ['file' => $file] + $opts);

        return [$code, Artisan::output()];
    }

    private function apply(string $file, array $extra = []): array
    {
        return $this->run_($file, ['--apply' => true, '--location' => 'main'] + $extra);
    }

    /** A world with every kind of row the card names. */
    private function world(): array
    {
        $alfa = $this->product('alfa3', 'Прокат трехместной палатки Terra Incognita Alfa 3');
        $platou = $this->product('platou3', 'Прокат палатки Terra Incognita Platou 3');
        $platouAlu = $this->product('platou3alu', 'Прокат палатки Terra Incognita Platou 3 ALU');
        $this->product('h2a', 'Прокат намету Alpha Hunter 2');
        $this->product('h2b', 'Прокат намету Beta Hunter 2');
        $this->product('cave', 'Прокат намету Super Cave 3 Plus');
        $bell = $this->product('bell3', 'Прокат намету Bell 3');
        $pack = $this->product('tornado', 'Рюкзак Tornado 50');
        $hand = $this->product('omega', 'Прокат намету Omega 2', ['short_name' => 'Ω2']);
        $capacity = $this->product('sarma', 'Прокат намету Sarma 2', ['fleet_capacity' => 5]);
        $counted = $this->product('lamp', 'Лампа Lantern 7', ['fleet_capacity' => 9]);
        $own = $this->product('nishe', 'Прокат намету Nishe 2', ['tracks_units' => true]);
        FleetUnit::create(['catalogue_product_id' => $own->id, 'inventory_no' => 'N-OWN', 'size' => 'L', 'condition_note' => 'cracked pole',
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Repair, 'acquired_at' => '2024-05-01']);

        $file = $this->tsv([
            ['Палатки', 'Alfa 3', 3], ['Палатки', 'Platou 3', 2], ['Палатки', 'Platou 3 ALU', 2], ['Палатки', 'Hunter 2', 2],
            ['Палатки', 'Cave 3', 1], ['Палатки', 'Bell 3', 0], ['Рюкзаки', 'Tornado 50', null], ['Палатки', 'Omega 2', 2],
            ['Палатки', 'Sarma 2', 2], ['Палатки', 'Nishe 2', 4], ['Палатки', 'Ghost 9', 1], ['Рюкзаки', 'Lantern 7', null],
        ]);

        return compact('file', 'alfa', 'platou', 'platouAlu', 'bell', 'pack', 'hand', 'capacity', 'counted', 'own');
    }

    private function snapshot(): string
    {
        return json_encode([
            DB::table('fleet_units')->orderBy('id')->get(),
            DB::table('catalogue_products')->orderBy('id')->get(['id', 'short_name', 'tracks_units', 'fleet_capacity']),
        ]);
    }

    public function test_dry_run_writes_nothing_and_says_what_would_happen(): void
    {
        $w = $this->world();
        $before = $this->snapshot();
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|alter|drop|create|truncate|replace)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        [$code, $out] = $this->run_($w['file']);

        $this->assertSame(0, $code);
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->snapshot());
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('Units to create: 9 on 4 models', $out);
    }

    public function test_units_are_created_one_per_thing_from_the_confirmed_list(): void
    {
        $w = $this->world();
        [$code, $out] = $this->apply($w['file']);

        $this->assertSame(0, $code, $out);
        $this->assertSame(['Alfa 3 №1', 'Alfa 3 №2', 'Alfa 3 №3'], $w['alfa']->fleetUnits()->orderBy('id')->pluck('inventory_no')->all());
        $this->assertSame(['Platou 3 №1', 'Platou 3 №2'], $w['platou']->fleetUnits()->orderBy('id')->pluck('inventory_no')->all());
        $this->assertSame(['Platou 3 ALU №1', 'Platou 3 ALU №2'], $w['platouAlu']->fleetUnits()->orderBy('id')->pluck('inventory_no')->all());
        $unit = $w['alfa']->fleetUnits()->first();
        $this->assertSame(FleetUnitStatus::Ready, $unit->status);
        $this->assertSame($this->location->id, $unit->current_location_id);
        $this->assertNull($unit->size);
        $this->assertStringContainsString('RECONCILE units: sheet side 9, database side 9 OK', $out);
        $this->assertStringContainsString('(LIKE BINARY): 0 OK', $out);
    }

    public function test_doubtful_rows_create_nothing_and_are_named(): void
    {
        $w = $this->world();
        [, $out] = $this->run_($w['file']);

        $this->assertStringContainsString('ambiguous      Hunter 2', $out);
        $this->assertStringContainsString('tentative      Cave 3', $out);
        $this->assertStringContainsString('none           Ghost 9', $out);
        $this->apply($w['file']);
        $ids = FleetUnit::pluck('catalogue_product_id')->unique()->all();
        foreach (['h2a', 'h2b', 'cave'] as $slug) {
            $this->assertNotContains(CatalogueProduct::where('slug', $slug)->value('id'), $ids);
        }
        $this->assertSame(0, CatalogueProduct::where('slug', 'cave')->value('tracks_units') ? 1 : 0);
        $this->assertStringContainsString('left unassigned 3', $out);
    }

    public function test_a_row_the_owner_assigns_creates_units(): void
    {
        $w = $this->world();
        $hunter = CatalogueProduct::where('slug', 'h2b')->first();
        file_put_contents($map = $this->dir.'/assign.tsv', "model\tproduct_id\nHunter 2\t{$hunter->id}\n");

        $this->apply($w['file'], ['--assign' => $map]);

        $this->assertSame(['Hunter 2 №1', 'Hunter 2 №2'], $hunter->fleetUnits()->orderBy('id')->pluck('inventory_no')->all());
        $this->assertSame(0, CatalogueProduct::where('slug', 'h2a')->first()->fleetUnits()->count());
    }

    public function test_second_run_creates_no_duplicates_and_renumbers_nothing(): void
    {
        $w = $this->world();
        $this->apply($w['file']);
        $first = $this->snapshot();

        [$code, $out] = $this->apply($w['file']);

        $this->assertSame(0, $code, $out);
        $this->assertSame($first, $this->snapshot());
        $this->assertStringContainsString('Units to create: 0', $out);
    }

    public function test_a_unit_the_owner_entered_stays_untouched(): void
    {
        $w = $this->world();
        $before = DB::table('fleet_units')->where('inventory_no', 'N-OWN')->first();

        [, $out] = $this->apply($w['file']);

        $this->assertEquals($before, DB::table('fleet_units')->where('inventory_no', 'N-OWN')->first());
        $this->assertSame(1, $w['own']->fleetUnits()->count());
        $this->assertStringContainsString('SKIPPED ROW: Nishe 2: model already has units', $out);
    }

    public function test_short_name_comes_from_the_sheet_but_a_hand_entered_one_is_not_overwritten(): void
    {
        $w = $this->world();
        [, $out] = $this->apply($w['file']);

        $this->assertSame('Alfa 3', $w['alfa']->fresh()->short_name);
        $this->assertSame('Bell 3', $w['bell']->fresh()->short_name);
        $this->assertSame('Tornado 50', $w['pack']->fresh()->short_name);
        $this->assertSame('Ω2', $w['hand']->fresh()->short_name);
        $this->assertSame(['Ω2 №1', 'Ω2 №2'], $w['hand']->fleetUnits()->orderBy('id')->pluck('inventory_no')->all());
        $this->assertStringContainsString('sheet overwrite skipped: 1', $out);
        $this->assertStringContainsString('NAME KEPT (not overwritten): Omega 2', $out);
    }

    public function test_acquired_at_is_empty(): void
    {
        $w = $this->world();
        $this->apply($w['file']);

        $this->assertNull($w['alfa']->fleetUnits()->first()->acquired_at);
        $this->assertSame(0, FleetUnit::whereIn('catalogue_product_id', [$w['alfa']->id, $w['platou']->id])->whereNotNull('acquired_at')->count());
    }

    public function test_tracking_is_on_exactly_where_units_were_created(): void
    {
        $w = $this->world();
        $this->apply($w['file']);

        $withUnits = FleetUnit::pluck('catalogue_product_id')->unique()->sort()->values()->all();
        $tracking = CatalogueProduct::where('tracks_units', true)->pluck('id')->sort()->values()->all();
        $this->assertSame($withUnits, $tracking);
        $this->assertFalse($w['bell']->fresh()->tracks_units, 'zero units: name only');
        $this->assertFalse($w['pack']->fresh()->tracks_units, 'empty quantity: name only');
    }

    public function test_counted_models_with_an_entered_capacity_are_untouched(): void
    {
        $w = $this->world();
        [, $out] = $this->apply($w['file']);

        $this->assertSame(5, (int) $w['capacity']->fresh()->fleet_capacity);
        $this->assertFalse($w['capacity']->fresh()->tracks_units);
        $this->assertSame(0, $w['capacity']->fleetUnits()->count());
        $this->assertSame(9, (int) $w['counted']->fresh()->fleet_capacity);
        $this->assertFalse($w['counted']->fresh()->tracks_units);
        $this->assertStringContainsString('SKIPPED ROW: Sarma 2: model has an entered capacity', $out);
    }

    public function test_apply_needs_a_location_and_a_readable_proposal(): void
    {
        $w = $this->world();
        [$code] = $this->run_($w['file'], ['--apply' => true]);
        $this->assertSame(1, $code);
        $this->assertSame(1, FleetUnit::count());

        [$code, $out] = $this->run_($this->dir.'/nope.tsv');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not found', $out);

        file_put_contents($bad = $this->dir.'/bad.tsv', "a\tb\n1\t2\n");
        [$code] = $this->run_($bad);
        $this->assertSame(1, $code);
    }
}
