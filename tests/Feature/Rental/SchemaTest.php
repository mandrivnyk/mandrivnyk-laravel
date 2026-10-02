<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * Structural coverage for docs/architecture/rental-schema.md (P-02). No
 * business logic is exercised here — only shape: nullability, unique keys,
 * the availability index, legacy_id, and that the full object graph the
 * card describes ("локація -> товар -> тариф зі сходинками -> одиниця ->
 * бронювання -> зайнятість") can be persisted.
 */
class SchemaTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    /**
     * @return array<string, array<string, mixed>>
     */
    private function columns(string $table): array
    {
        $columns = [];

        foreach (Schema::getColumns($table) as $column) {
            $columns[$column['name']] = $column;
        }

        return $columns;
    }

    public function test_nullable_columns_match_the_document(): void
    {
        $cases = [
            ['catalogue_products', 'deposit_amount'],
            ['rental_bookings', 'deposit_amount'],
            ['catalogue_products', 'min_rental_days'],
            ['rental_tariffs', 'weekend_mode'],
            ['occupancies', 'fleet_unit_id'],
            ['occupancies', 'booking_id'],
            ['occupancies', 'actual_from'],
            ['occupancies', 'actual_to'],
            ['catalogue_product_variants', 'article'],
            ['catalogue_product_variants', 'barcode'],
            ['catalogue_product_variants', 'price'],
            ['catalogue_product_variants', 'legacy_id'],
            ['catalogue_variant_supplier_stocks', 'synced_at'],
            ['suppliers', 'legacy_id'],
            ['catalogue_images', 'width'],
            ['catalogue_images', 'height'],
            ['catalogue_images', 'size'],
            ['catalogue_images', 'legacy_id'],
        ];

        foreach ($cases as [$table, $column]) {
            $columns = $this->columns($table);

            $this->assertTrue(
                $columns[$column]['nullable'],
                "{$table}.{$column} must be nullable per docs/architecture/rental-schema.md"
            );
        }
    }

    public function test_columns_the_document_does_not_mark_nullable_are_required(): void
    {
        $cases = [
            ['rental_bookings', 'unit_price'],
            ['rental_bookings', 'order_id'],
            ['rental_tariffs', 'price_next'],
            ['rental_tariffs', 'tier_count'],
            ['occupancies', 'planned_from'],
            ['occupancies', 'planned_to'],
            ['occupancies', 'catalogue_product_id'],
            ['occupancies', 'location_id'],
            ['locations', 'address'],
            ['catalogue_product_variants', 'catalogue_product_id'],
            ['catalogue_product_variants', 'condition'],
            ['catalogue_product_variants', 'is_available'],
            ['catalogue_product_variants', 'sort'],
            ['catalogue_variant_translations', 'locale'],
            ['catalogue_variant_translations', 'name'],
            ['catalogue_variant_stocks', 'quantity'],
            ['catalogue_variant_supplier_stocks', 'quantity'],
            ['suppliers', 'code'],
            ['suppliers', 'name'],
            ['catalogue_images', 'catalogue_product_id'],
            ['catalogue_images', 'path'],
            ['catalogue_images', 'original_filename'],
            ['catalogue_images', 'ext'],
            ['catalogue_images', 'sort'],
            ['catalogue_variant_image', 'catalogue_product_variant_id'],
            ['catalogue_variant_image', 'catalogue_image_id'],
            ['catalogue_variant_image', 'sort'],
        ];

        foreach ($cases as [$table, $column]) {
            $columns = $this->columns($table);

            $this->assertFalse(
                $columns[$column]['nullable'],
                "{$table}.{$column} must not be nullable per docs/architecture/rental-schema.md"
            );
        }
    }

    public function test_from_status_is_nullable_on_event_tables(): void
    {
        // A unit's or booking's first event has no prior state — no
        // synthetic "created" state, per docs/architecture/rental-schema.md,
        // "Бронювання".
        $cases = [
            ['fleet_unit_events', 'from_status'],
            ['rental_booking_events', 'from_status'],
        ];

        foreach ($cases as [$table, $column]) {
            $columns = $this->columns($table);

            $this->assertTrue(
                $columns[$column]['nullable'],
                "{$table}.{$column} must be nullable per docs/architecture/rental-schema.md"
            );
        }
    }

    public function test_money_columns_match_the_defined_precision(): void
    {
        // docs/architecture/rental-schema.md, "Точність грошових колонок":
        // must match PriceCalculator's and DepositResolver's rounding, or
        // the column silently truncates what the calculator computed.
        $cases = [
            ['rental_bookings', 'unit_price', 15, 4],
            ['rental_bookings', 'total_price', 15, 4],
            ['rental_bookings', 'deposit_amount', 15, 2],
            ['catalogue_products', 'deposit_amount', 15, 2],
            ['rental_tariff_tiers', 'price', 12, 2],
            ['rental_tariffs', 'price_next', 12, 2],
        ];

        foreach ($cases as [$table, $column, $precision, $scale]) {
            $row = DB::selectOne(
                'select NUMERIC_PRECISION, NUMERIC_SCALE from information_schema.COLUMNS '.
                'where TABLE_SCHEMA = DATABASE() and TABLE_NAME = ? and COLUMN_NAME = ?',
                [$table, $column]
            );

            $this->assertNotNull($row, "Expected {$table}.{$column} to exist");
            $this->assertSame(
                $precision,
                (int) $row->NUMERIC_PRECISION,
                "{$table}.{$column} must be decimal({$precision},{$scale}) per docs/architecture/rental-schema.md"
            );
            $this->assertSame(
                $scale,
                (int) $row->NUMERIC_SCALE,
                "{$table}.{$column} must be decimal({$precision},{$scale}) per docs/architecture/rental-schema.md"
            );
        }
    }

    public function test_database_collation_is_uca1400(): void
    {
        // CLAUDE.md: тести йдуть на MariaDB з колацією utf8mb4_uca1400_ai_ci
        // скрізь — те саме, що й на продакшн-сервері 11.8. Інша колація на
        // тестовій базі ховає розбіжності кирилиці, які ловить лише
        // `LIKE BINARY`.
        $row = DB::selectOne(
            'select DEFAULT_COLLATION_NAME from information_schema.SCHEMATA where SCHEMA_NAME = DATABASE()'
        );

        $this->assertSame('utf8mb4_uca1400_ai_ci', $row->DEFAULT_COLLATION_NAME);
    }

    public function test_unique_keys_match_the_document(): void
    {
        $this->assertUniqueIndexOn('catalogue_product_translations', ['catalogue_product_id', 'locale']);
        $this->assertUniqueIndexOn('rental_tariff_tiers', ['tariff_id', 'day']);
        $this->assertUniqueIndexOn('fleet_units', ['inventory_no']);
        $this->assertUniqueIndexOn('catalogue_products', ['slug']);
        $this->assertUniqueIndexOn('catalogue_category_translations', ['catalogue_category_id', 'locale']);
        $this->assertUniqueIndexOn('catalogue_variant_translations', ['catalogue_product_variant_id', 'locale']);
        $this->assertUniqueIndexOn('catalogue_variant_stocks', ['catalogue_product_variant_id', 'location_id']);
        $this->assertUniqueIndexOn('catalogue_variant_supplier_stocks', ['catalogue_product_variant_id', 'supplier_id']);
        $this->assertUniqueIndexOn('catalogue_product_variants', ['legacy_id']);
        $this->assertUniqueIndexOn('suppliers', ['code']);
        $this->assertUniqueIndexOn('catalogue_images', ['legacy_id']);
        $this->assertUniqueIndexOn('catalogue_variant_image', ['catalogue_product_variant_id', 'catalogue_image_id']);
    }

    private function assertUniqueIndexOn(string $table, array $columns): void
    {
        $found = collect(Schema::getIndexes($table))
            ->first(fn (array $index) => $index['unique'] && $index['columns'] === $columns);

        $this->assertNotNull(
            $found,
            'Expected a unique index on '.$table.' ('.implode(', ', $columns).')'
        );
    }

    public function test_occupancy_availability_index_exists(): void
    {
        $found = collect(Schema::getIndexes('occupancies'))->first(
            fn (array $index) => $index['columns'] === [
                'catalogue_product_id', 'location_id', 'planned_from', 'planned_to',
            ]
        );

        $this->assertNotNull($found, 'Expected an index on occupancies matching the availability query');
    }

    public function test_legacy_id_is_nullable_and_indexed_on_legacy_backed_tables(): void
    {
        // Tables the document lists `legacy_id` on. Deliberately excludes
        // fleet_unit_events, rental_booking_events, rental_tariff_tiers,
        // occupancies, and rental_settings — the document does not put
        // legacy_id on any of them (see the port report). P-14 adds the
        // same exclusion for catalogue_variant_stocks (own stock is not
        // carried over from legacy) and catalogue_variant_supplier_stocks
        // (the P-14 card's column list omits it; E-06 decides the mapping).
        $tables = [
            'locations',
            'catalogue_categories',
            'catalogue_products',
            'rental_tariffs',
            'fleet_units',
            'rental_bookings',
            'suppliers',
            'catalogue_product_variants',
            'catalogue_images',
        ];

        foreach ($tables as $table) {
            $columns = $this->columns($table);

            $this->assertArrayHasKey('legacy_id', $columns, "{$table} must have legacy_id");
            $this->assertTrue($columns['legacy_id']['nullable'], "{$table}.legacy_id must be nullable");

            $indexed = collect(Schema::getIndexes($table))
                ->contains(fn (array $index) => in_array('legacy_id', $index['columns'], true));

            $this->assertTrue($indexed, "{$table}.legacy_id must be indexed");
        }
    }

    public function test_object_graph_saves_without_errors(): void
    {
        $location = Location::create([
            'code' => 'kyiv-hq',
            'name' => 'Kyiv HQ',
            'role' => LocationRole::Customer,
            'address' => 'Kyiv, Velyka Vasylkivska 1',
            'is_active' => true,
        ]);

        $category = CatalogueCategory::create([
            'sort' => 1,
            'is_active' => true,
        ]);

        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => 'tent-4',
            'status' => 'published',
            'max_quantity' => 5,
            'servicing_days' => 1,
        ]);

        CatalogueProductTranslation::create([
            'catalogue_product_id' => $product->id,
            'locale' => 'uk',
            'name' => 'Намет на 4 особи',
        ]);

        $tariff = RentalTariff::create([
            'catalogue_product_id' => $product->id,
            'currency' => 'UAH',
            'price_next' => 60,
            'tier_count' => 14,
        ]);

        RentalTariffTier::create([
            'tariff_id' => $tariff->id,
            'day' => 1,
            'price' => 100,
        ]);

        $fleetUnit = FleetUnit::create([
            'catalogue_product_id' => $product->id,
            'inventory_no' => 'INV-001',
            'size' => 'M',
            'current_location_id' => $location->id,
            'status' => FleetUnitStatus::Ready,
            'acquired_at' => now()->toDateString(),
        ]);

        $booking = RentalBooking::create([
            'order_id' => $this->realOrderId(),
            'catalogue_product_id' => $product->id,
            'quantity' => 1,
            'date_from' => now()->toDateString(),
            'date_to' => now()->addDays(3)->toDateString(),
            'billed_days' => 3,
            'is_weekend' => false,
            'unit_price' => 300,
            'total_price' => 300,
            'deposit_amount' => 500,
            'status' => BookingStatus::Request,
            'channel' => 'site',
            'pickup_location_id' => $location->id,
            'return_location_id' => $location->id,
        ]);

        $occupancy = Occupancy::create([
            'catalogue_product_id' => $product->id,
            'fleet_unit_id' => $fleetUnit->id,
            'location_id' => $location->id,
            'cause' => OccupancyCause::Booking,
            'booking_id' => $booking->id,
            'planned_from' => now()->toDateString(),
            'planned_to' => now()->addDays(3)->toDateString(),
        ]);

        $this->assertDatabaseCount('occupancies', 1);
        $this->assertSame($fleetUnit->id, $occupancy->fleet_unit_id);
        $this->assertSame($booking->id, $occupancy->booking_id);
        $this->assertSame(OccupancyCause::Booking, $occupancy->cause);
    }

    public function test_product_translations_carry_the_rental_blurb(): void
    {
        // docs/architecture/rental-schema.md: `extra_info` holds the rental-specific
        // blurb (kit contents, specifications, handover terms) that the legacy keeps
        // in shop_prokat.prokat_extra_info. Added after the tables were first built,
        // so it is asserted explicitly to keep the two from drifting again.
        $this->assertTrue(
            Schema::hasColumn('catalogue_product_translations', 'extra_info'),
            'catalogue_product_translations.extra_info is required by the schema document'
        );
    }

    public function test_catalogue_products_has_no_condition_column(): void
    {
        // P-12 / ADR 0020: `condition` had no source in the legacy — the ETL
        // only ever wrote the constant `'new'` — so it is removed rather than
        // kept wrong. The physical state of a piece of kit belongs to the
        // fleet unit, where `condition_note` and `status` already wait for it.
        $this->assertFalse(
            Schema::hasColumn('catalogue_products', 'condition'),
            'catalogue_products.condition must not exist per ADR 0020'
        );
    }

    public function test_catalogue_products_has_no_price_used_price_or_article_columns(): void
    {
        // P-15 (docs/tasks/P-15-derived-prices.md), ADR 0021: all three are
        // derived from catalogue_product_variants on read
        // (CatalogueProduct::price()/usedPrice()/article()), never columns.
        foreach (['price', 'used_price', 'article'] as $column) {
            $this->assertFalse(
                Schema::hasColumn('catalogue_products', $column),
                "catalogue_products.{$column} must not exist per P-15"
            );
        }
    }

    public function test_rental_tariffs_catalogue_product_id_cascades_on_delete(): void
    {
        // P-23 (docs/tasks/P-23-delete-product.md): a tariff is part of its
        // product, like the product's translation — not operational history
        // like a fleet unit, an occupancy row or a booking, which stay
        // RESTRICT on purpose. Checked via information_schema rather than
        // assumed, because Schema::getColumns() does not expose the ON
        // DELETE rule.
        $row = DB::selectOne(
            'select DELETE_RULE from information_schema.REFERENTIAL_CONSTRAINTS '.
            'where CONSTRAINT_SCHEMA = DATABASE() and TABLE_NAME = ? and CONSTRAINT_NAME = ?',
            ['rental_tariffs', 'rental_tariffs_catalogue_product_id_foreign']
        );

        $this->assertNotNull($row, 'Expected rental_tariffs_catalogue_product_id_foreign to exist');
        $this->assertSame('CASCADE', $row->DELETE_RULE, 'rental_tariffs.catalogue_product_id must cascade on delete per docs/architecture/rental-schema.md, P-23');
    }

    public function test_fleet_units_occupancies_and_rental_bookings_still_restrict_on_delete(): void
    {
        // Same card: the other three catalogue_product_id foreign keys stay
        // RESTRICT — they hold operational history, not product parts —
        // and P-23 must not have widened them along with the tariff.
        $cases = [
            ['fleet_units', 'fleet_units_catalogue_product_id_foreign'],
            ['occupancies', 'occupancies_catalogue_product_id_foreign'],
            ['rental_bookings', 'rental_bookings_catalogue_product_id_foreign'],
        ];

        foreach ($cases as [$table, $constraint]) {
            $row = DB::selectOne(
                'select DELETE_RULE from information_schema.REFERENTIAL_CONSTRAINTS '.
                'where CONSTRAINT_SCHEMA = DATABASE() and TABLE_NAME = ? and CONSTRAINT_NAME = ?',
                [$table, $constraint]
            );

            $this->assertNotNull($row, "Expected {$constraint} to exist");
            $this->assertSame('RESTRICT', $row->DELETE_RULE, "{$table}.catalogue_product_id must stay RESTRICT per docs/architecture/rental-schema.md, P-23");
        }
    }

    public function test_catalogue_categories_parent_id_restricts_on_delete(): void
    {
        // P-27 (docs/tasks/P-27-category-children.md): a category with
        // children must not delete silently promoting them to root — the
        // rule was SET NULL, now RESTRICT, same shape as the canonical
        // category check below. Checked via information_schema rather than
        // assumed, because Schema::getColumns() does not expose the ON
        // DELETE rule.
        $row = DB::selectOne(
            'select DELETE_RULE from information_schema.REFERENTIAL_CONSTRAINTS '.
            'where CONSTRAINT_SCHEMA = DATABASE() and TABLE_NAME = ? and CONSTRAINT_NAME = ?',
            ['catalogue_categories', 'catalogue_categories_parent_id_foreign']
        );

        $this->assertNotNull($row, 'Expected catalogue_categories_parent_id_foreign to exist');
        $this->assertSame('RESTRICT', $row->DELETE_RULE, 'catalogue_categories.parent_id must restrict on delete per docs/tasks/P-27-category-children.md');
    }

    public function test_catalogue_products_catalogue_category_id_still_restricts_on_delete(): void
    {
        // Same card: the canonical-category foreign key must not have
        // shifted along with parent_id — P-27 touches only the parent/child
        // relation, not the one that makes a category canonical for a
        // product.
        $row = DB::selectOne(
            'select DELETE_RULE from information_schema.REFERENTIAL_CONSTRAINTS '.
            'where CONSTRAINT_SCHEMA = DATABASE() and TABLE_NAME = ? and CONSTRAINT_NAME = ?',
            ['catalogue_products', 'catalogue_products_catalogue_category_id_foreign']
        );

        $this->assertNotNull($row, 'Expected catalogue_products_catalogue_category_id_foreign to exist');
        $this->assertSame('RESTRICT', $row->DELETE_RULE, 'catalogue_products.catalogue_category_id must stay RESTRICT per docs/tasks/P-27-category-children.md');
    }

    public function test_catalogue_products_has_no_store_product_id_column(): void
    {
        // P-17 (docs/tasks/P-17-drop-store-product-id.md), ADR 0021: the
        // column was added under ADR 0017's now-withdrawn premise that a
        // separate store-module product existed to point at, and it was
        // never populated (201 rows, 0 non-null).
        $this->assertFalse(
            Schema::hasColumn('catalogue_products', 'store_product_id'),
            'catalogue_products.store_product_id must not exist per ADR 0021'
        );
    }
}
