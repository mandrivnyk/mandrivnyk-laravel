<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Cart\CartSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesIntentLandingKits;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-421: a buyer on ANY page of the storefront can phone or write. The phone, the Viber and the Telegram links
 * stand in the header, which the layout includes into every view. The list of views is built from the files on
 * disk, so a view added later has no answer in this test until someone says how to open it - it cannot slip by.
 * P-626: the cart wears the owner's SOLAR theme from this card on, as the home (P-619), the category
 * (P-620) and the product (P-623) already do. What is asked here is the STOREFRONT's frame, so the page
 * read is one that still wears it - `/favourites/`, which needs no fixture. NOT the sign-in page:
 * it is rate-limited (five a minute, P-? `customer-account`), and twenty guards knocking on it turned
 * the whole browser suite red with 429s. The frame is leaving the
 * site page by page; when the last one goes, these claims go with it rather than being pointed somewhere
 * else again.
 */
class ShopContactsInTheHeaderTest extends TestCase
{
    use CreatesIntentLandingKits;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function contactsOf(TestResponse $response): string
    {
        preg_match('~<header[^>]*>.*?<nav aria-label="contacts"[^>]*>(.*?)</nav>.*?</header>~s', $response->getContent(), $m);

        return $m[1] ?? '';
    }

    /** @return list<string> view names such as `sites.prokat.checkout.confirm` */
    private function viewsOnDisk(): array
    {
        $names = [];
        foreach ((new Finder)->files()->in(resource_path('views/sites/prokat'))->name('*.blade.php') as $file) {
            // P-619: two layouts now - the storefront's own and the owner's SOLAR theme, which the home page
            // wears. A view that extends either is a page of the storefront, and this guard walks both.
            // P-629: three frames now - the storefront's own, the SOLAR of P-619 and the v3 of P-629, which
            // the home page wears and which P-630 carries to the rest. A view that extends any of them is a
            // page of this storefront, and this guard walks all three.
            $extends = $file->getContents();
            $wears = str_contains($extends, "@extends('sites.prokat.layouts.app'")
                || str_contains($extends, "@extends('sites.prokat.layouts.solar'")
                || str_contains($extends, "@extends('sites.prokat.layouts.v3'");
            if ($wears) {
                $names[] = 'sites.prokat.'.str_replace('/', '.', substr($file->getRelativePathname(), 0, -strlen('.blade.php')));
            }
        }
        sort($names);

        return $names;
    }

    /** view => how to open it: a path, after the fixture is made */
    private function openings(): array
    {
        $this->kitProducts();
        $category = $this->category('ctc');
        $product = $this->product('ctc-tent');
        $category->products()->attach($product->id, ['sort' => 0]);
        $product->update(['catalogue_category_id' => $category->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }

        $tag = CatalogueTag::create([]);
        $tag->translations()->create(['locale' => 'uk', 'name' => 'мітка']);
        $tag->translations()->create(['locale' => 'ru', 'name' => 'метка']);
        $tag->products()->attach([$product->id]);

        $page = StaticPage::create(['is_published' => true, 'sort' => 0]);
        $page->translations()->create(['locale' => 'uk', 'slug' => 'pro-nas/', 'name' => 'Про нас', 'title' => '', 'content' => '<p>text</p>']);

        $blog = Blog::create(['locale' => 'uk', 'slug' => 'turistichniy-prokat-mandrivnyk', 'name' => 'Блог', 'status' => 'public', 'sort' => 0]);
        $blog->posts()->create(['slug' => 'a-post', 'title' => 'Допис', 'status' => 'published', 'published_at' => '2024-02-19 10:00:00', 'body' => '<p>b</p>']);

        // The cart and the three steps of the checkout need a cart; the buyer walks them in order.
        $this->post($this->at('/cart/add/'), ['product' => 'ctc-tent', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])->assertRedirect();
        $this->post($this->at('/checkout/'), ['name' => 'Тест', 'phone' => '+38 (050) 123-45-67', 'email' => 'b@example.test'])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);

        return [
            'sites.prokat.home' => '/',
            'sites.prokat.category' => '/category/ctc/',
            'sites.prokat.product' => '/product/ctc-tent/',
            'sites.prokat.tag' => '/tag/'.rawurlencode('мітка').'/',
            // P-590: a page of a guest list, which a visitor with no cookie sees empty - and still with the shop's
            // telephone in its header, which is what this test is about.
            'sites.prokat.guest-list' => '/viewed/',
            // P-592: the comparison table; empty for a visitor with no cookie, and the header is the point here.
            'sites.prokat.comparison' => '/compare/',
            // P-453: the page of a search result; the guard of the views on disk asks for every view, and the search is one.
            'sites.prokat.search' => '/search/?query=%D0%BC%D1%96%D1%82%D0%BA%D0%B0',
            'sites.prokat.static-page' => '/pro-nas/',
            'sites.prokat.blog-index' => '/turistichniy-prokat-mandrivnyk/',
            'sites.prokat.blog-post' => '/turistichniy-prokat-mandrivnyk/a-post/',
            'sites.prokat.landing' => '/prokat-na-vykhidni/',
            'sites.prokat.cart' => '/cart/',
            // P-604: the page a shared link opens. The set names a product that cannot exist, so the page
            // says «there is nothing here any more» - the view, drawn whole, without touching the session
            // of the openings around it.
            'sites.prokat.cart-shared' => '/cart/shared/'.CartSnapshot::encode(['x' => ['product' => 99999999, 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1, 'variant' => null]], []).'/',
            'sites.prokat.checkout.contacts' => '/checkout/',
            'sites.prokat.checkout.delivery' => '/checkout/delivery/',
            'sites.prokat.checkout.confirm' => '/checkout/confirm/',
            'sites.prokat.checkout.success' => '/checkout/success/',
            'sites.prokat.checkout.error' => '/checkout/error/',
            'sites.prokat.errors.404' => '/no-such-page-anywhere/',

            // P-423 brought six views of its own. Two of them are only reachable in a given state, so an opening
            // may carry the act that reaches it; the rest are plain addresses like the ones above.
            'sites.prokat.account.register' => '/account/register/',
            'sites.prokat.account.login' => '/account/login/',
            'sites.prokat.account.forgot' => '/account/forgot-password/',
            'sites.prokat.account.reset' => '/account/reset-password/a-token-of-the-letter/',
            'sites.prokat.account.verify' => ['/account/verify/', fn () => $this->actingAs(CustomerAccount::create([
                'name' => 'Не підтвердив', 'email' => 'unverified@example.test', 'password' => 'secret-of-the-buyer',
            ]), 'customer')],
            'sites.prokat.account.home' => ['/account/', function () {
                // `email_verified_at` is not fillable, so the account marks itself verified through its own API.
                $account = CustomerAccount::create(['name' => 'Підтвердив', 'email' => 'verified@example.test', 'password' => 'secret-of-the-buyer']);
                $account->markEmailAsVerified();

                return $this->actingAs($account, 'customer');
            }],
            // P-426: the form where the buyer names the number of the old orders. Behind the sign-in, like the cabinet.
            'sites.prokat.account.claim' => ['/account/claim/', function () {
                $account = CustomerAccount::create(['name' => 'Підтвердив', 'email' => 'claimant@example.test', 'password' => 'secret-of-the-buyer']);
                $account->markEmailAsVerified();

                return $this->actingAs($account, 'customer');
            }],
            // P-424: the order page of the cabinet. The opening makes an account that owns an order and signs in; the
            // address is the order's, which only the closure knows, so the order is made here with a fixed id.
            'sites.prokat.account.order' => ['/account/orders/777/', function () {
                $account = CustomerAccount::create(['name' => 'Власник', 'email' => 'owner@example.test', 'password' => 'secret-of-the-buyer']);
                $account->markEmailAsVerified();
                $client = Client::create(['name' => 'Власник', 'phone' => '0501112233', 'phone_key' => '501112233', 'source_site' => 'prokat']);
                $account->clients()->attach($client->id);
                $order = new Order(['site' => 'prokat', 'customer_id' => $client->id, 'status' => 'paid', 'channel' => 'site', 'currency' => 'UAH',
                    'total_amount' => 100, 'discount_amount' => 0, 'shipping_amount' => 0]);
                $order->id = 777;
                $order->save();

                return $this->actingAs($account, 'customer');
            }],
        ];
    }

