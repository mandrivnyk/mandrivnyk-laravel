<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-150-hint-once.md: the blocks of the order form are one width.
 *
 * Border of the proof: a test sees the class a block carries and the number in
 * the stylesheet source, not the pixels the browser lays out.
 */
class OrderFormWidthTest extends TestCase
{
    use RefreshDatabase;

    private const BLOCKS = ['Клієнт', 'Позиції', 'Застава', 'Статус'];

    private function width(string $selector): string
    {
        preg_match('/'.preg_quote($selector, '/').'\s*\{[^}]*?max-width:\s*([^;]+);/s', file_get_contents(resource_path('css/filament/orders/order-form.css')), $m);

        return $m[1] ?? 'none';
    }

    /** @return array<string, string> block heading => class of its section */
    private function classes(string $html): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xp = new DOMXPath($dom);
        $out = [];
        foreach (self::BLOCKS as $heading) {
            $h = $xp->query('//h2[normalize-space()="'.$heading.'"]/ancestor::div[contains(@class,"fi-sc-section")][1]');
            $this->assertSame(1, $h->length, "block {$heading} is on the page");
            $out[$heading] = $h->item(0)->getAttribute('class');
        }

        return $out;
    }

    public function test_the_blocks_of_the_create_form_carry_one_width(): void
    {
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());

        $widths = [];
        foreach ($this->classes($this->get(OrderResource::getUrl('create'))->assertOk()->getContent()) as $heading => $class) {
            $rule = str_contains($class, 'adm-ord-lines') ? '.adm-ord-lines' : (str_contains($class, 'adm-ord-block') ? '.adm-ord-block' : null);
            $this->assertNotNull($rule, "block {$heading} carries a width class");
            $widths[$heading] = $this->width($rule);
        }

        $this->assertSame(['48rem'], array_values(array_unique($widths)));
    }

    public function test_the_two_width_rules_are_the_same_number(): void
    {
        $this->assertSame($this->width('.adm-ord-lines'), $this->width('.adm-ord-block'));
        $this->assertSame('48rem', $this->width('.adm-ord-block'));
    }

    public function test_fields_inside_the_blocks_keep_their_places(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $html = $this->get(OrderResource::getUrl('create'))->assertOk()->getContent();

        $at = fn (string $needle): int => (int) strpos($html, $needle);
        foreach ([['Клієнт', 'form.client_id'], ['Позиції', 'form.shared_from'], ['Застава', 'form.deposit_custom'], ['Статус', 'form.status']] as [$block, $field]) {
            $this->assertGreaterThan(0, $at($field), "{$block}: {$field} is on the page");
        }
        // the order of the blocks and of the fields in a line is not changed
        $this->assertLessThan($at('id="form.pozicii'), $at('id="form.klient'));
        $this->assertLessThan($at('id="form.zastava'), $at('id="form.pozicii'));
        $this->assertLessThan($at('id="form.status'), $at('id="form.zastava'));
        $this->assertLessThan($at('.quantity"'), $at('.product_id"'));
        // product and quantity stay in one row of four columns, the product over three of them
        $this->assertStringContainsString('--cols-sm: repeat(4, minmax(0, 1fr))', $html);
        $this->assertMatchesRegularExpression('/product_id" class="fi-grid-col[^"]*"\s*style="[^"]*span 3/', $html);
    }
}
