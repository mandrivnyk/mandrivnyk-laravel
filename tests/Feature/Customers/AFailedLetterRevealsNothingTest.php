<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\OrderNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-439: the forms of the account answer the same for an address that has an account and for one that does not, also
 * when the letter cannot be sent. Every claim is a real HTTP request. The letter is broken two ways: in the transport
 * (a mailer on a port nobody listens on) and OUTSIDE it, at the building of the letter (the case that opened the card:
 * a link that cannot be built, not SMTP). A failure leaves a `failed` row of the ledger of telling and a log line,
 * both with the class of the exception only.
 */
class AFailedLetterRevealsNothingTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const SECRET_WORD = 'sekret-word-in-the-message';

    /** @return array<string, array{0: string}> */
    public static function breakages(): array
    {
        return ['the transport is dead' => ['transport'], 'the letter cannot be built' => ['build']];
    }

    private function breakMail(string $how): void
    {
        if ($how === 'transport') {
            config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 2]]);
            app('mail.manager')->forgetMailers();

            return;
        }
        Event::listen(NotificationSending::class, function (): void {
            throw new RuntimeException(self::SECRET_WORD);
        });
    }

    /** Status and place first, then the bodies as a plain comparison: a diff of two error pages with a trace in them takes minutes. */
    private function assertAlike(array $one, array $other): void
    {
        $this->assertSame($one['status'], $other['status']);
        $this->assertSame($one['location'], $other['location']);
        $this->assertTrue($one['body'] === $other['body'], 'the bodies of the answers differ');
        $this->assertTrue($one['page'] === $other['page'], 'the pages the answers lead to differ');
    }

    private function account(string $email, bool $verified): CustomerAccount
    {
        $account = CustomerAccount::create(['name' => 'Хтось', 'email' => $email, 'password' => 'old-pass-123']);
        if ($verified) {
            $account->markEmailAsVerified();
        }

        return $account;
    }

    /** @return array{status: int, location: ?string, body: string, page: ?string} what the visitor gets, with the address and the token taken out */
    private function answer(string $method, string $path, array $data, string $email): array
    {
        $this->flushSession();
        $token = null;
        $response = $this->{$method}($this->at($path), $data);
        $norm = fn (?string $text) => $text === null ? null : preg_replace(['~name="_token" value="[^"]+"~', '~'.preg_quote($email, '~').'~'], ['name="_token" value="T"', 'ADDR'], $text);
        $location = $response->headers->get('Location');

        return [
            'status' => $response->getStatusCode(),
            'location' => $location,
            'body' => (string) $norm($response->getContent()),
            'page' => $location === null ? null : $norm($this->get($location)->getContent()),
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('breakages')]
    public function test_forgot_password_answers_alike_for_a_known_and_an_unknown_address_with_the_mail_broken(string $how): void
    {
        $this->account('known@example.com', true);
        $this->breakMail($how);
        Log::spy();

        $known = $this->answer('post', '/account/forgot-password/', ['email' => 'known@example.com'], 'known@example.com');
        $unknown = $this->answer('post', '/account/forgot-password/', ['email' => 'unknown@example.com'], 'unknown@example.com');

        $this->assertSame(200, $known['status']);
        $this->assertStringContainsString('Якщо така адреса зареєстрована', $known['body']);
        $this->assertAlike($known, $unknown);

        $rows = OrderNotice::query()->whereNotNull('customer_account_id')->get();
        $this->assertCount(1, $rows, 'only the known address has a letter that failed');
        $this->assertSame('failed', $rows[0]->state->value);
        $this->assertSame('acc-reset', $rows[0]->moment);
        $this->assertNotSame('', (string) $rows[0]->failure);
        $this->assertStringNotContainsString(self::SECRET_WORD, (string) $rows[0]->failure, 'the class, never the message');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $line) => str_contains($line, 'acc-reset') && ! str_contains($line, self::SECRET_WORD) && ! str_contains($line, 'known@example.com'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('breakages')]
    public function test_registering_answers_alike_for_a_new_an_unconfirmed_and_a_confirmed_address_with_the_mail_broken(string $how): void
    {
        $this->account('confirmed@example.com', true);
        $this->account('pending@example.com', false);
        $this->breakMail($how);

        $answers = [];
        foreach (['new@example.com', 'pending@example.com', 'confirmed@example.com'] as $email) {
            $answers[$email] = $this->answer('post', '/account/register/', ['name' => 'Хтось', 'email' => $email, 'password' => 'some-pass-1', 'password_confirmation' => 'some-pass-1'], $email);
        }

        $this->assertSame(303, $answers['new@example.com']['status']);
        $this->assertAlike($answers['new@example.com'], $answers['pending@example.com']);
        $this->assertAlike($answers['new@example.com'], $answers['confirmed@example.com']);
        $this->assertEqualsCanonicalizing(['acc-verify', 'acc-verify', 'acc-exists'], OrderNotice::query()->whereNotNull('customer_account_id')->pluck('moment')->all());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('breakages')]
    public function test_sending_the_confirmation_again_answers_alike_for_every_kind_of_address_with_the_mail_broken(string $how): void
    {
        $this->account('confirmed@example.com', true);
        $this->account('pending@example.com', false);
        $this->breakMail($how);

        $answers = [];
        foreach (['pending@example.com', 'confirmed@example.com', 'nobody@example.com', ''] as $email) {
            $answers[$email] = $this->answer('post', '/account/verify/resend/', ['email' => $email], $email === '' ? 'ADDR-NONE' : $email);
        }

        $this->assertSame(303, $answers['pending@example.com']['status']);
        $this->assertAlike($answers['pending@example.com'], $answers['confirmed@example.com']);
        $this->assertAlike($answers['pending@example.com'], $answers['nobody@example.com']);
        $rows = OrderNotice::query()->whereNotNull('customer_account_id')->get();
        $this->assertCount(1, $rows, 'only the unconfirmed address is sent a letter');
        $this->assertSame('acc-verify', $rows[0]->moment);
    }

    public function test_with_the_mail_working_nothing_is_recorded_and_the_letter_goes(): void
    {
        $this->account('known@example.com', true);

        $this->post($this->at('/account/forgot-password/'), ['email' => 'known@example.com'])->assertOk();

        $this->assertSame(0, OrderNotice::query()->whereNotNull('customer_account_id')->count());
        $this->assertCount(1, app('mail.manager')->mailer()->getSymfonyTransport()->messages());
    }
}
