<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Modules\Orders\Actions\CreatedOrder;
use App\Modules\Orders\Actions\CreateOrder as CreateOrderAction;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Actions\OrderLineRefused;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Concerns\SwitchesOrderFormWidth;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Modules\Orders\Filament\OrderFormDeposit;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\RecordsLostDemand;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-86-create-order.md: the screen only collects the form and calls
 * {@see CreateOrderAction}; prices, bookings, the event and the actor are its work.
 */
class CreateOrder extends CreateRecord
{
    use RecordsLostDemand, SwitchesOrderFormWidth;

    protected static string $resource = OrderResource::class;

    private ?CreatedOrder $created = null;

    protected function handleRecordCreation(array $data): Model
    {
        $new = ($data['client_mode'] ?? 'existing') === 'new';

        try {
            $this->created = (new CreateOrderAction)(
                auth()->user(),
                $new ? null : (int) $data['client_id'],
                $new ? ['name' => $data['new_client_name'] ?? null, 'phone' => $data['new_client_phone'] ?? null] : null,
                array_values(OrderFormDates::expand($data['items'], $data)),
                OrderStatus::from($data['status']),
                OrderFormDeposit::customOf($data),
                OrderChannel::tryFrom((string) ($data['channel'] ?? '')),
            );
        } catch (OrderLineRefused|OrderEditRefused $e) {
            Notification::make()->title(__('Замовлення не збережено'))->body(OrderEditRefused::shown($e))->danger()->persistent()->send();

            throw new Halt;
        }

        return $this->created->order;
    }

    protected function getCreatedNotification(): ?Notification
    {
        $order = $this->created?->order;
        $notification = Notification::make()
            ->title(OrderCardPresenter::noticeTitle($order?->number, __('створено')))
            ->body(__('Сума: :sum', ['sum' => OrderCardPresenter::money($order?->total_amount)]))
            ->success();

        if ($this->created?->hasConflicts()) {
            $lines = collect($this->created->conflictsByLine)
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
