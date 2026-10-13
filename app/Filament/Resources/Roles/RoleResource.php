<?php

namespace App\Filament\Resources\Roles;

use App\Access\AccessJournal;
use App\Access\AccessRefused;
use App\Access\Actions\DeleteRole;
use App\Access\Power;
use App\Access\PowerLayout;
use App\Filament\Resources\Roles\Pages\CreateRolePage;
use App\Filament\Resources\Roles\Pages\EditRolePage;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Models\Role;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * P-258 / ADR 0031 items 1, 5, 6: where the owner makes a role from the eight powers. This is only
 * the SHOW. Every rule (who may change access, the built-in role is not edited or deleted, a held
 * role is not deleted, the last full access stays) lives in App\Access\Actions and is CALLED from
 * here with the real user as the actor; nothing in this file decides "may" and nothing writes the
 * role tables. The code of a role is never shown: a person named the role, not the key.
 * Opened by full access only, not by a power ({@see PowerLayout::fullAccessOnly()}).
 */
class RoleResource extends Resource
{
    protected static ?string $model = Role::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $navigationLabel = 'Ролі';

    protected static string|\UnitEnum|null $navigationGroup = 'Наладка';

    protected static ?int $navigationSort = 895;

    protected static ?string $modelLabel = 'роль';

    protected static ?string $pluralModelLabel = 'ролі';

    public static function canAccess(): bool
    {
        return PowerLayout::opensForFullAccess(auth()->user(), self::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return Role::query()->forListing();
    }

    /** @return array<string, string> power code => the owner's words */
    public static function powerOptions(): array
    {
        return array_combine(Power::values(), array_map(fn (Power $p) => $p->label(), Power::cases()));
    }

    /** The refusal of an action, in the words the action gave, on the screen instead of a white page. */
    public static function refusal(AccessRefused|AuthorizationException $e): void
    {
        Notification::make()->danger()->title('Не вдалося')->body($e->getMessage())->persistent()->send();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Назва ролі')->required()->maxLength(64),
            CheckboxList::make('powers')->label('Що може ця роль')
                ->options(static::powerOptions())
                ->columns(2)
                ->bulkToggleable(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Назва')->weight('bold'),
                TextColumn::make('is_builtin')->label('')->badge()->toggleable()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Вбудована' : '')
                    ->color('gray'),
                TextColumn::make('power_codes')->label('Повноваження')->wrap()->toggleable()
                    ->state(function (Role $role): string {
                        if ($role->is_builtin) {
                            return 'Усі повноваження';
                        }
                        $held = array_filter(explode(',', (string) $role->getAttribute('power_codes')));
                        $labels = array_map(fn (Power $p) => $p->label(), array_values(array_filter(Power::cases(), fn (Power $p) => in_array($p->value, $held, true))));

                        return $labels === [] ? 'Жодного' : implode(', ', $labels);
                    }),
                TextColumn::make('holders_count')->label('Користувачів')->toggleable(),
            ])
            ->recordActions([
                EditAction::make()->label('Змінити'),
                Action::make('journal')->label('Журнал')->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                    ->modalHeading(fn (Role $record) => 'Журнал ролі «'.$record->name.'»')
                    ->modalContent(fn (Role $record) => view('filament.access.journal', ['journal' => AccessJournal::about($record)]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Закрити'),
                Action::make('remove')->label('Видалити')->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Role $record): void {
                        try {
                            (new DeleteRole)(auth()->user(), $record);
                        } catch (AccessRefused|AuthorizationException $e) {
                            static::refusal($e);

                            return;
                        }
                        Notification::make()->success()->title('Роль видалено')->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRolePage::route('/create'),
            'edit' => EditRolePage::route('/{record}/edit'),
        ];
    }
}
