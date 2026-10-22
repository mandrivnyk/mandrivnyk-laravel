<?php

namespace App\Modules\Customers\Console\Commands;

use App\Modules\Customers\Claim\PhoneGroupAnalyzer;
use App\Modules\Customers\Claim\PhoneGroupClass;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P-422. Reads `clients` and `orders` and divides the phone-key groups into classes with a
 * claim rule each. It only reads: `CHECKSUM TABLE clients` is taken before and after and the
 * run fails if they differ. Prints counts and `legacy_contact_id` pointers; never a name,
 * an email or a number. Two runs over the same data print the same text.
 */
class ClientsPhoneGroupsCommand extends Command
{
    protected $signature = 'customers:clients:phone-groups {--groups : also list every group as class, cause and sizes}';

    protected $description = 'Divide the clients sharing a phone key into claim classes (read only)';

    public function __construct(private readonly PhoneGroupAnalyzer $analyzer)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $before = $this->checksum();
        [$clients, $orders] = $this->analyzer->load();
        $result = $this->analyzer->analyze($clients, $orders);
        $after = $this->checksum();

        $t = $result['totals'];
        $this->line('-- Що є --');
        $this->line(sprintf('clients: %d, orders: %d; номерів, спільних для кількох рядків клієнтів: %d (рядків %d, замовлень %d)',
            $t['clients'], $t['orders'], $t['groups'], $t['group_clients'], $t['group_orders']));

        $this->line('');
        $this->line('-- Класи (кожна група рівно в одному) --');
        $perClass = [];
        foreach ($result['groups'] as $g) {
            $c = $g['class']->value;
            $perClass[$c]['groups'] = ($perClass[$c]['groups'] ?? 0) + 1;
            $perClass[$c]['rows'] = ($perClass[$c]['rows'] ?? 0) + $g['rows'];
            $perClass[$c]['orders'] = ($perClass[$c]['orders'] ?? 0) + $g['orders'];
            $perClass[$c]['exact'] = ($perClass[$c]['exact'] ?? 0) + ($g['exact_names'] ? 1 : 0);
            $perClass[$c]['conflict'] = ($perClass[$c]['conflict'] ?? 0) + ($g['email_conflict'] ? 1 : 0);
            $perClass[$c]['typo'] = ($perClass[$c]['typo'] ?? 0) + ($g['via_typo'] ? 1 : 0);
        }
        $sum = 0;
        foreach (PhoneGroupClass::cases() as $class) {
            $n = $perClass[$class->value]['groups'] ?? 0;
            $sum += $n;
            $this->line(sprintf('%-20s груп %3d  рядків %3d  замовлень %3d  — %s',
                $class->value, $n, $perClass[$class->value]['rows'] ?? 0, $perClass[$class->value]['orders'] ?? 0, $class->label()));
        }
        $this->line(sprintf('імена збігаються до регістру й пробілів у %d груп; клас «імʼя по-різному» потребував правила описки в %d групах',
            array_sum(array_column($perClass, 'exact')), $perClass[PhoneGroupClass::SamePersonVariant->value]['typo'] ?? 0));
        $this->line(sprintf('груп, де власники замовлень мають різні пошти (ознака різних людей): %s',
            implode(', ', array_map(fn (PhoneGroupClass $k): string => $k->value.' '.($perClass[$k->value]['conflict'] ?? 0), PhoneGroupClass::cases()))));
        $this->line(sprintf('сума по класах: %d, груп усього: %d %s', $sum, $t['groups'], $sum === $t['groups'] ? '(зійшлося)' : 'РОЗБІЖНІСТЬ'));

        $this->line('');
        $this->line('-- Причина (одна з трьох) --');
        $causes = ['one_person' => 'одна людина записана кілька разів', 'different_people' => 'різні люди на спільному номері', 'admin' => 'слід адмінки'];
        foreach ($causes as $key => $label) {
            $in = array_filter($result['groups'], fn (array $g): bool => $g['cause'] === $key);
            $this->line(sprintf('%-17s груп %3d  замовлень %3d  — %s', $key, count($in), array_sum(array_column($in, 'orders')), $label));
        }

