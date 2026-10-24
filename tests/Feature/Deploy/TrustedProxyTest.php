<?php

namespace Tests\Feature\Deploy;

use App\Modules\Customers\Models\CustomerAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-442: behind a TLS proxy the application prints the address the visitor came by. Whom it believes is the
 * `TRUSTED_PROXIES` list of config/trustedproxy.php; empty means nobody. Every case is a real HTTP request
 * through the kernel (middleware included), the letter is really sent through the `array` transport (never the
 * network, whatever MAIL_MAILER is) and read.
 */
class TrustedProxyTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const PROXY = '172.30.0.2';

    private const STRANGER = '203.0.113.9';

    private const TLS = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array']]);
        Mail::purge('array');
    }

    /** @param  array<string, string>  $headers */
    private function visit(string $ip, string $path, array $headers = [])
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($this->at($path), $headers);
    }

    private function page(string $ip, array $headers = []): string
    {
        return $this->visit($ip, '/', $headers)->assertOk()->getContent();
    }

    private function trusting(string $list): void
    {
        config(['trustedproxy.proxies' => array_map('trim', explode(',', $list))]);
    }

    public function test_the_proxy_of_the_list_makes_the_canonical_link_and_the_language_switch_https(): void
    {
        $this->trusting(self::PROXY);
        $host = config('sites.prokat.host');

        $html = $this->page(self::PROXY, self::TLS);

        $this->assertStringContainsString('<link rel="canonical" href="https://'.$host.'/"', $html);
        $this->assertStringContainsString('hreflang="ru" href="https://'.$host.'/ru/"', $html);
        $this->assertStringNotContainsString('http://'.$host, $html);
    }

    public function test_a_network_of_the_list_counts_too(): void
    {
        $this->trusting('172.30.0.0/24');

        $this->assertStringContainsString('rel="canonical" href="https://', $this->page(self::PROXY, self::TLS));
        $this->assertStringContainsString('rel="canonical" href="http://', $this->page(self::STRANGER, self::TLS));
    }

    public function test_without_the_headers_nothing_changes_even_from_the_proxy(): void
    {
        $this->trusting(self::PROXY);

        $html = $this->page(self::PROXY);

        $this->assertStringContainsString('rel="canonical" href="http://', $html);
        $this->assertStringNotContainsString('https://'.config('sites.prokat.host'), $html);
    }

    public function test_the_same_headers_from_anybody_else_are_not_believed(): void
    {
        $this->trusting(self::PROXY);

        $html = $this->page(self::STRANGER, self::TLS + ['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-For' => '198.51.100.1']);

        $this->assertStringContainsString('rel="canonical" href="http://'.config('sites.prokat.host').'/"', $html);
        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringNotContainsString('https://'.config('sites.prokat.host'), $html);
    }

    public function test_with_an_empty_list_even_the_loopback_is_not_believed(): void
    {
        $this->trusting('');

        $this->assertStringContainsString('rel="canonical" href="http://', $this->page('127.0.0.1', self::TLS));
    }

    public function test_the_host_header_of_a_trusted_proxy_is_not_believed_either(): void
    {
        $this->trusting(self::PROXY);

        $html = $this->page(self::PROXY, self::TLS + ['X-Forwarded-Host' => 'evil.example']);

        // were the header believed, the request would be for another host and the storefront would not answer it
        $this->assertStringContainsString('<link rel="canonical" href="https://'.config('sites.prokat.host').'/"', $html);
        $this->assertStringNotContainsString('evil.example', $html);
    }

    public function test_wildcards_in_the_environment_are_refused(): void
    {
        foreach (['*', '**', '10.0.0.0/8,*', ' ,'] as $value) {
            putenv("TRUSTED_PROXIES={$value}");
            $config = require base_path('config/trustedproxy.php');
            $this->assertNotContains('*', $config['proxies']);
            $this->assertNotContains('**', $config['proxies']);
            $this->assertNotContains('', $config['proxies']);
        }
        putenv('TRUSTED_PROXIES');
    }

    public function test_the_client_address_is_the_one_the_proxy_reports_and_only_from_the_proxy(): void
    {
        $this->trusting(self::PROXY);
        $ip = function (string $remote): string {
            $request = Request::create('http://x/', 'GET', [], [], [], ['REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']);

            return (new TrustProxies)->handle($request, fn (Request $r) => response((string) $r->ip()))->getContent();
        };

        $this->assertSame('198.51.100.1', $ip(self::PROXY));
        $this->assertSame(self::STRANGER, $ip(self::STRANGER));
    }

    /** The signed link of the reset letter that went out. */
    private function resetLetterLink(string $ip, array $headers): string
    {
        CustomerAccount::create(['name' => 'Орест', 'email' => 'buyer@example.com', 'password' => 'correct-horse-9']);

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post($this->at('/account/forgot-password/'), ['email' => 'buyer@example.com'], $headers)->assertOk();

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertSame('buyer@example.com', $messages[0]->getEnvelope()->getRecipients()[0]->getAddress());
        $text = (string) $messages[0]->getOriginalMessage()->getTextBody();
        $this->assertSame(1, preg_match('~(https?://\S*/account/reset-password/\S+)~', $text, $m), $text);

        return $m[1];
    }

    public function test_the_link_in_the_letter_is_https_behind_the_proxy(): void
    {
        $this->trusting(self::PROXY);

        $link = $this->resetLetterLink(self::PROXY, self::TLS);

        $this->assertStringStartsWith('https://'.config('sites.prokat.host').'/account/reset-password/', $link);
    }

    public function test_the_link_in_the_letter_stays_http_without_the_headers_and_from_a_stranger(): void
    {
        $this->trusting(self::PROXY);

        $this->assertStringStartsWith('http://', $this->resetLetterLink(self::STRANGER, self::TLS));
    }

    public function test_the_verification_letter_and_the_redirect_after_registration_are_https_behind_the_proxy(): void
    {
        $this->trusting(self::PROXY);
        $host = config('sites.prokat.host');

        $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])
            ->post($this->at('/account/register/'), ['name' => 'Орест', 'email' => 'buyer@example.com', 'password' => 'correct-horse-9', 'password_confirmation' => 'correct-horse-9'], self::TLS)
            ->assertRedirect('https://'.$host.'/account/verify/');

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $text = (string) $messages[0]->getOriginalMessage()->getTextBody();
        $this->assertSame(1, preg_match('~(https?://\S*/account/verify/\S+)~', $text, $m), $text);
        $this->assertStringStartsWith('https://'.$host.'/account/verify/', $m[1]);
    }

    public function test_the_production_template_names_the_list_and_leaves_it_empty(): void
    {
        $this->assertMatchesRegularExpression('/^TRUSTED_PROXIES=$/m', (string) file_get_contents(base_path('.env.production.example')));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function envs(): array
    {
        return [
            'https and no list' => ['https://x.example', '', 'FAIL  APP_URL is https but TRUSTED_PROXIES is empty'],
            'http and no list' => ['http://x.example', '', 'warn  TRUSTED_PROXIES is empty'],
            'https and a list' => ['https://x.example', '172.18.0.1,10.0.0.0/8', 'ok    TRUSTED_PROXIES names 2 address(es)'],
            'a wildcard' => ['https://x.example', '10.0.0.0/8,**', 'FAIL  TRUSTED_PROXIES holds a wildcard'],
        ];
    }

    /**
     * P-442, measured 24.10: the `secure` flag arrives on its own behind a trusted proxy, so the variable is not what
     * makes it work - it is what keeps it from vanishing in silence when the proxy list is wrong. And set before TLS
     * it breaks the sign-in outright, because the browser never sends that cookie back over http.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function cookies(): array
    {
        return [
            'https and the variable set' => ['https://x.example', 'true', 'ok    SESSION_SECURE_COOKIE=true'],
            'https and the variable unset' => ['https://x.example', '', 'warn  SESSION_SECURE_COOKIE is not true'],
            'http and the variable set' => ['http://x.example', 'true', 'FAIL  SESSION_SECURE_COOKIE=true while APP_URL is not https'],
        ];
    }

    #[DataProvider('cookies')]
    public function test_the_deployment_check_reads_the_secure_cookie_against_the_scheme(string $appUrl, string $cookie, string $line): void
    {
        $dir = sys_get_temp_dir().'/p442c-'.bin2hex(random_bytes(4));
        mkdir($dir.'/tools', 0777, true);
        copy(base_path('tools/deploy-check.sh'), $dir.'/tools/deploy-check.sh');
        file_put_contents($dir.'/.env', "APP_URL={$appUrl}\nTRUSTED_PROXIES=172.18.0.1\nSITE_PROKAT_HOST=x.example\nSESSION_SECURE_COOKIE={$cookie}\n");

        try {
            $run = new Process(['bash', $dir.'/tools/deploy-check.sh', 'env']);
            $run->run();
            $this->assertStringContainsString($line, $run->getOutput());
        } finally {
            @unlink($dir.'/.env');
            @unlink($dir.'/tools/deploy-check.sh');
            @rmdir($dir.'/tools');
            @rmdir($dir);
        }
    }

    #[DataProvider('envs')]
    public function test_the_deployment_check_reads_the_list_against_the_address(string $appUrl, string $list, string $line): void
    {
        $dir = sys_get_temp_dir().'/p442-'.bin2hex(random_bytes(4));
        mkdir($dir.'/tools', 0777, true);
        copy(base_path('tools/deploy-check.sh'), $dir.'/tools/deploy-check.sh');
        file_put_contents($dir.'/.env', "APP_URL={$appUrl}\nTRUSTED_PROXIES={$list}\nSITE_PROKAT_HOST=x.example\n");

        try {
            $run = new Process(['bash', $dir.'/tools/deploy-check.sh', 'env']);
            $run->run();
            $this->assertStringContainsString($line, $run->getOutput());
        } finally {
            @unlink($dir.'/.env');
            @unlink($dir.'/tools/deploy-check.sh');
            @rmdir($dir.'/tools');
            @rmdir($dir);
        }
    }
}
