<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\CustomDeposit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesDepositFixtures;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-152: taking the base of the deposit out of the settings must not move one
 * stored number. The orders are made through the real action, their deposit
 * columns are read as a whole, the drop migration is rolled back and run again,
 * and the read is repeated: every figure and every term must be identical.
 *
 * No `RefreshDatabase` (DDL commits in MariaDB, the rows would stay), so the
 * schema is rebuilt in tearDown on the test database, which is what removes
 * the rows this test made.
 */
class DepositBaseDropKeepsStoredNumbersTest extends TestCase
{
    use MakesDepositFixtures;
    use RollsBackMigrationFiles;

    private const DROP_BASE = '2026_10_08_000003_drop_deposit_base_from_rental_shop_settings';

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh');

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        return [
            'bookings' => DB::table('rental_bookings')->orderBy('id')->get(['id', 'order_id', 'quantity', 'total_price', 'deposit_amount'])->map(fn ($r) => (array) $r)->all(),
            'orders' => DB::table('orders')->orderBy('id')->get([
                'id', 'total_amount', 'deposit_document_percent', 'deposit_documents', 'deposit_forms', 'deposit_custom_amount', 'deposit_custom_note',
            ])->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function test_dropping_the_base_leaves_every_stored_deposit_and_term_as_it_was(): void
    {
        Artisan::call('migrate');
        $this->depositLocation();
        $manager = User::factory()->fullAccess()->create();
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);
        $line = fn ($p, int $q = 1): array => ['product_id' => $p->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => $q];
        $a = $this->depositProduct('keep-a', ['used' => 3800, 'new' => 5420]);
        $b = $this->depositProduct('keep-b', ['used' => 1000]);
        $c = $this->depositProduct('keep-c', ['new' => 500]);
        $d = $this->depositProduct('keep-d');

        (new CreateOrder)($manager, $client->id, null, [$line($a), $line($b, 2), $line($c)]);
        (new CreateOrder)($manager, $client->id, null, [$line($a), $line($d)], customDeposit: new CustomDeposit('2000', 'Тільки паспорт і 2000 грн'));

        $before = $this->stored();
        $this->assertCount(5, $before['bookings']);
        $this->assertSame(['3800.00', '2000.00', '500.00', '3800.00', null], array_column($before['bookings'], 'deposit_amount'));
        $this->assertSame('2000.00', $before['orders'][1]['deposit_custom_amount']);

        $this->rollBackMigrationFiles([self::DROP_BASE]);
        $this->assertTrue(Schema::hasColumn('rental_shop_settings', 'deposit_base'));
        $this->assertSame($before, $this->stored(), 'rolling the drop back moved a stored number');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'deposit_base'));
        $this->assertSame($before, $this->stored(), 'dropping the base moved a stored number');
    }
}
