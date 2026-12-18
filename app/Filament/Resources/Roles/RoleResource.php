<?php

namespace App\Filament\Resources\Roles;

use App\Access\AccessJournal;
use App\Access\AccessRefused;
use App\Access\Actions\DeleteRole;
use App\Access\Power;
use App\Access\PowerLayout;
use App\Access\PowerMenu;
use App\Filament\Resources\Roles\Pages\CreateRolePage;
use App\Filament\Resources\Roles\Pages\EditRolePage;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\SentenceCaseResource;
use App\Models\Role;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

/**
 * P-258 / ADR 0031 items 1, 5, 6: where the owner makes a role from the eight powers. This is only
 * the SHOW. Every rule (who may change access, the built-in role is not edited or deleted, a held
 * role is not deleted, the last full access stays) lives in App\Access\Actions and is CALLED from
 * here with the real user as the actor; nothing in this file decides "may" and nothing writes the
 * role tables. The code of a role is never shown: a person named the role, not the key.
 * Opened by full access only, not by a power ({@see PowerLayout::fullAccessOnly()}).
 */
class RoleResource extends SentenceCaseResource
{
    protected static ?string $model = Role::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Ролі');
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 895;

    public static function getModelLabel(): string
    {
        return __('роль');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ролі');
    }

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
        return array_combine(Power::values(), array_map(fn (Power $p) => $p->translated(), Power::cases()));
    }

    /**
     * P-276: under each tick, the menu entries it opens, read from the layout ({@see PowerMenu}), never
     * written here. A power that opens none says so instead of staying silent.
     *
     * @return array<string, string> power code => the sentence under its tick
     */
    public static function powerDescriptions(): array
    {
        $out = [];
        foreach (Power::cases() as $power) {
            $screens = PowerMenu::screensOf($power);
            $out[$power->value] = $screens === []
                ? __('Не відкриває жодного екрана: поки що нічого не стереже, тож екрани «:power» бачить кожен працівник — з цією галочкою й без неї.', ['power' => $power->translated()])
                : __('Відкриває: :screens.', ['screens' => implode(', ', $screens)]);
        }

        return $out;
    }

    /** P-276: the screens that no tick opens, said once under the list. */
    public static function fullAccessOnlyNote(): string
    {
        $words = array_map(fn (string $w) => '«'.$w.'»', PowerMenu::fullAccessOnlyScreens());

        // P-280: three screens now (roles, users, journals): commas, then " і " before the last. For two it is as before.
        $said = count($words) > 1 ? implode(', ', array_slice($words, 0, -1)).' '.__('і').' '.end($words) : ($words[0] ?? '');

        return __(':screens не дає жодна галочка — їх відкриває лише повний доступ.', ['screens' => $said]);
    }

    /** The refusal of an action, in the words the action gave, on the screen instead of a white page. */
    public static function refusal(AccessRefused|AuthorizationException $e): void
    {
        Notification::make()->danger()->title(__('Не вдалося'))->body($e->getMessage())->persistent()->send();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(fn () => __('Назва ролі'))->required()->maxLength(64),
            CheckboxList::make('powers')->label(fn () => __('Що може ця роль'))
                ->options(static::powerOptions())
                ->descriptions(static::powerDescriptions())
                ->helperText(static::fullAccessOnlyNote())
                ->columns(2)
                ->bulkToggleable(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(fn () => __('Назва'))->weight('bold'),
                TextColumn::make('is_builtin')->label('')->badge()->toggleable()
                    ->formatStateUsing(fn (bool $state) => $state ? __('Вбудована') : '')
                    ->color('gray'),
                TextColumn::make('power_codes')->label(fn () => __('Повноваження'))->wrap()->toggleable()
                    ->state(function (Role $role): string {
                        if ($role->is_builtin) {
                            return __('Усі повноваження');
                        }
                        $held = array_filter(explode(',', (string) $role->getAttribute('power_codes')));
                        $labels = array_map(fn (Power $p) => $p->translated(), array_values(array_filter(Power::cases(), fn (Power $p) => in_array($p->value, $held, true))));

                        return $labels === [] ? __('Жодного') : implode(', ', $labels);
                    }),
                TextColumn::make('holders_count')->label(fn () => __('Користувачів'))->toggleable(),
            ])
            ->recordActions([
                EditAction::make()->label(fn () => __('Змінити')),
                Action::make('journal')->label(fn () => __('Журнал'))->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                    ->modalHeading(fn (Role $record) => __('Журнал ролі «:name»', ['name' => $record->name]))
                    ->modalContent(fn (Role $record) => view('filament.access.journal', ['journal' => AccessJournal::about($record)]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Закрити')),
                Action::make('remove')->label(fn () => __('Видалити'))->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Role $record): void {
                        try {
                            (new DeleteRole)(auth()->user(), $record);
                        } catch (AccessRefused|AuthorizationException $e) {
                            static::refusal($e);

                            return;
                        }
                        Notification::make()->success()->title(__('Роль видалено'))->send();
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
