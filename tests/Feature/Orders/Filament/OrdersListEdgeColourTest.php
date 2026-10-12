<?php

namespace Tests\Feature\Orders\Filament;

use Tests\TestCase;

/**
 * docs/tasks/P-241-the-orders-list-is-too-narrow.md (reopened 2026-10-12): the pulled edge of the list must not
 * light up when the pointer merely crosses it. Under the pointer it is a faint neutral grey; the panel's
 * accent colour appears only while the edge is being pulled (`--pulled`, set by the script on pointer down).
 * Reads the published stylesheet, which is what the browser gets (M-19). That the grey is faint enough, and
 * that the edge is easy to find at all, is the owner's eye.
 */
class OrdersListEdgeColourTest extends TestCase
{
    private function rule(string $selector): string
    {
        $css = file_get_contents(public_path('css/app/orders-order-card.css'));
        $this->assertSame(1, preg_match('/(?:^|\})\s*'.preg_quote($selector, '/').'\s*\{([^}]*)\}/m', $css, $m), "a rule for exactly `{$selector}`");

        return $m[1];
    }

    public function test_under_the_pointer_the_edge_is_neutral_grey_without_the_accent(): void
    {
        $hover = $this->rule('.adm-ord-list-edge:hover');
        $this->assertStringContainsString('var(--gray-200)', $hover);
        $this->assertStringNotContainsString('primary', $hover, 'the accent colour is not for the pointer passing over');

        $dark = $this->rule('.dark .adm-ord-list-edge:hover');
        $this->assertStringNotContainsString('primary', $dark);
        $this->assertStringContainsString('rgba(255, 255, 255', $dark, 'neutral in the dark theme too');
    }

    public function test_the_accent_is_kept_for_the_time_the_edge_is_pulled(): void
    {
        $this->assertStringContainsString('var(--primary-200)', $this->rule('.adm-ord-list-edge--pulled'));
        $this->assertStringContainsString('var(--primary-500)', $this->rule('.dark .adm-ord-list-edge--pulled'));
    }

    public function test_no_rule_gives_the_hover_the_accent_by_a_shared_selector(): void
    {
        $css = file_get_contents(public_path('css/app/orders-order-card.css'));

        $this->assertDoesNotMatchRegularExpression('/\.adm-ord-list-edge:hover\s*,/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.adm-ord-list-edge:hover\s*,\s*\.adm-ord-list-edge--pulled/', $css);
        $this->assertSame(md5_file(resource_path('css/filament/orders/order-card.css')), md5_file(public_path('css/app/orders-order-card.css')), 'M-19: the published copy is current');
    }
}
