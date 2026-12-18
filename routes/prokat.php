<?php

use App\Modules\Sites\Http\Controllers\Prokat\AccountController;
use App\Modules\Sites\Http\Controllers\Prokat\BlogController;
use App\Modules\Sites\Http\Controllers\Prokat\CalculateController;
use App\Modules\Sites\Http\Controllers\Prokat\CartController;
use App\Modules\Sites\Http\Controllers\Prokat\CategoryController;
use App\Modules\Sites\Http\Controllers\Prokat\CheckoutController;
use App\Modules\Sites\Http\Controllers\Prokat\ComparisonController;
use App\Modules\Sites\Http\Controllers\Prokat\GuestListController;
use App\Modules\Sites\Http\Controllers\Prokat\HomeController;
use App\Modules\Sites\Http\Controllers\Prokat\IntentLandingController;
use App\Modules\Sites\Http\Controllers\Prokat\LegacyUkrainianPrefixController;
use App\Modules\Sites\Http\Controllers\Prokat\NotFoundController;
use App\Modules\Sites\Http\Controllers\Prokat\NovaPoshtaController;
use App\Modules\Sites\Http\Controllers\Prokat\ProductController;
use App\Modules\Sites\Http\Controllers\Prokat\RetiredBlogAddressController;
use App\Modules\Sites\Http\Controllers\Prokat\RetiredLandingAddressController;
use App\Modules\Sites\Http\Controllers\Prokat\RetiredPageAddressController;
use App\Modules\Sites\Http\Controllers\Prokat\RetiredTagAddressController;
use App\Modules\Sites\Http\Controllers\Prokat\SearchController;
use App\Modules\Sites\Http\Controllers\Prokat\SitemapController;
use App\Modules\Sites\Http\Controllers\Prokat\StaticPageController;
use App\Modules\Sites\Http\Controllers\Prokat\TagController;
use App\Modules\Sites\Http\Middleware\EnsureCustomerAccount;
use App\Modules\Sites\Http\Middleware\SetStorefrontLocale;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\RetiredBlogAddresses;
use App\Modules\Sites\Support\RetiredLandingAddresses;
use App\Modules\Sites\Support\RetiredPageAddresses;
use Illuminate\Support\Facades\Route;

/*
 * P-304: the rental storefront (prokat.mandrivnyk.kiev.ua). Loaded by SitesServiceProvider on the
 * storefront host with the trailing-slash middleware (ADR 0006).
 *
 * The same routes are registered once per language (ADR 0009): Ukrainian with no prefix, Russian
 * under `/ru/`; a slug is shared. Route names are `prokat.<uk|ru>.<page>`; they serve the router
 * only - addresses are built by StorefrontUrl, which ends them with a slash.
 *
 * Slugs keep their case and are matched in the controller (see CatalogueRecordController); a
 * segment is anything but a slash, so `--` and a trailing `-` pass untouched.
 */

// P-336: what search engines read. Before the static-page route below, whose `{slug}` would take them for pages.
Route::get('sitemap.xml', [SitemapController::class, 'sitemap'])->name('prokat.sitemap');
Route::get('robots.txt', [SitemapController::class, 'robots'])->name('prokat.robots');

// P-343: the lists of the delivery step - cities and branches of Nova Poshta, from our tables. No language, no session.
// Outside `/checkout/` on purpose: a path under it is a step of the checkout to the guard of ADR 0010, and this is not one.
Route::get('nova-poshta/cities', [NovaPoshtaController::class, 'cities'])->name('prokat.nova-poshta.cities');
Route::get('nova-poshta/branches', [NovaPoshtaController::class, 'branches'])->name('prokat.nova-poshta.branches');

