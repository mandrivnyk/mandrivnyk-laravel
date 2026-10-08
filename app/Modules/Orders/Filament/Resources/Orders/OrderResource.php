<?php

namespace App\Modules\Orders\Filament\Resources\Orders;

use App\Modules\Customers\Filament\ClientSearch;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\OrderDepositPresenter;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Modules\Orders\Filament\OrderFormDeposit;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Models\CatalogueProduct;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-60-orders-admin.md: the list and card of orders, read-only.
 * No delete page; the edit page (P-132) opens for orders of ours only. Status moves only through the card's buttons
 * (P-84, {@see Concerns\TransitionsOrder}), any status into any other, and not
 * on imported orders (P-85). P-86 adds the one way in: an order taken by
 * phone ({@see CreateOrder}); `OrderPolicy::create` gates it.
 */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Замовлення';

    protected static ?string $modelLabel = 'замовлення';

    protected static ?string $pluralModelLabel = 'замовлення';

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * P-86: client, lines, starting status. Nothing is priced here: the preview
     * under each line is {@see OrderFormPresenter}, which asks `RentalQuote`.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Клієнт')->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                Radio::make('client_mode')
                    ->label('Клієнт')
                    ->options(['existing' => 'Наявний', 'new' => 'Новий'])
                    ->default('existing')
                    ->inline()
                    ->live()
                    ->required(),
                Select::make('client_id')
                    ->label('Знайти за телефоном або імʼям')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => OrderFormPresenter::clientOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => ($c = Client::query()->find($value)) ? OrderFormPresenter::clientLabel($c) : null)
                    ->visible(fn (Get $get): bool => $get('client_mode') !== 'new')
                    ->required(fn (Get $get): bool => $get('client_mode') !== 'new'),
                TextInput::make('new_client_name')
                    ->label('Імʼя')
                    ->maxLength(255)
                    ->visible(fn (Get $get): bool => $get('client_mode') === 'new')
                    ->required(fn (Get $get): bool => $get('client_mode') === 'new'),
                TextInput::make('new_client_phone')
                    ->label('Телефон')
                    ->extraInputAttributes(['inputmode' => 'tel'])
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->helperText(fn (Get $get): ?string => OrderFormPresenter::twinNote($get('new_client_phone')))
                    ->visible(fn (Get $get): bool => $get('client_mode') === 'new')
                    ->required(fn (Get $get): bool => $get('client_mode') === 'new'),
            ]),
            Section::make('Позиції')->columnSpanFull()->extraAttributes(['class' => 'adm-ord-lines'])->schema([
                Grid::make(['default' => 1, 'sm' => 2])->schema(OrderFormDates::sharedFields(todayByDefault: true)),
                Repeater::make('items')
                    ->columns(['default' => 1, 'sm' => 4])
                    ->label('Позиції прокату')
                    ->addActionLabel('Додати позицію')
                    ->minItems(1)
                    ->defaultItems(1)
                    ->required()
                    ->schema([
                        Select::make('product_id')
                            ->label('Товар')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => OrderFormPresenter::productOptions($search))
                            ->getOptionLabelUsing(fn ($value): ?string => ($p = CatalogueProduct::query()->find($value)) ? OrderFormPresenter::productName($p) : null)
                            ->live()
                            ->required()
                            ->columnSpan(['sm' => 3]),
                        TextInput::make('quantity')->label('Кількість')->numeric()->integer()->minValue(1)->default(1)->live(onBlur: true)->required(),
                        ...OrderFormDates::lineFields(),
                        View::make('filament.orders.create-line')->columnSpanFull()->viewData(fn (Get $get, Component $component): array => [
                            'line' => OrderFormDates::previewOf($get),
                            'first' => OrderFormDates::isFirstLine($get, $component),
                            'notPriced' => OrderFormPresenter::NOT_PRICED,
                            'hint' => OrderFormPresenter::CONFLICT_HINT,
                        ]),
                    ]),
                View::make('filament.orders.create-total')->viewData(fn (Get $get): array => [
                    'total' => OrderFormPresenter::orderTotal(OrderFormDates::linesOf($get)),
                ]),
            ]),
            OrderFormDeposit::section(edit: false),
            Section::make('Статус')->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                Select::make('status')
                    ->label('Статус на початку')
                    ->options(collect(app(OrderStatusLabels::class)->ordered())->mapWithKeys(fn (OrderStatus $s): array => [$s->value => OrderCardPresenter::statusLabel($s)])->all())
                    ->default(OrderStatus::Processing->value)
                    ->required(),
            ]),
        ]);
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
     * Six read-only blocks, in the order the owner reads them (P-158): who, what, the deposit, the delivery, the journal. Everything below is `View` components over data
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
            Section::make('Застава')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.orders.deposit')->viewData(fn (?Order $record): array => [
                        'deposit' => $record ? OrderDepositPresenter::card($record) : null,
                    ]),
                ]),
            Section::make('Доставка')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.orders.delivery')->viewData(fn (?Order $record): array => ['order' => $record]),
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
            // P-66: a phone-like query goes whole to the client's phone_key, a
            // name is searched word by word, in any order.
            ->searchable()
            // P-93: the same box also takes an order number, in any of its written
            // forms (2050, #1002050, 1002050); a number adds rows, it removes none.
            ->searchUsing(function (Builder $query, string $search): void {
                $numbers = OrderNumber::candidates($search);

                $query->where(function (Builder $match) use ($search, $numbers): void {
                    $match->whereHas('customer', fn (Builder $client) => ClientSearch::apply($client, $search));

                    if ($numbers !== []) {
                        $match->orWhereIn('number', $numbers);
                    }
                });
            })
            ->columns([
                // The only column that cannot be hidden: the list is the left half
                // of the list-and-card pair and a row in it is what gets selected,
                // so with every column hidden there would be nothing to click (P-71).
                // P-93/P-98: stored as `number`, shown through the format from the settings.
                TextColumn::make('number')
                    ->label('№')
                    ->state(fn (Order $record): ?string => OrderNumber::format($record->number))
                    ->placeholder(OrderCardPresenter::NUMBER_NONE),
                // P-71: short date, no time and a two-digit year, to leave the
                // width to the name and the sum. The sort still uses the full value.
                TextColumn::make('created_at')
                    ->label('Дата')
                    ->dateTime('d.m.y')
                    ->sortable()
                    ->toggleable(),
                // Phone first: it is the only way a manager recognises a caller
                // (clients-schema.md, no e-mail anywhere). Shown without the
                // country prefix (P-71); the search still reads `phone_key`.
                TextColumn::make('customer.phone')
                    ->label('Телефон')
                    ->placeholder('—')
                    ->state(fn (Order $record): ?string => OrderCardPresenter::shortPhone($record->customer?->phone))
                    ->toggleable(),
                TextColumn::make('customer.name')
                    ->label('Клієнт')
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('total_amount')
                    ->label('Сума')
                    ->state(fn (Order $record): ?string => OrderCardPresenter::money($record->total_amount))
                    ->alignEnd()
                    // P-155: a sum is read whole or not at all; "4 0" is 40, 400 or 4000.
                    ->extraCellAttributes(['class' => 'adm-ord-sum'])
                    ->toggleable(),
                TextColumn::make('items_count')
                    ->label('Позицій')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('channel')
                    ->label('Канал')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (Order $record): string => OrderCardPresenter::channelLabel($record->channel)),
                // P-149: only an order that departs from the deposit rule gets a word here.
                TextColumn::make('deposit_custom_note')
                    ->label('Умови')
                    ->badge()
                    ->color('warning')
                    ->state(fn (Order $record): ?string => OrderDepositPresenter::listMark($record))
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->wrap()
                    ->toggleable()
                    ->color(fn (Order $record): ?string => OrderCardPresenter::statusColor($record->status))
                    ->icon(fn (Order $record): ?string => OrderCardPresenter::statusIcon($record->status))
                    ->state(fn (Order $record): string => OrderCardPresenter::statusLabel($record->status)),
            ])
            ->recordActions([
                Action::make('select')
                    ->label('Відкрити')
                    ->iconButton()
                    ->icon(Heroicon::OutlinedEye)
                    ->tooltip('Відкрити')
                    ->action(fn (Order $record, $livewire) => $livewire->selectOrder($record->id)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'create' => CreateOrder::route('/create'),
            'view' => ViewOrder::route('/{record}'),
            'edit' => EditOrder::route('/{record}/edit'),
        ];
    }
}