    public function test_every_view_of_the_storefront_shows_the_contacts_in_its_header(): void
    {
        $openings = $this->openings();
        $views = $this->viewsOnDisk();

        $this->assertSame($views, collect($openings)->keys()->sort()->values()->all(), 'the views on disk and the views opened here must be the same list');
        // A FLOOR, not a count. The line above is the real guard - the list from disk and the list opened here must
        // be the same - and an exact number here has to be bumped by every card that adds a view, which is the trap
        // CLAUDE.md names: a number that lives longer than its measurement and ages in silence (it was 14, then 23,
        // then 24). What this line is for is the scan finding nothing at all.
        $this->assertGreaterThanOrEqual(25, count($views), 'the scan found the views on disk');

        $shown = [];
        foreach ($openings as $view => $opening) {
            [$path, $reach] = is_array($opening) ? $opening : [$opening, null];
            if ($reach !== null) {
                $reach();
            }
            $response = $this->get($this->at($path));
            $this->assertSame($view === 'sites.prokat.errors.404' ? 404 : 200, $response->getStatusCode(), "{$view} at {$path}");
            $response->assertViewIs($view);

            $contacts = $this->contactsOf($response);
            $this->assertStringContainsString('<a href="tel:+', $contacts, "{$view}: no tel: link in the header");
            $this->assertStringContainsString('viber://chat?number='.config('sites.contacts.viber'), $contacts, "{$view}: no Viber");
            $this->assertStringContainsString('href="'.config('sites.contacts.telegram').'"', $contacts, "{$view}: no Telegram");
            $shown[] = $view;
        }

        $this->assertSame($views, collect($shown)->sort()->values()->all());
    }

    public function test_the_number_in_the_tel_link_is_the_one_in_the_settings_and_follows_a_change(): void
    {
        RentalShopSetting::fetch()->update(['phone' => 'тел. 050 111 22 33']);
        // P-619: a page that still wears the storefront's own header; the home page is the SOLAR theme now.
        $first = $this->contactsOf($this->get($this->at('/favourites/')));
        $this->assertStringContainsString('<a href="tel:+380501112233">050-111-22-33</a>', $first);

        RentalShopSetting::fetch()->update(['phone' => '067 444 55 66']);
        $second = $this->contactsOf($this->get($this->at('/ru/favourites/')));
        $this->assertStringContainsString('<a href="tel:+380674445566">067-444-55-66</a>', $second);
        $this->assertStringNotContainsString('380501112233', $second);
    }

    public function test_the_messengers_come_from_one_key_of_the_config_and_the_landing_keeps_its_old_one_out(): void
    {
        $this->assertNull(config('sites.landings.phone'), 'the messengers no longer live under a group of pages');
        $this->assertSame(['viber', 'telegram'], array_keys(config('sites.contacts')));

        $landing = file_get_contents(resource_path('views/sites/prokat/landing.blade.php'));
        $this->assertStringNotContainsString('ShopPhone', $landing, 'the landing no longer assembles the contacts itself');
        $this->assertStringNotContainsString('sites.landings.phone', $landing);
    }
}
