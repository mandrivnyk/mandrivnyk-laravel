<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Modules\Orders\Filament\Concerns\LeavesOrderNote;
use App\Modules\Orders\Filament\Concerns\TransitionsOrder;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Livewire\Attributes\Url;

/**
 * docs/tasks/P-69-orders-screen.md: three columns on one screen. Left, the
 * list; in the middle, the lines and events of the selected order; on the
 * right, the order itself, its delivery and its client. The selected id lives
 * in the query string (`?order=`), so a click re-renders the card through
 * Livewire without reloading the page and the link can be shared.
 *
 * The blocks are the same views the standalone card uses; nothing here adds
 * a status counter or a print link (the card says why). The transition
 * buttons (P-84) are part of the "Замовлення" block.
 */
class ListOrders extends ListRecords
{
    use TransitionsOrder, LeavesOrderNote;

    protected static string $resource = OrderResource::class;

    /**
     * The one list in the panel that does not start at the panel's 50 (P-77).
     *
     * This is not an oversight to be tidied up: here the list is the narrow left
     * column beside the order itself (P-69). A manager walks it top to bottom
     * without losing their place, opening one order after another, and 25 rows
     * fit that column without scrolling the page. 50 would make the page scroll
     * at every step to the next order. On a full-width list a row is one row and
     * 50 read as one screen, which is why every other list keeps 50. 50 stays in
     * the options; only the starting size differs. Owner's decision, 2026-10-03.
     */
    public const DEFAULT_PAGE_SIZE = 25;

    /**
     * P-146: the way into the create page (P-86). The header slot is drawn by the
     * page layout, not by `content()`, so the two-column screen keeps it. Whether
     * the button shows is the policy's `create()`; nothing is decided here.
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }

    public function table(Table $table): Table
    {
        return $table->defaultPaginationPageOption(self::DEFAULT_PAGE_SIZE);
    }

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

    protected function transitionOrder(): ?Order
    {
        return $this->orderId === null ? null : Order::query()->find($this->orderId);
    }

    protected function refreshOrderCard(): void
    {
        $this->selected = null;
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
