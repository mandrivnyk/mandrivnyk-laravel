<?php

namespace Tests\Feature\Rental;

use Tests\TestCase;

/**
 * P-420: the issuance table scrolls (Filament's own `.fi-ta-content-ctn { overflow-x: auto }`), and the
 * scrollbar must SHOW it. Reads our own CSS, as IssuanceHeaderFloorTest does: whether the strip really
 * appears on 1280 px is measured in a browser (tools/screen-tour.sh), not here. Three things are guarded:
 * the strip has a height (without it an overlay scrollbar stays invisible), the rule is scoped to this
 * table only (never the bare container, which every list of the panel shares), and no standard
 * `scrollbar-width`/`scrollbar-color` sits on it, because Chrome then ignores the webkit pseudo-elements.
 */
class IssuanceScrollSignTest extends TestCase
{
    private const SCOPE = '.fi-ta-content-ctn:has(.adm-iss-rare-head)';

    private function css(): string
    {
        return file_get_contents(resource_path('css/filament/rental/issuance-row.css'));
    }

    private function rule(string $selector): string
    {
        $this->assertSame(1, preg_match('/(?:^|\})\s*'.preg_quote($selector, '/').'\s*\{([^}]*)\}/m', $this->css(), $m), "rule {$selector} exists");

        return $m[1];
    }

    public function test_the_scrollbar_of_this_table_has_a_strip_that_is_always_drawn(): void
    {
        $this->assertMatchesRegularExpression('/height:\s*\d+px/', $this->rule(self::SCOPE.'::-webkit-scrollbar'));
        $this->assertMatchesRegularExpression('/background:\s*#/', $this->rule(self::SCOPE.'::-webkit-scrollbar-track'));
        $this->assertMatchesRegularExpression('/background:\s*#/', $this->rule(self::SCOPE.'::-webkit-scrollbar-thumb'));
    }

    public function test_no_scrollbar_rule_reaches_a_container_of_another_list(): void
    {
        preg_match_all('/([^{}]*scrollbar[^{}]*)\{/', preg_replace('#/\*.*?\*/#s', '', $this->css()), $m);
        $selectors = array_map('trim', $m[1]);
        $this->assertNotEmpty($selectors);
        foreach ($selectors as $selector) {
            $this->assertStringStartsWith(self::SCOPE, preg_replace('/^\.dark\s+/', '', $selector), 'every scrollbar rule is scoped to the issuance table');
        }
    }

    public function test_the_standard_scrollbar_properties_are_not_used_for_it(): void
    {
        $this->assertDoesNotMatchRegularExpression('/\bscrollbar-(width|color)\s*:/', preg_replace('#/\*.*?\*/#s', '', $this->css()));
    }

    public function test_the_marker_the_scope_relies_on_reaches_the_real_page(): void
    {
        $this->assertStringContainsString('adm-iss-rare-head', file_get_contents(app_path('Modules/Rental/Filament/Resources/Bookings/BookingIssuanceResource.php')));
    }
}
