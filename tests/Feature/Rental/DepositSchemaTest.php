<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-42: structure of `deposits` per docs/architecture/rental-schema.md and
 * ADR 0015. Shape only, plus the one rule the card asks to be proven.
 */
class DepositSchemaTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private function fleetUnit(): FleetUnit
    {
        $location = Location::create([
            'code' => 'kyiv-hq', 'name' => 'Kyiv HQ', 'role' => LocationRole::Customer,
            'address' => 'Kyiv', 'is_active' => true,
        ]);
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id, 'slug' => 'tent-4', 'status' => 'published',
            'servicing_days' => 1, 'tracks_units' => true,
        ]);

        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => 'INV-001', 'size' => 'M',
            'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready,
            'acquired_at' => now()->toDateString(),
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function columns(): array
    {
        return collect(Schema::getColumns('deposits'))->keyBy('name')->all();
    }

    public function test_money_columns_are_decimal_15_2_and_nullable(): void
    {
        $columns = $this->columns();

        foreach (['expected_amount', 'held_amount', 'returned_amount', 'withheld_amount'] as $name) {
            $this->assertSame('decimal(15,2)', $columns[$name]['type'], $name);
            $this->assertTrue($columns[$name]['nullable'], $name);
        }
    }

    public function test_keys_and_nullability_match_the_document(): void
    {
        $columns = $this->columns();

        foreach (['order_id', 'kind', 'status'] as $name) {
            $this->assertFalse($columns[$name]['nullable'], "$name must be required");
        }

        foreach ([
            'held_at', 'held_by', 'returned_at', 'returned_by', 'withheld_reason',
            'withheld_fleet_unit_id', 'document_kind', 'card_mask', 'card_token', 'provider_operation_id',
        ] as $name) {
            $this->assertTrue($columns[$name]['nullable'], "$name must be nullable");
        }

        $this->assertStringStartsWith('bigint', $columns['order_id']['type']);
        $this->assertSame('varchar(16)', $columns['kind']['type']);
        $this->assertSame('varchar(32)', $columns['status']['type']);

        $this->assertNotContains('legacy_id', array_keys($columns));
        foreach (array_keys($columns) as $name) {
            $this->assertStringNotContainsString('document_number', $name);
            $this->assertNotSame('card_number', $name);
        }

        $foreign = collect(Schema::getForeignKeys('deposits'))->mapWithKeys(
            fn ($fk) => [$fk['columns'][0] => $fk['foreign_table']]
        )->all();
        ksort($foreign);
        $this->assertSame([
            'held_by' => 'users', 'order_id' => 'orders', 'returned_by' => 'users', 'withheld_fleet_unit_id' => 'fleet_units',
        ], $foreign, 'order_id is a real FK since P-62 (it was bare on purpose before)');

        $indexed = collect(Schema::getIndexes('deposits'))->pluck('columns')->map(fn ($c) => $c[0])->all();
        $this->assertContains('order_id', $indexed);
    }

    public function test_four_decimal_places_come_back_rounded_to_two_not_truncated(): void
    {
        $deposit = Deposit::create([
            'order_id' => $this->realOrderId(), 'kind' => DepositKind::Cash, 'status' => DepositStatus::Held,
            'held_amount' => '100.1299',
        ]);

        // Read the raw column: the model cast would hide what the database stored.
        $stored = DB::table('deposits')->where('id', $deposit->id)->value('held_amount');

        // 100.1299 truncated would be 100.12; rounded is 100.13.
        $this->assertSame('100.13', $stored);
    }

    public function test_partially_returned_state_with_all_three_amounts_is_valid(): void
    {
        $unit = $this->fleetUnit();
        $manager = User::factory()->create();

        $deposit = Deposit::create([
            'order_id' => $this->realOrderId(), 'kind' => DepositKind::Cash, 'status' => DepositStatus::PartiallyReturned,
            'expected_amount' => '1000.00',
            'held_amount' => '1000.00', 'held_at' => now(), 'held_by' => $manager->id,
            'returned_amount' => '600.00', 'returned_at' => now(), 'returned_by' => $manager->id,
            'withheld_amount' => '300.00', 'withheld_reason' => 'Lost a peg set',
            'withheld_fleet_unit_id' => $unit->id,
        ])->fresh();

        $this->assertSame(DepositStatus::PartiallyReturned, $deposit->status);
        $this->assertSame('1000.00', $deposit->held_amount);
        $this->assertSame('600.00', $deposit->returned_amount);
        $this->assertSame('300.00', $deposit->withheld_amount);
        $this->assertSame($unit->id, $deposit->withheldFleetUnit->id);
        // 600 + 300 != 1000: the schema does not force the parts to add up.
        $this->assertNotEquals(
            (float) $deposit->held_amount,
            (float) $deposit->returned_amount + (float) $deposit->withheld_amount
        );
    }

    public function test_a_document_deposit_cannot_be_partly_withheld(): void
    {
        $unit = $this->fleetUnit();

        $ok = Deposit::create([
            'order_id' => $this->realOrderId(), 'kind' => DepositKind::Document, 'status' => DepositStatus::Held,
            'document_kind' => 'passport',
        ]);
        $ok->status = DepositStatus::Returned;
        $ok->save();
        $this->assertSame(DepositStatus::Returned, $ok->fresh()->status);

        foreach ([
            ['status' => DepositStatus::PartiallyReturned],
            ['status' => DepositStatus::Withheld],
            ['status' => DepositStatus::Held, 'withheld_amount' => '10.00'],
            ['status' => DepositStatus::Held, 'withheld_fleet_unit_id' => $unit->id],
        ] as $attributes) {
            try {
                Deposit::create(['order_id' => $this->realOrderId(), 'kind' => DepositKind::Document] + $attributes);
                $this->fail('A document deposit was saved with '.json_encode(array_keys($attributes)));
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(1, Deposit::count());

        // The rule is about documents only: the same state is fine for cash.
        Deposit::create(['order_id' => $this->realOrderId(), 'kind' => DepositKind::Cash, 'status' => DepositStatus::PartiallyReturned]);
    }
}
