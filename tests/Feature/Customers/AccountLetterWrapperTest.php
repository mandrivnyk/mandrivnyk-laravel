<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Customers\Notifications\AccountAlreadyExists;
use App\Modules\Customers\Notifications\ResetAccountPassword;
use App\Modules\Customers\Notifications\VerifyAccountEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-440: the wrapper of the framework around the three letters of the account (the line under the button, the
 * footer) was English in a Ukrainian letter. Each letter is really sent through the `array` transport (never the
 * network, whatever MAIL_MAILER is) and the message that came out is read - the HTML and the text part both.
 */
class AccountLetterWrapperTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @return array<string, array{0: class-string<Notification>, 1: string}> */
    public static function letters(): array
    {
        $out = [];
        foreach (['uk', 'ru'] as $l) {
            foreach ([VerifyAccountEmail::class, ResetAccountPassword::class, AccountAlreadyExists::class] as $class) {
                $out[class_basename($class).' '.$l] = [$class, $l];
            }
        }

        return $out;
    }

    #[DataProvider('letters')]
    public function test_the_letter_has_no_english_of_the_framework(string $class, string $locale): void
    {
        config(['mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array']]);
        Mail::purge('array');
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => 'buyer@example.com', 'password' => 'correct-horse-9']);

        $account->notify($class === ResetAccountPassword::class ? new $class('tok', $locale) : new $class($locale));

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $sent = $messages[0]->getOriginalMessage();
        $text = (string) $sent->getTextBody();
        $html = (string) $sent->getHtmlBody();

        foreach ([$text, $html] as $body) {
            $this->assertNotSame('', $body);
            foreach (["If you're", 'trouble clicking', 'All rights reserved', 'Regards', 'Hello!', 'Whoops'] as $english) {
                $this->assertStringNotContainsString($english, $body);
            }
            $this->assertStringContainsString($locale === 'uk' ? 'Усі права захищені.' : 'Все права защищены.', $body);
        }
        $this->assertStringContainsString($locale === 'uk' ? 'не натискається' : 'не нажимается', $text);
        // the buyer's own words are still there: the card changes the wrapper, not the letter
        $this->assertStringContainsString('Орест', $text);
    }
}
