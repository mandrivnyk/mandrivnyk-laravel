<?php

namespace App\Support\Deps;

use Closure;
use DateTimeImmutable;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * docs/tasks/P-374: are there declared holes in the code we borrowed, as a number.
 *
 * The step is a sibling of the tests, not one of them: `composer audit` asks a remote
 * advisory database, and the build is offline on purpose. It is run on its own (`php artisan
 * deps:audit`), writes its answer to a file, and the Розробка screen reads that file.
 *
 * Three states per ecosystem, and only the first reads as "fine":
 *   clean    - checked, zero holes (none tolerated either)
 *   holes    - checked, N holes, the highest weight named
 *   unknown  - could not be checked (offline, no binary, unreadable answer, no lock file).
 *              A missing answer is not zero.
 * A hole may be tolerated only by a waiver with a reason and an expiry date; when the date
 * passes it counts again. A waiver without a date is ignored: a waiver without a date is
 * silence with a signature. Tolerated holes stay in the count and in the text.
 *
 * JS has a fourth, honest answer: "no JS dependencies" (docs/tasks/P-381). The project builds no JS
 * and package.json is gone; with nothing declared there is nothing to audit, and that is a zero that
 * reads as zero. The moment package.json declares a dependency without a lock file the answer goes
 * back to "unknown": a declared-but-unlocked dependency is exactly what cannot be checked.
 *
 * Composer is read with --locked: it reads composer.lock and never touches vendor/.
 */
final class DependencyAudit
{
    public const CLEAN = 'clean';

    public const HOLES = 'holes';

    public const UNKNOWN = 'unknown';

    /** Weight order; an advisory with no stated severity ranks above "low" and is shown as "невідома". */
    private const RANK = ['low' => 1, 'unknown' => 2, 'moderate' => 3, 'medium' => 3, 'high' => 4, 'critical' => 5];

    /**
     * @param  Closure(list<string>, string): array{0: int, 1: string}|null  $runner  command, cwd => [exit code, stdout]; tests inject it
     * @param  list<array<string, mixed>>  $waivers  each: advisory, until (Y-m-d), reason
     */
    public static function run(string $root, array $waivers = [], ?DateTimeImmutable $today = null, ?Closure $runner = null, string $composer = 'composer', string $npm = 'npm'): array
    {
        $today ??= new DateTimeImmutable('today');
        $runner ??= self::process(...);

        return [
            'measured_at' => $today->format('Y-m-d'),
            'commonmark' => self::lockedVersion($root, 'league/commonmark'),
            'composer' => self::composer($root, $waivers, $today, $runner, $composer),
            'js' => self::js($root, $runner, $npm),
        ];
    }

    private static function composer(string $root, array $waivers, DateTimeImmutable $today, Closure $runner, string $bin): array
    {
        if (! is_file($root.'/composer.lock')) {
            return self::unknown('composer.lock не знайдено: нічого перевіряти.');
        }

        [$exit, $out] = $runner([$bin, 'audit', '--locked', '--format=json', '--no-interaction'], $root);

        $json = self::json($out);
        if ($json === null || ! isset($json['advisories']) || ! is_array($json['advisories'])) {
            return self::unknown("composer audit не дав читабельної відповіді (код {$exit}): мережа, composer або база заявок недоступні.");
        }

        $valid = [];
        $notes = [];
        foreach ($waivers as $w) {
            $id = (string) ($w['advisory'] ?? '');
            $until = (string) ($w['until'] ?? '');
            $reason = trim((string) ($w['reason'] ?? ''));
            if ($id === '' || $reason === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
                $notes[] = 'Виняток '.($id ?: '(без заявки)').' проігноровано: без дати чи причини терпіння не існує.';

                continue;
            }
            $valid[$id] = ['until' => $until, 'reason' => $reason];
        }

        $holes = [];
        foreach ($json['advisories'] as $package => $list) {
            foreach ((array) $list as $a) {
                $id = (string) ($a['advisoryId'] ?? '');
                $sev = strtolower((string) ($a['severity'] ?? '')) ?: 'unknown';
                if (! isset(self::RANK[$sev])) {
                    $sev = 'unknown';
                }
                $line = sprintf('%s (%s): %s', $package, $sev === 'unknown' ? 'вага невідома' : $sev, $a['title'] ?? $id);
                $tolerated = false;
                if (isset($valid[$id])) {
                    if ($today->format('Y-m-d') <= $valid[$id]['until']) {
                        $tolerated = true;
                        $line .= " - ТЕРПИМО до {$valid[$id]['until']}: {$valid[$id]['reason']}";
                    } else {
                        $line .= " - термін терпіння вийшов {$valid[$id]['until']}, діра рахується знову";
                    }
                }
                $holes[] = ['severity' => $sev, 'tolerated' => $tolerated, 'line' => $line];
            }
        }

        return $holes === []
            ? ['state' => self::CLEAN, 'count' => 0, 'tolerated' => 0, 'active' => 0, 'max' => null, 'lines' => $notes, 'message' => 'Заявлених дір 0.']
            : self::holes($holes, $notes);
    }

