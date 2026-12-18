<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Modules\Customers\Filament\PhoneShape;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\ChannelCorrection;
use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\EditedOrder;
use App\Modules\Orders\Actions\EditOrder as EditOrderAction;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Actions\OrderLineRefused;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Filament\Concerns\SwitchesOrderFormWidth;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Modules\Orders\Filament\OrderFormDeposit;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\OrderFormWidth;
use App\Modules\Orders\Filament\RecordsLostDemand;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\CatalogueProduct;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Gate;

/**
 * docs/tasks/P-132-edit-order.md: the screen collects the form and calls
 * {@see EditOrderAction}; prices, bookings, the event and the actor are its work.
 *
 * There is no price field anywhere on it: a line's price is shown under the
 * line, read from `RentalQuote` through {@see OrderFormPresenter}. Status,
 * and the fleet are not here (other actions own them). Delivery is (P-269): typed by
 * the manager, fields by method, never into the sum; `shipping_amount` has no field.
 *
 * An imported order (`legacy_id`, ADR 0029) never gets the form: the page
 * sends the manager back to the card with the reason and where to fix it now.
 */
class EditOrder extends EditRecord
{
    use RecordsLostDemand, SwitchesOrderFormWidth;

    protected static string $resource = OrderResource::class;

    private ?EditedOrder $edited = null;

    public function mount(int|string $record): void
    {
        $order = Order::query()->findOrFail($record);

        // The role is checked before the border: someone without access learns nothing about the order.
        Gate::authorize('update', $order);

        if ($order->legacy_id !== null) {
            Notification::make()->title(__('Перенесене замовлення не редагується'))
                ->body(ImportedOrderIsReadOnly::forEdit()->translated())->danger()->persistent()->send();

            throw new HttpResponseException(redirect()->to(OrderResource::getUrl('view', ['record' => $order])));
        }

        parent::mount($record);
    }

