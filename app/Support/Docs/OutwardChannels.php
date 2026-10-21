<?php

namespace App\Support\Docs;

use App\Modules\Orders\Messaging\MailChannel;
use App\Modules\Orders\Messaging\TelegramChannel;

/**
 * docs/tasks/P-408: which ways OUT of the application have what they need, said on the screen "Розробка".
 * A channel without its key does nothing and says nothing (TelegramChannel returns, the Nova Poshta directory
 * stays empty): that silence is right for development and stays. This class only makes it VISIBLE.
 *
 * Two facts per row, and they are not one fact:
 *  - `state`: configured or not - the PRESENCE of the values the channel needs, nothing more;
 *  - `check`: always {@see self::UNCHECKED}. Nothing here goes to the network (no ping, no test message, no
 *    request to the carrier), so no row can say the channel answers. The third state of the card is this
 *    statement about every row, not a third kind of channel; the day a check by connection exists, this
 *    constant is the one place that changes.
 *
 * A value is NEVER read out of here: not the secret, not a piece of it, not its length or a hash. `config()`
 * is asked only whether a string is empty. The words of the verdict carry no value either.
 *
 * THE GUARD ({@see self::unlisted()}) stands on three things, because the interface alone would miss Nova Poshta
 * (it is not a `Channel`, it is a loader): the classes of `config('orders.channels')`, every `implements Channel`
 * in the source, and every `config('services.<name>…')` read in the source. Each must be named by a row.
 * It does NOT see: a secret read straight with `env()` or `getenv()`, a read of another config file than
 * `services`/`orders` (a new `config('sms.key')`), a key read through a variable name, a call out of the
 * application that has no key at all, and a row whose `needs` point at the wrong config key (it checks that a
 * row exists, not that the row looks at the right value).
 */
final class OutwardChannels
{
    public const UNCHECKED = 'unchecked';

    public const CONFIGURED = 'configured';

    public const NOT_CONFIGURED = 'not_configured';

    /**
     * The channels of THIS application, not the stubs of the framework's `config/services.php` (postmark,
     * resend, ses, slack: no reader in `app/`, measured 2026-10-21).
     *
     * `class`: implementing Channel, or null. `service`: the `services.<name>` it reads, or null.
     * `env`: config key => the name in `.env` shown when that value is missing (a name, never a value).
     *
     * @var array<string, array{title: string, class: ?string, service: ?string, env: array<string, string>}>
     */
    public const ROWS = [
        'telegram' => [
            'title' => 'Telegram менеджера',
            'class' => TelegramChannel::class,
            'service' => 'telegram',
            'env' => ['services.telegram.token' => 'TELEGRAM_BOT_TOKEN', 'services.telegram.chat_id' => 'TELEGRAM_CHAT_ID'],
        ],
        'nova_poshta' => [
            'title' => 'Нова Пошта (довідник відділень)',
            'class' => null,
            'service' => 'nova_poshta',
            'env' => ['services.nova_poshta.key' => 'NOVA_POSHTA_API_KEY'],
        ],
        'mail' => [
            'title' => 'Пошта покупцеві',
            'class' => MailChannel::class,
            'service' => null,
            'env' => [],
        ],
    ];

