<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\FleetModelMapScreen;
use App\Modules\Rental\Fleet\Sheet\FleetModelMap;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * P-135: a decision in the model map can be changed and cleared from the screen, in the same file,
 * and a save that did nothing says so. The map is a temp file; the real
 * docs/migration/fleet-model-map.tsv must come out of every run byte for byte as it went in.
 */
class FleetModelMapChangeTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    private const HEAD = "# Шапка: попередження про Alfa 2 і Camp 2.\n#\nsheet\tmodel\tproduct_id\tcandidate\n";

    private string $dir;

    private string $map;

    private string $realHash;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->realHash = hash_file('sha256', base_path('docs/migration/fleet-model-map.tsv'));
        $this->dir = sys_get_temp_dir().'/p135-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->map = $this->dir.'/map.tsv';
        config(['fleet.model_map' => $this->map, 'fleet.proposal' => $this->dir.'/p.tsv']);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    protected function tearDown(): void
    {
        $this->assertSame($this->realHash, hash_file('sha256', base_path('docs/migration/fleet-model-map.tsv')), 'the real map file was touched');
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function product(string $slug, string $name): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => true]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'uk', 'name' => $name]);

        return $p;
    }

    private function units(CatalogueProduct $p, int $n): void
    {
        $loc = Location::query()->first() ?? Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        for ($i = 1; $i <= $n; $i++) {
            FleetUnit::create(['catalogue_product_id' => $p->id, 'inventory_no' => "T{$p->id}-{$i}", 'current_location_id' => $loc->id,
                'status' => FleetUnitStatus::Ready, 'acquired_at' => '2026-01-01']);
        }
    }

    /** @param list<array{0:string,1:?int}> $models */
    private function proposal(array $models): void
    {
        $out = "sheet\tgroup\tmodel\tunits\tblocks\tfirst_block\tlast_block\n";
        foreach ($models as [$model, $units]) {
            $out .= "Палатки\tg\t{$model}\t".($units ?? '')."\t1\t#1\t#1\n";
        }
        file_put_contents($this->dir.'/p.tsv', $out);
    }

    private function key(string $model): string
    {
        return FleetModelMapScreen::field("Палатки\t{$model}");
    }

    /** @return list<array{title:string,body:string}> what the screen told the person since the last call */
    private function said(): array
    {
        return $this->sentNotifications()->map(fn ($n) => ['title' => (string) $n->getTitle(), 'body' => (string) $n->getBody()])->values()->all();
    }

    public function test_a_filled_decision_is_changed_from_the_screen_and_every_other_byte_stays(): void
    {
        $wrong = $this->product('camp-4', 'Camp 4');
        $right = $this->product('camp-2', 'Camp 2');
        $this->proposal([['Camp 2', 3], ['Alfa 2', 2]]);
        $before = self::HEAD."Палатки\tAlfa 2\t\t50\nПалатки\tCamp 2\t{$wrong->id}\t{$right->id}\n";
        file_put_contents($this->map, $before);

        Livewire::test(FleetModelMapScreen::class)
            ->assertSet('data.'.$this->key('Camp 2'), $wrong->id)
            ->set('data.'.$this->key('Camp 2'), $right->id)
            ->call('save');

        $this->assertSame(str_replace("Camp 2\t{$wrong->id}\t", "Camp 2\t{$right->id}\t", $before), file_get_contents($this->map));
    }

    public function test_clearing_a_decision_empties_the_cell_and_does_not_put_the_candidate_in(): void
    {
        $wrong = $this->product('camp-4', 'Camp 4');
        $cand = $this->product('camp-2', 'Camp 2');
        $this->proposal([['Camp 2', 3]]);
        $before = self::HEAD."Палатки\tCamp 2\t{$wrong->id}\t{$cand->id}\n";
        file_put_contents($this->map, $before);

        $c = Livewire::test(FleetModelMapScreen::class)->set('data.'.$this->key('Camp 2'), null)->call('save');

        $after = file_get_contents($this->map);
        $this->assertSame(self::HEAD."Палатки\tCamp 2\t\t{$cand->id}\n", $after);
        // the dry run sees the row as undecided again, and the screen lists it as pending
        $rows = (new FleetModelMap)->read($this->map);
        $this->assertNull($rows["Палатки\tCamp 2"]['product_id']);
        $c->assertSet('data.'.$this->key('Camp 2'), null);
    }

    public function test_the_header_the_order_and_crlf_survive_a_change_and_a_clear(): void
    {
        $a = $this->product('a', 'A');
        $b = $this->product('b', 'B');
        $this->proposal([['Zeta', 1], ['Alfa 2', 2], ['Camp 2', 3]]);
        $before = str_replace("\n", "\r\n", self::HEAD."Палатки\tZeta\t{$a->id}\t\nПалатки\tAlfa 2\t\t50\nПалатки\tCamp 2\t{$a->id}\t\n");
        file_put_contents($this->map, $before);

        Livewire::test(FleetModelMapScreen::class)
            ->set('data.'.$this->key('Zeta'), $b->id)
            ->set('data.'.$this->key('Camp 2'), null)
            ->call('save');

        $expected = str_replace(["Zeta\t{$a->id}\t", "Camp 2\t{$a->id}\t"], ["Zeta\t{$b->id}\t", "Camp 2\t\t"], $before);
        $this->assertSame($expected, file_get_contents($this->map));
        $this->assertStringStartsWith(str_replace("\n", "\r\n", self::HEAD), file_get_contents($this->map));
    }

    public function test_a_save_that_did_nothing_says_so(): void
    {
        $a = $this->product('a', 'A');
        $this->proposal([['Camp 2', 3], ['New', 1]]);
        $text = self::HEAD."Палатки\tCamp 2\t{$a->id}\t\n";
        file_put_contents($this->map, $text);

        // nothing differs from the file
        Livewire::test(FleetModelMapScreen::class)->call('save');
        $this->assertSame('Нічого не змінено', $this->said()[0]['title']);

        // a product the catalogue does not have is refused, by name, and the row stays
        Livewire::test(FleetModelMapScreen::class)->set('data.'.$this->key('Camp 2'), 999999)->call('save');
        $last = array_last($this->said());
        $this->assertStringContainsString('Camp 2 (товару 999999 у каталозі немає)', $last['body']);
        $this->assertSame($text, file_get_contents($this->map));

        // the file was changed by someone else after the screen was drawn: a conflict, named, not overwritten
        $b = $this->product('b', 'B');
        $c = Livewire::test(FleetModelMapScreen::class)->set('data.'.$this->key('Camp 2'), $b->id);
        $theirs = self::HEAD."Палатки\tCamp 2\t999\t\n";
        file_put_contents($this->map, $theirs);
        $c->call('save');
        $last = array_last($this->said());
        $this->assertSame('Файл не змінено', $last['title']);
        $this->assertStringContainsString('файл за цей час змінили: Camp 2', $last['body']);
        $this->assertSame($theirs, file_get_contents($this->map));
    }

    public function test_changing_a_product_that_already_has_units_says_the_number_and_leaves_the_units(): void
    {
        $wrong = $this->product('camp-4', 'Camp 4');
        $right = $this->product('camp-2', 'Camp 2');
        $this->units($wrong, 5);
        $this->proposal([['Camp 2', 3]]);
        file_put_contents($this->map, self::HEAD."Палатки\tCamp 2\t{$wrong->id}\t\n");

        $this->get(FleetModelMapScreen::getUrl())->assertOk()
            ->assertSee('Вже зіставлено: 1')
            ->assertSee('За цим товаром уже заведено одиниць парку: 5')
            ->assertSee('Camp 4');

        Livewire::test(FleetModelMapScreen::class)->set('data.'.$this->key('Camp 2'), $right->id)->call('save');

        $this->assertStringContainsString("Camp 2\t{$right->id}\t", file_get_contents($this->map));
        $this->assertSame(5, FleetUnit::query()->where('catalogue_product_id', $wrong->id)->count(), 'units are not removed by a change');
        $this->assertSame(0, FleetUnit::query()->where('catalogue_product_id', $right->id)->count(), 'and none are created');
        $this->assertSame(5, FleetUnit::query()->count());
        $this->assertStringContainsString("Camp 2: за товаром {$wrong->id} уже заведено одиниць 5", $this->said()[0]['body']);

        // clearing says it too
        Livewire::test(FleetModelMapScreen::class)->set('data.'.$this->key('Camp 2'), null)->call('save');
        $this->assertSame(5, FleetUnit::query()->count());
    }

    public function test_the_writer_changes_clears_appends_and_reports_each_case(): void
    {
        $text = self::HEAD."Палатки\tA\t7\t50\nПалатки\tB\t\t36\nПалатки\tC\t3\t\nПалатки\tD\t4\t\n";
        file_put_contents($this->map, $text);
        $k = fn (string $m) => "Палатки\t{$m}";

        $r = (new FleetModelMap)->change($this->map, [
            $k('A') => ['from' => 7, 'to' => 9],
            $k('B') => ['from' => null, 'to' => 8],
            $k('C') => ['from' => 3, 'to' => null],
            $k('D') => ['from' => 5, 'to' => 6],
            $k('N') => ['from' => null, 'to' => 2],
            $k('M') => ['from' => null, 'to' => null],
        ]);

        $this->assertSame([$k('A'), $k('B')], $r['written']);
        $this->assertSame([$k('C')], $r['cleared']);
        $this->assertSame([$k('D') => 4], $r['conflict']);
        $this->assertSame([$k('N')], $r['appended']);
        $this->assertSame([$k('M')], $r['missing']);
        $this->assertSame(self::HEAD."Палатки\tA\t9\t50\nПалатки\tB\t8\t36\nПалатки\tC\t\t\nПалатки\tD\t4\t\nПалатки\tN\t2\t\n", file_get_contents($this->map));

        $same = file_get_contents($this->map);
        $r = (new FleetModelMap)->change($this->map, [$k('A') => ['from' => 1, 'to' => 9]]);
        $this->assertSame([$k('A')], $r['unchanged']);
        $this->assertSame($same, file_get_contents($this->map), 'nothing to write, nothing written');
    }
}