foreach ((array) config('sites.locales') as $locale => $prefix) {
    Route::prefix($prefix)
        ->middleware(SetStorefrontLocale::class.':'.$locale)
        ->name("prokat.{$locale}.")
        ->group(function () {
            Route::get('/', HomeController::class)->name('home');
            Route::get('category/{slug}', CategoryController::class)->name('category');
            Route::get('product/{slug}', ProductController::class)->name('product');
            // P-344: the products of a tag; the address is the tag's NAME in this language, as in production (no slug). Not a catalogue record - see TagController.
            Route::get('tag/{tag}', TagController::class)->name('tag');
            // P-345: the brand archives production sends to a category (RetiredTagAddresses). Any other brand is a 404: there is no brand page.
            Route::get('brand/{brand}', RetiredTagAddressController::class)->where('brand', '[^/]+')->name('brand');
            // P-590/591: the pages of the guest lists - what the visitor looked at and what he marked. One
            // controller, the list named by the route, the address the same word as the node of the bottom bar.
            // Before the static-page route, which would take them for pages.
            Route::get('viewed', GuestListController::class)->defaults('list', 'viewed')->name('viewed');
            Route::get('favourites', GuestListController::class)->defaults('list', 'favourites')->name('favourites');
            // P-592: the third list is a TABLE, not a listing, so it has a page of its own; the cookie is the same.
            Route::get('compare', ComparisonController::class)->name('compare');
            // P-453: the search; the word is in the query string, as in production. Before the static-page route, which would take `search` for a page.
            Route::get('search', SearchController::class)->name('search');
            // P-340: the only route that answers a question - what a rental costs - and not with a page.
            Route::post('product/{slug}/calculate', CalculateController::class)->name('calculate');
            // P-341: the cart, the only pages with a session (SitesServiceProvider). Before the static-page route.
            Route::get('cart', [CartController::class, 'show'])->middleware('prokat.cart')->name('cart');
            Route::post('cart/add', [CartController::class, 'add'])->middleware('prokat.cart')->name('cart.add');
            // P-507: ONE address for buying, used or new - the id of the VARIANT the visitor picked from the page's one list.
            // It replaced `cart/buy` (a product's slug, P-447) and `cart/buy-new` (P-483); the page it comes from has no session,
            // so there is no token here either, as for `cart/add`.
            Route::post('cart/buy', [CartController::class, 'buy'])->middleware('prokat.cart')->name('cart.buy');
            Route::post('cart/unbuy', [CartController::class, 'unbuy'])->middleware('prokat.cart.write')->name('cart.unbuy');
            Route::post('cart/update', [CartController::class, 'update'])->middleware('prokat.cart.write')->name('cart.update');
            Route::post('cart/remove', [CartController::class, 'remove'])->middleware('prokat.cart.write')->name('cart.remove');
            // P-628: new dates for a line already in the cart - judged by the shop's calendar, priced by the
            // tariff, and never asked about the park (ADR 0010).
            Route::post('cart/dates', [CartController::class, 'dates'])->middleware('prokat.cart.write')->name('cart.dates');
            // P-627: «Повернути» after a removal - the row the session itself remembered, under its token.
            Route::post('cart/restore', [CartController::class, 'restore'])->middleware('prokat.cart.write')->name('cart.restore');
            // P-603: which lines the next order takes. It is the cart's own «Оформити заявку» - the form posts
            // here, the choice is kept and the visitor goes on to the checkout; a script posts the same thing
            // with `stay` when a tick changes, so the choice survives a reload without going anywhere.
            Route::post('cart/select', [CartController::class, 'select'])->middleware('prokat.cart.write')->name('cart.select');
            // P-604: a cart somebody shared. The whole set is IN the address (no row, no account), and the
            // page it opens asks what to do with it when the visitor's own cart is not empty.
            Route::get('cart/shared/{code}', [CartController::class, 'shared'])->middleware('prokat.cart')->name('cart.shared');
            Route::post('cart/shared', [CartController::class, 'takeShared'])->middleware('prokat.cart.write')->name('cart.shared.take');
            // P-342: the checkout - the request the manager takes in hand. The cart's session, nothing more; the POSTs carry the CSRF check too.
            Route::get('checkout', [CheckoutController::class, 'contacts'])->middleware('prokat.cart')->name('checkout');
            Route::post('checkout', [CheckoutController::class, 'saveContacts'])->middleware('prokat.cart.write')->name('checkout.contacts');
            Route::get('checkout/delivery', [CheckoutController::class, 'delivery'])->middleware('prokat.cart')->name('checkout.delivery');
            Route::post('checkout/delivery', [CheckoutController::class, 'saveDelivery'])->middleware('prokat.cart.write')->name('checkout.delivery.save');
            Route::get('checkout/confirm', [CheckoutController::class, 'confirm'])->middleware('prokat.cart')->name('checkout.confirm');
            Route::post('checkout/confirm', [CheckoutController::class, 'place'])->middleware('prokat.cart.write')->name('checkout.place');
            Route::get('checkout/success', [CheckoutController::class, 'success'])->name('checkout.success');
            Route::get('checkout/error', [CheckoutController::class, 'error'])->name('checkout.error');
            // P-423 / ADR 0036: the buyer's account. The session is the cart's group (SitesServiceProvider); the forms carry the
            // CSRF check, and the ones that can be hammered the limiter `customer-account`. Before the static-page route below.
            Route::prefix('account')->name('account.')->group(function () {
                Route::get('register', [AccountController::class, 'registerForm'])->middleware('prokat.cart')->name('register');
                Route::post('register', [AccountController::class, 'register'])->middleware(['prokat.cart.write', 'throttle:customer-account'])->name('register.store');
                Route::get('verify', [AccountController::class, 'verifyNotice'])->middleware('prokat.cart')->name('verify.notice');
                Route::post('verify/resend', [AccountController::class, 'resend'])->middleware(['prokat.cart.write', 'throttle:customer-account'])->name('verify.resend');
                Route::get('verify/{id}/{hash}', [AccountController::class, 'verify'])->middleware(['prokat.cart', 'signed'])->whereNumber('id')->name('verify');
                Route::get('login', [AccountController::class, 'loginForm'])->middleware('prokat.cart')->name('login');
                Route::post('login', [AccountController::class, 'login'])->middleware(['prokat.cart.write', 'throttle:customer-account'])->name('login.store');
                Route::post('logout', [AccountController::class, 'logout'])->middleware('prokat.cart.write')->name('logout');
                Route::get('forgot-password', [AccountController::class, 'forgotForm'])->middleware('prokat.cart')->name('forgot');
                Route::post('forgot-password', [AccountController::class, 'forgot'])->middleware(['prokat.cart.write', 'throttle:customer-account'])->name('forgot.store');
                Route::get('reset-password/{token}', [AccountController::class, 'resetForm'])->middleware('prokat.cart')->name('reset');
                Route::post('reset-password/{token}', [AccountController::class, 'reset'])->middleware(['prokat.cart.write', 'throttle:customer-account'])->name('reset.store');
                Route::get('/', [AccountController::class, 'home'])->middleware(['prokat.cart', EnsureCustomerAccount::class])->name('home');
                // P-426: the buyer names a number once, and the rule of P-422 decides what it hands over. The POST is the only write
                // of the cabinet; it is slowed per account and carries the CSRF check.
                Route::get('claim', [AccountController::class, 'claimForm'])->middleware(['prokat.cart', EnsureCustomerAccount::class])->name('claim');
                Route::post('claim', [AccountController::class, 'claim'])->middleware(['prokat.cart.write', EnsureCustomerAccount::class, 'throttle:customer-claim'])->name('claim.store');
                // P-424: one order of the buyer. GET only: the cabinet reads, it never writes.
                Route::get('orders/{order}', [AccountController::class, 'order'])->middleware(['prokat.cart', EnsureCustomerAccount::class])->whereNumber('order')->name('order');
            });
        });
}

