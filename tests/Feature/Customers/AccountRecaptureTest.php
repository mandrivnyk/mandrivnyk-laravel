<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Customers\Notifications\AccountAlreadyExists;
use App\Modules\Customers\Notifications\VerifyAccountEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-427: an address nobody confirmed may be registered again (P-423), but the link of the earlier letter must not
 * outlive that; and the registration form must not tell which addresses have an account. Every claim is made by a
 * real HTTP request, and the letters are caught as they leave (the link is read out of the sent message).
 */
class AccountRecaptureTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @return array<string, string> */
    private function registration(string $name, string $password, string $email = 'buyer@example.com'): array
    {
        return ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $password];
    }

    /** The links of the confirmation letters sent so far, oldest first. @return list<string> */
    private function confirmationLinks(): array
    {
        $links = [];
        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $sent) {
            $text = quoted_printable_decode($sent->getOriginalMessage()->toString());
            if (preg_match('~https?://\S+/account/verify/\d+/[0-9a-f]{40}\?\S+~', $text, $m)) {
                $links[] = html_entity_decode(rtrim($m[0], ')>"'));
            }
        }

        return $links;
    }

    public function test_a_link_from_before_the_address_was_taken_over_confirms_nothing_and_the_last_one_does(): void
    {
        $this->post($this->at('/account/register/'), $this->registration('Перший', 'first-pass-1'))->assertRedirect();
        $this->post($this->at('/account/register/'), $this->registration('Другий', 'second-pass-2'))->assertRedirect();

        [$old, $last] = $this->confirmationLinks();
        $this->assertNotSame($old, $last, 'the link must change when the address is taken over');
        $this->assertSame(1, CustomerAccount::count());

        $this->get($old)->assertForbidden();
        $this->assertFalse(CustomerAccount::firstOrFail()->hasVerifiedEmail());

        $this->get($last)->assertRedirectContains('/account/login/');
        $account = CustomerAccount::firstOrFail();
        $this->assertTrue($account->hasVerifiedEmail());
        $this->assertSame('Другий', $account->name);
        $this->assertTrue(Hash::check('second-pass-2', $account->password));
    }

    public function test_taking_over_with_the_same_password_text_still_kills_the_earlier_link(): void
    {
        $this->post($this->at('/account/register/'), $this->registration('Перший', 'same-pass-1'))->assertRedirect();
        $this->post($this->at('/account/register/'), $this->registration('Другий', 'same-pass-1'))->assertRedirect();

        [$old, $last] = $this->confirmationLinks();
        $this->get($old)->assertForbidden();
        $this->get($last)->assertRedirectContains('/account/login/');
    }

    public function test_sending_the_letter_again_gives_a_link_that_works_and_so_does_the_first_one(): void
    {
        $this->post($this->at('/account/register/'), $this->registration('Орест', 'only-pass-1'))->assertRedirect();
        $this->post($this->at('/account/verify/resend/'), ['email' => 'buyer@example.com'])->assertRedirect($this->at('/account/verify/'));

        [$first, $again] = $this->confirmationLinks();
        $this->assertSame(2, count($this->confirmationLinks()));

        $this->get($again)->assertRedirectContains('/account/login/');
        $this->assertTrue(CustomerAccount::firstOrFail()->hasVerifiedEmail());
        // the same applicant: the earlier letter is still his, and says the same
        $this->get($first)->assertRedirectContains('/account/login/');
    }

    public function test_a_stranger_cannot_get_into_a_confirmed_account_by_registering_its_address(): void
    {
        $owner = CustomerAccount::create(['name' => 'Хазяїн', 'email' => 'buyer@example.com', 'password' => 'owner-pass-1']);
        $owner->markEmailAsVerified();
        $hash = $owner->fresh()->password;

        $this->post($this->at('/account/register/'), $this->registration('Чужий', 'stranger-pass-1'))->assertRedirect();

        $row = $owner->fresh();
        $this->assertSame('Хазяїн', $row->name);
        $this->assertSame($hash, $row->password);
        $this->assertTrue($row->hasVerifiedEmail());
        $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => 'stranger-pass-1'])->assertStatus(422);
    }

    public function test_registering_a_confirmed_address_answers_exactly_as_a_new_one_does(): void
    {
        $owner = CustomerAccount::create(['name' => 'Хазяїн', 'email' => 'owner@example.com', 'password' => 'owner-pass-1']);
        $owner->markEmailAsVerified();

        $answers = [];
        foreach (['fresh@example.com', 'owner@example.com'] as $email) {
            $this->flushSession();
            $post = $this->post($this->at('/account/register/'), $this->registration('Хтось', 'some-pass-1', $email));
            $page = $this->get($post->headers->get('Location'));
            $norm = fn (string $text) => preg_replace(['~name="_token" value="[^"]+"~', '~'.preg_quote($email, '~').'~'], ['name="_token" value="T"', 'ADDR'], $text);
            $answers[] = [
                'status' => $post->getStatusCode(),
                'location' => $post->headers->get('Location'),
                'post body' => $norm($post->getContent()),
                'page status' => $page->getStatusCode(),
                'page body' => $norm($page->getContent()),
            ];
        }

        $this->assertSame(303, $answers[0]['status']);
        $this->assertSame($answers[0], $answers[1]);
    }

    public function test_the_owner_of_a_confirmed_address_gets_a_letter_with_the_way_in_and_the_way_to_a_password(): void
    {
        $owner = CustomerAccount::create(['name' => 'Хазяїн', 'email' => 'buyer@example.com', 'password' => 'owner-pass-1']);
        $owner->markEmailAsVerified();

        $this->post($this->at('/ru/account/register/'), $this->registration('Чужий', 'stranger-pass-1'))->assertRedirect();

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $mail = $messages->first()->getOriginalMessage();
        $this->assertSame('buyer@example.com', $mail->getTo()[0]->getAddress());
        $text = quoted_printable_decode($mail->toString());
        $this->assertStringContainsString('аккаунт на него уже есть', $text);
        $this->assertStringContainsString($this->at('/ru/account/login/'), $text);
        $this->assertStringContainsString($this->at('/ru/account/forgot-password/'), $text);
        $this->assertStringNotContainsString('stranger-pass-1', $text);
        $this->assertStringNotContainsString('owner-pass-1', $text);
        $this->assertStringNotContainsString('/account/verify/', $text, 'no confirmation link goes to a confirmed address');
    }

    public function test_the_notifications_go_where_expected(): void
    {
        Notification::fake();
        $owner = CustomerAccount::create(['name' => 'Хазяїн', 'email' => 'buyer@example.com', 'password' => 'owner-pass-1']);
        $owner->markEmailAsVerified();

        $this->post($this->at('/account/register/'), $this->registration('Чужий', 'stranger-pass-1'));

        Notification::assertSentToTimes($owner, AccountAlreadyExists::class, 1);
        Notification::assertNotSentTo($owner, VerifyAccountEmail::class);
    }
}
