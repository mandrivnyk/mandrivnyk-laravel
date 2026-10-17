<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\StaticPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-317: the 14 rules of legacy's .htaccess (lines 24-44) for the old addresses of the static
 * pages, 21 addresses. The expected list below is typed from that file, not derived from the code.
 */
class RetiredPageAddressesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @var array<string, string> old address => final address */
    private const RULES = [
        '/ua/contact/' => '/kontakti/',
        '/ua/o-nas/' => '/pro-nas/',
        '/ua/garantiya/' => '/garantya/',
        '/ua/pravila-prokata-i-kompensatsiya/' => '/pravila-prokatu-ta-kompensatsya/',
        '/ua/snaryazhenie-dlya-turizma-bu/' => '/sporyadzhennya-dlya-turizmu-bv/',
        '/ua/sposoby-oplaty/' => '/dostavka-ta-oplata/',
        '/ua/dostavka-i-oplata/' => '/dostavka-ta-oplata/',
        '/contact/' => '/ru/contact/',
        '/o-nas/' => '/ru/o-nas/',
        '/garantiya/' => '/ru/garantiya/',
        '/pravila-prokata-i-kompensatsiya/' => '/ru/pravila-prokata-i-kompensatsiya/',
        '/snaryazhenie-dlya-turizma-bu/' => '/ru/snaryazhenie-dlya-turizma-bu/',
        '/sposoby-oplaty/' => '/ru/dostavka-i-oplata/',
        '/dostavka-i-oplata/' => '/ru/dostavka-i-oplata/',
        '/ru/kontakti/' => '/ru/contact/',
        '/ru/pro-nas/' => '/ru/o-nas/',
        '/ru/garantya/' => '/ru/garantiya/',
        '/ru/pravila-prokatu-ta-kompensatsya/' => '/ru/pravila-prokata-i-kompensatsiya/',
        '/ru/sporyadzhennya-dlya-turizmu-bv/' => '/ru/snaryazhenie-dlya-turizma-bu/',
        '/ru/sposoby-oplaty/' => '/ru/dostavka-i-oplata/',
        '/ru/dostavka-ta-oplata/' => '/ru/dostavka-i-oplata/',
    ];

    private function page(string $uk, string $ru, bool $published = true): void
    {
        $page = StaticPage::create(['is_published' => $published, 'sort' => 0]);
        $page->translations()->create(['locale' => 'uk', 'slug' => $uk, 'name' => "Сторінка {$uk}", 'title' => '', 'content' => '<p>text</p>']);
        $page->translations()->create(['locale' => 'ru', 'slug' => $ru, 'name' => "Страница {$ru}", 'title' => '', 'content' => '<p>text</p>']);
    }

    /** The six published pairs the targets belong to, and the hidden one that `/ru/sposoby-oplaty/` also names. */
    private function seedPages(): void
    {
        $this->page('kontakti/', 'contact/');
        $this->page('pro-nas/', 'o-nas/');
        $this->page('garantya/', 'garantiya/');
        $this->page('pravila-prokatu-ta-kompensatsya/', 'pravila-prokata-i-kompensatsiya/');
        $this->page('sporyadzhennya-dlya-turizmu-bv/', 'snaryazhenie-dlya-turizma-bu/');
        $this->page('dostavka-ta-oplata/', 'dostavka-i-oplata/');
        $this->page('sposobi-oplati/', 'sposoby-oplaty/', published: false);
    }

    public function test_all_twenty_one_old_addresses_answer_one_301_to_a_target_that_answers_200(): void
    {
        $this->seedPages();
        $this->assertCount(21, self::RULES);
        $redirected = 0;
        $opened = 0;

        foreach (self::RULES as $from => $to) {
            $this->get($this->at($from))->assertStatus(301)->assertRedirect($this->at($to));
            $redirected++;
            $this->get($this->at($to))->assertOk();
            $opened++;
        }

        $this->assertSame(21, $redirected);
        $this->assertSame(21, $opened);
    }

    public function test_the_seven_ua_addresses_do_not_go_through_the_general_rule(): void
    {
        $this->seedPages();
        $own = 0;

        foreach (self::RULES as $from => $to) {
            if (! str_starts_with($from, '/ua/')) {
                continue;
            }
            // The general `/ua/{rest}` would answer the address without the prefix: a Russian slug at the root.
            $general = substr($from, 3);
            $this->assertNotSame($general, $to);
            $this->get($this->at($from))->assertStatus(301)->assertRedirect($this->at($to));
            $this->assertNotSame($this->at($general), $this->get($this->at($from))->headers->get('Location'));
            $own++;
        }

        $this->assertSame(7, $own);
        // The general rule still serves everything not named.
        $this->get($this->at('/ua/faq/'))->assertStatus(301)->assertRedirect($this->at('/faq/'));
        $this->get($this->at('/ua/category/x/'))->assertStatus(301)->assertRedirect($this->at('/category/x/'));
    }

    public function test_the_forms_without_the_slash_and_with_a_query_go_in_one_hop_too(): void
    {
        $this->seedPages();

        foreach (self::RULES as $from => $to) {
            $this->get($this->at(rtrim($from, '/')))->assertStatus(301)->assertRedirect($this->at($to));
            $this->get($this->at($from.'?a=1'))->assertStatus(301)->assertRedirect($this->at($to.'?a=1'));
        }
    }

    public function test_ua_without_the_slash_goes_to_the_root_in_one_hop(): void
    {
        $this->get($this->at('/ua'))->assertStatus(301)->assertRedirect($this->at('/'));
        $this->get($this->at('/ua/'))->assertStatus(301)->assertRedirect($this->at('/'));
        $this->get($this->at('/'))->assertOk();
    }

    public function test_ru_sposoby_oplaty_is_a_301_and_the_other_hidden_addresses_stay_404(): void
    {
        $this->seedPages();
        $this->page('kak-vzyat-naprokat-snaryazhenie-dlya-turizma-i-otdykha-na-prirode/', 'kak-vzyat-naprokat-snaryazhenie-dlya-turizma-i-otdykha-na-prirode/', published: false);

        $this->get($this->at('/ru/sposoby-oplaty/'))->assertStatus(301)->assertRedirect($this->at('/ru/dostavka-i-oplata/'));
        $this->get($this->at('/sposobi-oplati/'))->assertNotFound();
        $this->get($this->at('/kak-vzyat-naprokat-snaryazhenie-dlya-turizma-i-otdykha-na-prirode/'))->assertNotFound();
        $this->get($this->at('/ru/kak-vzyat-naprokat-snaryazhenie-dlya-turizma-i-otdykha-na-prirode/'))->assertNotFound();
        $this->get($this->at('/sposoby-oplaty/'))->assertStatus(301);
    }

    public function test_the_list_is_compared_byte_for_byte_another_spelling_is_not_a_retired_address(): void
    {
        $this->seedPages();

        // No case folding, no transliteration: these are not in the list.
        $this->get($this->at('/Contact/'))->assertNotFound();
        // ... and without the slash it is only an ordinary address missing its slash.
        $this->get($this->at('/Contact'))->assertStatus(301)->assertRedirect($this->at('/Contact/'));
        $this->get($this->at('/ru/Kontakti/'))->assertNotFound();
        $this->get($this->at('/ru/kontakti-/'))->assertNotFound();
        $this->get($this->at('/ru/contact/'))->assertOk();
        // Not in legacy's 14 rules: the blog is P-318 (RetiredBlogAddressesTest), the landings are P-319 (RetiredLandingAddressesTest).
        $this->get($this->at('/ru/newsletter/'))->assertNotFound();
        $this->get($this->at('/prokat-na-vykhodnye-x/'))->assertNotFound();
    }
}
