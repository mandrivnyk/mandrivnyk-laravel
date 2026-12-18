<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Enums\OrderItemColumn;
use App\Modules\Orders\Filament\Concerns\LeavesOrderNote;
use App\Modules\Orders\Filament\Concerns\TransitionsOrder;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Messaging\NoticeLedger;
use App\Modules\Orders\Models\Order;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Throwable;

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
    use LeavesOrderNote, TransitionsOrder;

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

    /** P-241: the narrowest and the widest the list may be pulled to, in pixels. */
    public const MIN_LIST_WIDTH = 320;

    public const MAX_LIST_WIDTH = 1600;

    /**
     * P-241: the right edge of the list was let go at `$pixels`. Answers `true` only when the
     * width is stored; anything else (outside the range, a failed write) is refused out loud
     * and the screen puts the edge back where it stood (as P-134 and P-135 do for the blocks).
     */
    public function storeListWidth(int $pixels): bool
    {
        if ($pixels < self::MIN_LIST_WIDTH || $pixels > self::MAX_LIST_WIDTH) {
            Notification::make()->title(__('Ширину не збережено'))->body(__('Край повернуто на місце: така ширина виходить за межі.'))->danger()->send();

            return false;
        }

        $user = Auth::user();
        $previous = $user->getRawOriginal('orders_list_width');

        try {
            $user->orders_list_width = $pixels;
            $user->save();
        } catch (Throwable $e) {
            report($e);
            $user->orders_list_width = $previous;
            $user->syncOriginal();
            Notification::make()->title(__('Ширину не збережено'))->body(__('Край повернуто на місце. Спробуйте ще раз.'))->danger()->send();

            return false;
        }

        return true;
    }

    /**
     * P-241: the inline width of a person who pulled the edge, and nothing for one who did not
     * (the stylesheet then keeps its range). The cap keeps room for the card and the side column
     * on a screen narrower than the one the width was pulled on.
     *
     * @return array<string, string>
     */
    private function screenAttributes(): array
    {
        $width = Auth::user()?->ordersListWidth();
        $style = $width === null
            ? ''
            : "--adm-ord-min:min({$width}px, calc(100% - 38rem));--adm-ord-max:min({$width}px, calc(100% - 38rem))";

        $pull = '{ pulling: false, w: null, left: 0, before: null, min: '.self::MIN_LIST_WIDTH.', max: '.self::MAX_LIST_WIDTH.', '
            ."start(e) { this.left = \$root.querySelector('.fi-orders-col-list').getBoundingClientRect().left; this.before = \$root.getAttribute('style'); this.w = null; this.pulling = true; e.currentTarget.setPointerCapture(e.pointerId) }, "
            ."move(e) { if (! this.pulling) return; this.w = Math.round(Math.min(this.max, Math.max(this.min, e.clientX - this.left))); const v = 'min(' + this.w + 'px, calc(100% - 38rem))'; \$root.style.setProperty('--adm-ord-min', v); \$root.style.setProperty('--adm-ord-max', v) }, "
            ."async end() { if (! this.pulling) return; this.pulling = false; if (this.w === null) return; let saved = false; try { saved = (await \$wire.storeListWidth(this.w)) === true } catch (e) {} if (! saved) { this.before === null ? \$root.removeAttribute('style') : \$root.setAttribute('style', this.before) } } }";

        return array_filter(['class' => 'fi-orders-screen', 'style' => $style, 'x-data' => $pull]);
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
                Group::make([View::make('filament.orders.notices')->viewData(fn (): array => ['standing' => NoticeLedger::standing()]), EmbeddedTable::make(), View::make('filament.orders.list-edge')])->extraAttributes(['class' => 'fi-orders-col fi-orders-col-list']),
                Group::make([
                    View::make('filament.orders.empty')->visible(fn (): bool => ! $has())
                        ->viewData(fn (): array => ['message' => __(OrderCardPresenter::EMPTY_SELECTION)]),
                    Section::make(__('Позиції'))->visible($has)->schema([
                        View::make('filament.orders.items')->viewData(fn (): array => [
                            'groups' => $this->selectedOrder() ? OrderCardPresenter::itemGroups($this->selectedOrder()) : null,
                            'orderId' => $this->selectedOrder()?->getKey(),
                            'columns' => Auth::user()?->orderItemColumns() ?? OrderItemColumn::defaultOrder(),
                        ]),
                    ]),
                    Section::make(__('Події'))->visible($has)->schema([
                        View::make('filament.orders.events')->viewData($order),
                    ]),
                ])->extraAttributes(['class' => 'fi-orders-col fi-orders-col-items']),
                Group::make([
                    Section::make(fn () => OrderCardPresenter::orderHeading($this->selectedOrder()))->key('order-card-order')->visible($has)->schema([
                        View::make('filament.orders.order')->viewData($order),
                    ]),
                    // P-250: the client stands above the delivery (they were the other way round).
                    Section::make(fn () => OrderCardPresenter::clientHeading($this->selectedOrder()))->key('order-card-client')->visible($has)->schema([]),
                    Section::make(__('Доставка'))->visible($has)->schema([
                        View::make('filament.orders.delivery')->viewData($order),
                    ]),
                ])->extraAttributes(['class' => 'fi-orders-col fi-orders-col-order']),
            ])->extraAttributes(fn (): array => $this->screenAttributes()),
        ]);
    }
}
