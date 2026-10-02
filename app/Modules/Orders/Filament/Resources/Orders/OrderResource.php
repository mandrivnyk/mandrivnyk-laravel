<?php

namespace App\Modules\Orders\Filament\Resources\Orders;

use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use BackedEnum;
use Filament\Actions\Action;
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
 * docs/tasks/P-60-orders-admin.md: the read-only list and card of migrated
 * orders. No create, edit or delete page and no status actions: the
 * ADR 0010 ladder lives together with displacement rules that do not exist
 * yet, so buttons first would mean invented rules.
 */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Замовлення';

    protected static ?string $modelLabel = 'замовлення';

    protected static ?string $pluralModelLabel = 'замовлення';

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

    /**
     * Everything the card blocks read, loaded once for one order: the number
     * of queries must not grow with the number of items, events or product
     * images (P-60, P-69). `orders_count` on the customer feeds the
     * "new client" mark.
     */
    public static function loadCard(Order $order): Order
    {
        $order->load([
            'customer' => fn ($query) => $query->withCount('orders'),
            'items' => fn ($query) => $query->orderBy('id'),
            'items.rentalBooking',
            'items.product.translations',
            'items.product.images',
            'events' => fn ($query) => $query->orderBy('occurred_at')->orderBy('id'),
            'events.actor',
        ]);

        return $order;
    }

    /**
     * Four read-only blocks. Everything below is `View` components over data
     * the page already loaded (see `with()` below): no template fires a query.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Замовлення')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.orders.order')->viewData(fn (?Order $record): array => ['order' => $record]),
                ]),
            Section::make('Доставка')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.orders.delivery')->viewData(fn (?Order $record): array => ['order' => $record]),
                ]),
            Section::make('Клієнт')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.orders.client')->viewData(fn (?Order $record): array => ['order' => $record]),
                ]),
            Section::make('Позиції')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.orders.items')->viewData(fn (?Order $record): array => [
                        'groups' => $record ? OrderCardPresenter::itemGroups($record) : null,
                    ]),
                ]),
            Section::make('Події')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.orders.events')->viewData(fn (?Order $record): array => ['order' => $record]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // One query per relation for the whole page, never one per row:
            // the count is a subquery inside the main select.
            ->modifyQueryUsing(fn (Builder $query) => $query->with('customer')->withCount('items'))
            // P-69: a click on a row selects the order in the panel beside the
            // list; Livewire keeps the page, only the card re-renders.
            ->recordAction('select')
            ->recordClasses(fn (Order $record, $livewire): ?string => property_exists($livewire, 'orderId') && $livewire->orderId === $record->id
                ? 'fi-orders-row-selected'
                : null)
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->searchPlaceholder('Телефон, імʼя')
            ->columns([
                TextColumn::make('legacy_id')
                    ->label('№')
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label('Дата')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                // Phone first: it is the only way a manager recognises a caller
                // (clients-schema.md, no e-mail anywhere). `phone_key` holds the
                // last nine digits, so a typed number is matched on both.
                TextColumn::make('customer.phone')
                    ->label('Телефон')
                    ->placeholder('—')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $digits = preg_replace('/\D+/', '', $search) ?? '';

                        return $query->whereHas('customer', function (Builder $client) use ($search, $digits): void {
                            $client->where(function (Builder $q) use ($search, $digits): void {
                                $q->where('phone', 'like', "%{$search}%");

                                if (strlen($digits) >= 9) {
                                    $q->orWhere('phone_key', substr($digits, -9));
                                } elseif ($digits !== '') {
                                    $q->orWhere('phone_key', 'like', "%{$digits}%");
                                }
                            });
                        });
                    }),
                TextColumn::make('customer.name')
                    ->label('Клієнт')
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'customer',
                        fn (Builder $client) => $client->where('name', 'like', "%{$search}%"),
                    )),
                TextColumn::make('total_amount')
                    ->label('Сума')
                    ->state(fn (Order $record): ?string => OrderCardPresenter::money($record->total_amount))
                    ->alignEnd(),
                TextColumn::make('items_count')
                    ->label('Позицій')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('channel')
                    ->label('Канал')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (Order $record): string => OrderCardPresenter::channelLabel($record->channel)),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->state(fn (Order $record): string => OrderCardPresenter::statusLabel($record->status)),
            ])
            ->recordActions([
                Action::make('select')
                    ->label('Відкрити')
                    ->link()
                    ->action(fn (Order $record, $livewire) => $livewire->selectOrder($record->id)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }
}