// P-317: the named old addresses of the static pages and `/ua`, each one hop to its final address.
// BEFORE the general `/ua/{rest}` below, as in legacy's .htaccess: after it, `/ua/contact/` would
// be stripped to `/contact/`, a Russian slug at the root that is not there.
Route::get('{path}', RetiredPageAddressController::class)
    ->where('path', implode('|', array_map('preg_quote', RetiredPageAddresses::paths())));

// P-318: the named old addresses of the blogs, one hop to the blog of the same language. BEFORE the
// general `/ua/{rest}` below: after it, `/ua/news/` would be stripped to `/news/`, the RUSSIAN blog.
// The parameter is named differently on purpose: two routes with the same URI template overwrite each other.
Route::get('{blogPath}', RetiredBlogAddressController::class)
    ->where('blogPath', RetiredBlogAddresses::pattern());

// P-319: the old addresses of the three landings, one hop to the landing of P-321. The third distinct
// parameter name (`path`, `blogPath`, `landingPath`): same URI templates would overwrite each other.
Route::get('{landingPath}', RetiredLandingAddressController::class)
    ->where('landingPath', RetiredLandingAddresses::pattern());

// Old Ukrainian prefix (step 17): `/ua/...` -> `/...`.
Route::get('ua/{rest?}', LegacyUkrainianPrefixController::class)->where('rest', '.*');

