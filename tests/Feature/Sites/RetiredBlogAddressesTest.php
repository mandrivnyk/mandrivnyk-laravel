<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-318: the six rules of legacy's .htaccess (lines 31-32, 48-49, 51-52) for the old blog
 * addresses, nine forms. The expected list is typed from that file, not derived from the code.
 *
 * The main check is the LANGUAGE of the page a redirect ends on (`<html lang>` and the self
 * hreflang of the index), not only the code and the address: before P-318 `/ua/news/` went to the
 * Russian blog and answered 200 - a substitution a status check cannot see.
 */
class RetiredBlogAddressesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const RU_POST = 'chto-vzyat-v-pokhod';

    private const UK_POST = 'shcho-vzyati-v-pokhid';

    /** @var array<string, array{0: string, 1: string}> old address => [final address, language of the page it ends on] */
    private const RULES = [
        '/ua/news/' => ['/turistichniy-prokat-mandrivnyk/', 'uk'],
        '/ua/articles/' => ['/turistichniy-prokat-mandrivnyk/', 'uk'],
        '/ua/news/'.self::UK_POST.'/' => ['/turistichniy-prokat-mandrivnyk/'.self::UK_POST.'/', 'uk'],
        '/ua/articles/'.self::UK_POST.'/' => ['/turistichniy-prokat-mandrivnyk/'.self::UK_POST.'/', 'uk'],
        '/ru/news/' => ['/news/', 'ru'],
        '/ru/articles/' => ['/news/', 'ru'],
        '/ru/news/'.self::RU_POST.'/' => ['/news/'.self::RU_POST.'/', 'ru'],
        '/ru/articles/'.self::RU_POST.'/' => ['/news/'.self::RU_POST.'/', 'ru'],
        '/ru/turistichniy-prokat-mandrivnyk/' => ['/news/', 'ru'],
        '/articles/' => ['/news/', 'ru'],
        '/articles/'.self::RU_POST.'/' => ['/news/'.self::RU_POST.'/', 'ru'],
    ];

    private function seedBlogs(): void
    {
        $ru = Blog::create(['locale' => 'ru', 'slug' => 'ekipirovochnyy-tsentr-mandrivnyk', 'name' => 'Туристический прокат', 'status' => 'public', 'sort' => 0]);
        $uk = Blog::create(['locale' => 'uk', 'slug' => 'turistichniy-prokat-mandrivnyk', 'name' => 'Туристичний прокат', 'status' => 'public', 'sort' => 1]);
        foreach ([[$ru, self::RU_POST], [$uk, self::UK_POST]] as [$blog, $slug]) {
            $blog->posts()->create(['slug' => $slug, 'title' => 'T', 'status' => 'published', 'published_at' => '2024-02-18 14:35:29', 'body' => '<p>text</p>']);
        }
    }

    public function test_every_old_address_answers_one_301_to_a_target_that_answers_200_in_the_same_language(): void
    {
        $this->seedBlogs();
        $checked = ['uk' => 0, 'ru' => 0];

        foreach (self::RULES as $from => [$to, $locale]) {
            $this->get($this->at($from))->assertStatus(301)->assertRedirect($this->at($to));
            // Follow it: the page the redirect ends on is in the language the legacy rule names.
            $this->get($this->at($to))->assertOk()->assertSee('<html lang="'.$locale.'">', false);
            $checked[$locale]++;
        }

        $this->assertSame(['uk' => 4, 'ru' => 7], $checked);
    }

    public function test_the_ukrainian_blog_index_ends_on_a_ukrainian_page_and_not_a_russian_one(): void
    {
        $this->seedBlogs();

        foreach (['/ua/news/', '/ua/articles/'] as $from) {
            $location = $this->get($this->at($from))->assertStatus(301)->headers->get('Location');
            $page = $this->get($location)->assertOk();
            $page->assertSee('<html lang="uk">', false)->assertDontSee('<html lang="ru">', false);
            $page->assertSee('hreflang="uk" href="http://'.config('sites.prokat.host').'/turistichniy-prokat-mandrivnyk/"', false);
        }
        // ... and the Russian one is the other way round.
        $page = $this->get($this->get($this->at('/ru/news/'))->headers->get('Location'))->assertOk();
        $page->assertSee('<html lang="ru">', false)->assertSee('hreflang="ru" href="http://'.config('sites.prokat.host').'/news/"', false);
    }

    public function test_the_ua_blog_rules_win_over_the_general_ua_rule(): void
    {
        // The general rule alone would strip the prefix: /ua/news/ -> /news/ (the Russian blog).
        $general = $this->get($this->at('/ua/faq/'))->assertStatus(301)->assertRedirect($this->at('/faq/'));
        $this->assertNotNull($general);
        foreach (['/ua/news/' => '/news/', '/ua/articles/' => '/articles/', '/ua/news/x/' => '/news/x/'] as $from => $stripped) {
            $location = $this->get($this->at($from))->assertStatus(301)->headers->get('Location');
            $this->assertNotSame($this->at($stripped), $location);
            $this->assertStringStartsWith($this->at('/turistichniy-prokat-mandrivnyk/'), $location);
        }
        // Other /ua/ addresses still use the general rule.
        $this->get($this->at('/ua/category/x/'))->assertStatus(301)->assertRedirect($this->at('/category/x/'));
    }

    public function test_the_ru_prefix_is_dropped_and_not_normalised_to_the_general_language_rule(): void
    {
        $this->seedBlogs();

        $this->get($this->at('/ru/news/'.self::RU_POST.'/'))->assertStatus(301)->assertRedirect($this->at('/news/'.self::RU_POST.'/'));
        $this->get($this->at('/ru/news/'.self::RU_POST.'/'))->assertRedirectContains('/news/');
        $this->assertStringNotContainsString('/ru/', (string) $this->get($this->at('/ru/news/'.self::RU_POST.'/'))->headers->get('Location'));
    }

    public function test_slugs_move_byte_for_byte_without_the_slash_and_with_a_query_too(): void
    {
        $slug = 'Slug--With_Case-%D0%B0-';

        $this->get($this->at('/ru/news/'.$slug.'/'))->assertStatus(301)->assertRedirect($this->at('/news/'.$slug.'/'));
        $this->get($this->at('/ua/articles/'.$slug))->assertStatus(301)->assertRedirect($this->at('/turistichniy-prokat-mandrivnyk/'.$slug.'/'));
        $this->get($this->at('/articles/'.$slug.'?a=1'))->assertStatus(301)->assertRedirect($this->at('/news/'.$slug.'/?a=1'));
        foreach (array_keys(self::RULES) as $from) {
            $to = self::RULES[$from][0];
            $this->get($this->at(rtrim($from, '/')))->assertStatus(301)->assertRedirect($this->at($to));
        }
    }

    public function test_other_spellings_are_not_retired_addresses(): void
    {
        $this->get($this->at('/ru/News/'))->assertNotFound();
        $this->get($this->at('/Articles/'))->assertNotFound();
        $this->get($this->at('/ru/newsletter/'))->assertNotFound();
        $this->get($this->at('/articlesx/'))->assertNotFound();
        // Without the slash it is an ordinary address missing its slash, not a retired one.
        $this->get($this->at('/articlesx'))->assertStatus(301)->assertRedirect($this->at('/articlesx/'));
        $this->get($this->at('/ru/newsletter'))->assertStatus(301)->assertRedirect($this->at('/ru/newsletter/'));
        $this->get($this->at('/ru/turistichniy-prokat-mandrivnyk/x/'))->assertNotFound();
        $this->get($this->at('/news/'))->assertNotFound();
    }
}
