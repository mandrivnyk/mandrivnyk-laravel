<?php

namespace App\Modules\Customers\Filament\Resources\Clients;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Customers\ClientJournal;
use App\Modules\Customers\Filament\ClientCardPresenter;
use App\Modules\Customers\Filament\ClientSearch;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ClaimsAwaiting;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ListClients;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ViewClient;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\AccountClaimAttempt;
use App\Modules\Customers\Models\Client;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * docs/tasks/P-61-clients-admin.md: read-only list and card of migrated
 * clients. Merging is a decision, not a button; no create, edit or delete.
 * P-67 / ADR 0028: access is narrower than the panel's gate (any role with a power),
 * `ClientPolicy` lets in only the roles that hold the Clients power.
 */
class ClientResource extends SentenceCaseResource
{
    protected static ?string $model = Client::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Клієнти');
    }

    public static function getModelLabel(): string
    {
        return __('клієнта');
    }

    public static function getPluralModelLabel(): string
    {
        return __('клієнти');
    }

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
            Section::make(__('Хто'))
                ->columnSpanFull()
                ->schema([
                    View::make('filament.customers.who')->viewData(fn (?Client $record): array => ['client' => $record]),
                ]),
            Section::make(__('Звідки'))
                ->columnSpanFull()
                ->schema([
                    View::make('filament.customers.origins')->viewData(fn (?Client $record): array => ['client' => $record]),
                ]),
            // P-278: the old names and phones live here; the card is gated by ClientPolicy::view, and so is this.
            Section::make(__('Виправлення даних'))
                ->columnSpanFull()
                ->schema([
                    View::make('filament.customers.journal')->viewData(fn (?Client $record): array => ['journal' => ClientJournal::about($record)]),
                ]),
            // P-426: who claimed the history on this number, what was given and kept back, and whether it was taken back.
            Section::make(__('Привласнення історії'))
                ->columnSpanFull()
                ->schema([
                    View::make('filament.customers.claims')->viewData(fn (?Client $record): array => ['claims' => self::claimsOn($record), 'attempts' => self::attemptsOn($record)]),
                ]),
            Section::make(__('Замовлення'))
                ->columnSpanFull()
                ->schema([
                    View::make('filament.customers.orders')->viewData(fn (?Client $record): array => ['client' => $record]),
                ]),
        ]);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, AccountClaim> the claims made on the number of this client */
    public static function claimsOn(?Client $client): \Illuminate\Database\Eloquent\Collection
    {
        if ($client?->phone_key === null) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return AccountClaim::query()->where('phone_key', $client->phone_key)->with(['account', 'revokedBy', 'reinstatements.user'])->orderByDesc('id')->get();
    }

    /**
     * P-430: the REFUSED attempts on the number of this client, one line per account: who, how many, what came of them, the last time.
     *
     * @return Collection<int, object>
     */
    public static function attemptsOn(?Client $client): Collection
    {
        if ($client?->phone_key === null) {
            return collect();
        }

        return AccountClaimAttempt::query()->where('phone_key', $client->phone_key)->with('account')->orderBy('id')->get()
            ->groupBy('customer_account_id')->map(fn ($rows) => (object) [
                'account' => $rows->first()->account,
                'wrong' => $rows->where('outcome', AccountClaimAttempt::WRONG_FACT)->count(),
                'locked' => $rows->where('outcome', AccountClaimAttempt::LOCKED)->count(),
                'over_limit' => $rows->where('outcome', AccountClaimAttempt::OVER_LIMIT)->count(),
                'last' => $rows->last()->created_at,
            ])->sortByDesc('last')->values();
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
            ->searchPlaceholder(__('Телефон, імʼя'))
            // P-66: not Filament's per-column word splitting. A phone-like query
            // goes whole to phone_key, a name is searched word by word.
            ->searchable()
            ->searchUsing(fn (Builder $query, string $search) => ClientSearch::apply($query, $search))
            ->columns([
                // The only column that cannot be hidden (P-80): a row is what gets
                // opened, so with every column hidden there would be nothing to click.
                // The name, not the phone: 42 of 1 941 clients have no name and 79 no
                // phone (measured 2026-10-03), and the name is what the list sorts by.
                TextColumn::make('name')
                    ->label(fn () => __('Імʼя'))
                    ->placeholder('—')
                    ->sortable(),
                // Phone is the only way to recognise a person (no e-mail in any
                // record). Same normalisation as the order list: `phone_key`
                // holds the last nine digits. Shown as the person wrote it.
                TextColumn::make('phone')
                    ->label(fn () => __('Телефон'))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('source_site')
                    ->label(fn () => __('Сайт'))
                    ->state(fn (Client $record): string => ClientCardPresenter::origins($record->legacyLinks))
                    ->toggleable(),
                // A zero for a shop client is a fact about our migration, not about
                // the person: the shop database is not imported yet.
                TextColumn::make('orders_count')
                    ->label(fn () => __('Замовлень'))
                    ->description(fn (Client $record): ?string => ClientCardPresenter::zeroOrdersNote($record))
                    ->toggleable(),
                TextColumn::make('rental_bookings_max_date_from')
                    ->label(fn () => __('Остання оренда'))
                    ->date('d.m.Y')
                    ->placeholder('')
                    ->toggleable(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClients::route('/'),
            'claims' => ClaimsAwaiting::route('/claims'),
            'view' => ViewClient::route('/{record}'),
        ];
    }
}
