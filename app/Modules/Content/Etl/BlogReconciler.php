<?php

namespace App\Modules\Content\Etl;

use App\Modules\Rental\Etl\ReconciliationReport;
use Illuminate\Support\Facades\DB;

/**
 * `content:blog:verify` — docs/tasks/P-313-the-blog-data.md.
 *
 * Expectations are built from the legacy rows, never from what the importer wrote. Text is
 * compared with `LIKE BINARY` (the app collation ignores case and diacritics) and by MD5 for the
 * long texts. There is no money in a blog. Commenters' personal data is compared too but only
 * COUNTS are printed: a mismatch names legacy ids, never values.
 *
 * What the importer does not carry is watched by sentinels (`notCarried`): red the day a fresh
 * dump has a value in a column nobody brought across.
 */
class BlogReconciler
{
    private const LOCALES = ['ru_RU' => 'ru', 'uk_UA' => 'uk'];

    public function __construct(private readonly LegacyBlogSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;
        $blogs = $this->legacy->blogs()->keyBy(fn ($r) => (int) $r->id);
        $posts = $this->legacy->posts()->keyBy(fn ($r) => (int) $r->id);
        $comments = $this->legacy->comments()->keyBy(fn ($r) => (int) $r->id);

        $this->scope($report, $blogs, $posts, $comments);
        $this->counts($report, $blogs, $posts, $comments);
        $this->structure($report, $blogs, $posts, $comments);
        $this->texts($report, 'blogs', $blogs, ['slug' => 'url', 'name' => 'name', 'status' => 'status']);
        $this->texts($report, 'blog_posts', $posts, [
            'slug' => 'url', 'title' => 'title', 'status' => 'status', 'body' => 'text', 'body_before_cut' => 'text_before_cut',
            'cut_link_label' => 'cut_link_label', 'meta_title' => 'meta_title', 'meta_keywords' => 'meta_keywords',
            'meta_description' => 'meta_description', 'author_name' => 'contact_name', 'published_at' => 'datetime',
        ], ['body' => 'text_md5']);
        $this->texts($report, 'blog_comments', $comments, [
            'status' => 'status', 'body' => 'text', 'posted_at' => 'datetime', 'author_name' => 'name',
            'author_email' => 'email', 'author_site' => 'site', 'auth_provider' => 'auth_provider', 'ip' => 'ip',
        ], ['body' => 'text_md5']);

        return $report;
    }

    private function scope(ReconciliationReport $report, $blogs, $posts, $comments): void
    {
        $report->info('-- Замір легасі (не перевірки) --');
        $report->info(sprintf('blog_blog: %d; blog_post: %d; blog_comment: %d', $blogs->count(), $posts->count(), $comments->count()));
        $report->info(sprintf(
            'коментарі: видалених %d, схвалених %d; відповідей (depth>=1) %d; відповідей на відповіді (depth>=2) %d; від зареєстрованих (contact_id>0) %d',
            $comments->where('status', 'deleted')->count(),
            $comments->where('status', 'approved')->count(),
            $comments->filter(fn ($c) => (int) $c->depth >= 1)->count(),
            $comments->filter(fn ($c) => (int) $c->depth >= 2)->count(),
            $comments->filter(fn ($c) => (int) $c->contact_id > 0)->count(),
        ));
        foreach ($blogs as $id => $b) {
            $mine = $posts->filter(fn ($p) => (int) $p->blog_id === $id);
            $report->info(sprintf(
                'блог legacy_id %d (%s, мова %s): постів %d, опублікованих %d, коментарів %d',
                $id, $b->url, self::LOCALES[$b->mylang_locale] ?? '?', $mine->count(), $mine->where('status', 'published')->count(),
                $comments->filter(fn ($c) => (int) $c->blog_id === $id)->count(),
            ));
        }

        foreach ($this->legacy->notCarried() as $what => $n) {
            $report->check("{$what}: значень, яких ми не переносимо (мають лишатися 0; поява = потрібен огляд)", 0, $n);
        }
    }

