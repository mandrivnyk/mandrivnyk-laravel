<?php

namespace App\Modules\Customers\Console\Commands;

use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Claim\PhoneGroupAnalyzer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P-426. How many orders a claim by phone can EVER hand over, and how many it can never: for every number, the union over
 * every input a claimant could give ({@see HistoryClaim::reach()}). READ ONLY: `CHECKSUM TABLE` of `clients` and `orders`
 * before and after, and the run fails if either moved. Prints counts only, never a name, an e-mail or a number.
 * Two runs over the same data print the same text.
 *
 * "Never" is split by WHY, because the owner reads the cause, not the sum: no usable number (the key is empty, so no rule
 * can reach the row at all); the staff row of legacy (the row the orders stayed on when a manager typed them for a
 * client: nobody's); the rest, which only a manager can hand over by a fact from the order itself.
 */
class ClaimsReachCommand extends Command
{
    protected $signature = 'customers:claims:reach';

    protected $description = 'Count the orders a claim by phone can never hand over (read only)';

    public function __construct(private readonly HistoryClaim $claim, private readonly PhoneGroupAnalyzer $analyzer)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $before = $this->checksums();

        $keys = DB::table('clients')->whereNotNull('phone_key')->distinct()->orderBy('phone_key')->pluck('phone_key')->all();
        $perClass = [];
        foreach ($keys as $key) {
            $r = $this->claim->reach((string) $key);
            if ($r['orders'] === 0) {
                continue;
            }
            $class = $r['class']?->value ?? 'single_row';
            $perClass[$class]['orders'] = ($perClass[$class]['orders'] ?? 0) + $r['orders'];
            $perClass[$class]['never'] = ($perClass[$class]['never'] ?? 0) + $r['never'];
        }
        ksort($perClass);

        $total = DB::table('orders')->count();
        $keyless = DB::table('orders as o')->join('clients as c', 'c.id', '=', 'o.customer_id')->whereNull('c.phone_key')->count();
        [$clients, $orders] = $this->analyzer->load();
        $staff = $this->analyzer->analyze($clients, $orders)['staff_rows'];
        $legacyStaff = array_sum(array_map(fn (array $r): int => $r['legacy'] ? $r['orders'] : 0, $staff));
        $ownStaff = array_sum(array_map(fn (array $r): int => $r['legacy'] ? 0 : $r['orders'], $staff));

        $this->line(sprintf('orders: %d; на номері без придатного ключа (за номером недосяжні): %d', $total, $keyless));
        $sumOrders = $keyless;
        $sumNever = $keyless;
        foreach ($perClass as $class => $c) {
            $this->line(sprintf('%-20s замовлень %4d  віддасть хоч якийсь вхід %4d  не віддасть жоден %4d', $class, $c['orders'], $c['orders'] - $c['never'], $c['never']));
            $sumOrders += $c['orders'];
            $sumNever += $c['never'];
        }
        $this->line(sprintf('сума замовлень: %d %s; не віддасть жоден вхід: %d', $sumOrders, $sumOrders === $total ? '(зійшлося)' : 'РОЗБІЖНІСТЬ', $sumNever));
        $this->line(sprintf('із них нічиї: без ключа %d + рядок адміна з легасі %d = %d; лише менеджер (за фактом із замовлення): %d, з яких на власному рядку персоналу без звʼязку з легасі %d',
            $keyless, $legacyStaff, $keyless + $legacyStaff, $sumNever - $keyless - $legacyStaff, $ownStaff));

        $after = $this->checksums();
        $this->line(sprintf('clients і orders до й після: %s', $before === $after ? 'не змінились' : 'ЗМІНИЛИСЬ'));

        return $before === $after && $sumOrders === $total ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, mixed> */
    private function checksums(): array
    {
        return [
            'clients' => DB::selectOne('CHECKSUM TABLE clients')->Checksum ?? null,
            'orders' => DB::selectOne('CHECKSUM TABLE orders')->Checksum ?? null,
            'links' => DB::table('customer_account_client')->count(),
        ];
    }
}
