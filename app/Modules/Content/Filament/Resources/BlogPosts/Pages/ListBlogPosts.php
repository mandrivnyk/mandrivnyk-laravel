<?php

namespace App\Modules\Content\Filament\Resources\BlogPosts\Pages;

use App\Modules\Content\Filament\Resources\BlogPosts\BlogPostResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

/** P-631: the posts, so that a picture can be put on one. */
class ListBlogPosts extends ListRecords
{
    protected static string $resource = BlogPostResource::class;

    public function getTitle(): string|Htmlable
    {
        return 'Фото статей блогу';
    }
}
