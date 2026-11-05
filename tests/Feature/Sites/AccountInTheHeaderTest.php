<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Cart\CartSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesIntentLandingKits;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-433 / ADR 0037: the way into the cabinet and out of it stands in the header of EVERY page of the storefront.
 *
 * A page of the catalogue has no session, so the header can know who is signed in only where the visitor's session
 * cookie already is (StartSessionWhereCookieIs). Nothing here uses `actingAs`: it puts a user on the guard past the
 * session, which would be green on a page where the real site has no session at all. A buyer signs in with a POST
 * and carries the cookie the answer gave him, as a browser does.
 */
class AccountInTheHeaderTest extends TestCase
{
    use CreatesIntentLandingKits;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const PASSWORD = 'secret-of-the-buyer';

    /** Views that only a signed-in buyer reaches; they are opened by the signed-in tests below. */
    private const BEHIND_THE_SIGN_IN = ['sites.prokat.account.home', 'sites.prokat.account.claim', 'sites.prokat.account.order'];

    private function accountOf(TestResponse $response): string
    {
        preg_match('~<header[^>]*>.*?<nav aria-label="account"[^>]*>(.*?)</nav>.*?</header>~s', $response->getContent(), $m);

        return $m[1] ?? '';
    }

    /** What the browser does with the answer: keep the cookies it set and send them with the next request. */
    private function carry(TestResponse $response): TestResponse
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        }

        return $response;
    }

    private function signIn(string $email = 'buyer@example.test', string $name = 'Олена Покупець'): CustomerAccount
    {
        $account = CustomerAccount::create(['name' => $name, 'email' => $email, 'password' => self::PASSWORD]);
        $account->markEmailAsVerified();

        // The form first, as a person opens it: it is the page that gives the cookie.
        $this->carry($this->get($this->at('/account/login/')));
        $this->carry($this->post($this->at('/account/login/'), ['email' => $email, 'password' => self::PASSWORD]))->assertStatus(303);

        return $account;
    }

    /** @return list<string> */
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

    /** The view => the address a GUEST opens it at. The three of the cabinet are not here; they need the sign-in. */
    private function guestOpenings(): array
    {
        $this->kitProducts();
        $category = $this->category('acc');
        $product = $this->product('acc-tent');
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

        $this->post($this->at('/cart/add/'), ['product' => 'acc-tent', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])->assertRedirect();
        $this->post($this->at('/checkout/'), ['name' => 'Тест', 'phone' => '+38 (050) 123-45-67', 'email' => 'b@example.test'])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);

        return [
            'sites.prokat.home' => '/',
            'sites.prokat.category' => '/category/acc/',
            'sites.prokat.product' => '/product/acc-tent/',
            'sites.prokat.tag' => '/tag/'.rawurlencode('мітка').'/',
            // P-590: a page of a guest list; a visitor with no cookie sees it empty, and the header is the point here.
            'sites.prokat.guest-list' => '/viewed/',
            // P-592: the comparison table.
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
            'sites.prokat.account.register' => '/account/register/',
            'sites.prokat.account.login' => '/account/login/',
            'sites.prokat.account.forgot' => '/account/forgot-password/',
            'sites.prokat.account.reset' => '/account/reset-password/a-token-of-the-letter/',
            'sites.prokat.account.verify' => '/account/verify/',
        ];
    }

    public function test_a_guest_sees_the_way_in_on_every_view_and_no_way_out(): void
    {
        $openings = $this->guestOpenings();
        $views = $this->viewsOnDisk();

        $this->assertSame($views, collect($openings)->keys()->merge(self::BEHIND_THE_SIGN_IN)->sort()->values()->all(), 'the views on disk and the views opened here (plus the ones behind the sign-in) must be the same list');

        // The cart above gave this client a cookie, so a guest WITH a cookie is what the loop sees; the next test is the one without.
        foreach ($openings as $view => $path) {
            $response = $this->get($this->at($path));
            $response->assertViewIs($view);

            $account = $this->accountOf($response);
            // P-619: the home page wears the owner's SOLAR theme, whose way in is a sign and the word beside
            // it; every other page has the storefront's plain link. What is asked of both is the same thing -
            // the address and the word - rather than one theme's markup.
            $this->assertStringContainsString('href="/account/login/"', $account, "{$view}: a guest has no way in");
            $this->assertStringContainsString('Вхід', $account, "{$view}: the way in has lost its word");
            $this->assertStringNotContainsString('<form', $account, "{$view}: a guest has no way out");
        }
    }

    public function test_the_russian_pages_say_it_in_russian_and_point_at_the_russian_addresses(): void
    {
        // P-619: the home page is the SOLAR theme, whose way in is a sign and the word; the address and the
        // word are what is asked of it, as of the storefront's own header above.
        $russianHome = $this->accountOf($this->get($this->at('/ru/')));
        $this->assertStringContainsString('href="/ru/account/login/"', $russianHome);
        $this->assertStringContainsString('Вход', $russianHome);

        $this->signIn();
        $account = $this->accountOf($this->get($this->at('/ru/')));
        $this->assertStringContainsString('href="/ru/account/"', $account);
        $this->assertStringContainsString('Олена Покупець', $account);
        $this->assertStringContainsString('action="/ru/account/logout/"', $account);
        $this->assertStringContainsString('>Выйти</button>', $account);
    }

    public function test_after_a_real_sign_in_the_buyer_sees_himself_on_a_catalogue_page_that_has_no_session_of_its_own(): void
    {
        $this->kitProducts();
        $this->category('acc');
        $this->signIn();

        // P-619: a page that still wears the storefront's own header; the home page is the SOLAR theme now.
        foreach (['/category/acc/', '/no-such-page-anywhere/', '/account/', '/account/claim/'] as $path) {
            $response = $this->get($this->at($path));
            $account = $this->accountOf($response);
            // P-619/P-620: the home and the category wear the SOLAR theme, whose account block is a sign and
            // the name beside it; the rest keep the storefront's plain link. Both are asked the same thing.
            $this->assertStringContainsString('href="/account/"', $account, "{$path}: the buyer is not shown");
            $this->assertStringContainsString('Олена Покупець', $account, "{$path}: the buyer has no name");
            if ($path === '/account/') {
                // The cabinet has its own button; a second one of the same name on one screen is what made a browser scenario a race.
                $this->assertStringNotContainsString('<form', $account, 'the cabinet page has one way out, its own');
                $this->assertSame(1, substr_count($response->getContent(), '>Вийти</button>'));
            } else {
                $this->assertStringContainsString('>Вийти</button>', $account, "{$path}: no way out");
            }
            $this->assertStringNotContainsString('/account/login/', $account, "{$path}: a signed-in buyer is offered the sign-in");
            $this->assertStringNotContainsString('type="submit"', $account, "{$path}: the way out is found as the page's own `button[type=submit]` by the checkout scenarios, and pressing it signs the buyer out");
            $this->assertStringNotContainsString('buyer@example.test', $account, "{$path}: the address of the mail is not for the header");
        }
    }

    public function test_the_way_out_works_from_a_catalogue_page_with_the_csrf_check_on(): void
    {
        $this->kitProducts();
        $this->category('acc');
        $this->signIn();

        // The framework skips the check under the `testing` environment; production does not.
        $this->app->detectEnvironment(fn () => 'production');

        $page = $this->get($this->at('/category/acc/'))->assertOk();
        $this->assertSame(1, preg_match('~<form method="post" action="/account/logout/">\s*<input type="hidden" name="_token" value="([^"]+)"~', $page->getContent(), $m), 'the form of the way out carries the token');

        $this->post($this->at('/account/logout/'))->assertStatus(419);
        $this->get($this->at('/category/acc/'));
        $this->assertStringContainsString('Вийти', $this->accountOf($this->get($this->at('/category/acc/'))), 'a post without the token did not sign him out');

        $this->post($this->at('/account/logout/'), ['_token' => $m[1]])->assertStatus(303)->assertRedirect($this->at('/'));
        $this->carry($this->get($this->at('/category/acc/')));
        $afterLogout = $this->accountOf($this->get($this->at('/category/acc/')));
        $this->assertStringContainsString('href="/account/login/"', $afterLogout);
        $this->assertStringContainsString('Вхід', $afterLogout);
        $this->get($this->at('/account/'))->assertStatus(303);
    }

    public function test_a_catalogue_page_for_a_visitor_without_a_cookie_sets_none_and_writes_nothing(): void
    {
        // The test environment keeps sessions in memory; the table is the place where a write is countable here.
        config(['session.driver' => 'database']);
        $this->kitProducts();
        $this->category('acc');
        $before = DB::table('sessions')->count();

        // P-619: a page that still wears the storefront's own header; the home page is the SOLAR theme now.
        foreach (['/category/acc/', '/ru/category/acc/', '/no-such-page-anywhere/'] as $path) {
            $response = $this->get($this->at($path));
            $this->assertSame([], $response->headers->getCookies(), "{$path} must not set a cookie");
            // P-630: the catalogue pages wear the v3 chrome, where the way in is `<a class="header-action"
            // href="…">`; the 404 still wears the storefront's own bare link. What is asked is the ADDRESS.
            $this->assertStringContainsString('href="/'.(str_starts_with($path, '/ru') ? 'ru/' : '').'account/login/"', $this->accountOf($response));
        }
        $this->assertSame($before, DB::table('sessions')->count(), 'a catalogue page wrote a session');

        // The other side: a page that DOES have a session writes one. Without it the count above would prove nothing.
        $this->get($this->at('/account/login/'));
        $this->assertSame($before + 1, DB::table('sessions')->count());
    }

    public function test_the_calculator_and_the_other_posts_stay_outside_the_session_even_with_the_cookie(): void
    {
        config(['session.driver' => 'database']);
        $this->kitProducts();
        $product = $this->product('acc-calc');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        $this->carry($this->get($this->at('/account/login/')));
        $rows = DB::table('sessions')->count();
        $payload = DB::table('sessions')->value('payload');

        $this->postJson($this->at('/product/acc-calc/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1])->assertOk();
        $this->get($this->at('/sitemap.xml'));
        $this->assertSame($rows, DB::table('sessions')->count());
        $this->assertSame($payload, DB::table('sessions')->value('payload'), 'the calculator or the sitemap touched the session');
    }

    public function test_a_page_that_has_a_session_of_its_own_reads_it_once_not_twice(): void
    {
        config(['session.driver' => 'database']);
        // P-457: the collector of old sessions runs on a lottery (2 requests in 100) and its sweep is a `delete from `sessions``, which the count
        // below reads as a second touch. One run in fifty went red on that and on nothing else. The question here is about reads, not about the
        // sweep, so the lottery is turned off and the count stays wide enough to see a second read.
        config(['session.lottery' => [0, 100]]);
        $this->carry($this->get($this->at('/account/login/')));

        DB::enableQueryLog();
        $this->get($this->at('/cart/'))->assertOk();
        $reads = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `sessions`'))->count();

        $this->assertSame(1, $reads, 'the cart route started the session a second time');
    }
}