    private function counts(ReconciliationReport $report, $blogs, $posts, $comments): void
    {
        $report->info('-- Кількості --');
        $report->check('blogs (COUNT)', $blogs->count(), DB::table('blogs')->whereNotNull('legacy_id')->count());
        $report->check('blog_posts (COUNT)', $posts->count(), DB::table('blog_posts')->whereNotNull('legacy_id')->count());
        $report->check('blog_comments (COUNT)', $comments->count(), DB::table('blog_comments')->whereNotNull('legacy_id')->count());

        foreach ($blogs as $id => $b) {
            $mine = $posts->filter(fn ($p) => (int) $p->blog_id === $id);
            $appPosts = DB::table('blog_posts')->join('blogs', 'blogs.id', '=', 'blog_posts.blog_id')->where('blogs.legacy_id', $id);
            $report->check("блог {$id}: постів (COUNT)", $mine->count(), (clone $appPosts)->count());
            $report->check("блог {$id}: опублікованих постів", $mine->where('status', 'published')->count(), (clone $appPosts)->where('blog_posts.status', 'published')->count());
            $report->check(
                "блог {$id}: коментарів (COUNT)",
                $comments->filter(fn ($c) => (int) $c->blog_id === $id)->count(),
                DB::table('blog_comments')->join('blog_posts', 'blog_posts.id', '=', 'blog_comments.blog_post_id')->join('blogs', 'blogs.id', '=', 'blog_posts.blog_id')->where('blogs.legacy_id', $id)->count(),
            );
        }

        foreach (['approved', 'deleted'] as $status) {
            $report->check("blog_comments, status={$status}", $comments->where('status', $status)->count(), DB::table('blog_comments')->whereNotNull('legacy_id')->where('status', $status)->count());
        }
        $report->check('blog_comments з parent_id (відповіді)', $comments->filter(fn ($c) => (int) $c->parent !== 0)->count(), DB::table('blog_comments')->whereNotNull('legacy_id')->whereNotNull('parent_id')->count());

        $unowned = DB::table('blogs')->whereNull('legacy_id')->count() + DB::table('blog_posts')->whereNull('legacy_id')->count() + DB::table('blog_comments')->whereNull('legacy_id')->count();
        if ($unowned > 0) {
            $report->info(sprintf('  рядків поза ETL (legacy_id IS NULL), не звіряються: %d', $unowned));
        }
    }

    private function structure(ReconciliationReport $report, $blogs, $posts, $comments): void
    {
        $report->info('-- Структура --');

        foreach (['ru', 'uk'] as $locale) {
            $report->check(
                "blogs, locale={$locale} (COUNT)",
                $blogs->filter(fn ($b) => (self::LOCALES[$b->mylang_locale] ?? null) === $locale)->count(),
                DB::table('blogs')->whereNotNull('legacy_id')->where('locale', $locale)->count(),
            );
        }

        $wrongBlog = $posts->filter(fn ($p) => ! DB::table('blog_posts')->join('blogs', 'blogs.id', '=', 'blog_posts.blog_id')
            ->where('blog_posts.legacy_id', $p->id)->where('blogs.legacy_id', $p->blog_id)->exists())->keys()->all();
        $report->check('пости на своєму блозі (legacy_id постів не на своєму: '.($wrongBlog === [] ? '-' : implode(', ', $wrongBlog)).')', 0, count($wrongBlog));

        $wrongPost = $comments->filter(fn ($c) => ! DB::table('blog_comments')->join('blog_posts', 'blog_posts.id', '=', 'blog_comments.blog_post_id')
            ->where('blog_comments.legacy_id', $c->id)->where('blog_posts.legacy_id', $c->post_id)->exists())->keys()->all();
        $report->check('коментарі під своїм постом (legacy_id не під своїм: '.($wrongPost === [] ? '-' : implode(', ', $wrongPost)).')', 0, count($wrongPost));

        $wrongParent = $comments->filter(fn ($c) => (int) $c->parent !== 0 && ! DB::table('blog_comments as k')->join('blog_comments as p', 'p.id', '=', 'k.parent_id')
            ->where('k.legacy_id', $c->id)->where('p.legacy_id', $c->parent)->exists())->keys()->all();
        $report->check('відповіді під своїм батьківським коментарем (legacy_id не під своїм: '.($wrongParent === [] ? '-' : implode(', ', $wrongParent)).')', 0, count($wrongParent));

        // The language is the blog's: a post that names one of its own must name its blog's.
        $contradict = $posts->filter(function ($p) use ($blogs) {
            $own = (string) $p->mylang_locale;

            return $own !== '' && (self::LOCALES[$own] ?? null) !== (self::LOCALES[$blogs[(int) $p->blog_id]->mylang_locale] ?? null);
        })->keys()->all();
        $report->check('пости, чия власна мова суперечить мові блогу (legacy_id: '.($contradict === [] ? '-' : implode(', ', $contradict)).'; мають бути 0)', 0, count($contradict));
        $noLocale = $posts->filter(fn ($p) => (string) $p->mylang_locale === '')->count();
        $report->info(sprintf('постів без власної мови в легасі (беруть мову блогу): %d', $noLocale));

        $dupBlog = DB::table('blogs')->select('slug')->groupBy('slug')->havingRaw('COUNT(*) > 1')->get()->count();
        $dupPost = DB::table('blog_posts')->select('blog_id', 'slug')->groupBy('blog_id', 'slug')->havingRaw('COUNT(*) > 1')->get()->count();
        $report->check('повторів слага блогу (мають бути 0)', 0, $dupBlog);
        $report->check('повторів слага поста в межах блогу (мають бути 0)', 0, $dupPost);
    }

