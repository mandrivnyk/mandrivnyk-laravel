<?php

namespace App\Modules\Customers\Console\Commands;

use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Throwable;

/**
 * P-436. The deployment step for the letters that carry the way back into the cabinet (ADR 0036: the post is the ONLY
 * channel of a forgotten password). It SENDS NOTHING to anybody: it asks the configured transport to open a session
 * (greeting, STARTTLS, login) and reads the public records of the sender's domain.
 *
 * What it can know: that the mailer is a real one (not `log`/`array`, which write the letter down and send nothing),
 * that the server answers and takes the login, and which of SPF / DMARC the domain publishes. What it CANNOT know, and
 * says so on every run: whether Gmail or ukr.net will put the letter in the inbox or in spam. DKIM cannot be found
 * without its selector, so it is looked up only when `--dkim-selector` is given.
 *
 * Prints no secret: only whether the host, the user and the password are SET.
 */
class MailCheckCommand extends Command
{
    protected $signature = 'mail:check {--dkim-selector= : the selector of the DKIM key, to look the key up}';

    protected $description = 'Check that the letters can leave the machine (opens a session, sends nothing)';

    public function handle(): int
    {
        $ok = true;
        $mailer = (string) config('mail.default');
        $this->line("mailer: {$mailer}");

        if (in_array($mailer, ['log', 'array'], true)) {
            $this->error("FAIL: the mailer `{$mailer}` writes the letter down and sends nothing out.");

            return self::FAILURE;
        }

        $config = (array) config("mail.mailers.{$mailer}");
        if (($config['transport'] ?? null) === 'smtp') {
            $set = fn (string $key): string => trim((string) ($config[$key] ?? '')) === '' ? 'NOT set' : 'set';
            $this->line("host: {$set('host')}, user: {$set('username')}, password: {$set('password')}, port: ".($config['port'] ?? '?'));
            if ($set('username') === 'NOT set' || $set('password') === 'NOT set') {
                $this->warn('WARN: no login is set; the relay must accept this machine by its address.');
            }
        }

        try {
            $transport = Mail::mailer($mailer)->getSymfonyTransport();
            if ($transport instanceof EsmtpTransport) {
                $transport->start();
                $transport->stop();
                $this->info('session: the server answered and took the login');
            } else {
                $this->line('session: not checked (the transport is not SMTP)');
            }
        } catch (Throwable $e) {
            $ok = false;
            $this->error('FAIL: no session with the mail server: '.class_basename($e).': '.mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200));
        }

        $sender = trim((string) RentalShopSetting::current()->sender_email) ?: (string) config('mail.from.address');
        $domain = strtolower(substr(strrchr($sender, '@') ?: '@', 1));
        $this->line('sender domain: '.($domain === '' ? '(none)' : $domain));
        if ($domain === '' || $domain === 'example.com') {
            $this->error('FAIL: the sender address has no real domain.');

            return self::FAILURE;
        }

        $spf = $this->txt($domain, 'v=spf1');
        $dmarc = $this->txt("_dmarc.{$domain}", 'v=DMARC1');
        $this->line('SPF:   '.($spf ?? 'MISSING'));
        $this->line('DMARC: '.($dmarc ?? 'MISSING'));
        if ($spf === null) {
            $ok = false;
            $this->error('FAIL: the domain publishes no SPF record.');
        }
        if ($dmarc === null) {
            $this->warn('WARN: the domain publishes no DMARC record; large mailboxes treat such a sender with more suspicion.');
        }
        if ($selector = (string) $this->option('dkim-selector')) {
            $key = $this->txt("{$selector}._domainkey.{$domain}", 'v=DKIM1');
            $this->line("DKIM ({$selector}): ".($key === null ? 'MISSING' : 'published'));
            $ok = $ok && $key !== null;
        } else {
            $this->line('DKIM: not looked up (give --dkim-selector=<selector> from the mail provider)');
        }

        $this->line('NOT KNOWN to this check: whether Gmail / ukr.net put the letter in the inbox or in spam. Only a real letter to a real box shows it.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** The first TXT record of the name that starts with the prefix, or null. */
    protected function txt(string $name, string $prefix): ?string
    {
        $records = @dns_get_record($name, DNS_TXT) ?: [];
        foreach ($records as $r) {
            $text = (string) ($r['txt'] ?? '');
            if (stripos($text, $prefix) === 0) {
                return $text;
            }
        }

        return null;
    }
}
