<?php

namespace App\Modules\Customers\Filament\Resources\Clients;

use App\Modules\Customers\Filament\ClientCardPresenter;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ListClients;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ViewClient;
use App\Modules\Customers\Models\Client;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-61-clients-admin.md: read-only list and card of migrated
 * clients. Merging is a decision, not a button; no create, edit or delete.
 * There is no role mechanism, so access is the panel's own `is_staff` gate
 * and nothing narrower (see the P-61 report).
 */
class ClientResource extends Resource
{
    protected static ?string $model = Client::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $navigationLabel = 'Клієнти';

    protected static ?string $modelLabel = 'клієнт';

    protected static ?string $pluralModelLabel = 'клієнти';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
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

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Хто')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.customers.who')->viewData(fn (?Client $record): array => ['client' => $record]),
                ]),
            Section::make('Звідки')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.customers.origins')->viewData(fn (?Client $record): array => ['client' => $record]),
                ]),
            Section::make('Замовлення')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.customers.orders')->viewData(fn (?Client $record): array => ['client' => $record]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // The two derived columns are subqueries inside the one main select
            // (exact, not approximate); the origin links are one extra query.
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('legacyLinks')
                ->withCount('orders')
                ->withMax('rentalBookings', 'date_from'))
            ->defaultSort(fn (Builder $query) => $query->orderBy('name')->orderBy('id'))
            ->searchPlaceholder('Телефон, імʼя')
            // Filament splits a query on spaces and ANDs the words; "+38 (067) 123-45-67"
            // would then be three fragments, none of which is a phone_key, and a client
            // stored as "0671234567" would never be found. The whole string is normalised
            // as one instead.
            ->splitSearchTerms(false)
            ->columns([
                TextColumn::make('name')
                    ->label('Імʼя')
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('name', 'like', "%{$search}%"))
                    ->sortable(),
                // Phone is the only way to recognise a person (no e-mail in any
                // record). Same normalisation as the order list: `phone_key`
                // holds the last nine digits. Shown as the person wrote it.
                TextColumn::make('phone')
                    ->label('Телефон')
                    ->placeholder('—')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $digits = preg_replace('/\D+/', '', $search) ?? '';

                        return $query->where(function (Builder $q) use ($search, $digits): void {
                            $q->where('phone', 'like', "%{$search}%");

                            if (strlen($digits) >= 9) {
                                $q->orWhere('phone_key', substr($digits, -9));
                            } elseif ($digits !== '') {
                                // The key has no national trunk zero: "067 123" is "67123" there.
                                $fragment = preg_replace('/^0/', '', $digits);
                                if ($fragment !== '') {
                                    $q->orWhere('phone_key', 'like', "%{$fragment}%");
                                }
                            }
                        });
                    }),
                TextColumn::make('source_site')
                    ->label('Сайт')
                    ->state(fn (Client $record): string => ClientCardPresenter::origins($record->legacyLinks)),
                TextColumn::make('orders_count')
                    ->label('Замовлень'),
                TextColumn::make('rental_bookings_max_date_from')
                    ->label('Остання оренда')
                    ->date('d.m.Y')
                    ->placeholder(''),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClients::route('/'),
            'view' => ViewClient::route('/{record}'),
        ];
    }
}
