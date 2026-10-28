<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\ShopTime;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P-281: a pair of dates is written by {@see ShopTime::span()} and nowhere else. A place that formats two dates
 * `d.m.Y` side by side (on one line or on neighbouring lines) has composed a stretch by hand, and the year it says twice is the
 * year this card took out. The guard names the file and the line. A single date is not a pair and is let through.
 */
class SpanSpellingGuardTest extends TestCase
{
    /** Files allowed to hold a hand-made pair, with the reason that is the whole point of the exception. */
    private const ALLOWED = [
        'app/Modules/Rental/ShopTime.php' => 'the home of the rule',
        'app/Modules/Rental/Actions/ExtendBooking.php' => 'the note of a journal event: its wording is stored with every old event, a new spelling would part them',
    ];

    /** @return list<string> "file:line" of every hand-made pair in $files (path => source) */
    public static function handMadePairs(array $files): array
    {
        $found = [];
        foreach ($files as $path => $source) {
            if (array_key_exists($path, self::ALLOWED)) {
                continue;
            }
            $hits = [];
            foreach (preg_split('~\R~', $source) as $i => $line) {
                $n = preg_match_all('~[\'"]d\.m\.Y[\'"]~', $line);
                if ($n > 0) {
                    $hits[$i + 1] = $n;
                }
            }
            $previous = null;
            foreach ($hits as $line => $n) {
                if ($n > 1 || ($previous !== null && $line - $previous <= 2)) {
                    $found[] = "$path:$line";
                }
                $previous = $line;
            }
        }

        return $found;
    }

    private function sources(): array
    {
        $files = [];
        foreach ((new Finder)->files()->in([base_path('app'), base_path('resources/views')])->name(['*.php']) as $file) {
            $files[ltrim(str_replace(base_path(), '', $file->getPathname()), '/')] = $file->getContents();
        }

        return $files;
    }

    public function test_no_place_writes_a_pair_of_dates_by_hand(): void
    {
        $this->assertSame([], self::handMadePairs($this->sources()), 'a pair of dates is written by ShopTime::span(), not by hand');
    }

    public function test_the_guard_sees_a_pair_on_one_line_on_neighbouring_lines_and_in_a_view(): void
    {
        $this->assertSame(['a.php:1'], self::handMadePairs(['a.php' => "\$x = \$a->format('d.m.Y').' - '.\$b->format('d.m.Y');"]));
        $this->assertSame(['b.php:3'], self::handMadePairs(['b.php' => "<?php\n\$a->format('d.m.Y'),\n\$b->format('d.m.Y'),\n"]));
        $this->assertSame(['c.blade.php:1'], self::handMadePairs(['c.blade.php' => "{{ \$a?->format('d.m.Y') }} — {{ \$b?->format('d.m.Y') }}"]));
    }

    public function test_a_single_date_and_a_moment_are_let_through(): void
    {
        $this->assertSame([], self::handMadePairs([
            'a.php' => "\$a->format('d.m.Y');\n\n\n\n\$b->format('d.m.Y');\n\$c->format('d.m.Y H:i');",
        ]));
    }

    public function test_the_journal_note_is_the_one_named_exception_and_keeps_its_own_wording(): void
    {
        $path = 'app/Modules/Rental/Actions/ExtendBooking.php';
        $source = file_get_contents(base_path($path));

        $this->assertArrayHasKey($path, self::ALLOWED);
        $this->assertStringContainsString("self::MARKER.\$to->format('d.m.Y').' (було '.CarbonImmutable::parse(\$wasTo)->format('d.m.Y').'): '.\$reason", $source);
        $this->assertSame(['x/'.basename($path).':1'], self::handMadePairs(['x/'.basename($path) => $this->pairLine()]), 'the exception is by name, not by silence');
    }

    private function pairLine(): string
    {
        return "\$a->format('d.m.Y').\$b->format('d.m.Y');";
    }
}
