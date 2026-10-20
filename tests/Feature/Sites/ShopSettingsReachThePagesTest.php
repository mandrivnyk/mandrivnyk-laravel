<?php

namespace Tests\Feature\Sites;

use App\Modules\Orders\Messaging\CustomerLetter;
use App\Modules\Orders\Messaging\Notice;
use App\Modules\Orders\Messaging\OrderMoment;
use App\Modules\Orders\Messaging\Recipient;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Settings\ShopPhone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\ReadsJsonLd;
use Tests\TestCase;

/**
 * P-388: what the manager keeps in the shop settings is what the buyer reads. The phone and the sender were
 * typed into the code and the config while the settings screen offered to edit them; every test here edits the ROW
 * and looks at the page, the structured data or the letter, so none of them can pass on a literal.
 */
class ShopSettingsReachThePagesTest extends TestCase
{
    use CreatesRealOrder;
    use CreatesStorefrontRecords;
    use ReadsJsonLd;
    use RefreshDatabase;

    private function setting(array $values): void
    {
        RentalShopSetting::fetch()->update($values);
    }

    private function headersOfTheLastLetter(): string
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHeaders()->toString();
    }

    private function send(): void
    {
        $notice = new Notice(OrderMoment::Created, Recipient::Customer, Order::query()->findOrFail($this->realOrderId()), 'uk');

        config(['mail.default' => 'array']);
        Mail::mailer('array')->to('buyer@example.test')->send(new CustomerLetter($notice));
    }

    public function test_the_one_value_gives_the_tel_link_and_the_spelling_on_the_page(): void
    {
        $this->category('ph-tents', true, 'Намети', 'Палатки')->update(['legacy_id' => 40]);

        $this->setting(['phone' => 'тел. 093 662 49 36']);
        $html = html_entity_decode($this->get($this->at('/category/ph-tents/'))->assertOk()->getContent());
        $this->assertStringContainsString('<a href="tel:+380936624936">093-662-49-36</a>', $html);

        $this->setting(['phone' => '+38 (067) 111-22-33']);
        $html = html_entity_decode($this->get($this->at('/category/ph-tents/'))->assertOk()->getContent());
        $this->assertStringContainsString('<a href="tel:+380671112233">067-111-22-33</a>', $html, 'the page follows the row at once');
        $this->assertStringNotContainsString('936624936', $html);
    }

    public function test_the_structured_data_of_a_page_carries_the_same_phone_in_both_places(): void
    {
        $this->category('ph-home', true);
        $this->setting(['phone' => '050 111 22 33']);

        $html = $this->get($this->at('/'))->assertOk()->getContent();
        $organisation = $this->jsonLdObjects($this->jsonLdBlocks($html), 'Organization')[0];

        $this->assertSame('+380501112233', $organisation['telephone']);
        $this->assertSame('+380501112233', $organisation['contactPoint'][0]['telephone']);
        $this->assertStringNotContainsString('936624936', $html);
    }

    public function test_a_value_that_is_not_a_ten_digit_number_is_shown_as_typed_and_not_guessed(): void
    {
        $this->assertSame(['093-662-49-36', '+380936624936'], [ShopPhone::from('+380936624936')->display, ShopPhone::from('+380936624936')->e164]);
        $this->assertSame(['12-34', '+1234'], [ShopPhone::from(' 12-34 ')->display, ShopPhone::from(' 12-34 ')->e164]);
    }

    public function test_the_letter_goes_from_the_address_in_the_settings_and_never_from_the_placeholder(): void
    {
        config(['mail.from.address' => 'hello@example.com']);
        $this->setting(['sender_email' => 'desk@shop.test']);
        $this->send();
        $headers = $this->headersOfTheLastLetter();

        $this->assertSame(1, substr_count($headers, 'desk@shop.test'));
        $this->assertSame(0, substr_count($headers, 'hello@example.com'), 'the placeholder of the framework is in no header');

        $this->setting(['sender_email' => 'other@shop.test']);
        $this->send();
        $headers = $this->headersOfTheLastLetter();
        $this->assertSame([1, 0], [substr_count($headers, 'other@shop.test'), substr_count($headers, 'desk@shop.test')]);
    }

    public function test_an_empty_sender_falls_back_to_the_environment(): void
    {
        $this->setting(['sender_email' => '']);
        config(['mail.from.address' => 'env@shop.test']);
        $this->send();

        $this->assertSame(1, substr_count($this->headersOfTheLastLetter(), 'env@shop.test'));
    }
}
