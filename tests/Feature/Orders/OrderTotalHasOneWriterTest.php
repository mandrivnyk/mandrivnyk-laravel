<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Actions\OrderTotal;
use App\Modules\Orders\Models\Order;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * P-205: the total of an order is never below zero, and that is one rule in one place, {@see OrderTotal::set()}.
 *
 * The CAPABILITY guard below walks app/ and lists every line that writes `total_amount`. A line outside
 * OrderTotal.php must be on the short list of writes that are not the rule's business, each with its reason.
 * A new path to the sum (a fourth action, a raw update) is red until it goes through `set()`.
 *
 * Where the rule is NOT: a model hook. It would also judge the rows the ETL carries over, and the legacy
 * owns what it has (ADR 0029, P-167); the importer writes the legacy figure as it is, by design and not by luck.
 * The last test states that the model has no such hook, so adding one is a decision and not a refactoring.
 */
class OrderTotalHasOneWriterTest extends TestCase
{
    /** file (relative to app/) => [trimmed line => why it is not the rule's business] */
    private const NOT_THE_RULES_BUSINESS = [
        'Modules/Orders/Models/Order.php' => [
            "'total_amount' => 'decimal:4'," => 'a cast, not a write',
        ],
        'Modules/Orders/Etl/OrderImporter.php' => [
            "'total_amount' => \$row->total," => 'the legacy figure carried over as it is (ADR 0029); legacy has 0 negative of 2 047, measured 2026-10-11',
        ],
        'Modules/Orders/Actions/CreateOrder.php' => [
            "'total_amount' => '0'," => 'the zero of a fresh row; the sum is then written by set()',
        ],
    ];

    private const WRITES = [
        '/[\'"]total_amount[\'"]\s*=>/',
        '/->total_amount\s*=(?!=)/',
        '/->\{[\'"]total_amount[\'"]\}\s*=(?!=)/',
        '/(setAttribute|increment|decrement|incrementQuietly|decrementQuietly)\(\s*[\'"]total_amount/',
    ];

    /** @return array<int, string> "path:line: code" of every write outside OrderTotal.php that is not on the list */
    public static function strayWrites(string $root): array
    {
        $stray = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');
            if ($relative === 'Modules/Orders/Actions/OrderTotal.php') {
                continue;
            }
            foreach (file($file->getPathname()) as $n => $line) {
                if (! str_contains($line, 'total_amount')) {
                    continue;
                }
                foreach (self::WRITES as $pattern) {
                    if (preg_match($pattern, $line) && ! isset(self::NOT_THE_RULES_BUSINESS[$relative][trim($line)])) {
                        $stray[] = $relative.':'.($n + 1).': '.trim($line);
                        break;
                    }
                }
            }
        }

        return $stray;
    }

    /** CAPABILITY: no code in app/ writes orders.total_amount except through OrderTotal::set() or the listed lines. Red when a new path appears. */
    public function test_boundar_y_every_write_of_the_order_total_goes_through_the_one_rule(): void
    {
        $this->assertSame([], self::strayWrites(app_path()), 'P-205: write the total through OrderTotal::set(), which refuses a result below zero');
    }

    /** The guard can see: the list is not stale, each listed line still exists where it says. */
    public function test_the_list_of_exceptions_has_no_dead_entries(): void
    {
        foreach (self::NOT_THE_RULES_BUSINESS as $relative => $lines) {
            $source = file_get_contents(app_path($relative));
            foreach (array_keys($lines) as $line) {
                $this->assertStringContainsString($line, $source, "$relative no longer has the listed line: $line");
            }
        }
    }

    public function test_set_refuses_below_zero_names_the_action_and_both_figures_and_assigns_nothing(): void
    {
        $order = new Order(['total_amount' => '250.5000']);

        try {
            OrderTotal::set($order, '-1050.6000', 'Заміна товару в броні');
            $this->fail('a negative total was accepted');
        } catch (OrderEditRefused $e) {
            $this->assertSame('Заміна товару в броні: замовлення не може коштувати менше за нуль. Сума була б -1050.6 грн (було 250.5 грн). Нічого не змінено; зменште знижку, а тоді міняйте.', $e->getMessage());
        }
        $this->assertSame('250.5000', $order->total_amount, 'refused, not cut to zero and not assigned');
    }

    public function test_the_rule_is_not_a_model_hook_so_the_import_is_not_judged(): void
    {
        foreach (['saving', 'saved', 'creating', 'updating'] as $event) {
            $this->assertFalse(Order::getEventDispatcher()->hasListeners("eloquent.$event: ".Order::class), "a '$event' hook on Order would judge the imported rows (ADR 0029)");
        }
    }
}