    /** @param list<string> $missing names in `.env` whose value is empty */
    private function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly string $state,
        public readonly array $missing,
        public readonly string $detail,
    ) {}

    /** @return list<self> */
    public static function all(): array
    {
        $rows = [];
        foreach (self::ROWS as $key => $row) {
            $rows[] = $key === 'mail' ? self::mail($row['title']) : self::keyed($key, $row);
        }

        return $rows;
    }

    /** @param array{title: string, env: array<string, string>} $row */
    private static function keyed(string $key, array $row): self
    {
        $missing = [];
        foreach ($row['env'] as $configKey => $envName) {
            if ((string) config($configKey) === '') {
                $missing[] = $envName;
            }
        }

        if ($missing === []) {
            return new self($key, $row['title'], self::CONFIGURED, [], 'Значення задані в .env.');
        }

        $detail = match ($key) {
            'telegram' => 'Повідомлення менеджерові нікуди не йдуть: канал мовчки нічого не робить.',
            'nova_poshta' => 'Довідник відділень не завантажити, у покупця вибір відділення лишається порожнім.',
            default => 'Канал нічого не робить.',
        };

        return new self($key, $row['title'], self::NOT_CONFIGURED, $missing, $detail);
    }

    /**
     * The mail is the subtle one: the values may all be "there" and the letter still goes nowhere, because the
     * mailer of development is `log` (the letter is written to the journal). So "configured" here means the
     * mailer is one that can leave the machine - and it still says nothing of whether the server answers.
     */
    private static function mail(string $title): self
    {
        if (! self::mailerLeavesTheMachine((string) config('mail.default'), 0)) {
            return new self('mail', $title, self::NOT_CONFIGURED, ['MAIL_MAILER'],
                'Листи покупцеві пишуться в журнал або нікуди (поштовий драйвер розробки): назовні не йдуть.');
        }

        return new self('mail', $title, self::CONFIGURED, [], 'Драйвер пошти такий, що лист може піти назовні.');
    }

    private static function mailerLeavesTheMachine(string $mailer, int $depth): bool
    {
        $config = (array) config('mail.mailers.'.$mailer);
        $transport = (string) ($config['transport'] ?? '');

        return match (true) {
            $transport === '', $transport === 'log', $transport === 'array' => false,
            $transport === 'smtp' => ! in_array(trim((string) ($config['host'] ?? '')), ['', '127.0.0.1', 'localhost', '::1'], true),
            in_array($transport, ['failover', 'roundrobin'], true) => $depth < 2
                && array_filter((array) ($config['mailers'] ?? []), fn ($m) => self::mailerLeavesTheMachine((string) $m, $depth + 1)) !== [],
            default => true,
        };
    }

    public function configured(): bool
    {
        return $this->state === self::CONFIGURED;
    }

    /** What the screen says of the state, in words and not only in colour. Never "працює". */
    public function stateWord(): string
    {
        return $this->configured() ? 'налаштований' : 'не налаштований';
    }

    /** The verdict for the connection: the same for every row, because nothing connects. */
    public static function checkWord(): string
    {
        return 'чи відповідає — не перевірялось';
    }

    public function sentence(): string
    {
        $missing = $this->missing === [] ? '' : ' Порожньо в .env: '.implode(', ', $this->missing).'.';

        return $this->detail.$missing;
    }

    /**
     * The guard: what the code has that no row names. Empty means every channel found is listed.
     *
     * @return list<string> one line per thing found and not listed
     */
    public static function unlisted(?string $appDir = null, ?array $configured = null): array
    {
        $appDir = rtrim($appDir ?? app_path(), '/');
        $configured ??= (array) config('orders.channels', []);
        $classes = array_filter(array_column(self::ROWS, 'class'));
        $services = array_filter(array_column(self::ROWS, 'service'));
        $found = [];

        foreach ($configured as $class) {
            if (! in_array($class, $classes, true)) {
                $found[] = "канал {$class} стоїть у config/orders.php, а рядка в переліку немає";
            }
        }

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($appDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $path = substr($file->getPathname(), strlen($appDir) + 1);

            if (preg_match('/^\s*(?:final\s+|abstract\s+)?class\s+(\w+)[^{]*\bimplements\b[^{]*\bChannel\b/m', $code, $m)) {
                $ns = preg_match('/^namespace\s+([^;]+);/m', $code, $n) ? $n[1].'\\' : '';
                if (! in_array($ns.$m[1], $classes, true)) {
                    $found[] = "клас {$ns}{$m[1]} реалізує Channel ({$path}), а рядка в переліку немає";
                }
            }

            if (preg_match_all('/(?:config\(\s*|Config::get\(\s*)[\'"]services\.([A-Za-z0-9_]+)/', $code, $all)) {
                foreach (array_unique($all[1]) as $service) {
                    if (! in_array($service, $services, true)) {
                        $found[] = "{$path} читає services.{$service}, а рядка в переліку немає";
                    }
                }
            }
        }

        return $found;
    }
}
