<?php

namespace Tests\Feature\Content;

use App\Modules\Content\Etl\BlogImporter;
use App\Modules\Content\Etl\BlogReconciler;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Content\Models\BlogPostParam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\Content\FakeLegacyBlogSource;
use Tests\TestCase;

/**
 * P-328: `blog_post_params` come across whole, idempotently, and are held against legacy by the reconciler.
 */
class BlogPostParamsTest extends TestCase
{
    use RefreshDatabase;

    /** Two posts that name each other, a third that names nobody. */
    private function fixture(): FakeLegacyBlogSource
    {
        $uk = '/turistichniy-prokat-mandrivnyk/yak-pidibrati/';
        $ru = '/news/kak-podobrat/';

        return (new FakeLegacyBlogSource)
            ->blog(1, 'ru-blog', 'Блог', 'ru_RU')
            ->blog(3, 'uk-blog', 'Блог', 'uk_UA')
            ->post(2, 1, 'kak-podobrat', 'Заголовок', '<p>x</p>')
            ->post(18, 3, 'yak-pidibrati', 'Заголовок', '<p>y</p>')
            ->post(4, 1, 'no-pair', 'Без пари', '<p>z</p>')
            ->param(2, 'seo_hreflang_uk', $uk)->param(2, 'seo_hreflang_ru', $ru)
            ->param(18, 'seo_hreflang_uk', $uk)->param(18, 'seo_hreflang_ru', $ru)
            ->param(18, 'seo_category_title', 'Прокат бігових лиж')->param(18, 'seo_product_ids', '457,455,228,227');
    }

    private function reconcile(FakeLegacyBlogSource $source): array
    {
        $report = (new BlogReconciler($source))->run();

        return [$report->ok, implode("\n", $report->lines)];
    }

    public function test_the_params_come_across_whole_and_a_second_run_changes_nothing(): void
    {
        $source = $this->fixture();
        $first = (new BlogImporter($source))->import();

        $this->assertSame([6, 6, 0, 0, []], [$first->params, $first->paramsCreated, $first->paramsUpdated, $first->paramsUnchanged, $first->paramsOutsideTheSet]);
        $this->assertSame(6, BlogPostParam::count());
        $this->assertSame('Прокат бігових лиж', BlogPost::where('legacy_id', 18)->first()->params()->where('name', 'seo_category_title')->value('value'));

        $second = (new BlogImporter($source))->import();
        $this->assertSame([6, 0, 0, 6], [$second->params, $second->paramsCreated, $second->paramsUpdated, $second->paramsUnchanged]);
        $this->assertSame(6, BlogPostParam::count(), 'no duplicate');
    }

    public function test_a_changed_value_is_updated_and_a_param_gone_from_legacy_is_pruned(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();
        $source->removeParam(18, 'seo_product_ids')->param(18, 'seo_category_title', 'Інший підпис');

        $summary = (new BlogImporter($source))->import();

        $this->assertSame([5, 1, 4], [$summary->params, $summary->paramsUpdated, $summary->paramsUnchanged]);
        $this->assertSame(1, $summary->pruned);
        $this->assertSame(5, BlogPostParam::count());
    }

    public function test_a_key_outside_the_known_five_is_carried_and_named_and_turns_the_report_red(): void
    {
        $source = $this->fixture()->param(4, 'seo_something_new', 'x');
        $summary = (new BlogImporter($source))->import();

        $this->assertSame(['4:seo_something_new'], $summary->paramsOutsideTheSet);
        $this->assertSame(1, BlogPostParam::where('name', 'seo_something_new')->count(), 'not skipped');
        [$ok, $text] = $this->reconcile($source);
        $this->assertFalse($ok);
        $this->assertStringContainsString('[MISMATCH] ключі поза переліком з п’яти (post_id:ключ: 4:seo_something_new', $text);
    }

    public function test_a_param_of_a_post_that_is_not_in_the_source_stops_the_run(): void
    {
        $source = $this->fixture()->param(99, 'seo_hreflang_uk', '/x/');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param 99:seo_hreflang_uk: post not in source');
        try {
            (new BlogImporter($source))->import();
        } finally {
            $this->assertSame(0, BlogPostParam::count(), 'nothing imported');
        }
    }

    public function test_the_reconciler_agrees_and_prints_which_posts_have_no_pair(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();

        [$ok, $text] = $this->reconcile($source);

        $this->assertTrue($ok, $text);
        $this->assertStringContainsString('[OK] blog_post_params (COUNT): legacy=6 app=6', $text);
        $this->assertStringContainsString('[OK] blog_post_params, name=seo_hreflang_uk (COUNT): legacy=2 app=2', $text);
        $this->assertStringContainsString('пости з парою: 2 з 3; без пари: 1 (4 (no-pair, ru))', $text);
        $this->assertStringContainsString('[OK] пости з повною парою у нашій базі (COUNT): legacy=2 app=2', $text);
    }

    public function test_a_value_that_differs_by_one_diacritic_is_a_mismatch_naming_post_and_key(): void
    {
        $source = $this->fixture()->param(18, 'seo_category_title', 'Прокат Ñandu');
        (new BlogImporter($source))->import();
        BlogPostParam::where('name', 'seo_category_title')->update(['value' => 'Прокат Nandu']);

        [$ok, $text] = $this->reconcile($source);

        $this->assertFalse($ok);
        $this->assertStringContainsString('blog_post_params: рядків збігається байт-у-байт (name і value, LIKE BINARY): legacy=6 app=5', $text);
        $this->assertStringContainsString('розбіжність, post_id:ключ: 18:seo_category_title', $text);
    }

    public function test_a_pair_lost_in_our_base_turns_the_report_red(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();
        BlogPostParam::where('name', 'seo_hreflang_ru')->delete();

        [$ok, $text] = $this->reconcile($source);

        $this->assertFalse($ok);
        $this->assertStringContainsString('[MISMATCH] blog_post_params (COUNT): legacy=6 app=4', $text);
        $this->assertStringContainsString('[MISMATCH] пости з повною парою у нашій базі (COUNT): legacy=2 app=0', $text);
    }

    public function test_a_pair_legacy_itself_gets_wrong_is_named(): void
    {
        // One side only; and a pair that names a post which is not there.
        $source = $this->fixture()->param(4, 'seo_hreflang_uk', '/turistichniy-prokat-mandrivnyk/yak-pidibrati/')
            ->param(4, 'seo_hreflang_ru', '/news/no-pair/');
        (new BlogImporter($source))->import();
        [$ok, $text] = $this->reconcile($source);
        $this->assertFalse($ok);
        $this->assertStringContainsString('legacy_id хибних: 4;', $text, 'the other post does not name the same pair');

        $half = $this->fixture()->param(4, 'seo_hreflang_uk', '/turistichniy-prokat-mandrivnyk/yak-pidibrati/');
        (new BlogImporter($half))->import();
        [$ok, $text] = $this->reconcile($half);
        $this->assertFalse($ok);
        $this->assertStringContainsString('лише з одним із двох seo_hreflang_* (legacy_id: 4;', $text);
    }
}
