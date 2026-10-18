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

    /**
     * `contact_name` is what legacy prints (P-363): the name of the post's contact
     * (`blogHelper::extendUser` -> `waContactNameField::formatName` -> `wa_contact.name`), and only
     * when the contact is missing or its name is empty the post's own `blog_post.contact_name`
     * (empty in all 14 posts). Nothing is made up and no login is put in a name's place.
     */
    public function posts(): Collection
    {
        return DB::connection('legacy_prokat')->table('blog_post as p')
            ->leftJoin('wa_contact as c', 'c.id', '=', 'p.contact_id')
            ->selectRaw("p.id, p.blog_id, p.contact_id, COALESCE(NULLIF(c.name, ''), p.contact_name) as contact_name, p.`datetime`, p.title, p.status, p.`text`, p.text_before_cut, p.cut_link_label, p.url, p.comments_allowed, p.meta_title, p.meta_keywords, p.meta_description, p.album_id, p.album_link_type, p.mylang_locale, MD5(p.`text`) as text_md5")
            ->orderBy('p.id')->get();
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
