<?php

namespace App\Filament\Resources\Users;

use App\Access\AccessJournal;
use App\Access\AccessRefused;
use App\Access\Actions\AssignRole;
use App\Access\Actions\RevokeAccess;
use App\Access\PowerLayout;
use App\Filament\Resources\SentenceCaseResource;
use App\Filament\Resources\Users\Pages\CreateUserPage;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Role;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * P-259 / ADR 0031 items 7-8: where the owner lets a person in and takes the access away. This is
 * only the SHOW. Every rule (who may change access, the last full access stays) lives in
 * App\Access\Actions and is CALLED from here with the real user as the actor; nothing in this file
 * decides "may" and nothing writes the users table. A person is never deleted (they stand as the
 * author in the journals): there is no delete here, the screen says that access is revoked instead.
 * The view preferences of a user (card width, block order...) are not shown or edited here (item 8).
 * Opened by full access only, not by a power ({@see PowerLayout::fullAccessOnly()}).
 */
class UserResource extends SentenceCaseResource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Користувачі');
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 896;

    public static function getModelLabel(): string
    {
        return __('користувача');
    }

    public static function getPluralModelLabel(): string
    {
        return __('користувачі');
    }

    public const NOT_DELETED = 'Користувачів не видаляють: вони записані авторами у журналах. Доступ відкликають — людина лишається в списку, але до панелі не входить.';

    public static function canAccess(): bool
    {
        return PowerLayout::opensForFullAccess(auth()->user(), self::class);
    }

    /** One query for the rows: the role's name and whether the role lets in (the built-in one, or one with a power: P-249) come with the user, not per row. */
    public static function getEloquentQuery(): Builder
    {
        return User::query()
            ->leftJoin('roles', 'roles.code', '=', 'users.role')
            ->select('users.*', 'roles.name as role_name')
            ->selectRaw('(roles.is_builtin = 1 or exists (select 1 from role_powers where role_powers.role = users.role)) as in_panel');
    }

    /** @return array<string, string> role code => the name a person reads */
    public static function roleOptions(): array
    {
        return Role::query()->orderBy('name')->pluck('name', 'code')->all();
    }

    /** The refusal of an action, in the words the action gave, on the screen instead of a white page. */
    public static function refusal(AccessRefused|AuthorizationException|InvalidArgumentException $e): void
    {
        Notification::make()->danger()->title(__('Не вдалося'))->body($e->getMessage())->persistent()->send();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('users.name')
            ->columns([
                TextColumn::make('name')->label(fn () => __('Імʼя'))->weight('bold')->searchable(),
                TextColumn::make('email')->label('Email')->searchable()->toggleable(),
                TextColumn::make('role_name')->label(fn () => __('Роль'))->placeholder(__('Без ролі'))->toggleable(),
                TextColumn::make('in_panel')->label(fn () => __('У панелі'))->badge()->toggleable()
                    ->formatStateUsing(fn ($state): string => $state ? __('Так') : __('Ні'))
                    ->color(fn ($state) => $state ? 'success' : 'gray'),
            ])
            ->recordActions([
                Action::make('changeRole')->label(fn () => __('Змінити роль'))->icon(Heroicon::OutlinedKey)
                    ->schema([
                        Select::make('role')->label(fn () => __('Роль'))->options(fn () => static::roleOptions())->required(),
                    ])
                    ->fillForm(fn (User $record) => ['role' => $record->role])
                    ->action(function (User $record, array $data): void {
                        try {
                            (new AssignRole)(auth()->user(), $record, $data['role']);
                        } catch (AccessRefused|AuthorizationException|InvalidArgumentException $e) {
                            static::refusal($e);

                            return;
                        }
                        Notification::make()->success()->title(__('Роль змінено'))->send();
                    }),
                Action::make('journal')->label(fn () => __('Журнал'))->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                    ->modalHeading(fn (User $record) => __('Журнал доступу: :name', ['name' => $record->name]))
                    ->modalContent(fn (User $record) => view('filament.access.journal', ['journal' => AccessJournal::about($record)]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Закрити')),
                Action::make('revoke')->label(fn () => __('Відкликати доступ'))->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                    ->visible(fn (User $record) => $record->role !== null)
                    ->requiresConfirmation()
                    ->modalDescription(__('Роль буде знято, і людина більше не ввійде до панелі. Сам запис лишається: користувача не видаляють, він записаний автором у журналах.'))
                    ->action(function (User $record): void {
                        try {
                            (new RevokeAccess)(auth()->user(), $record);
                        } catch (AccessRefused|AuthorizationException $e) {
                            static::refusal($e);

                            return;
                        }
                        Notification::make()->success()->title(__('Доступ відкликано'))->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUserPage::route('/create'),
        ];
    }
}