    /**
     * @param  array<string, string>  $fields  app column => legacy field
     * @param  array<string, string>  $md5s  app column => legacy field holding the legacy server's MD5
     */
    private function texts(ReconciliationReport $report, string $table, $rows, array $fields, array $md5s = []): void
    {
        $report->info("-- Тексти: {$table} --");

        foreach ($fields as $column => $source) {
            $legacyLength = 0;
            $legacyBytes = 0;
            $bad = [];
            foreach ($rows as $id => $row) {
                $value = $row->{$source};
                if ($value !== null) {
                    $legacyLength += mb_strlen((string) $value);
                    $legacyBytes += strlen((string) $value);
                }
                $q = DB::table($table)->where('legacy_id', $id);
                $ok = $value === null
                    ? (clone $q)->whereNull($column)->exists()
                    : (clone $q)->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike((string) $value)])->exists();
                if (! $ok) {
                    $bad[] = $id;
                }
            }
            $isNumber = $column === 'ip';
            if (! $isNumber) {
                $app = DB::table($table)->whereNotNull('legacy_id');
                $report->check("{$table}.{$column}: сума довжин (символів)", $legacyLength, (int) (clone $app)->sum(DB::raw("CHAR_LENGTH({$column})")));
                $report->check("{$table}.{$column}: сума довжин (байтів)", $legacyBytes, (int) (clone $app)->sum(DB::raw("LENGTH({$column})")));
            }
            $report->check("{$table}.{$column}: рядків збігається байт-у-байт (LIKE BINARY)", $rows->count(), $rows->count() - count($bad));
            if ($bad !== []) {
                $report->info('  розбіжність, legacy_id: '.implode(', ', $bad));
            }
        }

        foreach ($md5s as $column => $source) {
            $transport = [];
            $hash = [];
            foreach ($rows as $id => $row) {
                if (md5($row->{$fields[$column]}) !== $row->{$source}) {
                    $transport[] = $id;
                }
                if (DB::table($table)->where('legacy_id', $id)->value(DB::raw("MD5({$column})")) !== $row->{$source}) {
                    $hash[] = $id;
                }
            }
            $report->check("{$table}.{$column}: MD5 на сервері легасі = MD5 того, що прочитав PHP", $rows->count(), $rows->count() - count($transport));
            $report->check("{$table}.{$column}: MD5 легасі = MD5 у нашій базі", $rows->count(), $rows->count() - count($hash));
            if ($transport !== [] || $hash !== []) {
                $report->info('  розбіжність MD5, legacy_id: '.implode(', ', array_unique([...$transport, ...$hash])));
            }
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