// P-320: the blogs. One segment each, WITHOUT a language prefix (`/news/` is Russian, the other is
// Ukrainian: the language is the route's, see config/sites.php). Before the static-page route
// below, which would otherwise take `/news/` for a page called "news".
foreach ((array) config('sites.blogs') as $locale => $blog) {
    Route::middleware(SetStorefrontLocale::class.':'.$locale)
        ->name("prokat.blog.{$locale}.")
        ->group(function () use ($blog) {
            Route::get($blog['path'], [BlogController::class, 'index'])->name('index');
            Route::get($blog['path'].'/{slug}', [BlogController::class, 'post'])->where('slug', '[^/]+')->name('post');
        });
}

// P-321: the three intent landings, an address of their own in each language (ADR 0009: the slug
// differs by language). Before the static-page route below, which would take them for pages. The
// Ukrainian slug under `/ru/` is not here: that redirect is P-319's.
foreach ((array) config('sites.locales') as $locale => $prefix) {
    Route::prefix($prefix)
        ->middleware(SetStorefrontLocale::class.':'.$locale)
        ->name("prokat.{$locale}.")
        ->group(function () use ($locale) {
            foreach ((array) config('sites.landings.pages') as $kind => $page) {
                // P-676: a borrowing language (de, en) has no slug of its own in the config, so it
                // takes the default language's - the address exists, the page answers, and the
                // slug becomes its own the day somebody writes one.
                $slug = $page['slug'][$locale] ?? $page['slug'][ContentLocale::default()];
                Route::get($slug, IntentLandingController::class)->defaults('kind', $kind)->name("landing.{$kind}");
            }
        });
}

// P-312: static pages, `/<slug>/` in each language - the slug is that language's own (see
// StaticPageController). One segment that is not a reserved first segment (the admin's and the
// framework's, as for the fallback below). Registered after the routes above on purpose: the
// language homes, `/ua/` and the catalogue never reach it.
$notAPage = implode('|', array_map('preg_quote', (array) config('sites.reserved_prefixes')));
foreach ((array) config('sites.locales') as $locale => $prefix) {
    Route::prefix($prefix)
        ->middleware(SetStorefrontLocale::class.':'.$locale)
        ->name("prokat.{$locale}.")
        ->group(function () use ($notAPage) {
            Route::get('{slug}', StaticPageController::class)->where('slug', '(?!(?:'.$notAPage.')$)[^/]+')->name('page');
        });
}

// Anything else on this host: a real 404 page in the frame, noindex like production's. The admin
// and the framework's own addresses share this host on dev (APP_URL is the storefront host), so
// they are excluded here: their unknown addresses stay Laravel's plain 404, not a storefront page
// and not a redirect to a trailing slash.
Route::fallback(NotFoundController::class)
    ->where('fallbackPlaceholder', '^(?!(?:'.implode('|', array_map('preg_quote', (array) config('sites.reserved_prefixes'))).')(?:/|$)).*$');
