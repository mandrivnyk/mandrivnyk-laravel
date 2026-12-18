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
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * P-638: the EDITOR of a post of the blog - what P-631 said would be a card of its own.
 *
 * P-631 put one field here, the picture, because that was the thing the storefront was missing; the owner
 * asked on 08.11 where the rest of it was. Now the form holds the post: its title and address, its body,
 * the teaser and the words of its «read on» link, its SEO, its state and date, its author, its picture.
 *
 * TWO FORKS, both answered by the card itself and taken as it says:
 *   - edit only, no create and no delete. The posts are the legacy's (P-313); a NEW one needs a language, a
 *     blog and an address nobody has chosen yet, and that is a decision, not a form.
 *   - the body is a RichEditor. The bodies came from legacy as HTML and the storefront renders them as HTML
 *     (P-313), so what is stored stays HTML either way; the owner writes prose, not markup.
 *
 * A post edited here is OURS ({@see OurBlogPosts}): from the first save the import no longer writes it and
 * the reconciliation no longer compares its text. Without that mark the next `content:blog:import` would
 * quietly undo every edit - the picture survived only because the importer never names that column.
 *
 * It sits under `Power::Setup`, beside the texts of the site's pages (P-550) and for the same reason given
 * there: it is not daily work and it changes how the SITE reads.
 */
class BlogPostResource extends SentenceCaseResource
{
    protected static ?string $model = BlogPost::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Статті блогу');
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 905;

    public static function getModelLabel(): string
    {
        return __('статтю');
    }

    public static function getPluralModelLabel(): string
    {
        return __('статті блогу');
    }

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
        // P-638 (the owner, 08.11): the panel lays sections two to a row. The first shape of this form put
        // the four SHORT sections on the left and the two TALL ones on the right, so the left column ran out
        // and left a hole the height of a body. Now the short ones pair up - «Стаття» beside «Публікація»,
        // «SEO» beside «Фото» - and the text takes the full width below, where a body has room to be one.
        return $schema->components([
            Section::make(__('Стаття'))->columnSpan(1)->schema([
                TextInput::make('title')->label(fn () => __('Заголовок'))->required()->maxLength(255)->columnSpanFull(),
                // The address is editable and says what it costs: whoever holds the old one gets a 404, and
                // the legacy's addresses are in the SEO snapshot (P-03). The same stance as the pages of
                // P-550, where the address is shown and NOT edited - here the owner asked for the field.
                TextInput::make('slug')
                    ->label(fn () => __('Адреса'))
                    ->required()
                    ->maxLength(255)
                    ->rules([
                        fn (?BlogPost $record): Unique => Rule::unique('blog_posts', 'slug')
                            ->where('blog_id', $record?->blog_id)
                            ->ignore($record?->getKey()),
                    ])
                    ->helperText(__('Частина адреси статті на вітрині. Зміна ламає посилання, яке вже в когось є: стара адреса почне віддавати 404.'))
                    ->columnSpanFull(),
                Toggle::make('comments_allowed')->label(fn () => __('Дозволити коментарі'))->columnSpanFull(),
            ]),
            Section::make(__('Публікація'))->columnSpan(1)->schema([
                Select::make('status')
                    ->label(fn () => __('Стан'))
                    ->options(self::statuses())
                    ->required()
                    ->native(false)
                    ->columnSpanFull(),
                // ShopTime: the shop's own zone, as every other date on these screens.
                DateTimePicker::make('published_at')
                    ->label(fn () => __('Опубліковано'))
                    ->seconds(false)
                    ->timezone(ShopTime::zone())
                    ->columnSpanFull(),
                TextInput::make('author_name')->label(fn () => __('Автор'))->maxLength(150)->columnSpanFull(),
            ]),
            Section::make('SEO')->columnSpan(1)->collapsible()->schema([
                TextInput::make('meta_title')->label(fn () => __('Заголовок у пошуку'))->maxLength(255)->columnSpanFull(),
                Textarea::make('meta_description')->label(fn () => __('Опис у пошуку'))->rows(2)->columnSpanFull(),
                Textarea::make('meta_keywords')->label(fn () => __('Ключові слова'))->rows(2)->columnSpanFull(),
            ]),
            Section::make(__('Фото'))->columnSpan(1)->schema([
                // The same disk and the same shape as every other picture a person uploads here (P-548): the
                // public disk, so `public/storage` serves it, and the path is what the column holds.
                FileUpload::make('featured_image')
                    ->label(fn () => __('Фото статті'))
                    ->image()
                    ->disk('public')
                    ->directory('blog')
                    ->maxSize(5120)
                    ->helperText(__('Показується в бічному каталозі вітрини й на головній. Поки фото немає — рядок статті лишається без мініатюри.'))
                    ->columnSpanFull(),
            ]),
            // P-638 (the owner, доробка 2, 08.11): the body is a rich-text field the height of a page, and
            // a page the owner is not editing right now should not have to be scrolled past. The block
            // folds. It arrives OPEN, because the text is what the screen is for and a reader who came to
            // read it should not have to ask twice; folding is for when he is done with it.
            Section::make(__('Текст'))->columnSpanFull()->collapsible()->schema([
                // The bodies came from legacy as HTML and the storefront renders them as HTML (P-313), so
                // the editor stores HTML too. The teaser is a field of its own in legacy, not a cut of the
                // body: the storefront shows it in the list and the body on the page.
                RichEditor::make('body_before_cut')
                    ->label(fn () => __('Тизер'))
                    ->helperText(__('Показується в переліку статей. Порожній — перелік показує початок тіла.'))
                    ->columnSpanFull(),
                TextInput::make('cut_link_label')->label(fn () => __('Напис посилання «читати далі»'))->maxLength(255)->columnSpanFull(),
                RichEditor::make('body')->label(fn () => __('Тіло статті'))->columnSpanFull(),
            ]),
        ]);
    }

    /**
     * The four states legacy writes, and no more (`BlogImporter::POST_STATUSES`): a fifth would be a value
     * the storefront has never been asked to read.
     *
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return [
            'published' => __('Опубліковано'),
            'draft' => __('Чернетка'),
            'scheduled' => __('За розкладом'),
            'deadline' => __('До дати'),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('published_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('blog'))
            ->columns([
                ImageColumn::make('featured_image')->label(fn () => __(__('Фото')))->disk('public')->height(40)->toggleable(),
                TextColumn::make('title')->label(fn () => __(__('Стаття')))->searchable()->wrap()
                    ->description(fn (BlogPost $record): string => (string) $record->slug),
                TextColumn::make('blog.locale')->label(fn () => __('Мова'))->toggleable(),
                TextColumn::make('status')->label(fn () => __('Стан'))->toggleable(),
                TextColumn::make('published_at')->label(fn () => __('Опубліковано'))->dateTime('d.m.Y')->timezone(ShopTime::zone())->toggleable(),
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
