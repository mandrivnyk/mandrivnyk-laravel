<?php

namespace App\Modules\Content\Filament\Resources\BlogPosts\Pages;

use App\Modules\Content\Filament\Resources\BlogPosts\BlogPostResource;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Content\OurBlogPosts;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/**
 * P-638: one post, and from this card the whole of it - title, address, body, teaser, SEO, state, date,
 * author, picture.
 *
 * The save also MARKS the post as ours ({@see OurBlogPosts}), and that is the half without which the rest
 * is temporary: `BlogImporter` writes every one of those columns, so the next run of it would undo the
 * edit. P-631's picture never needed the mark only because the importer does not name that column.
 */
class EditBlogPost extends EditRecord
{
    protected static string $resource = BlogPostResource::class;

    public function getTitle(): string|Htmlable
    {
        $record = $this->getRecord();

        return $record instanceof BlogPost ? (string) $record->title : __('Стаття');
    }

    protected function getRedirectUrl(): ?string
    {
        return $this->getResource()::getUrl('index');
    }

    /**
     * The mark is set on EVERY save, not only on one that changed something: `OurBlogPosts::mark()` is the
     * place that decides, and it leaves the moment where it was once there is one. Saving a post unchanged
     * is still a person saying the words are theirs now.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $record->fill($data)->save();
        $record instanceof BlogPost && OurBlogPosts::mark($record);

        return $record;
    }
}
