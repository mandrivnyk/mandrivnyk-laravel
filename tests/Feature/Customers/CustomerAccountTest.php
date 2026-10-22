<?php

namespace Tests\Feature\Customers;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Customers\Notifications\ResetAccountPassword;
use App\Modules\Customers\Notifications\VerifyAccountEmail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-423 / ADR 0036: the buyer's account. Every request is a real HTTP request through the router and the
 * middleware of the storefront host. The three claims the card calls "proved by an attempt" are made by the
 * attempt itself: an unconfirmed address cannot sign in, a buyer cannot open the admin panel, staff cannot
 * sign in on the storefront.
 */
class CustomerAccountTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-9';

    private function account(bool $confirmed = true, string $email = 'buyer@example.com'): CustomerAccount
    {
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => $email, 'password' => self::PASSWORD]);
        if ($confirmed) {
            $account->markEmailAsVerified();
        }

        return $account;
    }

    /** @return array<string, string> */
    private function registration(string $email = 'buyer@example.com'): array
    {
        return ['name' => 'Орест', 'email' => $email, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
    }

    public function test_registration_makes_an_unconfirmed_account_and_sends_the_letter_in_the_language_of_the_page(): void
    {
        Notification::fake();

        $this->post($this->at('/account/register/'), $this->registration())->assertRedirect($this->at('/account/verify/'));
        $this->post($this->at('/ru/account/register/'), $this->registration('ru@example.com'))->assertRedirect($this->at('/ru/account/verify/'));

        $uk = CustomerAccount::where('email', 'buyer@example.com')->firstOrFail();
        $ru = CustomerAccount::where('email', 'ru@example.com')->firstOrFail();
        $this->assertFalse($uk->hasVerifiedEmail());
        $this->assertTrue(Hash::check(self::PASSWORD, $uk->password));
        $this->assertNotSame(self::PASSWORD, $uk->password);

        Notification::assertSentTo($uk, VerifyAccountEmail::class, function (VerifyAccountEmail $n) use ($uk) {
            $mail = $n->toMail($uk);

            return $n->locale === 'uk'
                && $mail->subject === 'Підтвердіть адресу пошти'
                && str_starts_with($mail->actionUrl, $this->at('/account/verify/'))
                && ! str_contains(json_encode($mail->toArray()), self::PASSWORD);
        });
        Notification::assertSentTo($ru, VerifyAccountEmail::class, function (VerifyAccountEmail $n) use ($ru) {
            $mail = $n->toMail($ru);

            return $n->locale === 'ru'
                && $mail->subject === 'Подтвердите адрес почты'
                && str_starts_with($mail->actionUrl, $this->at('/ru/account/verify/'));
        });
    }

    public function test_the_letter_reaches_the_mailer_with_a_signed_link_and_no_password(): void
    {
        $this->post($this->at('/account/register/'), $this->registration())->assertRedirect();

        $sent = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->toString();
        $sent = quoted_printable_decode($sent);
        $this->assertStringContainsString('/account/verify/', $sent);
        $this->assertStringContainsString('signature=', $sent);
        $this->assertStringNotContainsString(self::PASSWORD, $sent);
    }

    public function test_an_unconfirmed_address_cannot_sign_in_even_with_the_right_password(): void
    {
        $this->account(confirmed: false);

        $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertSee('ще не підтверджено', false);

        $this->assertFalse(Auth::guard('customer')->check());
        $this->get($this->at('/account/'))->assertRedirect($this->at('/account/login/'));
    }

    public function test_a_session_that_somehow_holds_an_unconfirmed_account_is_shown_nothing(): void
    {
        $account = $this->account(confirmed: false);

        $this->actingAs($account, 'customer')->get($this->at('/account/'))->assertRedirect($this->at('/account/login/'));
    }

    public function test_the_letter_confirms_then_the_buyer_signs_in_and_out(): void
    {
        $account = $this->account(confirmed: false);

        $this->get(VerifyAccountEmail::urlFor($account, 'uk'))->assertRedirectContains('/account/login/');
        $this->assertTrue($account->fresh()->hasVerifiedEmail());

        $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => 'not-it'])->assertStatus(422);
        $this->assertFalse(Auth::guard('customer')->check());

        $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => self::PASSWORD])
            ->assertRedirect($this->at('/account/'));
        $this->get($this->at('/account/'))->assertOk()->assertSee('Орест')->assertSee('buyer@example.com');

        $this->post($this->at('/account/logout/'))->assertRedirect();
        $this->get($this->at('/account/'))->assertRedirect($this->at('/account/login/'));
    }

    public function test_a_link_with_a_wrong_signature_a_wrong_hash_or_past_its_term_confirms_nothing(): void
    {
        $account = $this->account(confirmed: false);
        $good = VerifyAccountEmail::urlFor($account, 'uk');

        $this->get(str_replace('signature=', 'signature=0', $good))->assertForbidden();
        $this->get(preg_replace('~/[0-9a-f]{40}\?~', '/'.sha1('other@example.com').'?', $good))->assertForbidden();
        $this->assertFalse($account->fresh()->hasVerifiedEmail());

        $this->travel(VerifyAccountEmail::TERM_MINUTES + 1)->minutes();
        $this->get($good)->assertForbidden();
        $this->assertFalse($account->fresh()->hasVerifiedEmail());
    }

    public function test_a_buyer_signed_in_on_the_storefront_does_not_open_the_admin_panel(): void
    {
        $this->account();
        $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => self::PASSWORD])->assertRedirect();
        $this->assertTrue(Auth::guard('customer')->check());

        foreach (['/admin', '/admin/development', '/admin/clients'] as $path) {
            $response = $this->get($path);
            $this->assertContains($response->getStatusCode(), [302, 403, 404], $path);
            if ($response->isRedirect()) {
                $this->assertStringContainsString('/admin/login', $response->headers->get('Location'), $path);
            }
        }
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_staff_does_not_sign_in_on_the_storefront(): void
    {
        $staff = User::factory()->fullAccess()->create(['email' => 'staff@example.com', 'password' => self::PASSWORD]);

        $this->post($this->at('/account/login/'), ['email' => 'staff@example.com', 'password' => self::PASSWORD])->assertStatus(422);
        $this->assertFalse(Auth::guard('customer')->check());

        // and a staff member already signed in to the panel is a stranger on the account page
        $this->actingAs($staff)->get($this->at('/account/'))->assertRedirect($this->at('/account/login/'));
    }

    public function test_an_account_holds_several_client_rows_and_a_client_row_has_one_owner(): void
    {
        $account = $this->account();
        $this->assertCount(0, $account->clients, 'empty on a new account: filling it is P-426');

        $first = Client::create(['name' => 'Орест', 'phone' => '+380501112233', 'phone_key' => '501112233', 'source_site' => 'prokat']);
        $second = Client::create(['name' => 'Орест', 'phone' => '+380501112233', 'phone_key' => '501112233', 'source_site' => 'prokat']);
        $account->clients()->attach([$first->id, $second->id]);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], $account->fresh()->clients->pluck('id')->all());

        $other = $this->account(email: 'other@example.com');
        $this->expectException(QueryException::class);
        $other->clients()->attach($first->id);
    }

    public function test_registering_an_address_nobody_confirmed_takes_it_over_and_a_confirmed_one_is_refused(): void
    {
        Notification::fake();
        $squatter = $this->account(confirmed: false);
        $this->post($this->at('/account/register/'), ['name' => 'Хазяїн'] + $this->registration());

        $this->assertSame(1, CustomerAccount::count());
        $this->assertSame('Хазяїн', $squatter->fresh()->name);
        Notification::assertSentToTimes($squatter, VerifyAccountEmail::class, 1);

        // P-427: a confirmed address is no longer refused aloud - the answer is the new-address one and the row stays
        // as it was (AccountRecaptureTest compares the answers); the take-over above is what P-423 keeps.
        $squatter->markEmailAsVerified();
        $this->post($this->at('/account/register/'), ['name' => 'Інший'] + $this->registration())->assertRedirect($this->at('/account/verify/'));
        $this->assertSame('Хазяїн', $squatter->fresh()->name);
    }

    public function test_registration_checks_the_form(): void
    {
        $this->post($this->at('/account/register/'), ['name' => '', 'email' => 'nope', 'password' => 'short', 'password_confirmation' => 'x'])
            ->assertStatus(422)
            ->assertSee('Заповніть це поле')
            ->assertSee('Вкажіть адресу пошти')
            ->assertSee('щонайменше 8');
        $this->assertSame(0, CustomerAccount::count());
    }

    public function test_the_new_password_letter_names_the_page_language_and_the_link_sets_the_password(): void
    {
        Notification::fake();
        $account = $this->account();

        $this->post($this->at('/ru/account/forgot-password/'), ['email' => 'buyer@example.com'])->assertOk()->assertSee('Если такой адрес');
        $token = null;
        Notification::assertSentTo($account, ResetAccountPassword::class, function (ResetAccountPassword $n) use ($account, &$token) {
            $token = $n->token;
            $mail = $n->toMail($account);

            return $n->locale === 'ru'
                && $mail->subject === 'Новый пароль'
                && str_starts_with($mail->actionUrl, $this->at('/ru/account/reset-password/'.$n->token.'/?email='))
                && ! str_contains(json_encode($mail->toArray()), self::PASSWORD);
        });

        $form = $this->at('/account/reset-password/'.$token.'/');
        $this->get($form.'?email=buyer%40example.com')->assertOk()->assertSee('buyer@example.com');
        $this->post($form, ['email' => 'buyer@example.com', 'password' => 'brand-new-1', 'password_confirmation' => 'brand-new-1'])->assertRedirect($this->at('/account/login/'));

        $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => self::PASSWORD])->assertStatus(422);
        $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => 'brand-new-1'])->assertRedirect($this->at('/account/'));
    }

    public function test_a_bad_token_changes_nothing_and_an_unknown_address_gets_the_same_answer(): void
    {
        Notification::fake();
        $account = $this->account();

        $this->post($this->at('/account/reset-password/not-a-token/'), ['email' => 'buyer@example.com', 'password' => 'brand-new-1', 'password_confirmation' => 'brand-new-1'])
            ->assertStatus(422)->assertSee('недійсне');
        $this->assertTrue(Hash::check(self::PASSWORD, $account->fresh()->password));

        $this->post($this->at('/account/forgot-password/'), ['email' => 'nobody@example.com'])->assertOk()->assertSee('Якщо така адреса зареєстрована');
        Notification::assertNothingSent();
    }

    public function test_attempts_are_limited(): void
    {
        $this->account();
        for ($i = 0; $i < 5; $i++) {
            $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => 'guess-'.$i])->assertStatus(422);
        }

        // the sixth is refused before it is looked at - even with the right password
        $this->post($this->at('/account/login/'), ['email' => 'buyer@example.com', 'password' => self::PASSWORD])->assertStatus(429);
        $this->assertFalse(Auth::guard('customer')->check());
    }

    public function test_no_page_of_the_account_is_indexed_and_the_forms_exist_in_both_languages(): void
    {
        foreach (['/account/register/', '/account/login/', '/account/forgot-password/', '/account/verify/', '/ru/account/register/', '/ru/account/login/'] as $path) {
            $this->get($this->at($path))->assertOk()->assertSee('name="robots" content="noindex"', false);
        }
        $this->get($this->at('/ru/account/login/'))->assertSee('Вход')->assertSee('Забыли пароль?');
    }
}
