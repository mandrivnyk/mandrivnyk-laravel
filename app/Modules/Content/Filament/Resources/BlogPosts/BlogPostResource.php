<?php

namespace App\Modules\Content\Filament\Resources\BlogPosts;

use App\Access\PowerLayout;
use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Content\Filament\Resources\BlogPosts\Pages\EditBlogPost;
use App\Modules\Content\Filament\Resources\BlogPosts\Pages\ListBlogPosts;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Rental\ShopTime;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * P-631: the PICTURE of a post of the blog, and nothing else.
 *
 * The owner's words of 05.11: the blog in the side catalogue is unreadable as a column of bare links, and
 * he chose variant A - a field, filled by him. The posts themselves come from legacy (P-313) and are not
 * written here: this screen has no create, no delete and no text of the post in its form. What it has is
 * the one thing the storefront was missing, so that the thing he asked for can actually be done.
 *
 * A fuller editor of the blog - the body, the dates, the SEO - is a card of its own and a decision of his,
 * not something to grow out of this screen by accident.
 *
 * It sits under `Power::Setup`, beside the texts of the site's pages (P-550) and for the same reason given
 * there: it is not daily work and it changes how the SITE reads.
 */
class BlogPostResource extends SentenceCaseResource
{
    protected static ?string $model = BlogPost::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static ?string $navigationLabel = 'Фото статей блогу';

    protected static string|\UnitEnum|null $navigationGroup = 'Наладка';

    protected static ?int $navigationSort = 905;

    protected static ?string $modelLabel = 'статтю';

    protected static ?string $pluralModelLabel = 'фото статей блогу';

    /** ADR 0031: the screen lives under exactly one power; see {@see PowerLayout::homes()}. */
    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Стаття')->schema([
                Text::make(fn (?BlogPost $record): string => 'Заголовок: '.($record?->title ?? '')),
                Text::make(fn (?BlogPost $record): string => 'Адреса: '.($record?->slug ?? '')),
                Text::make('Текст статті цей екран не редагує: сюди вантажать лише фото.'),
            ]),
            Section::make('Фото')->schema([
                // The same disk and the same shape as every other picture a person uploads here (P-548): the
                // public disk, so `public/storage` serves it, and the path is what the column holds.
                FileUpload::make('featured_image')
                    ->label('Фото статті')
                    ->image()
                    ->disk('public')
                    ->directory('blog')
                    ->maxSize(5120)
                    ->helperText('Показується в бічному каталозі вітрини й на головній. Поки фото немає — рядок статті лишається без мініатюри.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('published_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('blog'))
            ->columns([
                ImageColumn::make('featured_image')->label('Фото')->disk('public')->height(40)->toggleable(),
                TextColumn::make('title')->label('Стаття')->searchable()->wrap()
                    ->description(fn (BlogPost $record): string => (string) $record->slug),
                TextColumn::make('blog.locale')->label('Мова')->toggleable(),
                TextColumn::make('status')->label('Стан')->toggleable(),
                TextColumn::make('published_at')->label('Опубліковано')->dateTime('d.m.Y')->timezone(ShopTime::zone())->toggleable(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogPosts::route('/'),
            'edit' => EditBlogPost::route('/{record}/edit'),
        ];
    }
}
