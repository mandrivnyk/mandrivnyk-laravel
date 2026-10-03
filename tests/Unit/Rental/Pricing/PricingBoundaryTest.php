<?php

namespace Tests\Unit\Rental\Pricing;

use PHPUnit\Framework\TestCase;

/**
 * P-87: the boundary of `app/Modules/Rental/Pricing` is a check, not an intent.
 * Exactly two files may know the database: `TariffFactory` (stored rows ->
 * `Tariff`) and `RentalQuote` (a product -> a quote). The rest, the formula
 * above all, stays testable without a database and comparable to the legacy
 * line by line. A third file that touches a model or `DB::` fails this test.
 *
 * Read off the source text (comments stripped by the tokenizer), because a
 * class can reach a model without importing it: `\App\...\Models\X::query()`.
 */
class PricingBoundaryTest extends TestCase
{
    private const ALLOWED = ['RentalQuote.php', 'TariffFactory.php'];

    /** @return array<string, string> file name => code without comments */
    private function sources(): array
    {
        $out = [];
        foreach (glob(dirname(__DIR__, 3).'/../app/Modules/Rental/Pricing/*.php') ?: [] as $file) {
            $code = '';
            foreach (token_get_all(file_get_contents($file)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= is_array($token) ? $token[1] : $token;
            }
            $out[basename($file)] = $code;
        }

        return $out;
    }

    private function knowsTheDatabase(string $code): bool
    {
        return (bool) preg_match('/\\\\Models\\\\|\bDB::|Facades\\\\DB\b|Illuminate\\\\Database|Eloquent/', $code);
    }

    public function test_the_package_is_found(): void
    {
        $names = array_keys($this->sources());

        $this->assertContains('PriceCalculator.php', $names);
        $this->assertContains('Tariff.php', $names);
        $this->assertContains('DepositResolver.php', $names);
        $this->assertContains('RentalQuote.php', $names);
        $this->assertContains('TariffFactory.php', $names);
    }

    public function test_exactly_the_factory_and_the_quote_know_the_database(): void
    {
        $knowing = array_keys(array_filter($this->sources(), $this->knowsTheDatabase(...)));
        sort($knowing);

        $this->assertSame(self::ALLOWED, $knowing, 'Pricing/: only TariffFactory and RentalQuote may touch models or DB::');
    }

    public function test_the_detector_sees_every_way_in(): void
    {
        foreach ([
            'use App\Modules\Rental\Models\RentalTariff;',
            '\App\Modules\Rental\Models\RentalTariff::query()',
            'use Illuminate\Support\Facades\DB;',
            'DB::table("x")',
            'use Illuminate\Database\Eloquent\Model;',
        ] as $snippet) {
            $this->assertTrue($this->knowsTheDatabase($snippet), $snippet);
        }
        $this->assertFalse($this->knowsTheDatabase('final class Tariff { private array $steps; }'));
    }
}
