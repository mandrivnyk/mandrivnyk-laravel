<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-548: the mark in the header is the live site's (a copy in public/images, 150x137), the owner can replace it on the
 * settings screen, and an empty setting means our vector. The header is read by real GET requests; the screen by Livewire.
 */
class ShopSettingsBrandMarkTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** P-619: the home page wears the owner's SOLAR theme; this reads the storefront's own header, which
     * every other page still has. */
    // P-626: the cart wears the SOLAR theme now, as the home, the category and the product already do. What
    // is read here is the STOREFRONT's header, so the page is one that still wears it.
    private function header(string $path = '/account/login/'): string
    {
        $response = $this->get('http://prokat.mandrivnyk.test'.$path)->assertOk();
        preg_match('~<header>(.*?)</header>~s', $response->getContent(), $m);

        return $m[1] ?? '';
    }

    private function mark(?string $path): void
    {
        $row = RentalShopSetting::fetch();
        $row->brand_mark = $path;
        $row->save();
    }

    public function test_the_copy_of_the_live_sites_mark_is_ours_and_is_the_size_of_production(): void
    {
        $this->assertSame('e39978b0d6b628c0d15ef094064dcbbadf15931201b07739f39cbb2ebfdfb914', hash_file('sha256', public_path('images/mandrivnyk-mark.png')));
        $this->assertSame([150, 137], array_slice(getimagesize(public_path('images/mandrivnyk-mark.png')), 0, 2));
        $this->assertFileExists(public_path('images/logo.svg'), 'the vector stays: it is what shows while no mark is set');
    }

    public function test_a_new_shop_shows_the_live_sites_mark_at_its_own_size(): void
    {
        RentalShopSetting::fetch();

        $header = $this->header();
        $this->assertMatchesRegularExpression('~<img class="brand-mark brand-mark--set" src="/images/mandrivnyk-mark\.png\?v=\d+" width="150" height="137" alt="Mandrivnyk - Мандрівник Київ">~', $header);
        $this->assertStringNotContainsString('logo.svg', $header);
    }

    public function test_an_empty_setting_means_our_vector(): void
    {
        $this->mark(null);
        $this->assertStringContainsString('<img class="brand-mark" src="/images/logo.svg" width="64" height="64"', $this->header());

        $this->mark('');
        $this->assertStringContainsString('src="/images/logo.svg"', $this->header());
    }

    public function test_a_file_that_is_gone_or_not_an_image_falls_back_to_the_vector(): void
    {
        Storage::fake('public');

        $this->mark('shop/gone.png');
        $this->assertStringContainsString('src="/images/logo.svg"', $this->header());

        Storage::disk('public')->put('shop/text.png', 'not a picture');
        $this->mark('shop/text.png');
        $this->assertStringContainsString('src="/images/logo.svg"', $this->header());

        $this->mark('/images/nothing-here.png');
        $this->assertStringContainsString('src="/images/logo.svg"', $this->header());
    }

    public function test_the_owner_sets_his_own_file_and_the_header_shows_it_at_the_files_size(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)
            ->fillForm(['brand_mark' => [UploadedFile::fake()->image('mine.png', 300, 274)]])
            ->call('save')->assertHasNoFormErrors();

        $path = RentalShopSetting::query()->value('brand_mark');
        $this->assertStringStartsWith('shop/', $path);
        Storage::disk('public')->assertExists($path);

        $header = $this->header();
        $this->assertMatchesRegularExpression('~<img class="brand-mark brand-mark--set" src="[^"]*/storage/'.preg_quote($path, '~').'\?v=\d+" width="300" height="274"~', $header);
        $this->assertStringNotContainsString('mandrivnyk-mark.png', $header);

        $this->assertSame(1, RentalShopSettingEvent::query()->where('field', 'brand_mark')->count(), 'the change did not reach the journal');
        $this->assertStringStartsWith('Знак у шапці вітрини: ', RentalShopSettingEvent::query()->where('field', 'brand_mark')->value('note'));
    }

    public function test_saving_the_screen_untouched_keeps_the_shipped_mark_and_writes_nothing(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        RentalShopSetting::fetch();

        Livewire::test(ShopSettings::class)->call('save')->assertHasNoFormErrors();

        $this->assertSame(RentalShopSetting::SHIPPED_BRAND_MARK, RentalShopSetting::query()->value('brand_mark'));
        $this->assertSame(0, RentalShopSettingEvent::query()->count());
    }

    public function test_clearing_a_set_file_returns_the_vector(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->fullAccess()->create());
        Storage::disk('public')->put('shop/mine.png', file_get_contents(public_path('images/mandrivnyk-mark.png')));
        $this->mark('shop/mine.png');

        Livewire::test(ShopSettings::class)->fillForm(['brand_mark' => null])->call('save')->assertHasNoFormErrors();

        $this->assertNull(RentalShopSetting::query()->value('brand_mark'));
        $this->assertStringContainsString('src="/images/logo.svg"', $this->header());
    }

    public function test_a_file_that_is_not_a_picture_is_refused(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->fullAccess()->create());
        RentalShopSetting::fetch();

        Livewire::test(ShopSettings::class)
            ->fillForm(['brand_mark' => [UploadedFile::fake()->create('mark.pdf', 10, 'application/pdf')]])
            ->call('save')->assertHasFormErrors(['brand_mark']);

        $this->assertSame(RentalShopSetting::SHIPPED_BRAND_MARK, RentalShopSetting::query()->value('brand_mark'));
    }
}
