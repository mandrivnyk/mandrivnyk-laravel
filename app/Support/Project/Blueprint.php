<?php

namespace App\Support\Project;

use App\Access\Power;
use App\Support\Docs\TaskCorpus;
use Composer\InstalledVersions;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/**
 * docs/tasks/P-380: every FACT the page "Як влаштований проєкт" prints, read from where the project keeps it.
 *
 * The rule of the page (ADR 0030 §3, P-378): prose is written once, numbers are read every time. REPORT.md said
 * "64 cards" with 418 on disk, and a remainder said "no storefront" while the storefront answered 451 addresses -
 * both were typed numbers nobody regenerated. So this class is the only place a number or a name that can drift
 * comes from, and the template holds none. Each reader names its source in its docblock, and the page prints
 * that source beside the fact.
 *
 * Reads only: files of the repository, the framework's own registries (routes, schedule, panel, commands,
 * configuration) and Composer's lock. Writes nothing, asks no network and no database. The repository root is a
 * constructor argument so a test can point it at a copy with one service more and watch the page change.
 */
final class Blueprint
{
    /** Where a CI run would be configured. Any of these existing is a presence, and the page says so. */
    public const CI_MARKERS = ['.github/workflows', '.gitlab-ci.yml', '.circleci', 'Jenkinsfile', '.woodpecker', 'bitbucket-pipelines.yml', 'azure-pipelines.yml', '.travis.yml'];

    /** Composer packages that would be monitoring (an error tracker, a metrics collector). `laravel/pail` only tails the log by hand. */
    public const MONITORING_PACKAGES = ['sentry/sentry-laravel', 'sentry/sentry', 'bugsnag/bugsnag-laravel', 'laravel/telescope', 'laravel/pulse', 'laravel/nightwatch', 'laravel/horizon', 'spatie/laravel-health', 'newrelic/newrelic', 'datadog/php-datadogstatsd', 'spatie/laravel-ray'];

    /** Composer packages that would be a payment provider. */
    public const PAYMENT_PACKAGES = ['stripe/stripe-php', 'laravel/cashier', 'paypal/paypal-server-sdk', 'liqpay/liqpay', 'wayforpay/wayforpay', 'omnipay/omnipay'];

    /** Composer packages that would be an SMS channel. */
    public const SMS_PACKAGES = ['twilio/sdk', 'vonage/client', 'laravel/vonage-notification-channel', 'laravel-notification-channels/twilio', 'laravel-notification-channels/smsc-ru', 'laravel-notification-channels/turbosms'];

