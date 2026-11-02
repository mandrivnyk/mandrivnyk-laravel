<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Customers\Notifications\VerifyAccountEmail;
use Illuminate\Support\Facades\Password;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * P-423 / ADR 0036: the journey of a buyer in a real Chrome - register, confirm by the link, sign in, sign out,
 * ask for a new password, set it, sign in with it - and the two doors that must stay shut on the way.
 *
 * The application under the browser is a separate process whose mailer is `array` (.env.dusk.local), so a letter
 * cannot be read from here. The link is therefore built by the very code the letter is built by
 * ({@see VerifyAccountEmail::urlFor()}, the framework's signed URL; for the password, the framework's broker
 * token), and that the letter CARRIES that link is held by tests/Feature/Customers/CustomerAccountTest.
 * What this test adds is what a Feature test cannot: the forms are typed into and submitted, the session lives in
 * a browser's cookie, and the redirects are followed by a browser.
 */
class CustomerAccountJourneyTest extends DuskTestCase
{
    private function at(string $path): string
    {
        return 'http://'.config('sites.prokat.host').':8000'.$path;
    }

    /**
     * P-605 (02.11): every press here goes through the shared step of P-599. The account forms wear the
     * checkout's own classes, so when ADR 0040 gave those fields the height of a thumb the buttons moved down
     * into the strip of the bottom bar - and the click landed on «Кошик» instead (measured in the full run).
     */
    public function test_from_registration_through_the_letter_to_sign_in_and_a_new_password(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit($this->at('/account/register/'))
                ->type('#account-name', 'Орест')
                ->type('#account-email', 'orest@example.com')
                ->type('#account-password', 'long-enough-1')
                ->type('#account-password_confirmation', 'long-enough-1')
                ->pressClearOfTheBar('Зареєструватися')
                ->waitForText('Перевірте пошту')
                ->assertPathIs('/account/verify/');

            $account = CustomerAccount::where('email', 'orest@example.com')->firstOrFail();
            $this->assertFalse($account->hasVerifiedEmail());

            // before the link: the right password opens nothing
            $browser->visit($this->at('/account/login/'))
                ->type('#account-email', 'orest@example.com')
                ->type('#account-password', 'long-enough-1')
                ->pressClearOfTheBar('Увійти')
                ->waitForText('ще не підтверджено')
                ->assertPathIs('/account/login/')
                ->visit($this->at('/account/'))
                ->assertPathIs('/account/login/');

            // the link of the letter
            $browser->visit(VerifyAccountEmail::urlFor($account, 'uk'))
                ->waitForText('Адресу підтверджено')
                ->assertPathIs('/account/login/');
            $this->assertTrue($account->fresh()->hasVerifiedEmail());

            $browser->type('#account-email', 'orest@example.com')
                ->type('#account-password', 'long-enough-1')
                ->pressClearOfTheBar('Увійти')
                ->waitForText('Вітаємо, Орест!')
                ->assertPathIs('/account/')
                ->screenshot('account-signed-in');

            // the account is not a key to the admin panel
            $browser->visit($this->at('/admin'))->assertPathIs('/admin/login');

            $browser->visit($this->at('/account/'))->pressClearOfTheBar('Вийти')
                ->visit($this->at('/account/'))
                ->assertPathIs('/account/login/');

            // a new password: the page, the answer, the link, the form, the sign-in
            $browser->visit($this->at('/account/forgot-password/'))
                ->type('#account-email', 'orest@example.com')
                ->pressClearOfTheBar('Надіслати посилання')
                ->waitForText('Якщо така адреса зареєстрована');

            $token = Password::broker('customer_accounts')->createToken($account);
            $browser->visit($this->at('/account/reset-password/'.$token.'/?email='.rawurlencode('orest@example.com')))
                ->type('#account-password', 'brand-new-pass-2')
                ->type('#account-password_confirmation', 'brand-new-pass-2')
                ->pressClearOfTheBar('Зберегти пароль')
                ->waitForText('Пароль змінено')
                ->assertPathIs('/account/login/');

            $browser->type('#account-email', 'orest@example.com')
                ->type('#account-password', 'long-enough-1')
                ->pressClearOfTheBar('Увійти')
                ->waitForText('Адреса або пароль не підходять')
                ->type('#account-password', 'brand-new-pass-2')
                ->pressClearOfTheBar('Увійти')
                ->waitForText('Вітаємо, Орест!')
                ->assertPathIs('/account/');
        });
    }

    public function test_the_russian_pages_and_staff_cannot_sign_in_on_the_storefront(): void
    {
        User::factory()->fullAccess()->create(['email' => 'staff@example.com', 'password' => 'staff-pass-123']);

        $this->browse(function (Browser $browser) {
            $browser->visit($this->at('/ru/account/login/'))
                ->assertSee('Вход')
                ->type('#account-email', 'staff@example.com')
                ->type('#account-password', 'staff-pass-123')
                ->pressClearOfTheBar('Войти')
                ->waitForText('Адрес или пароль не подходят')
                ->assertPathIs('/ru/account/login/')
                ->visit($this->at('/account/'))
                ->assertPathIs('/account/login/');
        });
    }
}