    public function getTitle(): string
    {
        return __('Редагування замовлення');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([OrderFormWidth::group([
            Section::make(__('Клієнт'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                Radio::make('client_mode')
                    ->label(fn () => __('Клієнт'))
                    ->options(fn (?Order $record): array => self::clientModes($record))
                    ->helperText(fn (?Order $record): ?string => $record !== null && self::clientIsImported($record) ? OrderEditRefused::importedClient()->translated() : null)
                    ->default('keep')
                    ->live()
                    ->required(),
                TextInput::make('client_name')
                    ->label(fn () => __('Імʼя'))
                    ->maxLength(255)
                    ->helperText(fn () => __(self::CORRECTION_REACH))
                    ->visible(fn (Get $get): bool => $get('client_mode') === 'correct')
                    ->required(fn (Get $get): bool => $get('client_mode') === 'correct'),
                PhoneShape::field(TextInput::make('client_phone'), fn (): ?string => $this->getRecord()->customer?->phone)
                    ->label(fn () => __('Телефон'))
                    ->helperText(PhoneShape::hint())
                    ->maxLength(255)
                    ->visible(fn (Get $get): bool => $get('client_mode') === 'correct')
                    ->required(fn (Get $get): bool => $get('client_mode') === 'correct'),
                Select::make('client_id')
                    ->label(fn () => __('Знайти за телефоном або імʼям'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => OrderFormPresenter::clientOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => ($c = Client::query()->find($value)) ? OrderFormPresenter::clientLabel($c) : null)
                    ->visible(fn (Get $get): bool => $get('client_mode') === 'replace')
                    ->required(fn (Get $get): bool => $get('client_mode') === 'replace'),
            ]),
            Section::make(__('Позиції'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-lines'])->schema([
                Grid::make(['default' => 1, 'sm' => 2])->schema(OrderFormDates::sharedFields(todayByDefault: false)),
                Repeater::make('items')
                    ->columns(['default' => 1, 'sm' => 4])
                    ->label(fn () => __('Позиції прокату'))
                    ->addActionLabel(__('Додати позицію'))
                    ->minItems(1)
                    ->deletable(fn (Get $get): bool => count($get('items') ?? []) > 1)
                    ->required()
                    ->schema([
                        Hidden::make('item_id'),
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
                        View::make('filament.orders.create-line')->columnSpanFull()->viewData(fn (Get $get, Component $component, ?Order $record, $livewire): array => [
                            'recorded' => $livewire->lostDemandRecorded ?? [],
                            'line' => OrderFormDates::previewOf($get, $record?->id),
                            'fleetWarning' => OrderFormPresenter::fleetWarning($record?->id, $get('item_id')),
                            'first' => OrderFormDates::isFirstLine($get, $component),
                            'notPriced' => __('Для цього строку тариф не налаштований: замовлення з цією позицією не збережеться.'),
                            'hint' => __('Збереження це не забороняє: рішення за вами.'),
                        ]),
                    ]),
                View::make('filament.orders.create-total')->viewData(fn (Get $get, ?Order $record): array => [
                    'total' => OrderFormPresenter::orderTotal(OrderFormDates::linesOf($get), $record?->id),
                ]),
            ]),
            OrderFormDeposit::section(edit: true, exceptOrderId: fn (): ?int => $this->getRecord()?->getKey()),
            Section::make(__('Знижка'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                TextInput::make('discount_amount')
                    ->label(fn () => __('Сума знижки, грн'))
                    ->numeric()
                    ->minValue(0)
                    ->default(0)
                    ->live(onBlur: true),
                Select::make('discount_reason')
                    ->label(fn () => __('Причина знижки'))
                    ->options(self::reasonOptions())
                    ->placeholder(__('— без знижки —'))
                    ->live()
                    ->required(fn (Get $get): bool => is_numeric($get('discount_amount')) && (float) $get('discount_amount') > 0)
                    ->helperText(__('Без причини знижка не зберігається.')),
            ]),
            Section::make(__('Доставка'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                // P-269: typed by the manager; no branch directory, no carrier API. Empty is "not recorded", never pickup.
                Select::make('delivery_method')
                    ->label(fn () => __('Спосіб'))
                    ->options(fn (): array => DeliveryMethod::options())
                    ->placeholder(__('Не вказано'))
                    ->live()
                    ->helperText(__('Одержувач платить перевізникові; у суму замовлення доставка не входить.')),
                TextInput::make('delivery_city')
                    ->label(fn () => __('Місто'))
                    ->maxLength(255)
                    ->visible(fn (Get $get): bool => self::deliveryIs($get, DeliveryMethod::NovaPoshtaBranch, DeliveryMethod::Address)),
                TextInput::make('delivery_branch_name')
                    ->label(fn () => __('Відділення'))
                    ->maxLength(255)
                    ->visible(fn (Get $get): bool => self::deliveryIs($get, DeliveryMethod::NovaPoshtaBranch)),
                TextInput::make('delivery_branch_address')
                    ->label(fn () => __('Адреса відділення'))
                    ->maxLength(500)
                    ->visible(fn (Get $get): bool => self::deliveryIs($get, DeliveryMethod::NovaPoshtaBranch)),
                TextInput::make('delivery_address')
                    ->label(fn () => __('Адреса доставки'))
                    ->maxLength(500)
                    ->visible(fn (Get $get): bool => self::deliveryIs($get, DeliveryMethod::Address)),
            ]),
            Section::make(__('Звідки замовлення'))->columnSpanFull()->extraAttributes(['class' => 'adm-ord-block'])->schema([
                // P-223: the channel is a fact about the past; correcting it leaves a line in the journal.
                // Empty is an answer ("not known", P-221), so the field is never required.
                Select::make('channel')
                    ->label(fn () => __('Канал'))
                    ->options(fn (): array => OrderCardPresenter::channelOptions())
                    ->placeholder(__('Не вказано'))
                    ->helperText(__('Виправлення каналу лишає запис у журналі замовлення.')),
            ]),
        ])]);
    }

    /** P-269: the client is shared, so a correction goes further than this order. Under the name: the phone's slot holds its format hint, the radio's the refusal for an imported client. */
    public const CORRECTION_REACH = 'Виправлення змінить цю людину в усіх її замовленнях, зокрема в закритих. Якщо це інша людина, оберіть вище «Замінити іншим клієнтом».';

    private static function deliveryIs(Get $get, DeliveryMethod ...$methods): bool
    {
        return in_array($get('delivery_method'), array_map(fn (DeliveryMethod $m): string => $m->value, $methods), true);
    }

    /** @return array<string, string> */
    public static function reasonOptions(): array
    {
        return [
            DiscountReason::Student->value => __('Студент'),
            DiscountReason::Military->value => __('Військовий'),
            DiscountReason::Regular->value => __('Постійний клієнт'),
            DiscountReason::Manual->value => __('Інше (вручну)'),
        ];
    }

    /** @return array<string, string> */
    private static function clientModes(?Order $order): array
    {
        $modes = ['keep' => __('Лишити поточного')];
        if ($order === null || ! self::clientIsImported($order)) {
            $modes['correct'] = __('Виправити імʼя й телефон поточного');
        }
        $modes['replace'] = __('Замінити іншим клієнтом');

        return $modes;
    }

    private static function clientIsImported(Order $order): bool
    {
        return $order->customer !== null && $order->customer->legacyLinks()->exists();
    }

    /** @param  array<string, mixed>  $data */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Order $order */
        $order = $this->getRecord();
        $order->load(['customer', 'items' => fn ($q) => $q->orderBy('id'), 'items.rentalBooking']);

        $lines = $order->items->where('kind', OrderItemKind::Rental)->map(fn ($item): array => [
            'item_id' => $item->id,
            'product_id' => $item->catalogue_product_id,
            'date_from' => $item->rentalBooking?->date_from?->toDateString(),
            'date_to' => $item->rentalBooking?->date_to?->toDateString(),
            'quantity' => (int) $item->quantity,
        ])->values()->all();

        return [
            ...OrderFormDates::fillFor($lines),
            'client_mode' => 'keep',
            'client_name' => $order->customer?->name,
            'client_phone' => $order->customer?->phone,
            'client_id' => null,
            'items' => $lines,
            'discount_amount' => (float) $order->discount_amount,
            'discount_reason' => $order->discount_reason?->value,
            'channel' => $order->channel?->value,
            'delivery_method' => $order->delivery_method?->value,
            'delivery_city' => $order->delivery_city,
            'delivery_branch_name' => $order->delivery_branch_name,
            'delivery_branch_address' => $order->delivery_branch_address,
            'delivery_address' => $order->delivery_address,
            ...OrderFormDeposit::fillFor($order),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $mode = $data['client_mode'] ?? 'keep';

        try {
            $this->edited = (new EditOrderAction)(
                auth()->user(),
                $record,
                array_values(OrderFormDates::expand($data['items'], $data)),
                $mode === 'replace' ? (int) $data['client_id'] : null,
                $mode === 'correct' ? ['name' => $data['client_name'] ?? null, 'phone' => $data['client_phone'] ?? null] : null,
                $data['discount_amount'] ?? null,
                filled($data['discount_reason'] ?? null) ? $data['discount_reason'] : null,
                OrderFormDeposit::customOf($data),
                new ChannelCorrection(OrderChannel::tryFrom((string) ($data['channel'] ?? ''))),
                new DeliveryCorrection(
                    DeliveryMethod::tryFrom((string) ($data['delivery_method'] ?? '')),
                    $data['delivery_city'] ?? null,
                    $data['delivery_branch_name'] ?? null,
                    $data['delivery_branch_address'] ?? null,
                    $data['delivery_address'] ?? null,
                ),
            );
        } catch (OrderLineRefused|OrderEditRefused|ImportedOrderIsReadOnly $e) {
            Notification::make()->title(__('Замовлення не збережено'))->body(OrderEditRefused::shown($e))->danger()->persistent()->send();

            throw new Halt;
        }

        return $this->edited->order;
    }

    protected function getSavedNotification(): ?Notification
    {
        $order = $this->edited?->order;

        if ($this->edited !== null && ! $this->edited->changed()) {
            return Notification::make()->title(__('Змін немає: нічого не записано'))->warning();
        }

        $notification = Notification::make()
            ->title(OrderCardPresenter::noticeTitle($order?->number, __('збережено')))
            ->body(__('Сума: :sum', ['sum' => OrderCardPresenter::money($order?->total_amount)]))
            ->success();

        if ($this->edited?->hasConflicts()) {
            $lines = collect($this->edited->conflictsByLine)
                ->flatMap(fn ($bookings) => OrderFormPresenter::conflictLines($bookings))
                ->implode('; ');
            $notification
                ->warning()
                ->persistent()
                ->body(__('Сума: :sum. Є накладки з іншими бронюваннями: :lines. Замовлення збережено; рішення за вами.', ['sum' => OrderCardPresenter::money($order->total_amount), 'lines' => $lines]));
        }

        return $notification;
    }

    protected function getRedirectUrl(): string
    {
        return OrderResource::getUrl('index', ['order' => $this->getRecord()->getKey()]);
    }
}