        $this->line('');
        $this->line('-- Слід адмінки: перевірено на самих даних --');
        $x = $result['tests'];
        $this->line(sprintf('рядків персоналу (>= %d замовлень, з них >= %d%% оформлені персоналом): %d; з них у спільних групах: %d',
            PhoneGroupAnalyzer::STAFF_ROW_MIN_ORDERS, (int) (PhoneGroupAnalyzer::STAFF_ROW_MIN_SHARE * 100),
            count($result['staff_rows']), count(array_filter($result['staff_rows'], fn (array $r): bool => $r['in_shared_group']))));
        foreach ($result['staff_rows'] as $row) {
            $this->line(sprintf('  рядок персоналу: замовлень %d, оформлено персоналом %d, розкид %d дн., в один момент: %s, походження: %s%s, з адресою %d',
                $row['orders'], $row['entered_by_staff'], $row['span_days'], $row['within_one_minute'] ? 'так' : 'ні',
                $row['legacy'] ? 'легасі' : 'власне (без звʼязку з легасі)', $row['anchor'] ? ", legacy_contact_id {$row['anchor']}" : '', $row['with_address']));
        }
        $this->line(sprintf('груп із рядком персоналу: %d', $x['staff_row_groups']));
        $this->line(sprintf('груп із замовленнями, які набрав персонал (create від адміна або канал не site): %d, замовлень поза рядком адміна: %d', $x['staff_entered_groups'], $x['staff_entered_orders_off_admin_row']));
        $this->line(sprintf('«імʼя останнього клієнта»: замовлень у спільних групах, чиє імʼя є на рядку з іншим номером у межах доби: %d (груп %d)', $x['echo_orders'], $x['echo_groups']));
        $this->line(sprintf('рядків із двома замовленнями (під порогом): %d, з них із замовленням від персоналу: %d — відрізнити від звичайного повторного покупця нічим', $x['two_order_rows'], $x['two_order_rows_with_staff']));
        $this->line(sprintf('найдовша серія поспіль на одному рядку: %d; серій по 3 і більше: %d', $x['longest_run'], $x['runs_of_three_or_more']));
        $this->line(sprintf('груп, де 3 і більше рядків мають замовлення того самого дня: %d', $x['burst_groups']));

        $this->line('');
        $this->line('-- Куди йдуть замовлення --');
        $o = $result['orders'];
        $d = $o['by_disposition'];
        $this->line(sprintf('на номері лише одного рядка: %d (віддати все після доведення номера)', $o['solo_number']));
        $this->line(sprintf('на рядках без придатного номера: %d', $o['no_usable_number']));
        $this->line(sprintf('у спільних групах: віддати все %d; віддати, спитавши друге, %d; лише менеджер %d; нічого віддавати %d',
            $d['all'], $d['second'], $d['manager'], $d['nothing']));
        $this->line(sprintf('НЕ ПОВЕРТАЮТЬСЯ НІКОМУ (на рядку адміна з легасі, незалежного запису про орендаря немає): %d', $o['on_legacy_staff_rows']));
        $this->line(sprintf('на рядках персоналу без звʼязку з легасі (власні, не легасі): %d', $o['on_own_staff_like_rows']));

        $this->line('');
        $this->line('-- Що замовлення тримає саме, коли заявника просять щось назвати (замовлень у спільних групах) --');
        $f = $result['facts'];
        $this->line(sprintf('усього %d; з позиціями %d; з датами бронювання %d; з містом доставки %d; з адресою доставки %d; на рядку є пошта %d',
            $f['orders'], $f['with_items'], $f['with_dates'], $f['with_city'], $f['with_address'], $f['with_row_email']));

        $this->line('');
        $this->line('-- Найбільші групи (описано числами) --');
        $bigOrders = $this->extreme($result['groups'], 'orders');
        $bigRows = $this->extreme($result['groups'], 'rows');
        foreach (['за замовленнями' => $bigOrders, 'за рядками' => $bigRows] as $title => $g) {
            if ($g === null) {
                continue;
            }
            $this->line(sprintf('%s: клас %s, причина %s; рядків %d, з замовленнями %d, замовлень %d, різних імен серед власників замовлень %d, рядків магазину %d, розкид замовлень %d дн., найбільше рядків із замовленням одного дня %d, подвійне надсилання %s',
                $title, $g['class']->value, $g['cause'], $g['rows'], $g['holders'], $g['orders'], $g['names'], $g['shop_rows'], $g['span_days'], $g['same_day_holders'], $g['double_submit'] ? 'так' : 'ні'));
        }

        $this->line('');
        $this->line('-- Правила привласнення --');
        foreach (PhoneGroupClass::cases() as $class) {
            $this->line($class->value.': '.$class->rule());
        }

        if ($this->option('groups')) {
            $this->line('');
            $this->line('-- Групи: legacy_contact_id найменшого рядка, клас, причина, рядків/власників/замовлень --');
            $lines = array_map(fn (array $g): string => sprintf('%s %s %s %d/%d/%d', $g['anchor'] ?? '-', $g['class']->value, $g['cause'], $g['rows'], $g['holders'], $g['orders']), $result['groups']);
            sort($lines);
            array_map($this->line(...), $lines);
        }

        $this->line('');
        $this->line(sprintf('clients: CHECKSUM до %s, після %s — %s', $before, $after, $before === $after ? 'не змінилась' : 'ЗМІНИЛАСЬ'));

        if ($sum !== $t['groups'] || $before !== $after) {
            $this->components->error('Поділ не зійшовся або clients змінилась.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function extreme(array $groups, string $key): ?array
    {
        $best = null;
        foreach ($groups as $g) {
            if ($best === null || $g[$key] > $best[$key]) {
                $best = $g;
            }
        }

        return $best;
    }

    private function checksum(): string
    {
        return (string) DB::selectOne('CHECKSUM TABLE clients')->Checksum;
    }
}
