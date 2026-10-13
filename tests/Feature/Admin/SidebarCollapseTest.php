<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-268: the sidebar hides on a wide screen by Filament's own button. The test reads
 * the panel and the rendered page over real HTTP; what the screen looks like it cannot say.
 */
class SidebarCollapseTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_panel_has_the_full_collapse_switched_on_and_the_icon_strip_off(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($panel->isSidebarFullyCollapsibleOnDesktop());
        $this->assertFalse($panel->isSidebarCollapsibleOnDesktop());
    }

    public function test_the_rendered_page_carries_the_desktop_collapse_button(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $response = $this->get('/admin');

        $response->assertOk();
        $response->assertSee('fi-body-has-sidebar-fully-collapsible-on-desktop', false);
        $response->assertSee('fi-topbar-collapse-sidebar-btn-ctn', false);
        $response->assertSee('fi-topbar-close-collapse-sidebar-btn', false);
    }
}
