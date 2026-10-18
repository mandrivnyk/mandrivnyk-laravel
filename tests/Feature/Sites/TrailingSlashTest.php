<?php

namespace Tests\Feature\Sites;

use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-304 / ADR 0006: a storefront address ends with a slash; the form without it answers 301 to the
 * form with it, and the two never both answer 200.
 */
class TrailingSlashTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    public function test_an_address_without_the_slash_answers_301_to_the_one_with_it_on_three_kinds_of_page(): void
    {
        $this->category('namioty');
        $this->product('tent-a');

        foreach (['/' => '/ru', '/category/namioty/' => '/category/namioty', '/product/tent-a/' => '/product/tent-a', '/ru/product/tent-a/' => '/ru/product/tent-a'] as $with => $without) {
            if ($with === '/') {
                $this->get($this->at('/ru'))->assertStatus(301)->assertRedirect($this->at('/ru/'));

                continue;
            }

            $this->get($this->at($without))->assertStatus(301)->assertRedirect($this->at($with));
            $r = $this->get($this->at($with));
            $r->assertOk();
        }
    }

    public function test_an_unknown_address_gets_its_slash_first_and_its_404_second(): void
    {
        $this->get($this->at('/no-such-page'))->assertStatus(301)->assertRedirect($this->at('/no-such-page/'));
        $this->get($this->at('/no-such-page/'))->assertStatus(404);
    }

    public function test_the_admin_sharing_the_host_is_neither_redirected_nor_given_the_storefront_404(): void
    {
        foreach (['/admin/no-such-page', '/admin/no-such-page/', '/livewire/no-such'] as $path) {
            $response = $this->get($this->at($path))->assertStatus(404);
            $this->assertStringNotContainsString('<footer>', (string) $response->getContent(), $path);
        }
    }

    public function test_a_storefront_request_leaves_the_language_as_it_found_it(): void
    {
        $this->assertSame('en', app()->getLocale());

        $this->get($this->at('/ru/'))->assertOk();

        $this->assertSame('en', app()->getLocale());
    }

    public function test_the_query_string_travels_with_the_redirect(): void
    {
        $this->category('namioty');

        $this->get($this->at('/category/namioty?page=2&x=a%20b'))
            ->assertStatus(301)
            ->assertRedirect($this->at('/category/namioty/?page=2&x=a%20b'));
    }

    public function test_only_reads_are_redirected_and_files_are_left_alone(): void
    {
        $this->post($this->at('/category/namioty'))->assertStatus(405);
        $this->get($this->at('/no-such-file.txt'))->assertStatus(404);
    }

    public function test_url_format_path_using_cannot_add_the_slash_so_addresses_are_built_by_storefront_url(): void
    {
        URL::formatPathUsing(static fn (string $path) => rtrim($path, '/').'/');

        try {
            $this->assertSame(
                false,
                str_ends_with(URL::to('probe'), '/'),
                'ADR 0006 proposed URL::formatPathUsing for the slash; UrlGenerator::format() trims it back off, so this must stay without it',
            );
        } finally {
            URL::formatPathUsing(static fn (string $path) => $path);
        }

        $this->assertSame('/category/namioty/', StorefrontUrl::catalogue('uk', 'category', 'namioty'));
        $this->assertSame('/ru/category/namioty/', StorefrontUrl::catalogue('ru', 'category', 'namioty'));
        $this->assertSame('/', StorefrontUrl::path('uk'));
        $this->assertSame('/ru/', StorefrontUrl::path('ru'));
    }
}
