<?php

namespace Tests\Support\Content;

use App\Modules\Content\Etl\LegacyBlogSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for `legacy_prokat.blog_*` — P-313.
 */
class FakeLegacyBlogSource implements LegacyBlogSource
{
    /** @var array<int, object> */
    private array $blogs = [];

    /** @var array<int, object> */
    private array $posts = [];

    /** @var array<int, object> */
    private array $comments = [];

    /** @var array<string, object> */
    private array $params = [];

    /** @var array<string, int> */
    public array $notCarried = ['blog_page' => 0, 'blog_page_params' => 0, 'blog_post.album_id' => 0, 'blog_post.album_link_type' => 0];

    public function blog(int $id, string $url, string $name, ?string $locale, string $status = 'public', int $sort = 0): static
    {
        $this->blogs[$id] = (object) ['id' => $id, 'url' => $url, 'name' => $name, 'status' => $status, 'sort' => $sort, 'mylang_locale' => $locale];

        return $this;
    }

    public function post(int $id, int $blogId, string $url, string $title, string $text, string $status = 'published', ?string $locale = null, string $datetime = '2024-02-18 14:35:29'): static
    {
        $this->posts[$id] = (object) [
            'id' => $id, 'blog_id' => $blogId, 'contact_id' => 1, 'contact_name' => '', 'datetime' => $datetime, 'title' => $title,
            'status' => $status, 'text' => $text, 'text_before_cut' => null, 'cut_link_label' => null, 'url' => $url,
            'comments_allowed' => 1, 'meta_title' => $title, 'meta_keywords' => null, 'meta_description' => '', 'album_id' => null,
            'album_link_type' => null, 'mylang_locale' => $locale, 'text_md5' => md5($text),
        ];

        return $this;
    }

    /** The contact's name as legacy prints it for the post (P-363); '' when the contact has none. */
    public function author(int $postId, int $contactId, string $name): static
    {
        $this->posts[$postId]->contact_id = $contactId;
        $this->posts[$postId]->contact_name = $name;

        return $this;
    }

    public function comment(int $id, int $postId, string $text, int $parent = 0, int $depth = 0, string $status = 'deleted', ?int $blogId = null): static
    {
        $this->comments[$id] = (object) [
            'id' => $id, 'depth' => $depth, 'parent' => $parent, 'post_id' => $postId,
            'blog_id' => $blogId ?? $this->posts[$postId]->blog_id, 'datetime' => '2022-02-09 11:52:16', 'status' => $status,
            'text' => $text, 'contact_id' => 0, 'name' => 'Ім’я', 'email' => 'a@example.test', 'site' => null,
            'auth_provider' => 'guest', 'ip' => -1062731775, 'text_md5' => md5($text),
        ];

        return $this;
    }

    public function param(int $postId, string $name, string $value): static
    {
        // PRIMARY KEY (post_id, name) in legacy: the same key set again is the same row.
        $this->params["{$postId}:{$name}"] = (object) ['post_id' => $postId, 'name' => $name, 'value' => $value];

        return $this;
    }

    public function removeParam(int $postId, string $name): static
    {
        unset($this->params["{$postId}:{$name}"]);

        return $this;
    }

    public function removeComment(int $id): static
    {
        unset($this->comments[$id]);

        return $this;
    }

    public function blogs(): Collection
    {
        return collect(array_values($this->blogs));
    }

    public function posts(): Collection
    {
        return collect(array_values($this->posts));
    }

    public function comments(): Collection
    {
        return collect(array_values($this->comments));
    }

    public function postParams(): Collection
    {
        return collect(array_values($this->params));
    }

    public function notCarried(): array
    {
        return $this->notCarried;
    }
}
