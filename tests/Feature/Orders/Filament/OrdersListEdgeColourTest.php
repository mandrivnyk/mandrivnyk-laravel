<?php

namespace Tests\Feature\Orders\Filament;

use Tests\TestCase;

/**
 * docs/tasks/P-241-the-orders-list-is-too-narrow.md (reopened 2026-10-12): the edge of the list paints nothing
 * when the pointer merely crosses it (reopened twice: a faint grey was still a stripe appearing). The
 * `col-resize` cursor is the whole signal; the panel's accent colour appears only while the edge is being pulled (`--pulled`, set by the script on pointer down).
 * Reads the published stylesheet, which is what the browser gets (M-19). That the edge is still found by the
 * cursor alone is the owner's eye.
 */
class OrdersListEdgeColourTest extends TestCase
{
    private function rule(string $selector): string
    {
        $css = file_get_contents(public_path('css/app/orders-order-card.css'));
        $this->assertSame(1, preg_match('/(?:^|\})\s*'.preg_quote($selector, '/').'\s*\{([^}]*)\}/m', $css, $m), "a rule for exactly `{$selector}`");

        return $m[1];
    }

    public function test_under_the_pointer_the_edge_paints_nothing(): void
    {
        $css = file_get_contents(public_path('css/app/orders-order-card.css'));

        // Any rule whose selector list mentions the edge together with :hover, grouped or not, dark or not.
        preg_match_all('/(?:^|\})\s*([^{}]*:hover[^{}]*)\{([^}]*)\}/m', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $selector, $body]) {
            if (! str_contains($selector, 'adm-ord-list-edge')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression(
                '/\b(background(-color|-image)?|border(-[a-z]+)*|outline(-[a-z]+)*|box-shadow|filter|opacity)\s*:/',
                $body,
                "the edge must not paint anything under the pointer ({$selector}); the cursor is the signal",
            );
        }
        $this->assertStringContainsString('cursor: col-resize', $this->rule('.adm-ord-list-edge'), 'the cursor is what tells the edge is there');
    }

    public function test_no_hover_rule_for_the_edge_exists_at_all(): void
    {
        $css = file_get_contents(public_path('css/app/orders-order-card.css'));

        $this->assertDoesNotMatchRegularExpression('/adm-ord-list-edge[^{}]*:hover/', $css);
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
