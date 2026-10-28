<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Console\Commands\MailCheckCommand;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\OrderNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-436. The deployment check of the post and the way a failed send looks: the check sends nothing and prints no secret;
 * a forgotten-password request for an existing account on a dead mail server ends in the exception of the transport
 * (it is reported by the handler to the log, and a visitor sees an error page), while the same request for an unknown
 * address answers 200 - a difference that tells which addresses have an account. Named here, not changed (P-436 report).
 */
class MailCheckCommandTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @param array<string, ?string> $records name => first TXT text */
    private function withDns(array $records): void
    {
        Artisan::registerCommand(new class($records) extends MailCheckCommand
        {
            /** @param array<string, ?string> $records */
            public function __construct(private array $records)
            {
                parent::__construct();
            }

            protected function txt(string $name, string $prefix): ?string
            {
                return $this->records[$name] ?? null;
            }
        });
    }

    public function test_a_mailer_that_only_writes_the_letter_down_fails(): void
    {
        config(['mail.default' => 'log']);

        $this->artisan('mail:check')->expectsOutputToContain('writes the letter down')->assertExitCode(1);
    }

    public function test_a_dead_server_fails_and_no_secret_is_printed(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.username' => 'user-sekret', 'mail.mailers.smtp.password' => 'pass-sekret']);
        $this->withDns(['mandrivnyk.kiev.ua' => 'v=spf1 +a ~all']);

        $this->artisan('mail:check')->expectsOutputToContain('FAIL: no session')->doesntExpectOutputToContain('sekret')->assertExitCode(1);
    }

    public function test_the_domain_without_spf_fails_and_without_dmarc_only_warns(): void
    {
        config(['mail.default' => 'probe', 'mail.mailers.probe' => ['transport' => 'array']]);

        $this->withDns([]);
        $this->artisan('mail:check')->expectsOutputToContain('publishes no SPF record')->assertExitCode(1);

        $this->withDns(['mandrivnyk.kiev.ua' => 'v=spf1 +a ~all']);
        $this->artisan('mail:check')->expectsOutputToContain('no DMARC record')->expectsOutputToContain('NOT KNOWN')->assertExitCode(0);
    }

    /** P-436 measured that a dead mail server made the form answer a known address with an exception and an unknown one with the page; P-439 closed it: the same answer, and a trace of the letter that failed. */
    public function test_forgot_password_on_a_dead_mail_server_answers_a_known_and_an_unknown_address_alike_and_leaves_a_trace(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => 'buyer@example.com', 'password' => 'correct-horse-9']);
        $account->markEmailAsVerified();

        $unknown = $this->post($this->at('/account/forgot-password/'), ['email' => 'nobody@example.com'])->assertOk();
        $known = $this->post($this->at('/account/forgot-password/'), ['email' => 'buyer@example.com'])->assertOk();

        $this->assertSame($unknown->getStatusCode(), $known->getStatusCode());
        $this->assertSame(1, OrderNotice::query()->where('customer_account_id', $account->getKey())->where('state', 'failed')->count());
    }
}
