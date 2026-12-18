<?php

namespace App\Modules\Orders\Filament\Resources\Orders;

use App\Enums\OrderCardBlock;
use App\Enums\OrderCardWidth;
use App\Enums\OrderItemColumn;
use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Customers\Filament\ClientSearch;
use App\Modules\Customers\Filament\PhoneShape;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\OrderDepositPresenter;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Modules\Orders\Filament\OrderFormDeposit;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\OrderFormWidth;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\ShopTime;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * docs/tasks/P-60-orders-admin.md: the list and card of orders, read-only.
 * No delete page; the edit page (P-132) opens for orders of ours only. Status moves only through the card's buttons
 * (P-84, {@see Concerns\TransitionsOrder}), any status into any other, and not
 * on imported orders (P-85). P-86 adds the one way in: an order taken by
 * phone ({@see CreateOrder}); `OrderPolicy::create` gates it.
 */
class OrderResource extends SentenceCaseResource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function getNavigationLabel(): string|Htmlable
    {
        /*
         * P-673: the menu says ORDERS, plural, and Ukrainian spells that exactly like the singular,
         * which three column headers of other screens also use («Замовлення» above the order a deposit
         * or an issuance belongs to). One key would have to be both, and English picked the wrong one:
         * the menu read «Order» until a screenshot showed it. So the role rides in the key, in brackets
         * that no screen ever shows; `lang/admin/uk.json` maps it back to the bare word.
         */
        return __('Замовлення [розділ]');
    }

    public static function getModelLabel(): string
    {
        return __('замовлення');
    }

    public static function getPluralModelLabel(): string
    {
        return __('замовлення');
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
     * P-86: client, lines, starting status. Nothing is priced here: the preview
     * under each line is {@see OrderFormPresenter}, which asks `RentalQuote`.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([OrderFormWidth::group([
            Section::make(__('Клієнт'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                Radio::make('client_mode')
                    ->label(fn () => __('Клієнт'))
                    ->options(['existing' => __('Наявний'), 'new' => __('Новий')])
                    ->default('existing')
                    ->inline()
                    ->live()
                    ->required(),
                Select::make('client_id')
                    ->label(fn () => __('Знайти за телефоном або імʼям'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => OrderFormPresenter::clientOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => ($c = Client::query()->find($value)) ? OrderFormPresenter::clientLabel($c) : null)
                    ->visible(fn (Get $get): bool => $get('client_mode') !== 'new')
                    ->required(fn (Get $get): bool => $get('client_mode') !== 'new'),
                TextInput::make('new_client_name')
                    ->label(fn () => __('Імʼя'))
                    ->maxLength(255)
                    ->visible(fn (Get $get): bool => $get('client_mode') === 'new')
                    ->required(fn (Get $get): bool => $get('client_mode') === 'new'),
                PhoneShape::field(TextInput::make('new_client_phone'))
                    ->label(fn () => __('Телефон'))
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->helperText(fn (Get $get): ?string => OrderFormPresenter::twinNote($get('new_client_phone')) ?? PhoneShape::hint())
                    ->visible(fn (Get $get): bool => $get('client_mode') === 'new')
                    ->required(fn (Get $get): bool => $get('client_mode') === 'new'),
            ]),
            Section::make(__('Позиції'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-lines'])->schema([
                Grid::make(['default' => 1, 'sm' => 2])->schema(OrderFormDates::sharedFields(todayByDefault: true)),
                Repeater::make('items')
                    ->columns(['default' => 1, 'sm' => 4])
                    ->label(fn () => __('Позиції прокату'))
                    ->addActionLabel(__('Додати позицію'))
                    ->minItems(1)
                    ->defaultItems(1)
                    ->required()
                    ->schema([
                        Select::make('product_id')
                            ->label(fn () => __('Товар'))
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => OrderFormPresenter::productOptions($search))
                            ->getOptionLabelUsing(fn ($value): ?string => ($p = CatalogueProduct::query()->find($value)) ? OrderFormPresenter::productName($p) : null)
                            ->live()
                            ->required()
                            ->columnSpan(['sm' => 3]),
                        TextInput::make('quantity')->label(fn () => __('Кількість'))->numeric()->integer()->minValue(1)->default(1)->live(onBlur: true)->required(),
                        ...OrderFormDates::lineFields(),
                        View::make('filament.orders.create-line')->columnSpanFull()->viewData(fn (Get $get, Component $component, $livewire): array => [
                            'recorded' => $livewire->lostDemandRecorded ?? [],
                            'line' => OrderFormDates::previewOf($get),
                            'first' => OrderFormDates::isFirstLine($get, $component),
                            'notPriced' => __('Для цього строку тариф не налаштований: замовлення з цією позицією не збережеться.'),
                            'hint' => __('Збереження це не забороняє: рішення за вами.'),
                        ]),
                    ]),
                View::make('filament.orders.create-total')->viewData(fn (Get $get): array => [
                    'total' => OrderFormPresenter::orderTotal(OrderFormDates::linesOf($get)),
                ]),
            ]),
            OrderFormDeposit::section(edit: false),
            Section::make(__('Звідки замовлення'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                // P-221: a fact somebody names. The default is the commonest one at the rental
                // point (the client comes in); choosing "Не вказано" stores nothing, not a guess.
                Select::make('channel')
                    ->label(fn () => __('Канал'))
                    ->options(fn (): array => OrderCardPresenter::channelOptions())
                    ->default(OrderChannel::WalkIn->value)
                    ->placeholder(__('Не вказано')),
            ]),
            Section::make(__('Статус'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                // P-174: buttons, not a list. Every part comes from the statuses' settings
                // (P-91): the words, the order (`sort_order`), the colour and the icon. A
                // status with no colour is drawn gray, Filament's neutral, never an invented one.
                ToggleButtons::make('status')
                    ->label(fn () => __('Статус на початку'))
                    ->inline()
                    ->options(fn (): array => collect(app(OrderStatusLabels::class)->ordered())->mapWithKeys(fn (OrderStatus $s): array => [$s->value => OrderCardPresenter::statusLabel($s)])->all())
                    ->colors(fn (): array => collect(app(OrderStatusLabels::class)->ordered())->mapWithKeys(fn (OrderStatus $s): array => [$s->value => OrderCardPresenter::statusColor($s) ?? 'gray'])->all())
                    ->icons(fn (): array => collect(app(OrderStatusLabels::class)->ordered())->filter(fn (OrderStatus $s): bool => OrderCardPresenter::statusIcon($s) !== null)->mapWithKeys(fn (OrderStatus $s): array => [$s->value => OrderCardPresenter::statusIcon($s)])->all())
                    ->default(OrderStatus::Processing->value)
                    ->required(),
            ]),
        ])]);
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
            'items.variant.translations',
            'items.product.translations',
            'items.product.images',
            'events' => fn ($query) => $query->orderBy('occurred_at')->orderBy('id'),
            'events.actor',
        ]);

        return $order;
    }

    /**
     * Six read-only blocks. Their order is the viewer's own (P-159, the default is the
     * one the owner named in P-158: who, what, the deposit, the delivery, the journal),
     * read from the user the request already holds: no query. All six are always drawn;
     * the order never hides a block. Everything below is `View` components over data
     * the page already loaded (see `loadCard()`): no template fires a query.
     *
     * The wrapper carries the drag (SortableJS, loaded panel-wide by `filament/support`,
     * as in the gallery of P-28), gripped by the grip at the top left of a block (P-252), not by its header. The drop is sent to
     * `ViewOrder::reorderCardBlocks()`; when it answers anything but `true` the blocks
     * jump back to where they stood (P-134), and the page says why (P-135).
     */
    public static function infolist(Schema $schema): Schema
    {
        $blocks = [
            OrderCardBlock::Order->value => fn (): Section => Section::make(fn (?Order $record) => OrderCardPresenter::orderHeading($record))->key('order-card-order')->schema([
                View::make('filament.orders.order')->viewData(fn (?Order $record): array => ['order' => $record]),
            ]),
            OrderCardBlock::Client->value => fn (): Section => Section::make(fn (?Order $record) => OrderCardPresenter::clientHeading($record))->key('order-card-client')->schema([]),
            OrderCardBlock::Items->value => fn (): Section => Section::make(__('Позиції'))->schema([
                View::make('filament.orders.items')->viewData(fn (?Order $record): array => [
                    'groups' => $record ? OrderCardPresenter::itemGroups($record) : null,
                    'orderId' => $record?->getKey(),
                    'columns' => Auth::user()?->orderItemColumns() ?? OrderItemColumn::defaultOrder(),
                    'reorderable' => true,
                ]),
            ]),
            OrderCardBlock::Deposit->value => fn (): Section => Section::make(fn (?Order $record) => OrderCardPresenter::depositHeading($record))->key('order-card-deposit')->schema([
                View::make('filament.orders.deposit')->viewData(fn (?Order $record): array => [
                    'deposit' => $record ? OrderDepositPresenter::card($record) : null,
                ]),
            ]),
            OrderCardBlock::Delivery->value => fn (): Section => Section::make(__('Доставка'))->schema([
                View::make('filament.orders.delivery')->viewData(fn (?Order $record): array => ['order' => $record]),
            ]),
            OrderCardBlock::Events->value => fn (): Section => Section::make(__('Події'))->schema([
                View::make('filament.orders.events')->viewData(fn (?Order $record): array => ['order' => $record]),
            ]),
        ];

        $spans = Auth::user()?->orderCardSpans() ?? OrderCardBlock::spans(null);
        $width = Auth::user()?->orderCardWidth() ?? OrderCardWidth::Narrow;
        // P-295: the card always declares both columns; whether two are drawn is the CSS's call (a container of 1400 px).
        // A block's own width is its own mark, so the button of a block changes that block and no other.
        $columns = OrderCardBlock::MAX_SPAN;

        return $schema->components([
            Group::make(array_map(
                fn (OrderCardBlock $block): Section => $blocks[$block->value]()
                    ->columnSpanFull()
                    ->icon(OrderCardPresenter::grip())
                    ->headerActions(array_filter([
                        OrderCardPresenter::spanAction($block, $spans[$block->value]),
                        // P-297: the block that the CSS forces wide says why its width is not chosen there.
                        $block === OrderCardBlock::Items ? OrderCardPresenter::spanNote($block) : null,
                    ]))
                    ->extraAttributes(
                        ['data-card-block' => $block->value, 'class' => 'adm-ord-draggable']
                        + ['data-card-span' => $spans[$block->value]] + ($block === OrderCardBlock::Items ? ['data-card-needs-wide' => ''] : []),
                    ),
                array_map(OrderCardBlock::from(...), array_keys($spans)),
            ))
                ->columnSpanFull()
                ->extraAttributes([
                    // P-158: the width lives here, inside the component, because the layout's
                    // own width class is drawn only on a full page load and never on an action.
                    'class' => 'adm-ord-card adm-ord-card--'.$width->value,
                    'data-card-blocks' => '',
                    'data-card-columns' => $columns,
                    'x-data' => "{ before: [], list() { return this.\$el.querySelector('.fi-grid') }, keys() { return Array.from(this.list().children).map((c) => c.querySelector('[data-card-block]').dataset.cardBlock) } }",
                    'x-init' => "Sortable.create(list(), { handle: '.adm-ord-grip', draggable: '.fi-grid-col', animation: 150, onStart: () => { before = keys() }, onEnd: async () => { let saved = false; try { saved = (await \$wire.reorderCardBlocks(keys())) === true } catch (e) {} if (! saved) { before.forEach((k) => list().appendChild(list().querySelector('[data-card-block=' + k + ']').closest('.fi-grid-col'))) } } })",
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
            ->searchPlaceholder(__('Телефон, імʼя'))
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
                    ->state(fn (Order $record): ?string => OrderCardPresenter::numberLabel($record->number, false))
                    ->placeholder(fn () => __(OrderCardPresenter::NUMBER_NONE)),
                // P-71: short date, no time and a two-digit year, to leave the
                // width to the name and the sum. The sort still uses the full value.
                TextColumn::make('created_at')
                    ->label(fn () => __('Дата'))
                    ->dateTime('d.m.y')->timezone(ShopTime::zone())
                    ->sortable()
                    ->toggleable(),
                // Phone first: it is the only way a manager recognises a caller
                // (clients-schema.md, no e-mail anywhere). Shown without the
                // country prefix (P-71); the search still reads `phone_key`.
                TextColumn::make('customer.phone')
                    ->label(fn () => __('Телефон'))
                    ->placeholder('—')
                    ->state(fn (Order $record): ?string => OrderCardPresenter::shortPhone($record->customer?->phone))
                    // P-241: hidden until switched on, it was eating the width; the search still reads it.
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('customer.name')
                    ->label(fn () => __('Клієнт'))
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('total_amount')
                    ->label(fn () => __('Сума'))
                    ->state(fn (Order $record): ?string => OrderCardPresenter::money($record->total_amount))
                    ->alignEnd()
                    // P-155: a sum is read whole or not at all; "4 0" is 40, 400 or 4000.
                    ->extraCellAttributes(['class' => 'adm-ord-sum'])
                    ->toggleable(),
                TextColumn::make('items_count')
                    ->label(fn () => __('Позицій'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('channel')
                    ->label(fn () => __('Канал'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (Order $record): string => OrderCardPresenter::channelLabel($record->channel)),
                // P-149: only an order that departs from the deposit rule gets a word here.
                TextColumn::make('deposit_custom_note')
                    ->label(fn () => __('Умови'))
                    ->badge()
                    ->color('warning')
                    ->state(fn (Order $record): ?string => OrderDepositPresenter::listMark($record))
                    ->toggleable(),
                TextColumn::make('status')
                    ->label(fn () => __('Статус'))
                    ->badge()
                    ->wrap()
                    ->toggleable()
                    ->color(fn (Order $record): ?string => OrderCardPresenter::statusColor($record->status))
                    ->icon(fn (Order $record): ?string => OrderCardPresenter::statusIcon($record->status))
                    ->state(fn (Order $record): string => OrderCardPresenter::statusLabel($record->status)),
            ])
            ->recordActions([
                Action::make('select')
                    ->label(fn () => __('Відкрити'))
                    ->iconButton()
                    ->icon(Heroicon::OutlinedEye)
                    ->tooltip(__('Відкрити'))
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
