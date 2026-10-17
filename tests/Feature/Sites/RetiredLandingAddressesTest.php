<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesIntentLandingKits;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-319: the four rules of legacy's .htaccess (line 36 and lines 45-47) for the old addresses of the
 * three landings, six addresses. The expected list is typed from that file, not derived from code.
 *
 * Two KINDS of rule, never mixed: a Russian slug at the root gets the `/ru/` prefix (same slug), a
 * Ukrainian slug under `/ru/` becomes the RUSSIAN slug (the language is corrected). The main check
 * is the language the redirect ENDS on (`<html lang>`), not only the code and the address.
 */
class RetiredLandingAddressesTest extends TestCase
{
    use CreatesIntentLandingKits;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** kind 1: old address => final address (the same slug, the prefix added) */
    private const PREFIX_ADDED = [
        '/prokat-snaryazheniya-dlya-pokhoda/' => '/ru/prokat-snaryazheniya-dlya-pokhoda/',
        '/prokat-na-vykhodnye/' => '/ru/prokat-na-vykhodnye/',
        '/prokat-snaryazheniya-dlya-grupp/' => '/ru/prokat-snaryazheniya-dlya-grupp/',
    ];

    /** kind 2: old address => final address (another slug, the language corrected) */
    private const LANGUAGE_CORRECTED = [
        '/ru/prokat-sporyadzhennya-dlya-pokhodu/' => '/ru/prokat-snaryazheniya-dlya-pokhoda/',
        '/ru/prokat-na-vykhidni/' => '/ru/prokat-na-vykhodnye/',
        '/ru/prokat-sporyadzhennya-dlya-grup/' => '/ru/prokat-snaryazheniya-dlya-grupp/',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->kitProducts();
    }

    public function test_all_six_old_addresses_answer_one_301_to_a_landing_that_answers_200_in_russian(): void
    {
        $checked = 0;

        foreach ([...self::PREFIX_ADDED, ...self::LANGUAGE_CORRECTED] as $from => $to) {
            $this->get($this->at($from))->assertStatus(301)->assertRedirect($this->at($to));
            // Follow it: the page the redirect ends on is the RUSSIAN landing (language, not only 200).
            $page = $this->get($this->at($to))->assertOk();
            $page->assertSee('<html lang="ru">', false)->assertDontSee('<html lang="uk">', false);
            $page->assertSee('hreflang="ru" href="http://'.config('sites.prokat.host').$to.'"', false);
            $checked++;
        }

        $this->assertSame(6, $checked);
    }

    public function test_kind_one_only_adds_the_prefix_and_kind_two_changes_the_slug(): void
    {
        $from = '/prokat-na-vykhodnye/';
        $location = (string) $this->get($this->at($from))->assertStatus(301)->headers->get('Location');
        $this->assertSame($this->at('/ru'.$from), $location, 'the same slug, the prefix added');

        $from = '/ru/prokat-na-vykhidni/';
        $location = (string) $this->get($this->at($from))->assertStatus(301)->headers->get('Location');
        $this->assertSame($this->at('/ru/prokat-na-vykhodnye/'), $location, 'another slug, the prefix kept');
        $this->assertNotSame($this->at($from), $location);
    }

    public function test_the_forms_without_the_slash_make_one_hop_too_and_the_query_travels(): void
    {
        foreach ([...self::PREFIX_ADDED, ...self::LANGUAGE_CORRECTED] as $from => $to) {
            $this->get($this->at(rtrim($from, '/')))->assertStatus(301)->assertRedirect($this->at($to));
            $this->get($this->at($from.'?a=1'))->assertStatus(301)->assertRedirect($this->at($to.'?a=1'));
        }
    }

    public function test_the_landings_themselves_and_other_spellings_are_untouched(): void
    {
        // The current addresses are pages, not redirects.
        foreach (['/prokat-sporyadzhennya-dlya-pokhodu/', '/prokat-na-vykhidni/', '/prokat-sporyadzhennya-dlya-grup/',
            '/ru/prokat-snaryazheniya-dlya-pokhoda/', '/ru/prokat-na-vykhodnye/', '/ru/prokat-snaryazheniya-dlya-grupp/'] as $path) {
            $this->get($this->at($path))->assertOk();
        }
        // Not in the list: case and neighbours stay a 404.
        $this->get($this->at('/Prokat-na-vykhodnye/'))->assertNotFound();
        $this->get($this->at('/ru/Prokat-na-vykhidni/'))->assertNotFound();
        $this->get($this->at('/prokat-na-vykhodnye/x/'))->assertNotFound();
        $this->get($this->at('/ru/prokat-na-vykhodnye/x/'))->assertNotFound();
        // The routes of P-317 and P-318 still work next to this one.
        $this->get($this->at('/contact/'))->assertStatus(301)->assertRedirect($this->at('/ru/contact/'));
        $this->get($this->at('/ru/news/'))->assertStatus(301)->assertRedirect($this->at('/news/'));
    }
}
