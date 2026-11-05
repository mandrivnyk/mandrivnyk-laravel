<?php

namespace App\Modules\Content\Filament\Resources\BlogPosts\Pages;

use App\Modules\Content\Filament\Resources\BlogPosts\BlogPostResource;
use App\Modules\Content\Models\BlogPost;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

/** P-631: one post, and the only field this screen edits is its picture. */
class EditBlogPost extends EditRecord
{
    protected static string $resource = BlogPostResource::class;

    public function getTitle(): string|Htmlable
    {
        $record = $this->getRecord();

        return $record instanceof BlogPost ? (string) $record->title : 'Стаття';
    }

    protected function getRedirectUrl(): ?string
    {
        return $this->getResource()::getUrl('index');
    }
}
