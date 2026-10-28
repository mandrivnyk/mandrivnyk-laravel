<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Orders\Messaging\MailChannel;
use App\Support\Docs\OutwardChannels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-408: the screen "Розробка" says which ways out have their values. Presence only, three
 * statements (configured / not configured / not checked by connection), never a value, never "працює".
 * Real HTTP requests; nothing here goes to the network.
 */
class DevelopmentChannelsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = [
        'services.telegram.token' => 'zQ7xK2mV9wLpR4',
        'services.telegram.chat_id' => 'hY3nB8cTf6Ud',
        'services.nova_poshta.key' => 'kD5jS1gXe0Mq7A',
    ];

    private function page(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())->get('/admin/development')->assertOk()->getContent();
    }

    private function section(string $html): string
    {
        $this->assertSame(1, preg_match('/<section class="dev-channels".*?<\/section>/s', $html, $m), 'the channels section is not on the page');

        return $m[0];
    }

    private function row(string $html, string $key): string
    {
        $this->assertSame(1, preg_match('/<li data-channel="'.$key.'".*?<\/li>/s', $html, $m), "no row for {$key}");

        return $m[0];
    }

    private function nothingSet(): void
    {
        config(['services.telegram.token' => '', 'services.telegram.chat_id' => '', 'services.nova_poshta.key' => '', 'mail.default' => 'log']);
    }

    public function test_every_listed_channel_has_a_row_with_its_state_on_the_real_page(): void
    {
        $this->nothingSet();
        $html = $this->page();

        foreach (array_keys(OutwardChannels::ROWS) as $key) {
            $row = $this->row($html, $key);
            $this->assertStringContainsString('data-channel-state="not_configured"', $row);
            $this->assertStringContainsString('не налаштований', $row);
            $this->assertStringContainsString('data-channel-check="unchecked"', $row);
            $this->assertStringContainsString('чи відповідає — не перевірялось', $row);
        }
    }

    public function test_a_channel_with_no_values_reads_as_unconfigured_and_names_what_is_empty(): void
    {
        $this->nothingSet();
        $html = $this->page();

        $this->assertStringContainsString('TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID', $this->row($html, 'telegram'));
        $this->assertStringContainsString('нікуди не йдуть', $this->row($html, 'telegram'));
        $this->assertStringContainsString('NOVA_POSHTA_API_KEY', $this->row($html, 'nova_poshta'));
        $this->assertStringContainsString('журнал', $this->row($html, 'mail'));
    }

    public function test_a_half_set_telegram_is_still_unconfigured(): void
    {
        $this->nothingSet();
        config(['services.telegram.token' => self::SECRETS['services.telegram.token']]);
        $row = $this->row($this->page(), 'telegram');

        $this->assertStringContainsString('data-channel-state="not_configured"', $row);
        $this->assertStringContainsString('TELEGRAM_CHAT_ID', $row);
        $this->assertStringNotContainsString('TELEGRAM_BOT_TOKEN', $row);
    }

    public function test_set_values_read_as_configured_and_still_not_checked(): void
    {
        $this->nothingSet();
        config(self::SECRETS + ['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.org']);
        $html = $this->page();

        foreach (array_keys(OutwardChannels::ROWS) as $key) {
            $row = $this->row($html, $key);
            $this->assertStringContainsString('data-channel-state="configured"', $row, $key);
            $this->assertStringContainsString('data-channel-check="unchecked"', $row, $key);
            $this->assertStringContainsString('чи відповідає — не перевірялось', $row, $key);
        }
    }

    public function test_the_mail_with_every_value_present_but_the_log_mailer_is_not_configured(): void
    {
        $this->nothingSet();
        config(['mail.default' => 'log', 'mail.mailers.smtp.host' => 'smtp.example.org']);

        $this->assertStringContainsString('data-channel-state="not_configured"', $this->row($this->page(), 'mail'));
    }

    public function test_no_value_and_no_piece_of_one_reaches_the_page(): void
    {
        $this->nothingSet();
        config(self::SECRETS + ['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.org', 'mail.mailers.smtp.password' => 'wT9uPz4RnB6e']);
        $html = $this->page();

        foreach (array_merge(array_values(self::SECRETS), ['wT9uPz4RnB6e']) as $secret) {
            $this->assertStringNotContainsString($secret, $html);
            for ($i = 0; $i + 5 <= strlen($secret); $i++) {
                $this->assertStringNotContainsString(substr($secret, $i, 5), $html, 'a piece of a secret is on the page');
            }
        }
        $this->assertStringNotContainsString('smtp.example.org', $html);
    }

    public function test_the_word_works_is_not_said_of_any_row_and_the_section_says_why(): void
    {
        $this->nothingSet();
        config(self::SECRETS + ['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.org']);
        $section = $this->section($this->page());

        $rows = preg_replace('/<p class="dev-muted" data-channels-note>.*?<\/p>/s', '', $section);
        $this->assertStringNotContainsString('працю', mb_strtolower($rows));
        $this->assertStringContainsString('слова «працює» тут немає навмисно', $section);
        $this->assertStringContainsString('Зв’язком канали не перевіряли', $section);
    }

    public function test_the_screen_is_closed_to_a_user_without_the_role(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/development')->assertForbidden();
    }

    public function test_the_guard_finds_nothing_unlisted_in_the_real_source(): void
    {
        $this->assertSame([], OutwardChannels::unlisted());
    }

    public function test_the_guard_goes_red_for_a_channel_a_loader_and_a_config_line_nobody_listed(): void
    {
        $dir = sys_get_temp_dir().'/channels-'.bin2hex(random_bytes(6));
        mkdir($dir.'/Modules/X', 0777, true);
        file_put_contents($dir.'/Modules/X/SmsChannel.php', "<?php\nnamespace App\\Modules\\X;\nfinal class SmsChannel implements Channel\n{\n}\n");
        file_put_contents($dir.'/Modules/X/SmsLoader.php', "<?php\nnamespace App\\Modules\\X;\nclass SmsLoader { function k() { return config('services.sms.key'); } }\n");
        file_put_contents($dir.'/Modules/X/Listed.php', "<?php\nclass Listed { function k() { return config('services.telegram.token'); } }\n");

        try {
            $found = OutwardChannels::unlisted($dir, [MailChannel::class, 'App\\Modules\\X\\PushChannel']);
        } finally {
            foreach (glob($dir.'/Modules/X/*') as $f) {
                unlink($f);
            }
            rmdir($dir.'/Modules/X');
            rmdir($dir.'/Modules');
            rmdir($dir);
        }

        $text = implode("\n", $found);
        $this->assertStringContainsString('App\\Modules\\X\\SmsChannel', $text);
        $this->assertStringContainsString('services.sms', $text);
        $this->assertStringContainsString('App\\Modules\\X\\PushChannel', $text);
        $this->assertStringNotContainsString('services.telegram', $text);
        $this->assertCount(3, $found);
    }
}
