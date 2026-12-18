<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Suppliers\Enrichment\EnrichmentFailed;
use App\Modules\Suppliers\Enrichment\SupplierEnricher;
use App\Modules\Suppliers\Enrichment\SupplierEnrichers;
use App\Modules\Suppliers\Enrichment\TrampEnricher;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ViewStockSyncRun;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Sync\PreviewRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-682: the draft made from a Tramp row (P-667) takes the photos of its offer from the
 * supplier's own YML price list, and says so when it cannot. The price list is P-681's fixture
 * (two real offers, anonymised); the network is faked end to end (P-487) - the photo host
 * `24.ecomm.plus:8080` included.
 */
class TrampEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_URL = 'https://prices.test/tramp.yml';

    private const PHOTOS = 'https://24.ecomm.plus:8080/TrampOpt/*';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale((string) config('locales.default'));
        Storage::fake('local');
        Storage::fake('public');
        Cache::flush();
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function yml(): string
    {
        return (string) file_get_contents(__DIR__.'/fixtures/tramp-offer-sample.yml');
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(8, 6);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    /** The price list and the photo host answer; $photos overrides the photo answer. */
    private function network(mixed $photos = null, mixed $price = null): void
    {
        // One fake with answers read at request time: a second Http::fake() would not override the first.
        $this->photoAnswer = $photos;
        $this->priceAnswer = $price;
        Http::fake([
            self::PRICE_URL => fn () => $this->priceAnswer ?? Http::response($this->yml(), 200),
            self::PHOTOS => fn ($request) => ($this->photoAnswer instanceof \Closure ? ($this->photoAnswer)($request) : $this->photoAnswer) ?? Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    private mixed $photoAnswer = null;

    private mixed $priceAnswer = null;

    private function supplier(string $code = 'tramp'): StockSyncSupplier
    {
        return StockSyncSupplier::firstOrCreate(['code' => $code], [
            'code' => $code, 'name' => 'Tramp', 'source_type' => 'url', 'source_url' => self::PRICE_URL, 'auth_type' => 'none',
            'skip_rows' => 0,
            // the YML reader's own columns: 0 id, 1 name, 2 price, 3 vendorCode, 4 quantity
            'column_map' => [
                'match' => 'vendor_code', 'match_target' => 'sku',
                'vendor_code' => 3, 'name' => 1, 'price' => 2, 'quantity' => 4, 'quantity_mode' => 'number',
            ],
            'brands' => ['Tramp'], 'zero_missing' => false,
        ]);
    }

    private function row(string $vendorCode, ?StockSyncSupplier $supplier = null): StockSyncItem
    {
        $this->network();
        PreviewRun::of($supplier ?? $this->supplier());

        return StockSyncItem::where('status', StockSyncItemStatus::Unmatched)->where('vendor_code', $vendorCode)->latest('id')->firstOrFail();
    }

    private function category(): CatalogueCategory
    {
        return CatalogueCategory::create(['slug' => 'tents', 'sort' => 1]);
    }

    private function create(StockSyncItem $item, bool $withPhotos = true): Testable
    {
        return Livewire::test(ViewStockSyncRun::class, ['record' => $item->stock_sync_run_id])
            ->callTableAction('createProduct', $item, ['categoryId' => $this->category()->id, 'withEnrichment' => $withPhotos]);
    }

    /** The text of the confirmation window: the mounted action's own description, as the browser would get it. */
    private function window(StockSyncItem $item): string
    {
        $page = Livewire::test(ViewStockSyncRun::class, ['record' => $item->stock_sync_run_id])->mountTableAction('createProduct', $item);

        return strip_tags(str_replace('<br>', "\n", (string) $page->instance()->getMountedTableAction()->getModalDescription()));
    }

    private function draft(StockSyncItem $item): CatalogueProduct
    {
        return CatalogueProduct::whereHas('translations', fn ($q) => $q->where('name', $item->name))->firstOrFail();
    }

    public function test_the_contract_resolves_per_supplier_and_only_tramp_has_a_driver(): void
    {
        $this->assertInstanceOf(TrampEnricher::class, SupplierEnrichers::for($this->supplier('tramp')));
        $this->assertInstanceOf(SupplierEnricher::class, SupplierEnrichers::for($this->supplier('tramp')));
        $this->assertNull(SupplierEnrichers::for($this->supplier('someone-else')));
    }

    public function test_the_offer_is_found_by_vendor_code_and_gives_its_photos_and_characteristics(): void
    {
        $item = $this->row('TRC-022');
        $found = (new TrampEnricher)->enrich($item);

        $this->assertCount(5, $found->images);
        $this->assertSame('https://24.ecomm.plus:8080/TrampOpt/cf360114-4076-11eb-80d5-da642b340251.jpg', $found->images[0], 'the port of the host is kept');
        $this->assertCount(7, $found->attributes);
        $this->assertContains(['name' => 'rozmir', 'value' => '25 мл'], $found->attributes);
        $this->assertContains(['name' => 'osobennosti', 'value' => 'можут вставлятись один в одний'], $found->attributes);

        $tent = (new TrampEnricher)->enrich($this->row('TRT-036'));
        $this->assertCount(3, $tent->images);
        $this->assertCount(16, $tent->attributes);
    }

    public function test_a_vendor_code_the_price_list_does_not_have_fails_with_words(): void
    {
        $item = $this->row('TRC-022');
        $item->update(['vendor_code' => 'NOPE-1']);
        Cache::flush();

        $this->expectException(EnrichmentFailed::class);
        $this->expectExceptionMessage('NOPE-1');
        (new TrampEnricher)->enrich($item);
    }

    public function test_the_price_list_is_fetched_once_for_the_window_and_the_creation_together(): void
    {
        $item = $this->row('TRC-022');
        Cache::flush();
        Http::swap(new Factory);
        $this->network();

        $this->create($item)->assertHasNoTableActionErrors();

        $prices = Http::recorded(fn ($request) => $request->url() === self::PRICE_URL)->count();
        $this->assertSame(1, $prices, 'window and confirmation share one download of the 4 MB');
    }

    public function test_the_confirmed_draft_gets_the_photos_in_its_own_gallery_and_stays_unpublished(): void
    {
        $item = $this->row('TRC-022');

        $this->create($item)->assertHasNoTableActionErrors();

        $product = $this->draft($item);
        $this->assertFalse($product->is_published);

        // P-667 stays as it was: the new main variant carries the key and the row's numbers.
        $variant = $product->variants()->firstOrFail();
        $this->assertSame($variant->id, $product->main_variant_id);
        $this->assertSame('TRC-022', $variant->article);

        $images = CatalogueImage::where('catalogue_product_id', $product->id)->orderBy('sort')->get();
        $this->assertCount(5, $images);
        foreach ($images as $image) {
            $this->assertStringStartsWith("catalogue/{$product->id}/", $image->path, 'a file of ours, not a link to the supplier');
            Storage::disk('public')->assertExists($image->path);
            $this->assertSame(8, $image->width);
        }
        $this->assertDatabaseCount('catalogue_attribute_values', 0);
    }

    public function test_without_the_confirmation_no_photo_is_taken(): void
    {
        $item = $this->row('TRC-022');
        $this->network();

        $this->create($item, withPhotos: false);

        $this->assertSame(0, CatalogueImage::count());
        $this->assertNotNull($this->draft($item));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'TrampOpt'));
    }

    public function test_when_the_price_list_does_not_come_the_draft_is_still_made_and_it_is_said(): void
    {
        $item = $this->row('TRC-022');
        Cache::flush();
        $this->network(price: Http::response('', 503));

        $this->create($item)->assertNotified(__('Фото не прикріплено'));

        $this->assertSame(0, CatalogueImage::count());
        $this->assertFalse($this->draft($item)->is_published);
    }

    public function test_a_photo_that_is_not_an_image_is_not_attached(): void
    {
        $item = $this->row('TRC-022');
        $this->network(photos: Http::response('<html>login</html>', 200));

        $this->create($item)->assertNotified(__('Фото прикріплено не всі'));

        $this->assertSame(0, CatalogueImage::count());
        $this->assertNotNull($this->draft($item));
    }

    public function test_some_photos_failing_keeps_the_ones_that_came(): void
    {
        $item = $this->row('TRC-022');
        $broken = ['cf360111-4076-11eb-80d5-da642b340251', 'cf360113-4076-11eb-80d5-da642b340251'];
        $this->network(photos: fn ($request) => Str::contains($request->url(), $broken)
            ? Http::response('', 404)
            : Http::response($this->jpeg(), 200));

        $this->create($item)->assertNotified(__('Фото прикріплено не всі'));

        $this->assertSame(3, CatalogueImage::count());
    }

    public function test_the_window_lists_what_would_be_attached(): void
    {
        $item = $this->row('TRC-022');

        $window = $this->window($item);

        $this->assertStringContainsString('Назва: Набір 4 стопки TRAMP, 25 мл', $window, 'the row, as P-667 shows it');
        $this->assertStringContainsString('фото: 5', $window);
        $this->assertStringContainsString('rozmir: 25 мл', $window);
        $this->assertStringContainsString('лише для перегляду', $window);
    }

    public function test_a_failure_is_shown_in_the_window_instead_of_the_list(): void
    {
        $item = $this->row('TRC-022');
        Cache::flush();
        $this->network(price: Http::response('', 503));

        $window = $this->window($item);

        $this->assertStringContainsString('не підтягнуто', $window);
        $this->assertStringNotContainsString('rozmir', $window);
    }

    public function test_the_run_screen_opens_over_http(): void
    {
        $item = $this->row('TRC-022');

        $this->get(StockSyncSupplierResource::getUrl('run', ['record' => $item->stock_sync_run_id]))
            ->assertOk()->assertSee('TRC-022');
    }

    public function test_a_supplier_without_a_driver_keeps_the_plain_window(): void
    {
        $item = $this->row('TRC-022', $this->supplier('someone-else'));
        $this->network();

        $window = $this->window($item);
        $this->assertStringContainsString('Назва: ', $window);
        $this->assertStringNotContainsString('Буде прикріплено', $window);
        $this->assertStringNotContainsString('не підтягнуто', $window);

        $this->create($item);
        $this->assertSame(0, CatalogueImage::count());
        $this->assertNotNull($this->draft($item));
    }
}
