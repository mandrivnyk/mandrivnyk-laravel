<?php

namespace App\Support\Docs;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * docs/tasks/P-399: what the test files WRITE, read from the files and nothing else. After
 * `TaskCorpus`: it walks one directory, parses and keeps nothing. It starts no test, no
 * phpunit and no process; the screen "Розробка" reads it on every request.
 *
 * The number it gives is "test methods in the files". It is not the number of cases a run
 * reports: a method with a data provider is one method here and several cases in a run, and
 * a run counts only the suites phpunit.xml lists (the browser tests are not among them).
 * Assertions are not counted, only a run knows them.
 *
 * Measured 2026-10-20 (quiet container, tree after P-396 and P-397): 3 769 methods in 396
 * files; `artisan test --list-tests` and `artisan test` both 4 138 cases. The 369 cases the
 * files do not show are the data providers. The earlier "4 138 against 4 125" came from two
 * measurements on a tree that moved between them (13 tests were merged in between).
 *
 * A method is a test when PHPUnit would take it for one: its name starts with `test`, or it
 * carries `#[Test]`. A name inside a comment or a string is not a method. A directory called
 * `.claude` is never entered: agent worktrees are whole copies of the repository.
 */
final class TestCorpus
{
    /** The first-level directories that are suites, in the order the screen shows them. Browser is last and marked apart. */
    public const SUITES = ['Unit', 'Feature', 'Browser'];

    /** The suite no ordinary run includes (phpunit.xml lists Unit and Feature only; tools/browser.sh runs the rest). */
    public const BROWSER = 'Browser';

    /**
     * @param  array<string, list<array{suite: string, catalogue: string, path: string, class: string, methods: list<array{name: string, provider: bool}>}>>  $files  suite => files, sorted by path
     */
    public function __construct(
        public readonly string $dir,
        public readonly bool $missing,
        public readonly array $files,
    ) {}

    public static function load(string $dir): self
    {
        $dir = rtrim($dir, '/');
        if (! is_dir($dir)) {
            return new self($dir, true, array_fill_keys(self::SUITES, []));
        }

        $found = [];
        $walk = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            fn (\SplFileInfo $f) => $f->getFilename() !== '.claude',
        ));
        foreach ($walk as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), 'Test.php')) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($dir) + 1);
            $parts = explode('/', $relative);
            $suite = count($parts) > 1 ? $parts[0] : '';
            if (! in_array($suite, self::SUITES, true)) {
                continue; // outside Unit, Feature and Browser: not in the suite of any run, so not shown as one
            }
            $found[$suite][] = [
                'suite' => $suite,
                'catalogue' => count($parts) > 2 ? $parts[1] : '',
                'path' => $relative,
                ...self::parse((string) file_get_contents($file->getPathname())),
            ];
        }

        $files = [];
        foreach (self::SUITES as $suite) {
            $rows = $found[$suite] ?? [];
            usort($rows, fn (array $a, array $b) => strcmp($a['path'], $b['path']));
            $files[$suite] = $rows;
        }

        return new self($dir, false, $files);
    }

    /** @return array{class: string, methods: list<array{name: string, provider: bool}>} */
    public static function parse(string $source): array
    {
        // The tokenizer is the slow part (measured 2026-10-20 on 397 files: 238 ms with it, 36 ms without), and a line that begins with
        // `public function` is a method unless it sits inside a string that spans lines. Only a heredoc does that in
        // these tests, so only a file with `<<<` pays for the tokenizer; elsewhere a method line is a method line.
        // Comments cannot hide one either: a `//` or `#` line starts with that, and a doc comment line starts with `*`.
        $code = str_contains($source, '<<<') ? self::withoutStrings($source) : $source;

        $class = preg_match('/^(?:(?:final|abstract|readonly)\s+)*class\s+(\w+)/m', $code, $m) ? $m[1] : '';

        $methods = [];
        $rows = explode("\n", $code);
        foreach ($rows as $i => $row) {
            if (! preg_match('/^\s*(?:(?:final|abstract|static)\s+)*public\s+(?:(?:final|static)\s+)*function\s+(\w+)\s*\(/', $row, $m)) {
                continue;
            }
            // The attributes and the doc comment of the method are the lines right above it.
            $above = '';
            for ($j = $i - 1; $j >= 0; $j--) {
                $line = trim($rows[$j]);
                if (! (str_starts_with($line, '#[') || str_starts_with($line, '/*') || str_starts_with($line, '*') || str_starts_with($line, '@'))) {
                    break;
                }
                $above = $line."\n".$above;
            }
            $isTest = str_starts_with($m[1], 'test') || (bool) preg_match('/#\[(?:[\w\\\\]*\\\\)?Test(?:\]|\()/', $above);
            if (! $isTest) {
                continue;
            }
            $methods[] = [
                'name' => $m[1],
                'provider' => (bool) preg_match('/#\[(?:[\w\\\\]*\\\\)?DataProvider(?:External)?\(|@dataProvider\b/', $above),
            ];
        }

        return ['class' => $class, 'methods' => $methods];
    }

    /** @return list<array{suite: string, catalogue: string, path: string, class: string, methods: list<array{name: string, provider: bool}>}> */
    public function allFiles(): array
    {
        return array_merge(...array_values($this->files));
    }

    public function fileCount(?string $suite = null): int
    {
        return count($suite === null ? $this->allFiles() : ($this->files[$suite] ?? []));
    }

    public function methodCount(?string $suite = null): int
    {
        return array_sum(array_map(fn (array $f) => count($f['methods']), $suite === null ? $this->allFiles() : ($this->files[$suite] ?? [])));
    }

    /** Methods that name a data provider: each is one method here and an unknown number of cases in a run. */
    public function providerCount(?string $suite = null): int
    {
        $n = 0;
        foreach ($suite === null ? $this->allFiles() : ($this->files[$suite] ?? []) as $f) {
            $n += count(array_filter($f['methods'], fn (array $m) => $m['provider']));
        }

        return $n;
    }

    /**
     * One suite as catalogue => files. The catalogue is the directory under the suite; a file that
     * lies directly in the suite has the empty one.
     *
     * @return array<string, list<array{suite: string, catalogue: string, path: string, class: string, methods: list<array{name: string, provider: bool}>}>>
     */
    public function catalogues(string $suite): array
    {
        $by = [];
        foreach ($this->files[$suite] ?? [] as $f) {
            $by[$f['catalogue']][] = $f;
        }
        ksort($by, SORT_STRING);

        return $by;
    }

    /** Methods of a list of files. @param list<array{methods: list<mixed>}> $files */
    public static function methodsIn(array $files): int
    {
        return array_sum(array_map(fn (array $f) => count($f['methods']), $files));
    }

    /** The source with strings and plain comments blanked, line for line, so a name inside either is not a method. */
    private static function withoutStrings(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $t) {
            if (! is_array($t)) {
                $code .= $t;
            } elseif ($t[0] === T_COMMENT) {
                $code .= str_repeat("\n", substr_count($t[1], "\n"));
            } elseif (in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                $code .= str_repeat("\n", substr_count($t[1], "\n")).'""';
            } else {
                $code .= $t[1];
            }
        }

        return $code;
    }
}
