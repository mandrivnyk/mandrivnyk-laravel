<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Livewire\Attributes\Url;

/**
 * docs/tasks/P-69-orders-screen.md: three columns on one screen. Left, the
 * list; in the middle, the lines and events of the selected order; on the
 * right, the order itself, its delivery and its client. The selected id lives
 * in the query string (`?order=`), so a click re-renders the card through
 * Livewire without reloading the page and the link can be shared.
 *
 * The blocks are the same views the standalone card uses; nothing here adds
 * a status counter, a transition button or a print link (the card says why).
 */
class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    #[Url(as: 'order', except: null)]
    public ?int $orderId = null;

    private ?Order $selected = null;

    public function selectOrder(int $orderId): void
    {
        $this->orderId = $orderId;
    }

    /** Loaded at most once per request; null when nothing is selected or the id is stale. */
    protected function selectedOrder(): ?Order
    {
        if ($this->orderId === null) {
            return null;
        }

        return $this->selected ??= ($found = Order::query()->find($this->orderId)) === null
            ? null
            : OrderResource::loadCard($found);
    }

    public function content(Schema $schema): Schema
    {
        $order = fn (): array => ['order' => $this->selectedOrder()];
        $has = fn (): bool => $this->selectedOrder() !== null;

        return $schema->components([
            Group::make([
                Group::make([EmbeddedTable::make()])->extraAttributes(['class' => 'fi-orders-col fi-orders-col-list']),
                Group::make([
                    View::make('filament.orders.empty')->visible(fn (): bool => ! $has())
                        ->viewData(fn (): array => ['message' => OrderCardPresenter::EMPTY_SELECTION]),
                    Section::make('Позиції')->visible($has)->schema([
                        View::make('filament.orders.items')->viewData(fn (): array => [
                            'groups' => $this->selectedOrder() ? OrderCardPresenter::itemGroups($this->selectedOrder()) : null,
                        ]),
                    ]),
                    Section::make('Події')->visible($has)->schema([
                        View::make('filament.orders.events')->viewData($order),
                    ]),
                ])->extraAttributes(['class' => 'fi-orders-col fi-orders-col-items']),
                Group::make([
                    Section::make('Замовлення')->visible($has)->schema([
                        View::make('filament.orders.order')->viewData($order),
                    ]),
                    Section::make('Доставка')->visible($has)->schema([
                        View::make('filament.orders.delivery')->viewData($order),
                    ]),
                    Section::make('Клієнт')->visible($has)->schema([
                        View::make('filament.orders.client')->viewData($order),
                    ]),
                ])->extraAttributes(['class' => 'fi-orders-col fi-orders-col-order']),
            ])->extraAttributes(['class' => 'fi-orders-screen']),
        ]);
    }
}
