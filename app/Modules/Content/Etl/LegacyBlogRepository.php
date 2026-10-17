<?php

namespace App\Modules\Content\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to legacy `prokat.blog_*` over `legacy_prokat` (`legacy_ro`) — P-313.
 * No WHERE: unpublished posts and deleted comments come across too.
 */
class LegacyBlogRepository implements LegacyBlogSource
{
    public function blogs(): Collection
    {
        return DB::connection('legacy_prokat')->table('blog_blog')
            ->select('id', 'url', 'name', 'status', 'sort', 'mylang_locale')
            ->orderBy('id')->get();
    }

    public function posts(): Collection
    {
        return DB::connection('legacy_prokat')->table('blog_post')
            ->selectRaw('id, blog_id, contact_id, contact_name, `datetime`, title, status, `text`, text_before_cut, cut_link_label, url, comments_allowed, meta_title, meta_keywords, meta_description, album_id, album_link_type, mylang_locale, MD5(`text`) as text_md5')
            ->orderBy('id')->get();
    }

    public function comments(): Collection
    {
        return DB::connection('legacy_prokat')->table('blog_comment')
            ->selectRaw('id, depth, parent, post_id, blog_id, `datetime`, status, `text`, contact_id, name, email, site, auth_provider, ip, MD5(`text`) as text_md5')
            ->orderBy('id')->get();
    }

    public function postParams(): Collection
    {
        return DB::connection('legacy_prokat')->table('blog_post_params')
            ->select('post_id', 'name', 'value')
            ->orderBy('post_id')->orderBy('name')->get();
    }

    public function notCarried(): array
    {
        $db = DB::connection('legacy_prokat');

        return [
            'blog_page' => $db->table('blog_page')->count(),
            'blog_page_params' => $db->table('blog_page_params')->count(),
            'blog_post.album_id' => $db->table('blog_post')->whereNotNull('album_id')->count(),
            'blog_post.album_link_type' => $db->table('blog_post')->whereNotNull('album_link_type')->count(),
        ];
    }
}
