<?php

namespace App\Modules\Content\Filament\Resources\BlogPosts\Pages;

use App\Modules\Content\Filament\Resources\BlogPosts\BlogPostResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

/** P-638: the posts of the blog, each of which this screen now edits whole (P-631 edited the picture). */
class ListBlogPosts extends ListRecords
{
    protected static string $resource = BlogPostResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Статті блогу');
    }
}
