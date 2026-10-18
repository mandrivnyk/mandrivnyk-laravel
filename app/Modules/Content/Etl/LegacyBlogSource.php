<?php

namespace App\Modules\Content\Etl;

use Illuminate\Support\Collection;

/**
 * What `BlogImporter` and `BlogReconciler` need from legacy `prokat.blog_*` — P-313.
 * `LegacyBlogRepository` is the real read-only implementation; the fixture stand-in is
 * `Tests\Support\Content\FakeLegacyBlogSource`.
 */
interface LegacyBlogSource
{
    /**
     * Every `blog_blog` row. Fields: id, url, name, status, sort, mylang_locale.
     *
     * @return Collection<int, object>
     */
    public function blogs(): Collection;

    /**
     * Every `blog_post` row, whatever its status. Fields: id, blog_id, contact_id, contact_name
     * (the contact's name as legacy prints it, P-363),
     * datetime, title, status, text, text_before_cut, cut_link_label, url, comments_allowed,
     * meta_title, meta_keywords, meta_description, album_id, album_link_type, mylang_locale,
     * text_md5 (md5 computed by the legacy server itself).
     *
     * @return Collection<int, object>
     */
    public function posts(): Collection;

    /**
     * Every `blog_comment` row, deleted ones too. Fields: id, depth, parent, post_id, blog_id,
     * datetime, status, text, contact_id, name, email, site, auth_provider, ip, text_md5.
     *
     * @return Collection<int, object>
     */
    public function comments(): Collection;

    /**
     * Every `blog_post_params` row (P-328). Fields: post_id, name, value.
     *
     * @return Collection<int, object>
     */
    public function postParams(): Collection;

    /**
     * Row counts of legacy tables and columns this ETL does not carry; they must stay 0.
     *
     * @return array<string, int>
     */
    public function notCarried(): array;
}
