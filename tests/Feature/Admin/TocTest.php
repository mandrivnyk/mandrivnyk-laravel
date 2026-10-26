<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P-502: the contents of the long pages of the "Проєкт" group. The nav itself is built in the
 * browser from the headings that are actually drawn - that is the whole point, since half of the
 * Розробка screen does not exist while a card is open - so what it looks like is a browser test
 * (P-395). What a run WITHOUT a browser can still hold is the wiring: the mark the script looks
 * for, on every page of the group, and the script itself on the page. Without either, the nav is
 * silently absent and nothing else in the suite would notice.
 */
class TocTest extends TestCase
{
    use RefreshDatabase;

    /** the three pages of the group, by their address */
    private const PAGES = ['/admin/development', '/admin/how-it-is-built', '/admin/new-project-instruction'];

    private function owner(): User
    {
        return User::factory()->fullAccess()->create();
    }

    public function test_every_page_of_the_group_carries_the_mark_the_contents_are_built_from(): void
    {
        $owner = $this->owner();

        foreach (self::PAGES as $url) {
            $html = $this->actingAs($owner)->get($url)->assertOk()->getContent();

            $this->assertStringContainsString(
                'data-toc',
                $html,
                "P-502: {$url} has no data-toc, so the contents are not built there and nothing says so."
            );
        }
    }

    public function test_the_script_that_builds_them_is_on_the_page(): void
    {
        $html = $this->actingAs($this->owner())->get('/admin/development')->assertOk()->getContent();

        $this->assertStringContainsString(
            'admin-toc',
            $html,
            'P-502: the mark without the script is a nav that never appears.'
        );
    }

    public function test_the_script_reads_the_headings_rather_than_a_list_beside_them(): void
    {
        $js = (string) file_get_contents(resource_path('js/filament/admin-toc.js'));

        $this->assertStringContainsString('[data-toc] h2', $js);

        // a list of section names in the script would be the drift this is built to avoid
        foreach (['Канали назовні', 'Чекає на людину', 'Тести', 'Усі картки'] as $heading) {
            $this->assertStringNotContainsString(
                $heading,
                $js,
                'P-502: the script names a section. Half of that screen does not exist while a card is open, '
                .'so a written list is wrong in half the states - read the headings instead.'
            );
        }
    }
}
