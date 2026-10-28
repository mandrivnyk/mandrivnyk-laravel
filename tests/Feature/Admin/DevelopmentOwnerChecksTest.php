<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Development;
use App\Models\User;
use App\Support\Docs\OwnerCheckList;
use App\Support\Docs\TaskCorpus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-231-owner-checks-are-a-list-not-a-route.md. The grouping is OwnerCheckList::group();
 * the screen is compared with that call and with the headings of the file it writes
 * (OwnerCheckList::render), never with a list rewritten here. Because such a comparison stays
 * green when the grouping changes on both sides, one test also pins the grouping of the invented
 * fixture below: that is the one that goes red when the grouping is broken.
 *
 * Fixture (tests/Fixtures/Docs/valid, copied and edited): A-02 and A-03 and A-04 in review,
 * A-01 stays done. A-02 names two screens, A-03 none, A-04 says nothing to look at.
 */
class DevelopmentOwnerChecksTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/dev-owner-'.bin2hex(random_bytes(6));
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

    private function review(string $file, string $check): void
    {
        $path = $this->dir.'/'.$file;
        $text = str_replace(['Статус:       todo', 'Статус:       done'], 'Статус:       review', file_get_contents($path));
        file_put_contents($path, rtrim($text)."\n\n".$check);
    }

    private function cardsInReview(): void
    {
        $this->review('A-02-second.md', "## Перевірка власником\n\n**Де:** `/admin/orders/1711` та `/admin/customers`.\n\n**Що:** чи видно **кнопку** «Видати».\n");
        $this->review('A-03-third.md', "## Перевірка власником\n\n**Де:** у листі клієнта.\n\n**Що:** чи лист читається.\n");
        $this->review('A-04-fourth.md', "## Перевірка власником\n\n**Де:** Дивитися нічого.\n\n**Що:** нічого.\n");
    }

    private function html(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())
            ->get('/admin/development')->assertOk()->getContent();
    }

    private function block(string $html): string
    {
        $this->assertSame(1, preg_match('#<section class="dev-standing-owner-checks">.*?</section>#s', $html, $m), 'the owner-check block is not on the page');

        return $m[0];
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));
    }

    public function test_the_screen_shows_the_groups_of_owner_check_list_group_in_its_order(): void
    {
        $this->cardsInReview();
        $block = $this->block($this->html());
        $expected = OwnerCheckList::group(TaskCorpus::load($this->dir));

        preg_match_all('#<h3[^>]*data-owner-group="([^"]*)"[^>]*>.*?<span class="dev-muted">(\d+)</span>#s', $block, $m, PREG_SET_ORDER);
        $shown = array_map(fn ($x) => [html_entity_decode($x[1]), (int) $x[2]], $m);
        $this->assertSame(
            array_map(fn ($g) => [$g['key'], count($g['cards'])], $expected['groups']),
            $shown,
        );

        $parts = preg_split('#(?=<h3[^>]*data-owner-group=)#', $block);
        array_shift($parts);
        foreach ($expected['groups'] as $i => $g) {
            preg_match_all('#data-owner-card="([^"]+)"#', $parts[$i], $ids);
            $this->assertSame(array_map(fn ($c) => $c->id, $g['cards']), $ids[1], "cards of {$g['key']}");
        }
    }

    public function test_the_screen_agrees_with_the_headings_of_the_file(): void
    {
        $this->cardsInReview();
        $file = (new OwnerCheckList)->render(TaskCorpus::load($this->dir));
        preg_match_all('/^## (.+) \((\d+)\)$/mu', $file, $f, PREG_SET_ORDER);
        $fromFile = array_map(fn ($x) => [$x[1], (int) $x[2]], $f);

        preg_match_all('#data-owner-group="([^"]*)".*?<span class="dev-muted">(\d+)</span>#s', $this->block($this->html()), $m, PREG_SET_ORDER);
        $this->assertSame($fromFile, array_map(fn ($x) => [html_entity_decode($x[1]), (int) $x[2]], $m));
    }

    /** The one that goes red when the grouping is broken: the fixture is invented, so this is not a copy of the real list. */
    public function test_the_grouping_of_the_fixture_is_pinned(): void
    {
        $this->cardsInReview();
        preg_match_all('#data-owner-group="([^"]*)".*?<span class="dev-muted">(\d+)</span>#s', $this->block($this->html()), $m, PREG_SET_ORDER);

        $this->assertSame(
            [['/admin/customers', 1], ['/admin/orders', 1], [OwnerCheckList::NOTHING, 1], [OwnerCheckList::OTHER, 1]],
            array_map(fn ($x) => [html_entity_decode($x[1]), (int) $x[2]], $m),
        );
    }

    public function test_a_screen_group_links_to_that_screen_and_the_others_do_not(): void
    {
        $this->cardsInReview();
        $block = $this->block($this->html());

        $this->assertStringContainsString('href="'.url('/admin/orders').'" target="_blank" rel="noopener" data-owner-screen', $block);
        $this->assertStringContainsString('href="'.url('/admin/customers').'" target="_blank"', $block);
        $this->assertSame(2, substr_count($block, 'data-owner-screen'));

        $parts = preg_split('#(?=<h3[^>]*data-owner-group=)#', $block);
        foreach ($parts as $part) {
            if (str_contains($part, 'data-owner-group="'.OwnerCheckList::OTHER.'"') || str_contains($part, 'data-owner-group="'.OwnerCheckList::NOTHING.'"')) {
                $this->assertStringNotContainsString('target="_blank"', $part, 'a group with no address gets no link');
                $this->assertStringNotContainsString('data-owner-screen', $part);
            }
        }
    }

    public function test_where_and_what_are_shown_word_for_word_and_the_card_still_links(): void
    {
        $this->cardsInReview();
        $block = $this->block($this->html());
        $text = $this->text($block);

        $this->assertStringContainsString('Де: /admin/orders/1711 та /admin/customers.', $text);
        $this->assertStringContainsString('Що: чи видно кнопку «Видати».', $text);
        $this->assertStringContainsString('Де: у листі клієнта. Що: чи лист читається.', $text);
        $this->assertStringContainsString('Перевірки власника за місцем', $text);
        $this->assertStringContainsString('href="'.Development::getUrl(['card' => 'A-02']).'"', $block);
        $this->assertSame(2, substr_count($block, 'data-owner-card="A-02"'), 'a card naming two screens stands in both');
    }

    public function test_with_nothing_in_review_the_block_says_so_in_words(): void
    {
        $text = $this->text($this->block($this->html()));

        $this->assertStringContainsString('Карток у review немає, перевіряти нічого.', $text);
    }

    public function test_the_screen_writes_nothing_and_asks_the_database_for_no_more(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->html();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $this->html();
        $before = $count();
        $this->cardsInReview();
        $filesBefore = array_map('md5_file', glob($this->dir.'/*'));
        $after = $count();

        fwrite(STDERR, "\nP-231 queries: empty={$before} with-checks={$after}\n");
        $this->assertSame($before, $after);
        $this->assertSame($filesBefore, array_map('md5_file', glob($this->dir.'/*')));
        $this->assertFileDoesNotExist($this->dir.'/'.OwnerCheckList::FILE);
    }
}