    private const PAYMENT_ROUTE = '/(^|[\/\-_.])(pay|payment|payments|liqpay|monobank|wayforpay|fondy|stripe|paypal)([\/\-_.]|$)/i';

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? base_path(), '/');
    }

    // ---- containers ----------------------------------------------------------------------------------------

    /**
     * The services of `compose.yaml`: the keys under the top-level `services:`. There is no YAML library in the
     * project (and none is added for this), so the file is read for exactly what it is: two-space keys, with an
     * optional `profiles: [...]` line one level down.
     *
     * @return list<array{name: string, profiles: list<string>}>
     */
    public function services(): array
    {
        $in = false;
        $out = [];
        $current = null;
        foreach ($this->lines('compose.yaml') as $line) {
            if (preg_match('/^\S/', $line)) {
                $in = (bool) preg_match('/^services:\s*$/', $line);
                $current = null;

                continue;
            }
            if (! $in) {
                continue;
            }
            if (preg_match('/^  ([A-Za-z][\w-]*):\s*$/', $line, $m)) {
                $out[] = ['name' => $m[1], 'profiles' => []];
                $current = array_key_last($out);
            } elseif ($current !== null && preg_match('/^    profiles:\s*\[(.*)\]/', $line, $m)) {
                $out[$current]['profiles'] = array_values(array_filter(array_map(fn ($p) => trim($p, " \t\"'"), explode(',', $m[1]))));
            }
        }

        return $out;
    }

    // ---- the application -----------------------------------------------------------------------------------

    /** @return array{php: string, laravel: string, filament: string} PHP_VERSION and Composer's installed versions, the ones this process runs */
    public function versions(): array
    {
        return [
            'php' => PHP_VERSION,
            'laravel' => ltrim((string) InstalledVersions::getPrettyVersion('laravel/framework'), 'v'),
            'filament' => ltrim((string) InstalledVersions::getPrettyVersion('filament/filament'), 'v'),
        ];
    }

    /** @return list<string> the directories of `app/Modules` */
    public function modules(): array
    {
        $dirs = glob($this->root().'/app/Modules/*', GLOB_ONLYDIR) ?: [];
        $names = array_map('basename', $dirs);
        sort($names);

        return $names;
    }

    /** @return array{pages: int, resources: int} what the admin panel registered by discovery, as Filament reports it */
    public function panel(): array
    {
        $panel = Filament::getPanel('admin');

        return ['pages' => count($panel->getPages()), 'resources' => count($panel->getResources())];
    }

    /** @return list<string> route files that serve a storefront: `routes/*.php` other than the web and console ones */
    public function storefrontRouteFiles(): array
    {
        $files = array_map('basename', glob($this->root().'/routes/*.php') ?: []);

        return array_values(array_diff($files, ['web.php', 'console.php']));
    }

    // ---- data ----------------------------------------------------------------------------------------------

    /**
     * Connections of `config/database.php` that point at the legacy copy: name, database and the user. The
     * password is never read.
     *
     * @return list<array{name: string, database: string, username: string}>
     */
    public function legacyConnections(): array
    {
        $out = [];
        foreach ((array) config('database.connections') as $name => $c) {
            if (str_starts_with((string) $name, 'legacy_')) {
                $out[] = ['name' => (string) $name, 'database' => (string) ($c['database'] ?? ''), 'username' => (string) ($c['username'] ?? '')];
            }
        }

        return $out;
    }

    /** @return array<string, string> what the application uses for each of: queue, session, cache */
    public function drivers(): array
    {
        return [
            'queue' => (string) config('queue.default'),
            'session' => (string) config('session.driver'),
            'cache' => (string) config('cache.default'),
        ];
    }

    // ---- outside -------------------------------------------------------------------------------------------

    /**
     * The schedule as the framework holds it. `Artisan::all()` first: it is what makes the console kernel load
     * `routes/console.php`, which a web request does not do by itself.
     *
     * @return list<array{command: string, time: ?string, zone: string}> time is "HH:MM" for a once-a-day expression, else null
     */
    public function schedule(): array
    {
        Artisan::all();
        $out = [];
        foreach (app(Schedule::class)->events() as $event) {
            $parts = preg_split('/\s+/', trim((string) $event->expression)) ?: [];
            $daily = count($parts) === 5 && ctype_digit($parts[0]) && ctype_digit($parts[1]) && array_slice($parts, 2) === ['*', '*', '*'];
            $out[] = [
                'command' => trim((string) preg_replace('/^.*artisan[\'"]?\s+/', '', (string) $event->command)),
                'time' => $daily ? sprintf('%02d:%02d', (int) $parts[1], (int) $parts[0]) : null,
                'zone' => (string) ($event->timezone ?? config('app.timezone')),
            ];
        }

        return $out;
    }

    /**
     * Files of `app/` that call the network through `Http::` - every way the application speaks outwards. The
     * page names each one by what it is for; a new file here that the page does not know fails the guard test.
     *
     * @return list<string> paths relative to the root
     */
    public function outboundCallers(): array
    {
        $out = [];
        $base = $this->root().'/app';
        if (! is_dir($base)) {
            return [];
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            // This directory only reads files and names the facade in its own patterns: it is not a caller.
            if (str_contains($file->getPathname(), '/app/Support/Project/')) {
                continue;
            }
            if ($file->isFile() && $file->getExtension() === 'php' && preg_match('/\bHttp::/', (string) file_get_contents($file->getPathname()))) {
                $out[] = substr($file->getPathname(), strlen($this->root()) + 1);
            }
        }
        sort($out);

        return $out;
    }

    // ---- the cycle -----------------------------------------------------------------------------------------

    /**
     * The agents: `.claude/agents/*.md`, the front matter lines `name`, `model`, `tools`.
     *
     * @return list<array{name: string, model: string, tools: list<string>, writes: bool}> writes = may Write, Edit or run Bash
     */
    public function agents(): array
    {
        $out = [];
        foreach (glob($this->root().'/.claude/agents/*.md') ?: [] as $file) {
            $head = [];
            foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($file)) ?: [] as $i => $line) {
                if ($i === 0) {
                    continue;
                }
                if (trim($line) === '---') {
                    break;
                }
                if (preg_match('/^(\w+):\s*(.*)$/', $line, $m)) {
                    $head[$m[1]] = trim($m[2]);
                }
            }
            $tools = array_values(array_filter(array_map('trim', explode(',', $head['tools'] ?? ''))));
            $out[] = [
                'name' => $head['name'] ?? basename($file, '.md'),
                'model' => $head['model'] ?? '',
                'tools' => $tools,
                'writes' => array_intersect($tools, ['Write', 'Edit', 'Bash']) !== [],
            ];
        }
        usort($out, fn ($a, $b) => [$a['writes'], $a['name']] <=> [$b['writes'], $b['name']]);

        return $out;
    }

    /**
     * The words of a card's life: the `Статус:` list of the first fenced block of TEMPLATE.md - the very list
     * `docs:tasks:check` holds cards to.
     *
     * @return list<string>
     */
    public function cardStatuses(): array
    {
        return $this->corpus()->template?->list('Статус') ?? [];
    }

    /**
     * The publication order: the fenced block of CLAUDE.md that ends with the push. One entry per line, the
     * command and, after the first run of spaces and `#`, its note. Null when the block cannot be found: the page
     * then says so, it does not print an order from memory.
     *
     * @return list<array{command: string, note: string}>|null
     */
    public function publicationSteps(): ?array
    {
        $blocks = [];
        $open = null;
        foreach ($this->lines('CLAUDE.md') as $line) {
            if (str_starts_with(trim($line), '```')) {
                if ($open === null) {
                    $open = [];
                } else {
                    $blocks[] = $open;
                    $open = null;
                }

                continue;
            }
            if ($open !== null) {
                $open[] = $line;
            }
        }
        foreach (array_reverse($blocks) as $block) {
            if (preg_grep('/^git push origin main/', $block)) {
                $steps = [];
                foreach ($block as $line) {
                    if (trim($line) === '') {
                        continue;
                    }
                    $parts = preg_split('/\s{2,}#\s*/', rtrim($line), 2);
                    $steps[] = ['command' => trim($parts[0]), 'note' => trim($parts[1] ?? '')];
                }

                return $steps;
            }
        }

        return null;
    }

    // ---- the instruments -----------------------------------------------------------------------------------

    /**
     * @param  list<string>  $names
     * @return array<string, ?string> name => the description the command declares, null when it is not registered
     */
    public function commandDescriptions(array $names): array
    {
        $all = Artisan::all();
        $out = [];
        foreach ($names as $name) {
            $out[$name] = isset($all[$name]) ? $all[$name]->getDescription() : null;
        }

        return $out;
    }

    /** The rule numbers `TaskChecker` names in its own comments: distinct integers after "Rule"/"rule", and the ranges of its header. */
    public function checkRules(): int
    {
        $source = $this->read('app/Support/Docs/TaskChecker.php');
        preg_match_all('/\b[Rr]ules?\s+(\d+)/', $source, $m);
        $numbers = $m[1];
        if (preg_match('/Rules ([\d\-, ]+) are\s+blocking, ([\d\-, ]+) are warnings/s', $source, $h)) {
            foreach ([$h[1], $h[2]] as $list) {
                foreach (explode(',', $list) as $piece) {
                    $piece = trim($piece);
                    if (preg_match('/^(\d+)-(\d+)$/', $piece, $r)) {
                        for ($n = (int) $r[1]; $n <= (int) $r[2]; $n++) {
                            $numbers[] = (string) $n;
                        }
                    } elseif ($piece !== '') {
                        $numbers[] = $piece;
                    }
                }
            }
        }

        return count(array_unique(array_map('intval', $numbers)));
    }

    /** Files `docs/decisions/NNNN-*.md`. */
    public function decisions(): int
    {
        return count(glob($this->root().'/docs/decisions/[0-9][0-9][0-9][0-9]-*.md') ?: []);
    }

    /** Card files of `docs/tasks`, the way `TaskCorpus` tells a card from the board and the generated files. */
    public function cards(): int
    {
        return count($this->corpus()->cards);
    }

    /** @return list<Power> */
    public function powers(): array
    {
        return Power::cases();
    }

    // ---- trust boundaries ----------------------------------------------------------------------------------

    /** Is the way in without a password registered here? It is, only where the place says dev (routes/web.php). */
    public function passwordlessRouteExists(): bool
    {
        return Route::has('dev-login');
    }

    /** Deny rules of `.claude/settings.json`: what no session may do, whoever asks. */
    public function denyRules(): int
    {
        $json = json_decode($this->read('.claude/settings.json'), true);

        return is_array($json) ? count($json['permissions']['deny'] ?? []) : 0;
    }

    /** Does CLAUDE.md contain this phrase: the rule is written where sessions read it. */
    public function claudeMdSays(string $phrase): bool
    {
        return str_contains($this->read('CLAUDE.md'), $phrase);
    }

    /** Does `.gitignore` list `.env` on a line of its own: the file with the secrets never reaches git. */
    public function envIsIgnored(): bool
    {
        return in_array('.env', array_map('trim', $this->lines('.gitignore')), true);
    }

    /**
     * Keys of `.env.example` that look like a secret (PASSWORD, SECRET, TOKEN, KEY) and carry a value. A literal
     * `null` or an empty value is no value. CLAUDE.md states this as a check before every push; here it is a count.
     */
    public function secretValuesInExample(): int
    {
        $n = 0;
        foreach ($this->lines('.env.example') as $line) {
            if (preg_match('/^([A-Z0-9_]*(PASSWORD|SECRET|TOKEN|KEY)[A-Z0-9_]*)=(.*)$/', trim($line), $m)) {
                $value = trim($m[3], " \t\"'");
                if ($value !== '' && $value !== 'null') {
                    $n++;
                }
            }
        }

        return $n;
    }

    /** Worktrees agents work in: directories under `.claude/worktrees`. Each is a full, separate copy of the tree. */
    public function agentWorktrees(): int
    {
        return count(glob($this->root().'/.claude/worktrees/*', GLOB_ONLYDIR) ?: []);
    }

    // ---- what is not there ---------------------------------------------------------------------------------

    /**
     * Each absence is a probe, not a sentence: it looks for the thing where it would live. If it finds it, the
     * page says the paragraph is out of date instead of repeating it.
     *
     * @return array<string, list<string>> key => what was found (empty = absent)
     */
    public function presences(): array
    {
        $packages = $this->packages();
        $found = static fn (array $wanted) => array_values(array_intersect($wanted, $packages));
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri());
        $channels = array_map(fn ($c) => class_basename((string) $c), (array) config('orders.channels', []));
        $services = array_map(fn ($s) => $s['name'], $this->services());

        return [
            'ci' => array_values(array_filter(self::CI_MARKERS, fn ($p) => file_exists($this->root().'/'.$p))),
            'monitoring' => [
                ...$found(self::MONITORING_PACKAGES),
                ...array_values(array_filter($services, fn ($s) => preg_match('/prometheus|grafana|uptime|sentry|loki/i', $s))),
            ],
            'webhook' => $uris->filter(fn ($u) => stripos($u, 'webhook') !== false)->values()->all(),
            'payments' => [
                ...$found(self::PAYMENT_PACKAGES),
                ...$uris->filter(fn ($u) => preg_match(self::PAYMENT_ROUTE, $u))->values()->all(),
            ],
            'sms' => [
                ...$found(self::SMS_PACKAGES),
                ...array_values(array_filter($channels, fn ($c) => stripos($c, 'sms') !== false)),
            ],
        ];
    }

    /**
     * A document the page points at: an ADR (`docs/decisions/NNNN-*.md`) or a card (`docs/tasks/X-NN-*.md`),
     * with its title read from the heading. Null when the file is not there, so a reference to a renamed or
     * removed document shows as missing instead of as a dead name.
     *
     * @return array{label: string, title: string, path: string}|null
     */
    public function reference(string $id): ?array
    {
        $isAdr = (bool) preg_match('/^\d{4}$/', $id);
        $files = glob($this->root().($isAdr ? "/docs/decisions/{$id}-*.md" : "/docs/tasks/{$id}-*.md")) ?: [];
        if ($files === []) {
            return null;
        }
        $heading = '';
        foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($files[0])) ?: [] as $line) {
            if (str_starts_with($line, '# ')) {
                $heading = substr($line, 2);
                break;
            }
        }
        $title = trim((string) preg_replace('/^(ADR\s+\d{4}|[A-Z]-\d{2,}):\s*/u', '', $heading));

        return ['label' => $isAdr ? "ADR {$id}" : $id, 'title' => $title, 'path' => substr($files[0], strlen($this->root()) + 1)];
    }

    // ---- readers -------------------------------------------------------------------------------------------

    /** @return list<string> names of the packages in composer.lock */
    private function packages(): array
    {
        $lock = json_decode($this->read('composer.lock'), true);
        $names = [];
        foreach (['packages', 'packages-dev'] as $group) {
            foreach ($lock[$group] ?? [] as $p) {
                $names[] = (string) ($p['name'] ?? '');
            }
        }

        return $names;
    }

    private function corpus(): TaskCorpus
    {
        return TaskCorpus::load($this->root().'/docs/tasks');
    }

    private function read(string $relative): string
    {
        $path = $this->root().'/'.$relative;

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** @return list<string> */
    private function lines(string $relative): array
    {
        return preg_split('/\r\n|\n|\r/', $this->read($relative)) ?: [];
    }
}
