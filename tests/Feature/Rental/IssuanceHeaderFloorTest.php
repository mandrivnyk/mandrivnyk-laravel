<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-299: a header of the issuance table never stands a letter to a line. The cause was two lines of our
 * own CSS, so the guard reads our own file: the two rare headers must break at spaces (not `anywhere`)
 * and keep a floor, and the model and status cells must be allowed to wrap. The real request shows the
 * classes reach the page; the pixels themselves are measured in a browser, not here.
 */
class IssuanceHeaderFloorTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private function rule(string $selector): string
    {
        $css = file_get_contents(resource_path('css/filament/rental/issuance-row.css'));
        $this->assertSame(1, preg_match('/(?:^|\})\s*'.preg_quote($selector, '/').'\s*\{([^}]*)\}/m', $css, $m), "rule {$selector} exists");

        return $m[1];
    }

    public function test_the_rare_header_breaks_at_spaces_and_keeps_a_floor(): void
    {
        $rule = $this->rule('.adm-iss-rare-head');
        $this->assertMatchesRegularExpression('/overflow-wrap:\s*break-word/', $rule);
        $this->assertMatchesRegularExpression('/min-width:\s*\d/', $rule);
        $this->assertStringNotContainsString('anywhere', $rule);
    }

    public function test_the_head_rule_comes_after_the_cell_rule_so_that_it_wins(): void
    {
        $css = file_get_contents(resource_path('css/filament/rental/issuance-row.css'));
        $this->assertGreaterThan(strpos($css, '.adm-iss-rare {'), strpos($css, '.adm-iss-rare-head {'));
    }

    public function test_the_model_and_status_cells_may_wrap(): void
    {
        $css = file_get_contents(resource_path('css/filament/rental/issuance-row.css'));
        $this->assertSame(1, preg_match('/\.adm-iss-flow,\s*\.adm-iss-flow :where\(div, p\)\s*\{([^}]*)\}/', $css, $m));
        $this->assertMatchesRegularExpression('/white-space:\s*normal/', $m[1]);
    }

    public function test_a_real_request_carries_the_classes(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1]);
        RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tent->id, 'quantity' => 1,
            'date_from' => '2026-10-05', 'date_to' => '2026-10-07', 'billed_days' => 1, 'is_weekend' => false,
            'unit_price' => 1, 'total_price' => 1, 'status' => BookingStatus::Issued, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);

        $html = $this->get('/admin/booking-issuance?filters[status][value]=issued')->assertOk()->getContent();
        $this->assertSame(2, preg_match_all('/<th[^>]*adm-iss-rare-head/', $html), 'both rare headers');
        $this->assertGreaterThanOrEqual(2, preg_match_all('/<td[^>]*adm-iss-flow/', $html), 'model and status cells');
    }
}
