<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Development;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Livewire;
use ReflectionProperty;
use Tests\TestCase;

/**
 * docs/tasks/P-181-development-sections-fold.md. Fixture milestones: A-01 "процес",
 * A-02 and A-03 "прокат", A-04 "магазин". The state of the folds is the `open` list in
 * the address; a folded section keeps its heading and its count and draws no rows.
 */
class DevelopmentFoldTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-fold-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(__DIR__.'/../../Fixtures/Docs/valid/*.md') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
        config(['development.tasks_dir' => $this->dir, 'development.dates_file' => $this->dir.'/DATES.tsv']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    private function open(string $query = ''): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())
            ->get('/admin/development'.$query)->assertOk()->getContent();
    }

    private function rowsOf(string $html, string $key): bool
    {
        return str_contains($html, 'data-section-rows="'.$key.'"');
    }

    public function test_the_default_is_folded_and_named_in_the_code(): void
    {
        $this->assertFalse(Development::SECTIONS_OPEN_BY_DEFAULT);

        $html = $this->open();
        foreach (['процес', 'прокат', 'магазин'] as $key) {
            $this->assertFalse($this->rowsOf($html, $key), "{$key} must start folded");
        }
        $this->assertStringNotContainsString('Base card', explode('Усі картки', $html)[1]);
    }

    public function test_a_folded_section_keeps_its_heading_and_its_count(): void
    {
        $html = $this->open();

        $this->assertMatchesRegularExpression('/data-section="прокат">\s*<button[^>]*aria-expanded="false"[^>]*>прокат <span class="dev-muted">2<\/span>/u', $html);
        $this->assertMatchesRegularExpression('/data-section="процес">\s*<button[^>]*aria-expanded="false"[^>]*>процес <span class="dev-muted">1<\/span>/u', $html);
        $this->assertStringContainsString("wire:click=\"toggleSection('прокат')\"", $html);
    }

    public function test_the_heading_folds_and_unfolds_its_section(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $page = Livewire::test(Development::class);

        $page->assertSet('open', [])->call('toggleSection', 'процес')->assertSet('open', ['процес']);
        $page->assertSeeHtml('data-section-rows="процес"')->assertDontSeeHtml('data-section-rows="прокат"');
        $page->call('toggleSection', 'прокат')->assertSeeHtml('data-section-rows="прокат"');
        $page->call('toggleSection', 'процес')->assertSet('open', ['прокат'])->assertDontSeeHtml('data-section-rows="процес"');
    }

    public function test_the_open_milestone_lives_in_the_address_and_the_link_reproduces_the_view(): void
    {
        $url = (new ReflectionProperty(Development::class, 'open'))->getAttributes(Url::class)[0]->newInstance();
        $this->assertSame('open', $url->as);

        $html = $this->open('?open[]=прокат');
        $this->assertTrue($this->rowsOf($html, 'прокат'));
        $this->assertStringContainsString('A-03', $html);
        $this->assertFalse($this->rowsOf($html, 'процес'));
        $this->assertFalse($this->rowsOf($html, 'магазин'));
        $this->assertStringContainsString('aria-expanded="true"', $html);

        $both = $this->open('?open[]=прокат&open[]=магазин');
        $this->assertTrue($this->rowsOf($both, 'прокат') && $this->rowsOf($both, 'магазин'));
        $this->assertFalse($this->rowsOf($both, 'процес'));
    }

    /** The main test of the card: a search must never meet a folded section holding the match. */
    public function test_a_search_opens_the_folded_sections_that_hold_a_match(): void
    {
        $html = $this->open('?q=third');
        $this->assertTrue($this->rowsOf($html, 'прокат'), 'the match lies in a folded section and is hidden');
        $this->assertStringContainsString('A-03', $html);
        $this->assertFalse($this->rowsOf($html, 'процес'), 'a section with no match is not drawn at all');

        $this->actingAs(User::factory()->fullAccess()->create());
        Livewire::test(Development::class)->assertDontSeeHtml('data-section-rows="прокат"')
            ->set('search', 'third')->assertSeeHtml('data-section-rows="прокат"')->assertSee('A-03')
            ->set('search', '')->assertDontSeeHtml('data-section-rows="прокат"');
    }

    public function test_a_kind_or_status_filter_opens_the_sections_with_matches(): void
    {
        $html = $this->open('?status=done');
        $this->assertStringContainsString('Показано карток: 2 із 4', $html);
        $shown = 0;
        foreach (['процес', 'прокат', 'магазин'] as $key) {
            $shown += $this->rowsOf($html, $key) ? 1 : 0;
        }
        $this->assertGreaterThan(0, $shown);

        $this->actingAs(User::factory()->fullAccess()->create());
        $page = Livewire::test(Development::class)->set('kind', 'функція');
        $this->assertStringContainsString('<table', $page->html());
        $this->assertStringContainsString('data-section-rows', $page->html());
    }

    public function test_a_filter_wins_over_the_address_that_names_other_sections(): void
    {
        $html = $this->open('?q=third&open[]=магазин');

        $this->assertTrue($this->rowsOf($html, 'прокат'));
        $this->assertStringContainsString('A-03', $html);
    }

    public function test_the_way_back_from_an_open_card_opens_its_milestone(): void
    {
        $html = $this->open('?card=A-03');
        $this->assertStringContainsString('href="'.e(Development::getUrl(['open' => ['прокат']])).'"', $html);
        $this->assertStringContainsString('open%5B0%5D=%D0%BF%D1%80%D0%BE%D0%BA%D0%B0%D1%82', Development::getUrl(['open' => ['прокат']]));

        $back = $this->open('?open[0]=прокат');
        $this->assertTrue($this->rowsOf($back, 'прокат'));
        $this->assertStringContainsString('A-03', $back);
    }

    public function test_the_section_that_waits_for_a_person_is_never_folded(): void
    {
        $html = $this->open();

        $this->assertStringContainsString('Чекає на людину', $html);
        $this->assertStringContainsString('На погляд власника (review)', $html);
        $this->assertStringNotContainsString('data-section="Чекає', $html);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*>\s*Чекає на людину/u', $html);
    }

    public function test_the_empty_milestone_has_a_token_for_the_address(): void
    {
        $this->assertSame('~', Development::sectionKey(''));
        $this->assertSame('процес', Development::sectionKey('процес'));
    }

    public function test_folding_does_not_change_the_number_of_queries(): void
    {
        $count = function (string $query): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->open($query);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $this->open();
        $folded = $count('');
        $unfolded = $count('?open[]=процес&open[]=прокат&open[]=магазин');

        fwrite(STDERR, "\nP-181 queries: folded={$folded} unfolded={$unfolded}\n");
        $this->assertSame($folded, $unfolded);
    }
}
