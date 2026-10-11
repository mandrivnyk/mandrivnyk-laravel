<?php

namespace Tests\Feature\Orders;

use PHPUnit\Framework\TestCase;

/**
 * P-226: a domain action or an importer does not depend on a screen. The screen
 * may not exist (a report, a command, a test), the action must still run.
 *
 * The guard looks at the DEPENDENCY, not at a class name: any path through a
 * `Filament` namespace, App\Modules\*\Filament\* or the vendor's Filament\*,
 * in a `use` (plain, aliased with `as`, grouped) or written out in full. A
 * renamed presenter or an alias does not get past it.
 *
 * Coarse on purpose, like the other scanners (P-182): it reads text, so a
 * namespace assembled from a string is not caught. A mention of "Filament\"
 * in a comment inside these directories would redden it too; there is none.
 */
final class DomainLayerIndependenceTest extends TestCase
{
    private const PATTERN = '/(?:^|[^A-Za-z0-9_])Filament\\\\/m';

    /** @return list<string> */
    private static function offenders(string $root): array
    {
        $hits = [];
        foreach (array_merge(glob($root.'/app/Modules/*/Actions') ?: [], glob($root.'/app/Modules/*/Etl') ?: []) as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php' && self::mentionsFilament(file_get_contents($file->getPathname()))) {
                    $hits[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($hits);

        return $hits;
    }

    private static function mentionsFilament(string $source): bool
    {
        return preg_match(self::PATTERN, $source) === 1;
    }

    public function test_no_action_or_importer_depends_on_filament(): void
    {
        $this->assertSame([], self::offenders(dirname(__DIR__, 3)), 'P-226: a domain Action/Etl class imports a Filament class (the screen), the layers are upside down');
    }

    public function test_the_scanner_reddens_on_every_shape_of_the_import(): void
    {
        $shapes = [
            'plain' => "use App\\Modules\\Orders\\Filament\\OrderCardPresenter;\n",
            'aliased' => "use App\\Modules\\Orders\\Filament\\OrderCardPresenter as Labels;\n",
            'grouped' => "use App\\Modules\\Orders\\{Enums\\OrderChannel, Filament\\OrderCardPresenter};\n",
            'vendor' => "use Filament\\Notifications\\Notification;\n",
            'full name in code' => "\$x = \\App\\Modules\\Orders\\Filament\\OrderCardPresenter::money(1);\n",
            'renamed presenter' => "use App\\Modules\\Orders\\Filament\\SomethingElseEntirely;\n",
        ];
        foreach ($shapes as $name => $source) {
            $this->assertTrue(self::mentionsFilament("<?php\n".$source), "the scanner missed: {$name}");
        }
    }

    public function test_the_scanner_does_not_redden_on_the_new_home(): void
    {
        $clean = "<?php\nuse App\\Modules\\Orders\\Labels\\MoneyLabel;\nuse App\\Modules\\Orders\\Enums\\OrderChannel;\n";
        $this->assertFalse(self::mentionsFilament($clean));
    }
}
