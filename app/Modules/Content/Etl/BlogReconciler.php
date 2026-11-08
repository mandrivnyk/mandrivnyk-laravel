<?php

namespace App\Modules\Content\Etl;

use App\Modules\Content\Models\BlogPostParam;
use App\Modules\Content\OurBlogPosts;
use App\Modules\Rental\Etl\ReconciliationReport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `content:blog:verify` — docs/tasks/P-313-the-blog-data.md.
 *
 * Expectations are built from the legacy rows, never from what the importer wrote. Text is
 * compared with `LIKE BINARY` (the app collation ignores case and diacritics) and by MD5 for the
 * long texts. There is no money in a blog. Commenters' personal data is compared too but only
 * COUNTS are printed: a mismatch names legacy ids, never values.
 *
 * **Post params and pairs (P-328).** Counts of the table and of each known key, every `name`/`value` row by
 * `LIKE BINARY`, the sums of lengths, and the keys outside the known five (a sentinel: 0, a new key needs a look).
 * The pair of a post is judged from legacy's rows alone: it is whole when both `seo_hreflang_*` keys are
 * there, it names the post's own address in the post's own language, and the other address is a published
 * post of the other blog that names the same pair. A post with no pair is listed by legacy id and slug.
 * Nothing here is derived from a slug: the addresses are the ones the data names.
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
        $params = $this->legacy->postParams();

        // P-638: the words of a post edited in the admin are OURS, so they are not compared with the legacy.
        // The post itself is still counted and still structurally checked - only its text steps aside.
        $ours = array_values(array_intersect(OurBlogPosts::legacyIds(), $posts->keys()->map(fn ($id) => (int) $id)->all()));

        $this->scope($report, $blogs, $posts, $comments);
        $this->counts($report, $blogs, $posts, $comments, $ours);
        $this->structure($report, $blogs, $posts, $comments);
        $this->params($report, $blogs, $posts, $params);
        $this->texts($report, 'blogs', $blogs, ['slug' => 'url', 'name' => 'name', 'status' => 'status']);
        $this->ours($report, $posts, $ours);
        $theirs = $posts->reject(fn ($row, $id) => in_array((int) $id, $ours, true));
        $this->texts($report, 'blog_posts', $theirs, [
            'slug' => 'url', 'title' => 'title', 'status' => 'status', 'body' => 'text', 'body_before_cut' => 'text_before_cut',
            'cut_link_label' => 'cut_link_label', 'meta_title' => 'meta_title', 'meta_keywords' => 'meta_keywords',
            'meta_description' => 'meta_description', 'author_name' => 'contact_name', 'published_at' => 'datetime',
        ], ['body' => 'text_md5'], $ours);
        $named = $theirs->filter(fn ($r) => (string) $r->contact_name !== '')->count();
        $notOurs = fn () => DB::table('blog_posts')->whereNotNull('legacy_id')->whereNull('ours_since');
        $report->check('blog_posts: з іменем автора (COUNT; легасі = ім’я контакту, P-363)', $named, $notOurs()->where('author_name', '<>', '')->count());
        $report->check('blog_posts: без імені автора (COUNT; тег Person не пишеться)', $theirs->count() - $named, $notOurs()->where('author_name', '')->count());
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

    /**
     * @param  Collection<int, object>  $params
     */
    private function params(ReconciliationReport $report, $blogs, $posts, $params): void
    {
        $report->info('-- Параметри постів (blog_post_params) --');

        $report->check('blog_post_params (COUNT)', $params->count(), DB::table('blog_post_params')->count());
        $names = $params->pluck('name')->unique()->merge(BlogPostParam::KNOWN_NAMES)->unique()->sort()->values();
        foreach ($names as $name) {
            $report->check(
                "blog_post_params, name={$name} (COUNT)",
                $params->where('name', $name)->count(),
                DB::table('blog_post_params')->whereRaw('name LIKE BINARY ?', [$this->escapeLike($name)])->count(),
            );
        }
        $report->check('постів із параметрами (COUNT)', $params->pluck('post_id')->unique()->count(), DB::table('blog_post_params')->distinct()->count('blog_post_id'));

        $outside = $params->filter(fn ($p) => ! in_array($p->name, BlogPostParam::KNOWN_NAMES, true))->map(fn ($p) => "{$p->post_id}:{$p->name}")->values()->all();
        $report->check('ключі поза переліком з п’яти (post_id:ключ: '.($outside === [] ? '-' : implode(', ', $outside)).'; мають бути 0, поява = потрібен огляд)', 0, count($outside));

        $bad = [];
        foreach ($params as $row) {
            $ok = DB::table('blog_post_params as k')->join('blog_posts as p', 'p.id', '=', 'k.blog_post_id')
                ->where('p.legacy_id', $row->post_id)
                ->whereRaw('k.name LIKE BINARY ?', [$this->escapeLike((string) $row->name)])
                ->whereRaw('k.value LIKE BINARY ?', [$this->escapeLike((string) $row->value)])->exists();
            $ok || $bad[] = "{$row->post_id}:{$row->name}";
        }
        $report->check('blog_post_params: рядків збігається байт-у-байт (name і value, LIKE BINARY)', $params->count(), $params->count() - count($bad));
        if ($bad !== []) {
            $report->info('  розбіжність, post_id:ключ: '.implode(', ', $bad));
        }
        $report->check('blog_post_params.value: сума довжин (символів)', $params->sum(fn ($p) => mb_strlen((string) $p->value)), (int) DB::table('blog_post_params')->sum(DB::raw('CHAR_LENGTH(value)')));
        $report->check('blog_post_params.value: сума довжин (байтів)', $params->sum(fn ($p) => strlen((string) $p->value)), (int) DB::table('blog_post_params')->sum(DB::raw('LENGTH(value)')));
        $report->check('blog_post_params.name: сума довжин (байтів)', $params->sum(fn ($p) => strlen((string) $p->name)), (int) DB::table('blog_post_params')->sum(DB::raw('LENGTH(name)')));

        $this->pairs($report, $blogs, $posts, $params);
    }

    private function pairs(ReconciliationReport $report, $blogs, $posts, $params): void
    {
        $locale = fn ($post) => self::LOCALES[$blogs[(int) $post->blog_id]->mylang_locale] ?? '?';
        $address = fn ($post) => '/'.config('sites.blogs.'.$locale($post).'.path').'/'.$post->url.'/';
        $named = fn (int $postId, string $name): ?string => $params->first(fn ($p) => (int) $p->post_id === $postId && $p->name === $name)?->value;

        $half = [];
        $paired = [];
        $unpaired = [];
        foreach ($posts as $id => $post) {
            $uk = (string) $named($id, BlogPostParam::HREFLANG_UK);
            $ru = (string) $named($id, BlogPostParam::HREFLANG_RU);
            if ($uk !== '' && $ru !== '') {
                $paired[$id] = ['uk' => $uk, 'ru' => $ru];
            } elseif ($uk !== '' || $ru !== '') {
                $half[] = $id;
            } else {
                $unpaired[] = "{$id} ({$post->url}, {$locale($post)})";
            }
        }

        $report->info(sprintf('пости з парою: %d з %d; без пари: %d (%s)', count($paired), $posts->count(), count($unpaired) + count($half), $unpaired === [] ? '-' : implode('; ', $unpaired)));
        $report->check('пости лише з одним із двох seo_hreflang_* (legacy_id: '.($half === [] ? '-' : implode(', ', $half)).'; мають бути 0)', 0, count($half));

        // A pair must name the post itself in its own language, and the other address must be a published post
        // of the other blog that names the same pair; the language of an address is the blog's path, not a guess.
        $byAddress = $posts->filter(fn ($p) => $p->status === 'published')->mapWithKeys(fn ($p) => [$address($p) => (int) $p->id]);
        $broken = [];
        foreach ($paired as $id => $pair) {
            $own = $locale($posts[$id]);
            $other = $own === 'uk' ? 'ru' : 'uk';
            $there = $byAddress[$pair[$other]] ?? null;
            $ok = ($pair[$own] === $address($posts[$id]))
                && $there !== null
                && $locale($posts[$there]) === $other
                && ($paired[$there] ?? null) === $pair;
            $ok || $broken[] = $id;
        }
        $report->check('пари, що вказують на себе й на опублікований пост іншого блогу з тією ж парою (legacy_id хибних: '.($broken === [] ? '-' : implode(', ', $broken)).'; мають бути 0)', 0, count($broken));

        $appPaired = DB::table('blog_posts as p')->whereNotNull('p.legacy_id')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('blog_post_params as k')->whereColumn('k.blog_post_id', 'p.id')->where('k.name', BlogPostParam::HREFLANG_UK)->where('k.value', '!=', ''))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('blog_post_params as k')->whereColumn('k.blog_post_id', 'p.id')->where('k.name', BlogPostParam::HREFLANG_RU)->where('k.value', '!=', ''))
            ->count();
        $report->check('пости з повною парою у нашій базі (COUNT)', count($paired), $appPaired);
    }

    /** @param  list<int>  $ours  legacy ids of the posts that are ours (P-638) */
    private function counts(ReconciliationReport $report, $blogs, $posts, $comments, array $ours = []): void
    {
        $report->info('-- Кількості --');
        $report->check('blogs (COUNT)', $blogs->count(), DB::table('blogs')->whereNotNull('legacy_id')->count());
        $report->check('blog_posts (COUNT)', $posts->count(), DB::table('blog_posts')->whereNotNull('legacy_id')->count());
        $report->check('blog_comments (COUNT)', $comments->count(), DB::table('blog_comments')->whereNotNull('legacy_id')->count());

        foreach ($blogs as $id => $b) {
            $mine = $posts->filter(fn ($p) => (int) $p->blog_id === $id);
            $appPosts = DB::table('blog_posts')->join('blogs', 'blogs.id', '=', 'blog_posts.blog_id')->where('blogs.legacy_id', $id);
            $report->check("блог {$id}: постів (COUNT)", $mine->count(), (clone $appPosts)->count());
            // P-638: the STATE of a post edited in the admin is its own - the owner may have put it back to
            // a draft - so neither side of this tally counts it. The number of posts above still does: the
            // post is there either way, and only its words stopped being the legacy's.
            $theirs = $mine->reject(fn ($p, $pid) => in_array((int) $pid, $ours, true));
            $report->check(
                "блог {$id}: опублікованих постів",
                $theirs->where('status', 'published')->count(),
                (clone $appPosts)->where('blog_posts.status', 'published')->whereNull('blog_posts.ours_since')->count(),
            );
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
     * Says out loud what the reconciliation leaves out, as P-550 does for the pages: a green line that did
     * not look at a post must not look the same as one that did. Counted in POSTS, the unit the owner edits.
     *
     * @param  list<int>  $ours
     */
    private function ours(ReconciliationReport $report, $posts, array $ours): void
    {
        $report->info('-- Статті, правлені в нас --');
        $report->info(sprintf(
            'статей: звірено %d із %d, %d пропущено — їх правили в адмінці, вони наші й від легасі не залежать (legacy id: %s); заголовок, адреса, тіло, тизер, SEO, стан, дата й автор не порівнюються, структура й кількості — порівнюються',
            $posts->count() - count($ours),
            $posts->count(),
            count($ours),
            $ours === [] ? '-' : implode(', ', $ours),
        ));
    }

    /**
     * @param  array<string, string>  $fields  app column => legacy field
     * @param  array<string, string>  $md5s  app column => legacy field holding the legacy server's MD5
     * @param  list<int>  $skip  legacy ids whose rows are ours (P-638): left out of the sums as well as of
     *                           the row-by-row walk, or the totals would count text nobody compared
     */
    private function texts(ReconciliationReport $report, string $table, $rows, array $fields, array $md5s = [], array $skip = []): void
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
                $skip === [] || $app->whereNotIn('legacy_id', $skip);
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