    private static function js(string $root, Closure $runner, string $bin): array
    {
        if (! is_file($root.'/package-lock.json')) {
            if (! self::declaresJsDependencies($root)) {
                return ['state' => self::CLEAN, 'count' => 0, 'tolerated' => 0, 'active' => 0, 'max' => null, 'lines' => [], 'none' => true, 'message' => 'Залежностей JS немає: package.json відсутній чи нічого не оголошує, перевіряти нема що.'];
            }

            return self::unknown('НЕ ПЕРЕВІРЕНО: package-lock.json немає, npm audit без замка не має що читати. Це не нуль дір.');
        }

        [$exit, $out] = $runner([$bin, 'audit', '--json'], $root);
        $json = self::json($out);
        if ($json === null || ! isset($json['metadata']['vulnerabilities'])) {
            return self::unknown("НЕ ПЕРЕВІРЕНО: npm audit не дав читабельної відповіді (код {$exit}). Це не нуль дір.");
        }

        $v = $json['metadata']['vulnerabilities'];
        $holes = [];
        foreach (['low', 'moderate', 'high', 'critical'] as $sev) {
            for ($i = 0; $i < (int) ($v[$sev] ?? 0); $i++) {
                $holes[] = ['severity' => $sev, 'tolerated' => false, 'line' => "npm ({$sev})"];
            }
        }

        return $holes === []
            ? ['state' => self::CLEAN, 'count' => 0, 'tolerated' => 0, 'active' => 0, 'max' => null, 'lines' => [], 'message' => 'Заявлених дір 0.']
            : self::holes($holes, []);
    }

    /** Does package.json exist and declare at least one dependency of any kind. An unreadable one counts as declaring: silence is not zero. */
    private static function declaresJsDependencies(string $root): bool
    {
        if (! is_file($root.'/package.json')) {
            return false;
        }
        $manifest = json_decode((string) file_get_contents($root.'/package.json'), true);
        if (! is_array($manifest)) {
            return true;
        }
        foreach (['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies'] as $kind) {
            if (! empty($manifest[$kind])) {
                return true;
            }
        }

        return false;
    }

    /** The version composer.lock pins for a package, so the answer can name what was actually audited. */
    private static function lockedVersion(string $root, string $package): ?string
    {
        $lock = is_file($root.'/composer.lock') ? json_decode((string) file_get_contents($root.'/composer.lock'), true) : null;
        foreach (is_array($lock) ? ($lock['packages'] ?? []) : [] as $p) {
            if (($p['name'] ?? null) === $package) {
                return (string) $p['version'];
            }
        }

        return null;
    }

    /** Some images print a banner before the JSON; the answer starts at the first line that opens an object. */
    private static function json(string $out): ?array
    {
        if (! preg_match('/^\{.*\}\s*$/ms', $out, $m)) {
            return null;
        }
        $json = json_decode($m[0], true);

        return is_array($json) ? $json : null;
    }

    private static function holes(array $holes, array $notes): array
    {
        $max = 'low';
        foreach ($holes as $h) {
            if (self::RANK[$h['severity']] > self::RANK[$max]) {
                $max = $h['severity'];
            }
        }
        $tolerated = count(array_filter($holes, fn ($h) => $h['tolerated']));

        return [
            'state' => self::HOLES,
            'count' => count($holes),
            'tolerated' => $tolerated,
            'active' => count($holes) - $tolerated,
            'max' => $max,
            'lines' => [...array_column($holes, 'line'), ...$notes],
            'message' => sprintf('Заявлених дір: %d, найвища вага: %s%s.', count($holes), $max === 'unknown' ? 'невідома' : $max, $tolerated ? ", з них терпимо за датою: {$tolerated}" : ''),
        ];
    }

    private static function unknown(string $message): array
    {
        return ['state' => self::UNKNOWN, 'count' => null, 'tolerated' => 0, 'active' => 0, 'max' => null, 'lines' => [], 'message' => $message];
    }

    /** @return array{0: int, 1: string} */
    private static function process(array $command, string $cwd): array
    {
        try {
            $p = new Process($command, $cwd, null, null, 120);
            $p->run();

            return [$p->getExitCode() ?? 1, $p->getOutput()];
        } catch (Throwable) {
            return [127, ''];
        }
    }

    /** The answer the command left in its file, or null when it was never run (or the file is unreadable). */
    public static function stored(string $file): ?array
    {
        if (! is_file($file) || ! is_array($r = json_decode((string) @file_get_contents($file), true)) || ! isset($r['composer']['state'], $r['js']['state'])) {
            return null;
        }

        return $r;
    }

    /**
     * What the screen shows: [verdict, sentence]. Verdict "ok" only when composer is clean and
     * no hole is tolerated; a never-run step, an unreadable answer and "not checked" are all "warn".
     *
     * @return array{0: string, 1: string}
     */
    public static function verdict(?array $r): array
    {
        if ($r === null) {
            return ['unknown', 'Залежності ще ні разу не перевірено (php artisan deps:audit). Це не нуль.'];
        }

        $c = $r['composer'];
        $j = $r['js'];
        $when = ' Виміряно '.($r['measured_at'] ?? '?').'.';
        $js = $j['state'] === self::CLEAN ? (($j['none'] ?? false) ? ' JS: залежностей немає.' : ' JS: дір 0.') : ($j['state'] === self::HOLES ? " JS: {$j['message']}" : ' JS: '.$j['message']);

        if ($c['state'] === self::UNKNOWN) {
            return ['unknown', 'PHP: '.$c['message'].' Це не нуль.'.$js.$when];
        }
        if ($c['state'] === self::HOLES || $j['state'] === self::HOLES) {
            return ['holes', 'PHP: '.$c['message'].$js.' Потрібна дія.'.$when];
        }

        return [$j['state'] === self::CLEAN ? 'ok' : 'partial', 'PHP: заявлених дір 0'.(isset($r['commonmark']) ? " (league/commonmark {$r['commonmark']})" : '').'.'.$js.$when];
    }

    /**
     * Should the step go red: composer did not answer, or any hole is not covered by a live
     * waiver. JS "unknown" does not fail (no lock file is a standing, named condition), but it
     * is printed and stored as "not checked", never as zero.
     */
    public static function failing(array $result): bool
    {
        $c = $result['composer'];
        $j = $result['js'];

        return $c['state'] === self::UNKNOWN || $c['active'] > 0 || $j['active'] > 0;
    }
}
