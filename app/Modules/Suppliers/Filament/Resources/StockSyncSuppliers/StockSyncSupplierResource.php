<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers;

use App\Access\PowerLayout;
use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Suppliers\Enums\StockSyncAuth;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\EditStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncSuppliers;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-516: the one place where the owner types the entrance of a supplier profile.
 *
 * Only the four credential columns and the switch; the thirty other columns stay with the commands. No
 * create (profiles come from `suppliers:presets:import`) and no delete.
 *
 * THE PASSWORD IS WRITE-ONLY. `$hidden` on the model keeps it out of toArray(), but a form reads attributes
 * directly, so an ordinary field would put the decrypted password into the page. Therefore the secret fields
 * carry names that are NOT columns (`new_password`, `new_extra`): nothing can fill them from the record, and
 * the edit page maps them to the columns only when something was typed. `auth_extra` is treated the same way
 * (in the legacy it holds the fields of the login form). The login and `auth_url` are plain, visible fields.
 */
class StockSyncSupplierResource extends SentenceCaseResource
{
    protected static ?string $model = StockSyncSupplier::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $navigationLabel = 'Постачальники';

    // P-153: a setup screen leaves the main menu for the one group - the main menu is the daily work, and
    // SetupMenuGroupTest pins both lists. 903 puts it after the Nova Poshta directory (902), at the end.
    protected static string|\UnitEnum|null $navigationGroup = 'Наладка';

    protected static ?int $navigationSort = 903;

    protected static ?string $modelLabel = 'постачальника';

    protected static ?string $pluralModelLabel = 'постачальники';

    public const AUTH_OPTIONS = [
        'none' => 'Без входу',
        'basic' => 'Логін і пароль у запиті',
        'form' => 'Форма входу на сайті',
    ];

    /**
     * P-248 / ADR 0031: a screen is neither allowed nor forbidden by default - it lives under exactly one
     * power, and the guard of completeness only sees screens that say so with a `canAccess` of their own.
     * This one holds the entrance to a third party's site, so it goes where its menu group already is:
     * `Power::Setup`, beside the board marks and the Nova Poshta directory. P-516 named the choice for the
     * owner; `PowerLayout::fullAccessOnly()` is the other place it could live.
     */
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

    /**
     * "є" when a password is stored: the screen says that and never more. NOT about the viewer's access to this
     * screen - who may open it is a question P-516 left to the owner, and `canAccess()` is where that would live.
     */
    public static function hasCredentials(StockSyncSupplier $supplier): bool
    {
        return (string) $supplier->auth_password !== '';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(fn (?StockSyncSupplier $record): string => $record === null ? '' : $record->code.' - '.$record->name),
            Toggle::make('is_enabled')->label('Увімкнений')
                ->helperText('Збережені доступи нічого не вмикають: вмикач окремий.'),
            Select::make('auth_type')->label('Вхід')->options(self::AUTH_OPTIONS)->native(false)->required(),
            TextInput::make('auth_login')->dehydrateStateUsing(fn (?string $state): string => (string) $state)->label('Логін')->maxLength(255),
            TextInput::make('auth_url')->dehydrateStateUsing(fn (?string $state): string => (string) $state)->label('Адреса входу')->maxLength(255),
            TextInput::make('new_password')->label('Новий пароль')->password()->dehydrated()
                ->autocomplete('new-password')
                ->helperText('Порожнє поле не змінює збереженого пароля.'),
            Text::make(fn (?StockSyncSupplier $record): string => $record !== null && self::hasCredentials($record) ? 'Пароль збережено' : 'Пароля немає'),
            Textarea::make('new_extra')->label('Додаткові параметри входу (JSON)')->rows(3)->dehydrated()
                ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                    if (filled($value) && ! is_array(json_decode((string) $value, true))) {
                        $fail('Це має бути JSON-обʼєкт, наприклад {"ключ": "значення"}.');
                    }
                })
                ->helperText('Порожнє поле не змінює збереженого.'),
            Text::make(fn (?StockSyncSupplier $record): string => $record !== null && ! empty($record->auth_extra) ? 'Додаткові параметри збережено' : 'Додаткових параметрів немає'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('code')->label('Код'),
                TextColumn::make('name')->label('Назва')->toggleable(),
                IconColumn::make('is_enabled')->label('Увімкнений')->boolean()->toggleable(),
                TextColumn::make('auth_type')->label('Вхід')->toggleable()
                    ->formatStateUsing(fn ($state): string => self::AUTH_OPTIONS[$state instanceof StockSyncAuth ? $state->value : (string) $state] ?? (string) $state),
                TextColumn::make('credentials')->label('Доступи')->toggleable()
                    ->state(fn (StockSyncSupplier $record): string => self::hasCredentials($record) ? 'є' : 'немає'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockSyncSuppliers::route('/'),
            'edit' => EditStockSyncSupplier::route('/{record}/edit'),
        ];
    }
}
