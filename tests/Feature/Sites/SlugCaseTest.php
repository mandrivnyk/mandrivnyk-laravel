<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-304: slugs keep their capitals; a spelling of the case that is not the stored one is a 301 to
 * the stored one, never a second 200 (see CatalogueRecordController).
 */
class SlugCaseTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    public function test_the_column_really_is_blind_to_case_and_diacritics_which_is_why_the_controller_compares_bytes(): void
    {
        $this->product('Kiev-TRG-011');

        $this->assertStringContainsString('_ai_ci', DB::selectOne(
            "SELECT COLLATION_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'catalogue_products' AND COLUMN_NAME = 'slug'",
        )->c);
        $this->assertSame(1, DB::table('catalogue_products')->where('slug', 'kiev-trg-011')->count());
        $this->assertSame(1, DB::table('catalogue_products')->where('slug', 'KIEV-TRG-011')->count());
        $this->assertSame(0, DB::table('catalogue_products')->whereRaw('BINARY slug = ?', ['kiev-trg-011'])->count());
    }

    public function test_the_stored_spelling_answers_200_and_every_other_case_answers_301_to_it(): void
    {
        $this->product('arenda-Kiev-TRG-011');
        $this->category('arenda-letnego-spalnika-Kiev');

        foreach (['/product/' => 'arenda-Kiev-TRG-011', '/category/' => 'arenda-letnego-spalnika-Kiev'] as $kind => $slug) {
            foreach (['', '/ru'] as $prefix) {
                $this->get($this->at($prefix.$kind.$slug.'/'))->assertOk();

                foreach ([strtolower($slug), strtoupper($slug), 'X'.substr($slug, 1)] as $variant) {
                    if ($variant === $slug || strtolower($variant) !== strtolower($slug)) {
                        continue;
                    }
                    $this->get($this->at($prefix.$kind.$variant.'/'))
                        ->assertStatus(301)
                        ->assertRedirect($this->at($prefix.$kind.$slug.'/'));
                }
            }
        }
    }

    public function test_a_letter_with_a_diacritic_is_not_taken_for_the_plain_one(): void
    {
        $this->product('nord-N');

        $this->get($this->at('/product/nord-Ñ/'))->assertStatus(301)->assertRedirect($this->at('/product/nord-N/'));
    }

    public function test_double_hyphen_and_trailing_hyphen_slugs_pass_through_untouched(): void
    {
        foreach (['kotelok-na-4-l--trenoga', 'kotelok-na-4-l--trenoga-1', 'chaynik-fire-maple-fmc-t2-na-prokat-'] as $slug) {
            $this->product($slug);
            $this->get($this->at("/product/{$slug}/"))->assertOk()->assertSee('rel="canonical" href="http://'.config('sites.prokat.host')."/product/{$slug}/\"", false);
            $this->get($this->at("/ru/product/{$slug}/"))->assertOk();
        }
    }

    public function test_a_slug_with_spaces_or_a_cyrillic_look_alike_letter_is_served_and_percent_encoded(): void
    {
        $spaced = 'kotelok-Fire Maple FMC-212-M-na-2-8-L';
        $cyrillicX = "kotelok-fire-maple--FMC-\u{0425}202-1-7L";
        $this->product($spaced);
        $this->product($cyrillicX);

        $this->get($this->at('/product/'.rawurlencode($spaced).'/'))->assertOk()
            ->assertSee('href="http://'.config('sites.prokat.host').'/product/kotelok-Fire%20Maple%20FMC-212-M-na-2-8-L/"', false);
        $this->get($this->at('/product/'.rawurlencode($cyrillicX).'/'))->assertOk();
        // The Latin X is a different letter: the clean address that production serves is NOT found.
        $this->get($this->at('/product/kotelok-fire-maple-fmc-x202-1-7l/'))->assertStatus(404);
    }

    public function test_unpublished_and_inactive_records_are_404(): void
    {
        $this->product('hidden', published: false);
        $this->category('hidden-cat', active: false);

        $this->get($this->at('/product/hidden/'))->assertStatus(404);
        $this->get($this->at('/category/hidden-cat/'))->assertStatus(404);
    }
}
