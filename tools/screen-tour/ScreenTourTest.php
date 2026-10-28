<?php

namespace Tools\ScreenTour;

use App\Filament\Pages\Development;
use App\Filament\Pages\HowItIsBuilt;
use App\Filament\Pages\Journal;
use App\Filament\Pages\NewProjectInstruction;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Delivery\Filament\Pages\NovaPoshtaDirectoryScreen;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\OrderStatusLabels\OrderStatusLabelResource;
use App\Modules\Rental\Filament\Pages\CatalogueAttributesScreen;
use App\Modules\Rental\Filament\Pages\FleetModelMapScreen;
use App\Modules\Rental\Filament\Pages\HowRentalWorks;
use App\Modules\Rental\Filament\Pages\LostDemandScreen;
use App\Modules\Rental\Filament\Pages\ModelCapacityScreen;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Pages\RentalCatalogue;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use App\Modules\Rental\Filament\Resources\BoardMarks\BoardMarkResource;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\Deposits\DepositResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\Locations\LocationResource;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\RetiredTagAddresses;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;
use Throwable;

/**
 * P-401: the screen tour. This is NOT a test: it asserts nothing, and nothing a storefront or an admin screen
 * does can make it red. It opens each screen of its list in a real Chrome, keeps a picture and writes
 * storage/browser/tour/INDEX.md - screen, file, address, width, what the address answered - plus the list of what
 * it could not open and why. Its one consumer is a person who looks.
 *
 * It is a PHPUnit class only because DuskTestCase is the machinery that already exists (the browser driver, the
 * viewport, `loginAs()`, and above all the REFUSAL to start on any database but a test one, before the first
 * `migrate:fresh`). It lives in tools/, not in tests/: phpunit.xml and phpunit.dusk.xml do not see it, and
 * `artisan test` and tools/browser.sh never run it. Started by tools/screen-tour.sh, by hand.
 *
 * Why it cannot go red: every screen runs inside its own `try`; a failure is written as a line of the list of what
 * was not opened. The only red it can give is DuskTestCase refusing a wrong database, which is the point.
 *
 * Data: only what the project already has for making rows - LocationSeeder, the trait CreatesStorefrontRecords
 * (category, product), the rental price rows made the way tests/Browser/CheckoutDeliveryBlocksTest makes them, the
 * user of `User::factory()->fullAccess()` that `loginAs()` needs, and the order that the storefront's own checkout
 * writes when a visitor finishes it. Everything created is listed in INDEX.md under its own heading. A screen
 * that needs a row nothing here makes (a blog, a post, a static page) is not given one: it is listed as not opened.
 */
class ScreenTourTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private const WIDTHS = [1280, 375];

    /** The tour's own list of the admin's screens; the panel's registry is compared with it in the end. */
    private const RESOURCES = [
        RoleResource::class, UserResource::class, ClientResource::class, OrderResource::class, OrderStatusLabelResource::class,
        BoardGroupResource::class, BoardMarkResource::class, BookingIssuanceResource::class, CatalogueCategoryResource::class,
        LocationResource::class, DepositResource::class, FleetUnitResource::class, CatalogueProductResource::class,
    ];

    private const PAGES = [
        NewProjectInstruction::class, HowItIsBuilt::class, Development::class, Journal::class,
        LostDemandScreen::class, FleetModelMapScreen::class, ShopSettings::class, RentalCatalogue::class, HowRentalWorks::class,
        OccupancyBoard::class, ModelCapacityScreen::class, CatalogueAttributesScreen::class, NovaPoshtaDirectoryScreen::class,
    ];

    private string $dir;

    private int $number = 0;

    /** @var list<array<string, mixed>> one per picture or per attempt */
    private array $rows = [];

    /** @var list<array{string, string}> screen => reason */
    private array $notOpened = [];

    /** @var list<string> */
    private array $created = [];

    /** @var list<string> */
    private array $notes = [];

    private string $flowBroken = '';

    public function test_the_tour(): void
    {
        // A tour has nothing to assert; PHPUnit would call a test with no assertion risky.
        $this->expectNotToPerformAssertions();

        $started = microtime(true);
        $this->dir = storage_path('browser/tour');
        @mkdir($this->dir, 0777, true);

        try {
            $this->makeTheData();
            $this->browse(function (Browser $browser) {
                $this->storefront($browser);
                $this->admin($browser);
            });
        } catch (Throwable $e) {
            $this->notes[] = 'The tour itself stopped before the end: '.$e::class.': '.strtok($e->getMessage(), "\n");
        }

        $this->write(microtime(true) - $started);
    }

    // ------------------------------------------------------------------ data

    private function makeTheData(): void
    {
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\LocationSeeder', '--force' => true]);
        $this->created[] = '`LocationSeeder` (the project\'s own seeder): location `shop` "Магазин", м.Буча, role customer - the pickup point.';

        $category = $this->category('tour-category');
        $this->created[] = '`CreatesStorefrontRecords::category()`: category `tour-category` (uk "Категорія tour-category", ru "Категория tour-category"), active.';

        $product = $this->product('tour-tent');
        $category->products()->attach($product->id, ['sort' => 1]);
        $product->update(['catalogue_category_id' => $category->id]);
        $this->created[] = '`CreatesStorefrontRecords::product()`: product `tour-tent` (uk "Товар tour-tent", ru "Товар ru tour-tent"), published, rentable, attached to `tour-category`.';

        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
        $this->created[] = 'Written as tests/Browser/CheckoutDeliveryBlocksTest writes it (no helper exists for it): a tariff of `tour-tent` (UAH, 100/200/300 for days 1-3, 90 for each next day) and one variant (condition new, price 3000, available). Without them the product cannot be added to the cart.';
    }

    // ------------------------------------------------------------------ storefront

    private function storefront(Browser $browser): void
    {
        $landing = (array) config('sites.landings.pages.hike');
        $blog = '/'.config('sites.blogs.uk.path').'/';
        $brand = RetiredTagAddresses::brandNames()[0] ?? '';

        $simple = [
            ['home', 'Головна', '/', ''],
            ['category', 'Категорія', '/category/tour-category/', ''],
            ['product', 'Товар', '/product/tour-tent/', ''],
            ['brand', 'Бренд', '/brand/'.rawurlencode($brand).'/', 'there is no brand page in the storefront: the address answers a 301 to a category when that category exists and 404 otherwise, and the category of this brand does not exist in the data of the tour'],
            ['blog', 'Блог (список)', $blog, 'needs a blog row; no seeder and no helper makes one (the blog comes with the ETL from legacy)'],
            ['landing', 'Лендінг (hike, uk)', '/'.($landing['slug']['uk'] ?? 'missing').'/', ''],
            ['static', 'Статична сторінка (kontakti, uk)', '/kontakti/', 'needs a static-page row; no seeder and no helper makes one (the pages come with the ETL from legacy)'],
        ];
        foreach ($simple as [$key, $title, $path, $needs]) {
            foreach (self::WIDTHS as $width) {
                $this->shoot($browser, $key, $title, self::ORIGIN.$path, $width, $needs);
            }
        }

        $this->notOpened[] = ['Допис блогу (`/<blog>/<slug>/`)', 'the address has a parameter (the slug of a post) and a post needs a blog row; no seeder and no helper makes either, so no address was tried'];

        // The visitor's own path to the checkout: the product page, the calculator's two dates, "add to cart".
        try {
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/product/tour-tent/')->waitFor('[data-cart-add] button');
            $browser->script("document.querySelector('[data-calculator] [name=from]').value = '2031-07-12'; document.querySelector('[data-calculator] [name=to]').value = '2031-07-15';");
            $browser->click('[data-cart-add] button')->waitForLocation('/cart/');
        } catch (Throwable $e) {
            $this->flowBroken = 'the cart could not be filled by the visitor\'s path (product page -> dates -> add to cart): '.$this->why($e);
        }
        $this->flowShoot($browser, 'cart', 'Кошик', '/cart/');

        $this->flowShoot($browser, 'checkout-contacts', 'Чекаут, крок 1 (контакти)', '/checkout/');
        $this->flowStep('contacts filled and sent', function () use ($browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/checkout/')
                ->type('name', 'Тест Покупець')
                ->type('phone', '+38 (050) 123-45-67')
                ->click('.checkout__form button[type=submit]')
                ->waitForLocation('/checkout/delivery/');
        });

        $this->flowShoot($browser, 'checkout-delivery', 'Чекаут, крок 2 (доставка)', '/checkout/delivery/');
        $this->flowStep('delivery (pickup) chosen and sent', function () use ($browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/checkout/delivery/')
                ->radio('method', 'pickup')
                ->click('.checkout__form button[type=submit]')
                ->waitForLocation('/checkout/confirm/');
        });

        $this->flowShoot($browser, 'checkout-confirm', 'Чекаут, крок 3 (підтвердження)', '/checkout/confirm/');
        $this->flowStep('the request placed (the order is written by the storefront itself)', function () use ($browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/checkout/confirm/')
                ->click('.checkout__form button[type=submit]')
                ->waitForLocation('/checkout/success/');
            $this->created[] = 'Written by the storefront\'s own checkout, finished by the tour as a visitor would (name "Тест Покупець", phone +38 (050) 123-45-67, pickup, 12-15 July 2031 of `tour-tent`): one site request - an order with its position, booking, client and creation event, whatever `PlaceSiteRequest` writes.';
        });

        foreach (['checkout-success' => ['Чекаут, успіх', '/checkout/success/'], 'checkout-error' => ['Чекаут, помилка', '/checkout/error/']] as $key => [$title, $path]) {
            foreach (self::WIDTHS as $width) {
                $this->shoot($browser, $key, $title, self::ORIGIN.$path, $width, 'a static page of the checkout; it needs no data');
            }
        }
    }

    /** Both widths of a page that needs the cart; when the way to it broke, says so instead of showing a redirect. */
    private function flowShoot(Browser $browser, string $key, string $title, string $path): void
    {
        foreach (self::WIDTHS as $width) {
            if ($this->flowBroken !== '') {
                $this->rows[] = $this->row($key, $title, null, self::ORIGIN.$path, null, $width, 'не відкрито', $this->flowBroken);
                $this->notOpened[] = ["{$title}, {$width}", $this->flowBroken];

                continue;
            }
            $this->shoot($browser, $key, $title, self::ORIGIN.$path, $width, 'the page of a step of the visitor\'s path');
        }
    }

    private function flowStep(string $what, callable $do): void
    {
        if ($this->flowBroken !== '') {
            return;
        }
        try {
            $do();
        } catch (Throwable $e) {
            $this->flowBroken = "the step \"{$what}\" did not go through: ".$this->why($e);
        }
    }

    // ------------------------------------------------------------------ admin

    private function admin(Browser $browser): void
    {
        $this->listTablesWithRows();

        try {
            $user = User::factory()->fullAccess()->create();
            $this->created[] = '`User::factory()->fullAccess()` (what `loginAs()` needs, as in tests/Browser/ShopSettingsTabsTest): one user with role full access. It is the only row the Users screen will show.';
            $browser->loginAs($user);
        } catch (Throwable $e) {
            $reason = 'login through loginAs() failed: '.$this->why($e);
            $this->notOpened[] = ['Вся адмінка (26 екранів)', $reason];

            return;
        }

        foreach (self::RESOURCES as $resource) {
            $name = class_basename($resource);
            $this->shoot($browser, 'admin-'.$name.'-index', "Адмінка: {$name}, перелік", $this->safeUrl(fn () => $resource::getUrl('index')), 1280, '', true);

            try {
                $pages = array_keys($resource::getPages());
                $key = in_array('view', $pages, true) ? 'view' : (in_array('edit', $pages, true) ? 'edit' : null);
                if ($key === null) {
                    $this->notOpened[] = ["Адмінка: {$name}, картка", 'the resource has neither a `view` nor an `edit` page'];

                    continue;
                }
                $record = $resource::getEloquentQuery()->first();
                if ($record === null) {
                    $this->notOpened[] = ["Адмінка: {$name}, картка", 'the table of `'.class_basename($resource::getModel()).'` has no row in the data of the tour, and no seeder or helper makes one'];

                    continue;
                }
                $this->shoot($browser, 'admin-'.$name.'-'.$key, "Адмінка: {$name}, картка ({$key})", $this->safeUrl(fn () => $resource::getUrl($key, ['record' => $record])), 1280, '', true);
            } catch (Throwable $e) {
                $this->notOpened[] = ["Адмінка: {$name}, картка", 'the address of the record could not be built: '.$this->why($e)];
            }
        }

        foreach (self::PAGES as $page) {
            $name = class_basename($page);
            $this->shoot($browser, 'admin-'.$name, "Адмінка: сторінка {$name}", $this->safeUrl(fn () => $page::getUrl()), 1280, '', true);
        }

        $this->reconcile();
    }

    private function reconcile(): void
    {
        $panel = Filament::getPanel('admin');
        $registered = ['resources' => array_values($panel->getResources()), 'pages' => array_values($panel->getPages())];
        $own = ['resources' => self::RESOURCES, 'pages' => self::PAGES];

        foreach (['resources' => 'ресурсів', 'pages' => 'сторінок'] as $kind => $label) {
            $this->notes[] = sprintf('Реєстр панелі `admin`: %d %s; перелік обходу: %d.', count($registered[$kind]), $label, count($own[$kind]));
            foreach (array_diff($registered[$kind], $own[$kind]) as $class) {
                $this->notes[] = "ЗАРЕЄСТРОВАНО В ПАНЕЛІ, АЛЕ НЕ В ПЕРЕЛІКУ ОБХОДУ (не відкрито): `{$class}`";
                $this->notOpened[] = ['Адмінка: '.class_basename($class), "is registered in the panel but is not on the tour's list (the list is a constant of this file and has gone stale, or the screen was left out on purpose)"];
            }
            foreach (array_diff($own[$kind], $registered[$kind]) as $class) {
                $this->notes[] = "У ПЕРЕЛІКУ ОБХОДУ, АЛЕ НЕ ЗАРЕЄСТРОВАНО В ПАНЕЛІ: `{$class}`";
            }
        }
    }

    // ------------------------------------------------------------------ one screen

    private function shoot(Browser $browser, string $key, string $title, string $url, int $width, string $needs, bool $admin = false): void
    {
        $file = sprintf('%02d-%s-%d.png', ++$this->number, $key, $width);
        try {
            $this->viewport($browser, $width, 900);
            $browser->visit($url);
            $browser->waitUsing(15, 100, fn () => $browser->script('return document.readyState')[0] === 'complete');
            // Livewire screens of the admin fill themselves after the first paint
            $browser->pause($admin ? 1800 : 300);

            [[$status, $final, $docTitle, $h1, $scrollWidth, $innerWidth]] = $browser->script(<<<'JS'
                const nav = performance.getEntriesByType('navigation')[0];
                return [
                    nav ? (nav.responseStatus || 0) : 0,
                    location.pathname + location.search,
                    document.title,
                    ((document.querySelector('h1') || {}).textContent || '').trim().replace(/\s+/g, ' ').slice(0, 120),
                    document.documentElement.scrollWidth,
                    window.innerWidth,
                ];
            JS);

            $saved = $this->picture($browser, $file) ? $file : null;

            $asked = parse_url($url, PHP_URL_PATH).(($q = parse_url($url, PHP_URL_QUERY)) ? '?'.$q : '');
            $detail = trim(($h1 !== '' ? "h1: «{$h1}»" : 'без h1').'; title: «'.$docTitle.'»'
                .($scrollWidth > $innerWidth ? "; сторінка ширша за вікно: {$scrollWidth} px при {$innerWidth} px (виміряно, не оцінка)" : ''));

            if ((int) $status === 200 && $final === $asked) {
                $result = 'відкрито (200)';
                $reason = '';
            } elseif ((int) $status === 200) {
                $result = 'відкрито за іншою адресою (200)';
                $reason = "запитано `{$asked}`, браузер опинився на `{$final}`";
            } else {
                $result = 'відповідь '.((int) $status ?: '?');
                $reason = $needs !== '' ? $needs : "the address answered {$status}; the tour does not know why";
            }
            $this->rows[] = $this->row($key, $title, $saved, $url, $final, $width, $result, $detail.($reason !== '' ? ' | '.$reason : ''));

            if ($result !== 'відкрито (200)') {
                $this->notOpened[] = ["{$title}, {$width}", ($result === 'відкрито за іншою адресою (200)' ? 'a redirect, not the page: ' : "answered {$status}: ").($reason ?: '—')];
            }
        } catch (Throwable $e) {
            $this->picture($browser, $file);
            $reason = 'did not open: '.$this->why($e);
            $this->rows[] = $this->row($key, $title, is_file($this->dir.'/'.$file) ? $file : null, $url, null, $width, 'не відкрито', $reason);
            $this->notOpened[] = ["{$title}, {$width}", $reason];
        }
    }

    /** A picture of the WHOLE page (up to 12000 px), not only of the window; the plain screenshot when that fails. */
    private function picture(Browser $browser, string $file): bool
    {
        try {
            [[$height, $width]] = $browser->script('return [Math.min(Math.max(document.documentElement.scrollHeight, 900), 12000), window.innerWidth];');
            $shot = $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Page.captureScreenshot',
                'params' => ['format' => 'png', 'captureBeyondViewport' => true, 'clip' => ['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height, 'scale' => 1]],
            ]);
            $data = is_array($shot) ? ($shot['data'] ?? null) : null;
            if (is_string($data) && $data !== '' && file_put_contents($this->dir.'/'.$file, base64_decode($data)) !== false) {
                return true;
            }
        } catch (Throwable) {
            // fall through to the window's own screenshot
        }
        $this->notes[] = "`{$file}`: знято лише вікно (900 px заввишки), а не всю сторінку - знімок на всю висоту не вдався.";
        try {
            $browser->driver->takeScreenshot($this->dir.'/'.$file);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private function row(string $key, string $title, ?string $file, string $asked, ?string $final, int $width, string $result, string $detail): array
    {
        return compact('key', 'title', 'file', 'asked', 'final', 'width', 'result', 'detail');
    }

    private function safeUrl(callable $url): string
    {
        try {
            return $url();
        } catch (Throwable $e) {
            return self::ORIGIN.'/__no-address__/'.rawurlencode($this->why($e));
        }
    }

    private function why(Throwable $e): string
    {
        return $e::class.': '.mb_substr(trim((string) strtok($e->getMessage(), "\n")), 0, 240);
    }

    private function listTablesWithRows(): void
    {
        $filled = [];
        // Only the connection's own database: with no schema given, getTableListing() lists every database of the
        // server (one per test process and per prefix), and the same table name was counted once for each of them.
        foreach (Schema::getTableListing(DB::connection()->getDatabaseName(), false) as $table) {
            if ($table === 'migrations') {
                continue;
            }
            $count = DB::table($table)->count();
            if ($count > 0) {
                $filled[] = "{$table}: {$count}";
            }
        }
        $this->notes[] = 'Таблиці з рядками на початку обходу адмінки (без `migrations`; усе, чого тут немає, порожнє): '.implode(', ', $filled).'.';
    }

    // ------------------------------------------------------------------ the description

    private function write(float $seconds): void
    {
        $md = [];
        $md[] = '# Обхід екранів (P-401)';
        $md[] = '';
        $md[] = sprintf('Зібрано %s; обхід тривав %d с (виміряно самим обходом). База: `%s` на `%s` (лише тестова).', date('Y-m-d H:i'), round($seconds), getenv('DB_DATABASE'), getenv('DB_HOST'));
        $md[] = '';
        $md[] = '**Це не перевірка.** Обхід нічого не стверджує: він відкрив екрани й зберіг знімки. Колонка «відповідь» — те, що сказав браузер, а не вердикт.';
        $md[] = '';
        $md[] = '## Чого обхід не знає';
        $md[] = '';
        $md[] = '- Знімок — **один браузер** (Chrome 155 у контейнері), **одна ширина** на рядок і **один стан даних** (нижче). Інша ширина, інший браузер, інші дані чи інша мова можуть виглядати інакше.';
        $md[] = '- **Мова браузера — українська** (`uk-UA`, `LANG`/`LANGUAGE` служби `chrome` у `compose.yaml`, тож так само в `tools/browser.sh`): поля дат, написи на кнопках і повідомлення самого браузера — українські, як у українського відвідувача. Російська вітрина й браузер з іншою мовою тут не знімались.';
        $md[] = '- Знімок — це сторінка **одразу після завантаження**: ніякі ховери, відкриті меню, модальні вікна, помилки валідації, інші вкладки сторінки й стани кнопок тут не відкривались.';
        $md[] = '- Знімок на всю висоту (до 12000 px) зроблено через CDP `captureBeyondViewport`; приклеєні шапки й `vh`-блоки можуть виглядати на ньому інакше, ніж у вікні.';
        $md[] = '- Не знято: сторінку входу в адмінку, віджети, дію «створити» й «редагувати» ресурсів, російську версію вітрини, решту лендінгів (є ще `terms` і `groups`), теги, 404 вітрини.';
        $md[] = '- Колонка «відповідь» береться з `PerformanceNavigationTiming.responseStatus` — це код, який віддав сервер **цій** навігації.';
        $md[] = '';
        $md[] = '## Не відкрито, і чому';
        $md[] = '';
        if ($this->notOpened === []) {
            $md[] = 'Нічого: усі екрани відкрились.';
        }
        foreach ($this->notOpened as [$screen, $why]) {
            $md[] = "- **{$screen}** — {$why}";
        }
        $md[] = '';
        $md[] = '## Звідки взялись дані (кожен створений запис)';
        $md[] = '';
        foreach ($this->created as $line) {
            $md[] = "- {$line}";
        }
        $md[] = '';
        $md[] = '## Звірка з реєстром панелі та інше';
        $md[] = '';
        foreach ($this->notes as $line) {
            $md[] = "- {$line}";
        }
        $md[] = '';
        $md[] = '## Екрани: екран → файл → адреса → ширина';
        $md[] = '';
        $md[] = '| № | Екран | Файл | Запитана адреса | Ширина | Відповідь | Що видно / примітка |';
        $md[] = '|---|---|---|---|---|---|---|';
        foreach ($this->rows as $i => $r) {
            $path = parse_url($r['asked'], PHP_URL_PATH).(($q = parse_url($r['asked'], PHP_URL_QUERY)) ? '?'.$q : '');
            $md[] = sprintf('| %d | %s | %s | `%s` | %d | %s | %s |', $i + 1, $r['title'], $r['file'] ? '`'.$r['file'].'`' : '—', $path, $r['width'], $r['result'], str_replace('|', '/', $r['detail']));
        }
        $md[] = '';

        file_put_contents($this->dir.'/INDEX.md', implode("\n", $md));
    }
}
