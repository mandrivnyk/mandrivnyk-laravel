<?php

namespace Tests\Feature\Content;

use App\Access\Actions\CreateRole;
use App\Access\Journal\JournalRegistry;
use App\Access\Power;
use App\Models\User;
use App\Modules\Content\Filament\Resources\StaticPages\Pages\EditStaticPage;
use App\Modules\Content\Filament\Resources\StaticPages\Pages\ListStaticPages;
use App\Modules\Content\Filament\Resources\StaticPages\StaticPageResource;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Content\Models\StaticPageEvent;
use App\Modules\Content\Models\StaticPageTranslation;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * docs/tasks/P-550: the texts of the site's pages are edited in the admin.
 *
 * What the tests hold: ten pages are listed and each opens; the two languages are saved apart; the HTML stays what was typed,
 * byte for byte; an address cannot be moved; a page with no Russian text does not get one; a save that changes nothing leaves
 * no mark and no line; a change leaves both, and the line names fields, never a text; the storefront shows the new text.
 */
class StaticPagesScreenTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));
    }

    /** A fragment with what the card names: a table and links, plus the things an editor would "tidy". */
    private const HTML = "<table class=\"t\">\r\n<tr><td>Застава</td><td><a href=\"/ru/kontakt/?a=1&amp;b=2\" target=_blank>тут</a></td></tr>\r\n</table>\r\n<p>Ñandu &amp; Nandu <br> <b>  як є  </b></p>\n<!-- ✓ -->  \n";

    private function admin(): User
    {
        return User::factory()->fullAccess()->create(['name' => 'Власниця Олена']);
    }

    private function page(string $uk, ?string $ru, string $content = '<p>старий</p>', bool $published = true, int $sort = 0): StaticPage
    {
        $page = StaticPage::create(['is_published' => $published, 'sort' => $sort, 'legacy_id' => 100 + $sort]);
        $page->translations()->create(['locale' => 'uk', 'slug' => $uk, 'name' => 'Сторінка '.$uk, 'title' => 'SEO '.$uk, 'description' => 'Опис '.$uk, 'content' => $content, 'legacy_id' => 200 + $sort]);
        if ($ru !== null) {
            $page->translations()->create(['locale' => 'ru', 'slug' => $ru, 'name' => 'Страница '.$ru, 'title' => 'SEO '.$ru, 'description' => null, 'content' => $content, 'legacy_id' => 300 + $sort]);
        }

        return $page;
    }

    /** Ten pages, as the legacy has: nine in two languages, one in Ukrainian only. */
    private function tenPages(): void
    {
        foreach (range(1, 9) as $i) {
            $this->page("storinka-{$i}/", "stranitsa-{$i}/", sort: $i);
        }
        $this->page('privacy-policy/', null, sort: 10);
    }

    private function edit(StaticPage $page, ?User $as = null)
    {
        return Livewire::actingAs($as ?? $this->admin())->test(EditStaticPage::class, ['record' => $page->getRouteKey()]);
    }

    public function test_ten_pages_are_listed_and_each_one_opens_over_http(): void
    {
        $this->tenPages();
        $admin = $this->admin();

        $list = $this->actingAs($admin)->get(StaticPageResource::getUrl('index'))->assertOk();
        foreach (range(1, 9) as $i) {
            $list->assertSee("storinka-{$i}/");
        }
        $list->assertSee('privacy-policy/');
        Livewire::actingAs($admin)->test(ListStaticPages::class)->assertCountTableRecords(10);

        foreach (StaticPage::all() as $page) {
            $this->actingAs($admin)->get(StaticPageResource::getUrl('edit', ['record' => $page]))->assertOk();
        }
    }

    public function test_the_two_languages_are_saved_apart(): void
    {
        $page = $this->page('pravila/', 'pravila-ru/');

        $this->edit($page)
            ->fillForm(['uk' => ['name' => 'Правила', 'title' => 'Правила SEO', 'description' => 'Опис укр', 'content' => '<p>Новий укр</p>']])
            ->call('save')->assertHasNoFormErrors();

        $uk = $page->translations()->where('locale', 'uk')->first();
        $ru = $page->translations()->where('locale', 'ru')->first();
        $this->assertSame(['Правила', 'Правила SEO', 'Опис укр', '<p>Новий укр</p>'], [$uk->name, $uk->title, $uk->description, $uk->content]);
        $this->assertSame(['Страница pravila-ru/', '<p>старий</p>'], [$ru->name, $ru->content], 'the Russian text did not move');

        $this->edit($page)->fillForm(['ru' => ['content' => '<p>Новый рус</p>', 'description' => 'Описание']])->call('save')->assertHasNoFormErrors();

        $this->assertSame('<p>Новый рус</p>', $page->translations()->where('locale', 'ru')->value('content'));
        $this->assertSame('<p>Новий укр</p>', $page->translations()->where('locale', 'uk')->value('content'), 'and the Ukrainian one did not');
    }

    public function test_the_html_is_stored_byte_for_byte_as_typed(): void
    {
        $page = $this->page('pravila/', 'pravila-ru/');

        $this->edit($page)->fillForm(['uk' => ['content' => self::HTML]])->call('save')->assertHasNoFormErrors();

        $stored = DB::table('static_page_translations')->where('static_page_id', $page->id)->where('locale', 'uk')->value('content');
        $this->assertSame(self::HTML, $stored);
        $this->assertSame(bin2hex(self::HTML), bin2hex($stored), 'the bytes, not the look of them');
        $this->assertSame(DB::selectOne('SELECT MD5(?) AS m', [self::HTML])->m, DB::selectOne('SELECT MD5(content) AS m FROM static_page_translations WHERE static_page_id = ? AND locale = ?', [$page->id, 'uk'])->m, 'the database computes the same MD5');
    }

    public function test_a_save_that_only_differs_in_line_breaks_is_not_a_change(): void
    {
        // A browser turns CRLF of a textarea into LF; the legacy texts are full of CRLF. Touching the description
        // must not rewrite the bytes of the content, and a page nobody changed must not become ours.
        $page = $this->page('pravila/', 'pravila-ru/', "<p>a</p>\r\n<p>b</p>\r\n");

        $this->edit($page)->fillForm(['uk' => ['content' => "<p>a</p>\n<p>b</p>\n"]])->call('save');
        $this->assertSame("<p>a</p>\r\n<p>b</p>\r\n", $page->translations()->where('locale', 'uk')->value('content'));
        $this->assertNull($page->fresh()->ours_since);
        $this->assertSame(0, StaticPageEvent::count());

        $this->edit($page)->fillForm(['uk' => ['content' => "<p>a</p>\n<p>b</p>\n", 'description' => 'Інший опис']])->call('save');
        $this->assertSame("<p>a</p>\r\n<p>b</p>\r\n", $page->translations()->where('locale', 'uk')->value('content'), 'the untouched content kept its CRLF');
        $this->assertSame('Інший опис', $page->translations()->where('locale', 'uk')->value('description'));
    }

    public function test_the_address_of_a_language_is_shown_and_cannot_be_moved(): void
    {
        $page = $this->page('pravila/', 'pravila-ru/');
        $admin = $this->admin();

        $this->actingAs($admin)->get(StaticPageResource::getUrl('edit', ['record' => $page]))->assertOk()->assertSee('pravila/')->assertSee('pravila-ru/');

        $this->assertArrayNotHasKey('slug', $this->edit($page, $admin)->get('data.uk'), 'the address is not in the form state at all');
        $this->edit($page, $admin)->set('data.uk.slug', 'hacked/')->set('data.ru.slug', 'hacked-ru/')->set('data.uk.name', 'Нова назва')->call('save');

        $this->assertSame(['pravila/', 'pravila-ru/'], $page->translations()->orderBy('locale', 'desc')->pluck('slug')->all());
        $this->assertSame('Нова назва', $page->translations()->where('locale', 'uk')->value('name'));
    }

    public function test_a_page_with_no_russian_text_gets_none(): void
    {
        $page = $this->page('privacy-policy/', null);

        $component = $this->edit($page);
        $component->fillForm(['uk' => ['content' => '<p>нова політика</p>']])->set('data.ru', ['name' => 'Выдумка', 'content' => 'x', 'title' => '', 'description' => ''])->call('save');

        $this->assertSame(1, StaticPageTranslation::where('static_page_id', $page->id)->count());
        $this->assertSame('<p>нова політика</p>', StaticPageTranslation::where('static_page_id', $page->id)->value('content'));
        $this->actingAs($this->admin())->get(StaticPageResource::getUrl('edit', ['record' => $page]))->assertOk()->assertSee('Перекладу цією мовою немає');
    }

    public function test_publication_is_a_flag_and_is_saved(): void
    {
        $page = $this->page('pravila/', 'pravila-ru/', published: true);

        $this->edit($page)->fillForm(['is_published' => false])->call('save');

        $this->assertFalse($page->fresh()->is_published);
        $this->assertNotNull($page->fresh()->ours_since);
        $this->get($this->at('/pravila/'))->assertNotFound();
    }

    /**
     * P-597: which pages stand in the strip above the header and in the footer's column is the owner's to set, here,
     * with no file to edit. ONE switch for both places - the two show the same set by design (P-584), and a second
     * switch is how two lists of one thing begin.
     */
    public function test_the_strip_is_a_flag_on_the_page_and_is_saved(): void
    {
        $page = $this->page('dostavka/', 'dostavka-ru/', published: true);
        // `fresh()`: the column has a default in the database, and a model that was never told about it holds null.
        $this->assertFalse($page->fresh()->in_info_strip, 'a page is out of the strip until somebody puts it in');

        $this->edit($page)->fillForm(['in_info_strip' => true])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($page->fresh()->in_info_strip);

        // And the storefront has it - in the strip AND in the footer, on the next page view.
        // P-619: the strip stands on every page that wears the storefront's header; the home is SOLAR now.
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        preg_match('~<nav class="info-strip".*?</nav>~s', $html, $strip);
        preg_match('~<footer>.*?</footer>~s', $html, $footer);
        $this->assertStringContainsString('/dostavka/', $strip[0]);
        $this->assertStringContainsString('/dostavka/', $footer[0]);

        // The journal says what the owner did, under a word of its own - not «публікація», which would be a false
        // record: the page's own address answers either way.
        $this->assertStringContainsString(
            'смужка інфо-лінків',
            (string) StaticPageEvent::query()->where('static_page_id', $page->id)->latest('id')->value('note'),
        );

        $this->edit($page)->fillForm(['in_info_strip' => false])->call('save');
        $this->assertStringNotContainsString('/dostavka/', $this->get($this->at('/favourites/'))->getContent());
        // The page itself still answers: the strip is a SET, not a publication state.
        $this->get($this->at('/dostavka/'))->assertOk();
    }

    /** The list says which pages are in the strip, and the owner drags that list to order them. */
    public function test_the_list_shows_the_flag_and_can_be_reordered(): void
    {
        // Distinct `sort`s: the helper derives `legacy_id` from it, and two pages of the same sort collide.
        $inStrip = $this->page('kontakti/', 'contact/', published: true, sort: 5);
        $inStrip->update(['in_info_strip' => true]);
        $outside = $this->page('arkhiv/', null, published: true, sort: 6);

        $page = Livewire::actingAs($this->admin())->test(ListStaticPages::class);
        $table = $page->instance()->getTable();
        $cell = fn (StaticPage $record) => $table->getColumn('in_info_strip')->record($page->instance()->getTableRecords()->firstWhere('id', $record->id));

        $this->assertTrue((bool) $cell($inStrip)->getState());
        $this->assertFalse((bool) $cell($outside)->getState());
        // The order of the strip is the order of THIS list, so the list is what he drags - `sort` is the column.
        $this->assertSame('sort', $table->getReorderColumn());
    }

    public function test_a_save_that_changes_nothing_leaves_no_mark_and_no_line(): void
    {
        $page = $this->page('pravila/', 'pravila-ru/');

        $this->edit($page)->call('save')->assertHasNoFormErrors();

        $this->assertNull($page->fresh()->ours_since);
        $this->assertSame(0, StaticPageEvent::count());
    }

    public function test_a_change_makes_the_page_ours_and_the_journal_says_who_and_when_without_the_text(): void
    {
        $page = $this->page('pravila/', 'pravila-ru/');
        $admin = $this->admin();
        $this->travelTo('2026-10-29 10:15:00');

        $this->edit($page, $admin)->fillForm(['uk' => ['content' => '<p>СЕКРЕТНИЙ-МАРКЕР-ТЕКСТУ</p>', 'description' => 'Інший'], 'ru' => ['title' => 'Другой']])->call('save');

        $page = $page->fresh();
        $this->assertSame('2026-10-29 10:15:00', $page->ours_since->format('Y-m-d H:i:s'));
        $event = StaticPageEvent::sole();
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame($page->id, $event->static_page_id);
        $this->assertSame('2026-10-29 10:15:00', $event->occurred_at->format('Y-m-d H:i:s'));
        $this->assertSame('Сторінку «Сторінка pravila/» змінено — українська: опис, вміст; російська: SEO-заголовок', $event->note);

        $all = json_encode(DB::table('static_page_events')->get(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('СЕКРЕТНИЙ-МАРКЕР-ТЕКСТУ', $all, 'a text of a page is never in the journal');
        $this->assertStringNotContainsString('Інший', $all);

        // The second edit moves nothing of the mark, and adds a line.
        $this->travelTo('2026-10-30 09:00:00');
        $this->edit($page, $admin)->fillForm(['is_published' => false])->call('save');
        $this->assertSame('2026-10-29 10:15:00', $page->fresh()->ours_since->format('Y-m-d H:i:s'));
        $this->assertSame(2, StaticPageEvent::count());
        $this->assertSame('Сторінку «Сторінка pravila/» змінено — публікація', StaticPageEvent::latest('id')->value('note'));
        $this->travelBack();
    }

    public function test_the_journal_screen_has_the_tab_and_the_list_says_when_and_by_whom(): void
    {
        $page = $this->page('pravila/', 'pravila-ru/');
        $admin = $this->admin();
        $this->edit($page, $admin)->fillForm(['uk' => ['name' => 'Правила прокату']])->call('save');

        $this->assertNotNull(JournalRegistry::find('pages'));
        $this->assertSame('Сторінки', JournalRegistry::find('pages')->tab());
        $entry = JournalRegistry::find('pages')->entries([StaticPageEvent::sole()->id])[StaticPageEvent::sole()->id];
        $this->assertSame('Власниця Олена', $entry->actor);
        $this->assertSame(StaticPageResource::getUrl('edit', ['record' => $page]), $entry->url);

        $this->actingAs($admin)->get(StaticPageResource::getUrl('index'))->assertOk()->assertSee('Власниця Олена');
        $this->assertStringContainsString('Власниця Олена', StaticPageResource::lastEdit($page));
    }

    public function test_only_the_setup_power_opens_the_screen(): void
    {
        $page = $this->page('pravila/', 'pravila-ru/');
        $setup = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Наладчик', [Power::Setup->value])->code]);
        $manager = User::factory()->staff()->create(['role' => (new CreateRole)(null, 'Менеджер', [Power::Orders->value, Power::Clients->value, Power::Rental->value, Power::Deposits->value, Power::Fleet->value])->code]);
        $bare = User::factory()->staff()->create();

        $this->actingAs($setup)->get(StaticPageResource::getUrl('index'))->assertOk();
        $this->actingAs($setup)->get(StaticPageResource::getUrl('edit', ['record' => $page]))->assertOk();

        foreach ([$manager, $bare] as $who) {
            $this->actingAs($who)->get(StaticPageResource::getUrl('index'))->assertForbidden();
            $this->actingAs($who)->get(StaticPageResource::getUrl('edit', ['record' => $page]))->assertForbidden();
        }
    }

    public function test_the_storefront_shows_the_changed_text_of_the_rules_page(): void
    {
        $page = $this->page('pravila-prokatu-ta-kompensatsya/', 'pravila-prokata-i-kompensatsiya/');
        $this->get($this->at('/pravila-prokatu-ta-kompensatsya/'))->assertOk()->assertSee('старий', false);

        $this->edit($page)->fillForm([
            'uk' => ['name' => 'Правила прокату', 'content' => self::HTML],
            'ru' => ['content' => '<p>Новые правила</p>'],
        ])->call('save')->assertHasNoFormErrors();

        $uk = $this->get($this->at('/pravila-prokatu-ta-kompensatsya/'))->assertOk()->assertSee('<h1>Правила прокату</h1>', false);
        $this->assertStringContainsString(self::HTML, $uk->getContent(), 'the markup reaches the page as stored: the table, the link, the entities');
        $uk->assertDontSee('старий', false);
        $this->get($this->at('/ru/pravila-prokata-i-kompensatsiya/'))->assertOk()->assertSee('Новые правила', false);
    }

    public function test_the_middleware_of_the_application_leaves_a_livewire_request_alone_so_the_form_is_not_trimmed_on_the_way(): void
    {
        // Livewire::test() skips the HTTP stack, so it cannot show this. The two middleware that would change a typed text
        // are asked directly: a Livewire request passes both untouched, and the same body without the header does not.
        $body = ['components' => [['updates' => ['data.uk.content' => "  <p>x</p>\r\n  ", 'data.uk.description' => '']]]];
        $through = function (bool $livewire) use ($body): array {
            $request = Request::create('/livewire/update', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
            if ($livewire) {
                $request->headers->set('X-Livewire', '1');
            }
            app()->instance('request', $request);
            $seen = null;
            app(TrimStrings::class)->handle($request, function ($r) use (&$seen) {
                return app(ConvertEmptyStringsToNull::class)->handle($r, function ($r) use (&$seen) {
                    $seen = $r->json()->all();

                    return response('');
                });
            });

            return $seen['components'][0]['updates'];
        };

        $this->assertSame($body['components'][0]['updates'], $through(true), 'what Livewire carries is what was typed');
        $this->assertNotSame($body['components'][0]['updates'], $through(false), 'the control: an ordinary JSON request IS trimmed, so the first assertion proves something');
    }
}
