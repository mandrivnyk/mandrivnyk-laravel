<?php

namespace App\Modules\Orders\Filament;

use App\Enums\OrderCardBlock;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Labels\MoneyLabel;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Fleet\FreeByVariant;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Support\LocalizedName;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * docs/tasks/P-60-orders-admin.md: labels and the three "unknown" rules of the
 * read-only order screen, kept in one place so the list and the card say the
 * same thing.
 *
 * The three places where history says "unknown" (P-58/P-59) are shown as
 * emptiness with a reason, never as a number or a made-up name:
 *  - deposit `null`  -> {@see self::DEPOSIT_UNKNOWN}, never "0" (ADR 0014);
 *  - product gone    -> `name_snapshot` plus {@see self::PRODUCT_GONE};
 *  - no event actor  -> an empty cell ({@see self::NO_ACTOR}), not "system";
 *    P-342: on an order of the `site` channel the same emptiness is the word {@see self::SITE_ACTOR},
 *    because the storefront's request has no person behind it by design.
 *    A legacy employee (`legacy_actor_id`) is shown by the generic
 *    {@see self::STAFF_ACTOR}, never by a name: names were not migrated (P-63, P-75).
 */
final class OrderCardPresenter
{
    public const DEPOSIT_UNKNOWN = 'невідомо';

    /** P-100: short form for the list cell, where there is no room for the reason. */
    public const NUMBER_NONE = 'без номера';

    /**
     * P-100: why an order of ours has no number, and when it will. Same kind of
     * text as "лише перегляд до перемикання" (P-79): the reason, the limit in time.
     */
    public const NUMBER_NONE_REASON = 'Номера ще немає: до перемикання номери замовлень видає стара система, а номер — це обіцянка клієнтові, яку ми поки не можемо виконати. Номер зʼявиться після перемикання.';

    /** P-217: said beside a provisional number, in words. */
    public const NUMBER_PROVISIONAL = 'провізорний';

    public const NUMBER_PROVISIONAL_NOTE = 'провізорний номер: він зміниться при перемиканні на нову систему, до того клієнтові його не обіцяйте.';

    /** P-217: the number as the screen shows it, provisional marked in words. */
    public static function numberLabel(?int $number, bool $long): ?string
    {
        $formatted = OrderNumber::format($number);

        if ($formatted === null || ! OrderNumber::isProvisional($number)) {
            return $formatted;
        }

        return $formatted.($long ? ' — '.__(self::NUMBER_PROVISIONAL_NOTE) : ' ('.__(self::NUMBER_PROVISIONAL).')');
    }

    /**
     * P-243: the title of "saved" / "created" names the order, by the number the screen writes everywhere
     * ({@see numberLabel()}, short form: provisional marked). No number: the title stays without one,
     * the internal id is never put in its place.
     */
    public static function noticeTitle(?int $number, string $verb): string
    {
        $label = self::numberLabel($number, long: false);

        return $label === null ? __('Замовлення :verb', ['verb' => $verb]) : __('Замовлення :number :verb', ['number' => $label, 'verb' => $verb]);
    }

    public const DEPOSIT_UNKNOWN_HINT = 'Легасі не зберегло суму застави. Це не означає, що застави не брали.';

    /**
     * ADR 0027: the prepayment that makes a booking firm is 30% of the rental
     * sum. A rule in code, not a column: for the migrated history the amount
     * was never stored, so what the screen shows is derived, not paid.
     */
    public const PREPAYMENT_RATE = 0.30;

    public const PREPAYMENT_NOTE = 'Бронь — розрахунок за правилом: 30% від суми позиції, а не платіж із легасі (суми передоплати легасі не зберігало). Це частина оренди, яка йде в її рахунок; на відміну від застави, її не повертають.';

    public const PRODUCT_GONE = 'товару більше немає';

    public const NO_ACTOR = '—';

    /** P-342: the word for an event with no person on an order that came from the site. */
    public const SITE_ACTOR = 'сайт';

    public const SITE_ACTOR_NOTE = '«сайт» у стовпці «Хто» — запис зробив сам сайт: заявку подав відвідувач, який не є користувачем системи.';

    public const JOURNAL_ENDS_BEFORE_STATUS = 'Статус «%s» поставила міграція. У легасі це замовлення просто не закрили: прокат відбувся, але записів про закриття в журналі немає, і журнал закінчується раніше за статус.';

    public const JOURNAL_NEVER_CONTINUED = 'Статус «%s» поставила міграція. У легасі це замовлення просто не закрили: журнал не продовжували взагалі, у ньому один запис, а записів про закриття немає.';

    public const STAFF_ACTOR = 'співробітник';

    /** P-220: said under the journal, in words, once per kind of row; the cell itself stays short. */
    public const STAFF_ACTOR_NOTE = '«співробітник» у стовпці «Хто» — запис із легасі: хто саме його зробив, легасі в журналі не зберегло, імена співробітників не переносилися.';

    public const NO_ACTOR_NOTE = '«—» у стовпці «Хто» — людини за записом немає: це дія клієнта або системи, або автора легасі не записало.';

    public const NOTE_BUTTON = 'Лишити запис';

    public const NO_CURRENT_NAME = 'назви товару немає';

    public const NEW_CLIENT = 'новий клієнт';

    public const EMPTY_SELECTION = 'Виберіть замовлення у списку ліворуч.';

    public const NO_NAME = 'назви в легасі немає';

    public const DELIVERY_NOT_STORED = 'у легасі не зберігалося';

    public const DELIVERY_NOT_STORED_HINT = 'Легасі писало відділення в адресу контакту, а не в замовлення, тож куди відправляли саме це замовлення, невідомо. Це не означає самовивіз.';

    public const DELIVERY_NOT_RECORDED = 'не вказано';

    /** P-368: what the manager reads when the visitor picked the city or the branch from the list, not typed it; the key itself is not shown. */
    public const DELIVERY_PICKED = 'уточнено зі списку Нової Пошти';

    private const DELIVERY_METHOD = [
        'pickup' => 'Самовивіз',
        'nova_poshta' => 'Відділення Нової Пошти',
        'address' => 'Адресна доставка',
    ];

    /** The words of an event that carries no transition (P-75): an action, not a status. */
    private const EVENT_TYPE = [
        'create' => 'Створення',
        'process' => 'Взято в роботу',
        'pay' => 'Оплата',
        'complete' => 'Завершення',
        'ship' => 'Відправлення',
        'edit' => 'Редагування',
        'comment' => 'Коментар',
        'delete' => 'Видалення',
        'restore' => 'Відновлення',
        'transition' => 'Зміна статусу',
        'deposit_held' => 'Заставу взято',
        'deposit_returned' => 'Заставу повернуто',
        'deposit_withheld' => 'Заставу утримано',
        'offer_made' => 'Запропоновано заміну',
        'offer_accepted' => 'Клієнт погодився на заміну',
        'offer_declined' => 'Клієнт відмовився від заміни',
        'money_refunded' => 'Гроші за бронь повернуто',
        'booking_cancel' => 'Бронь скасовано',
    ];

    public static function statusLabel(?OrderStatus $status): string
    {
        return $status === null ? '—' : app(OrderStatusLabels::class)->label($status);
    }

    /** P-91: colour and icon of a status badge; null when the owner set none. */
    public static function statusColor(?OrderStatus $status): ?string
    {
        return $status === null ? null : app(OrderStatusLabels::class)->color($status);
    }

    public static function statusIcon(?OrderStatus $status): ?string
    {
        return $status === null ? null : app(OrderStatusLabels::class)->icon($status);
    }

    /** P-252: the words on the grip of a block, the only place a block is taken by. */
    public const GRIP_HINT = 'Перетягнути блок';

    /**
     * P-296: a block of the whole row cuts the packed flow of the card in two (CSS `column-span: all`): the blocks
     * above it pack apart from those below it. Said where the owner widens a block, not left to be guessed.
     */
    public const WIDE_BLOCK_HINT = '. Блок на всю ширину розрізає картку: блоки над ним і під ним пакуються окремо, тому його краще ставити першим або останнім';

    /**
     * P-252: the grip of a block as a real element (it was a ::before of the heading, which a handle cannot
     * be). It goes in as the icon of the Section, so it is the first thing in the header, in every block.
     * Sortable takes its handle on `.adm-ord-grip`, nothing else of the header drags.
     */
    public static function grip(): HtmlString
    {
        return new HtmlString('<span class="adm-ord-grip" data-order-card-grip title="'.e(__(self::GRIP_HINT)).'">&#x2807;</span>');
    }

    /**
     * P-297: what stands in place of the width button of the items block while the card is too narrow for two
     * columns of it (CSS: the strip 1400-1809 px, where the block is the whole row whatever is stored). Said in
     * words, not hidden: the button there would offer what is already so, or "narrow" what cannot be narrowed.
     */
    public const FORCED_WIDE_NOTE = 'Ширину тут не вибирають: таблиця позицій не вміщається у вужчий стовпець';

    /**
     * P-297: the note as the second thing in the header of the block. The server does not know the width of the
     * card (a container query), so both it and the button are always in the markup and the CSS shows exactly one
     * (`data-card-span-note`, the pair of `data-card-span-button`). It is a disabled link-looking action: it does
     * nothing, and it is the same element kind in the header so the focus order and spacing are the panel's own.
     */
    public static function spanNote(OrderCardBlock $block): Action
    {
        return Action::make('cardSpanNote'.ucfirst($block->value))
            ->link()
            ->color('gray')
            ->disabled()
            ->label(fn () => __(self::FORCED_WIDE_NOTE))
            ->extraAttributes(['data-card-span-note' => $block->value]);
    }

    /**
     * P-293: the button at the right of a block's header that changes how many columns of the card the block
     * stands across (P-295: the whole row narrows to one column of two, and back). A press, not a drag at the edge: the edge of a block is where P-283 was
     * reopened three times. It names what it will do, not what is now, and calls the page, which writes
     * the user (`users.order_card_blocks`), never the order.
     */
    public static function spanAction(OrderCardBlock $block, int $span): Action
    {
        $next = OrderCardBlock::nextSpan($span);

        return Action::make('cardSpan'.ucfirst($block->value))
            ->iconButton()
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->label(fn () => $next > $span ? __('Розтягнути блок «:block» на всю ширину', ['block' => __($block->title())]).__(self::WIDE_BLOCK_HINT) : __('Звузити блок «:block» до половини ширини', ['block' => __($block->title())]))
            ->extraAttributes(['data-card-span-button' => $block->value])
            ->action(fn ($livewire) => $livewire->cycleCardBlockSpan($block->value));
    }

    /**
     * P-240: the title of the "Замовлення" block: the number (only a real one, written as the screen
     * writes it everywhere), right after it the status (its colour and icon from the owner's data, never
     * chosen here) and then the buttons of the other steps of the ladder. No number: the title is just
     * "Замовлення", no reason in its place. The grip is not here: it is the icon of the block (P-252),
     * so the buttons in the title do not start a drag.
     */
    public static function orderHeading(?Order $order): HtmlString
    {
        if ($order === null) {
            return new HtmlString(e(__('Замовлення')));
        }

        $steps = null;
        if (self::transitionRefusal($order) === null && Gate::allows('transition', $order)) {
            $steps = array_values(array_map(
                fn (array $step): OrderStatus => $step['status'],
                array_filter(self::transitionLadder($order), fn (array $step): bool => ! $step['current']),
            ));
        }

        return new HtmlString(view('filament.orders.order-heading', [
            'number' => self::numberLabel($order->number, long: false),
            'status' => $order->status,
            'steps' => $steps,
        ])->render());
    }

    /**
     * P-254: the title of the "Клієнт" block: name, phone and the client's number stand in it (the body is
     * empty on purpose). Same shell as the order's title. Reads the loaded customer, no query.
     */
    public static function clientHeading(?Order $order): HtmlString|string
    {
        return $order === null
            ? __('Клієнт')
            : new HtmlString(view('filament.orders.client-heading', ['order' => $order])->render());
    }

    /**
     * P-254: the title of the "Застава" block: what the client left (or that nothing is taken yet).
     */
    public static function depositHeading(?Order $order): HtmlString|string
    {
        return $order === null
            ? __('Застава')
            : new HtmlString(view('filament.orders.deposit-heading', ['deposit' => OrderDepositPresenter::card($order)])->render());
    }

    /**
     * P-240: every step of the ladder in the owner's order, the current one marked. The current step is
     * not a button. An imported order has no ladder (P-85). {@see transitionTargets()} still says where
     * one may go; this only adds where we stand.
     *
     * @return list<array{status: OrderStatus, current: bool}>
     */
    public static function transitionLadder(Order $order): array
    {
        if ($order->legacy_id !== null) {
            return [];
        }

        return array_map(
            fn (OrderStatus $s): array => ['status' => $s, 'current' => $s === $order->status],
            app(OrderStatusLabels::class)->ordered(),
        );
    }

    /**
     * P-234: a kind missing from the map shows its code instead of failing the whole card with a 500.
     * That hides nothing from the guard: OrderEventTypeWordsTest reads the map itself, not this method.
     */
    public static function eventTypeLabel(?OrderEventType $type): string
    {
        return $type === null ? '—' : (isset(self::EVENT_TYPE[$type->value]) ? __(self::EVENT_TYPE[$type->value]) : $type->value);
    }

    /**
     * P-342: an order of ours (not carried in from legacy) that came by the `site` channel. Only such an order has no
     * person behind its events by design; a legacy order of the same channel (1671 of them) keeps the old empty cell.
     */
    public static function isSiteRequest(?Order $order): bool
    {
        return $order !== null && $order->legacy_id === null && $order->channel === OrderChannel::Site;
    }

    /**
     * Who did it. A user wins; else a legacy employee is the generic name
     * (never a made-up one); else nobody is recorded (a client's own request).
     */
    public static function actorLabel(OrderEvent $event, ?Order $order = null): string
    {
        if ($event->actor !== null) {
            return $event->actor->name;
        }
        if ($event->legacy_actor_id !== null) {
            return __(self::STAFF_ACTOR);
        }

        return self::isSiteRequest($order) ? __(self::SITE_ACTOR) : self::NO_ACTOR;
    }

    /**
     * P-220: the sentences that say what a "Хто" cell without a name means.
     * Read from the loaded events only (no query), and only for the kinds of
     * row that are on this journal. Neither cell is made longer: the tests of
     * the cells (P-75) keep their words.
     *
     * @return list<string>
     */
    public static function actorNotes(Order $order): array
    {
        $notes = [];

        if ($order->events->contains(fn (OrderEvent $e) => $e->actor_id === null && $e->legacy_actor_id !== null)) {
            $notes[] = __(self::STAFF_ACTOR_NOTE);
        }
        if ($order->events->contains(fn (OrderEvent $e) => $e->actor_id === null && $e->legacy_actor_id === null)) {
            $notes[] = __(self::isSiteRequest($order) ? self::SITE_ACTOR_NOTE : self::NO_ACTOR_NOTE);
        }

        return $notes;
    }

    /**
     * P-74: the sentence under the journal of a MIGRATED order whose last
     * transition is not its current status; null when none is due.
     *
     * Keyed on `legacy_id`, never on the mismatch alone: a live order changes
     * state only through an event (order-schema.md), so a journal lagging its
     * status there is a real defect that no note may hide. Reads the loaded
     * events only (no query) and adds no event: it is text, not history.
     * P-222: "one record" counts events without an author (the importer's); a manager's note
     * on the order is not legacy's journal.
     */
    public static function journalNote(Order $order): ?string
    {
        if ($order->legacy_id === null) {
            return null;
        }

        $last = $order->events->filter(fn (OrderEvent $e) => $e->to_status !== null)
            ->sortBy([['occurred_at', 'asc'], ['id', 'asc']])->last();

        if ($last !== null && $last->to_status === $order->status) {
            return null;
        }

        return sprintf(
            __($order->events->whereNull('actor_id')->count() === 1 ? self::JOURNAL_NEVER_CONTINUED : self::JOURNAL_ENDS_BEFORE_STATUS),
            self::statusLabel($order->status),
        );
    }

    /**
     * P-84: the buttons of the card, every status but the current one, in the
     * owner's order (P-91), labelled by {@see self::statusLabel()} — the journal's own
     * words. No status is greyed out: the only limit is where the order comes
     * from (P-85), and that replaces the buttons altogether.
     *
     * @return list<OrderStatus>
     */
    public static function transitionTargets(Order $order): array
    {
        if ($order->legacy_id !== null) {
            return [];
        }

        return array_values(array_filter(app(OrderStatusLabels::class)->ordered(), fn (OrderStatus $s) => $s !== $order->status));
    }

    /**
     * Why an imported order has no buttons: the exception's own words (P-85),
     * the same ones the variants block says (P-79). Null for our own order.
     */
    public static function transitionRefusal(Order $order): ?string
    {
        return $order->legacy_id === null ? null : ImportedOrderIsReadOnly::make()->translated();
    }

    /**
     * P-132: why an imported order has no "edit" (the same three things P-79
     * asks for: the reason, until when, where to fix it now). Null for our own.
     */
    public static function editRefusal(Order $order): ?string
    {
        return $order->legacy_id === null ? null : ImportedOrderIsReadOnly::forEdit()->translated();
    }

    /** P-221: the channels as the create form offers them: code => words. */
    public static function channelOptions(): array
    {
        return OrderChannel::options();
    }

    public static function channelLabel(?OrderChannel $channel): string
    {
        return OrderChannel::labelOf($channel);
    }

    /**
     * The delivery of THIS order, read from the order's own columns only.
     * Never from the client: `clients.np_branch` is the client's last address
     * and is overwritten by the next order (P-70).
     *
     * `unknown` is true when nothing is recorded; `reason` then says why in
     * words. A migrated order (legacy_id set) was never given a delivery by
     * legacy; a live one simply has none yet. Neither reads as pickup.
     *
     * @return array{unknown: bool, reason: ?string, hint: ?string, rows: array<string, string>}
     */
    public static function delivery(Order $order): array
    {
        $rows = array_filter([
            __('Спосіб') => $order->delivery_method === null ? null : __(self::DELIVERY_METHOD[$order->delivery_method->value]),
            __('Місто') => $order->delivery_city,
            __('Відділення') => $order->delivery_branch_name,
            __('Адреса відділення') => $order->delivery_branch_address,
            __('Вибір') => filled($order->delivery_city_ref) || filled($order->delivery_branch_ref) ? __(self::DELIVERY_PICKED) : null,
            __('Адреса доставки') => $order->delivery_address,
        ], fn ($value) => filled($value));

        if ($rows !== []) {
            return ['unknown' => false, 'reason' => null, 'hint' => null, 'rows' => $rows];
        }

        $migrated = $order->legacy_id !== null;

        return [
            'unknown' => true,
            'reason' => __($migrated ? self::DELIVERY_NOT_STORED : self::DELIVERY_NOT_RECORDED),
            'hint' => $migrated ? __(self::DELIVERY_NOT_STORED_HINT) : null,
            'rows' => [],
        ];
    }

    /**
     * P-71: the phone for the narrow list column, without the country prefix:
     * "050 777-00-11". Only a number of exactly ten digits, or twelve with the
     * 380 country prefix, is shortened. Anything else (nine or fewer, eleven,
     * thirteen and more) is shown as stored: dropping digits would invent a
     * plausible Ukrainian number that is not in the database (P-72).
     */
    public static function shortPhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        $length = strlen($digits);

        if ($length === 12 && str_starts_with($digits, '380')) {
            $d = substr($digits, 2);
        } elseif ($length === 10) {
            $d = $digits;
        } else {
            return $phone;
        }

        return substr($d, 0, 3).' '.substr($d, 3, 3).'-'.substr($d, 6, 2).'-'.substr($d, 8, 2);
    }

    /** P-199: whether the card has to say that the discount is already off the total. */
    public static function discountIsOff(Order $order): bool
    {
        return (float) $order->discount_amount > 0;
    }

    /** Whole hryvnias only: display rounding, the stored decimal(15,4) is untouched. */
    public static function money(null|string|float $amount): ?string
    {
        return MoneyLabel::whole($amount);
    }

    /**
     * 30% of the ORDER LINE's sum (ADR 0027, addendum of 2026-10-02), not the
     * booking's: the line is money owed, the booking is occupancy, and a
     * prepayment is a share of money. They differ in exactly one of the 3 788
     * rental lines — order legacy_id 1791, where the line says quantity 0 and
     * 0 грн while the booking says 1 and 2 300. Taking the booking there would
     * show 690 грн owed on a line the order prices at nothing, patching the
     * anomaly with a number instead of showing it.
     */
    public static function prepayment(null|string|float $lineTotal): ?string
    {
        return $lineTotal === null ? null : self::money((float) $lineTotal * self::PREPAYMENT_RATE);
    }

    /**
     * P-69: the product's name today, ru then uk (the order the catalogue
     * screen uses). Null when the product is gone or has no translation;
     * the snapshot is never touched.
     */
    public static function currentName(OrderItem $item): ?string
    {
        $product = $item->product;

        if ($product === null) {
            return null;
        }

        return LocalizedName::of($product->translations);
    }

    /**
     * True only when both names exist and the snapshot is none of the names the product carries today (P-435: a
     * snapshot may be written in the language of the buyer's page, so it equals the uk name as well as the ru one;
     * "differs" means renamed).
     *
     * P-466: two things that are not a rename no longer count as one (measured 2026-10-25 on dev: 3 609 of 3 960
     * lines printed the label, 91 %, so the real renames drowned):
     *  - a name of the THING (`item_name`, P-448) counts as a name of the product beside the page's name: a sale line
     *    remembers it by design, and a line imported from legacy remembers it too;
     *  - a name of the product plus ONE trailing bracket is the product with its variant, not another product. Legacy
     *    wrote "Назва (б/у, цвет: хаки)"; CreateOrder writes "Назва (Б/У)" on a sale line (P-447). One rule covers both,
     *    and the suffix of P-447 stays as it is: the manager still reads that the thing is used.
     * The snapshot itself is never touched; only the comparison changed.
     */
    public static function nameDiffers(OrderItem $item): bool
    {
        $current = self::currentName($item);

        if ($current === null || ! filled($item->name_snapshot)) {
            return false;
        }

        $snapshot = trim($item->name_snapshot);

        foreach (self::namesToday($item->product) as $name) {
            if ($snapshot === $name) {
                return false;
            }

            if (str_starts_with($snapshot, $name.' (') && str_ends_with($snapshot, ')')) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> every non-empty name the product carries today: the page's and the thing's, every language */
    private static function namesToday(CatalogueProduct $product): array
    {
        $names = [];

        foreach ($product->translations as $t) {
            foreach ([(string) $t->name, (string) preg_replace('/\s+/u', ' ', (string) $t->item_name)] as $name) {
                if (trim($name) !== '') {
                    $names[] = trim($name);
                }
            }
        }

        return $names;
    }

    /**
     * Thumbnail of the item's product: the first gallery image, through the
     * same presenter the catalogue admin uses. Null when the product is gone
     * or has no image: the cell stays empty, no placeholder.
     *
     * @return array{src: string, width: ?int, height: ?int}|null
     */
    public static function thumbnail(OrderItem $item): ?array
    {
        $image = $item->product?->images->first();

        return $image === null ? null : VariantsBlockPresenter::thumbnail($image);
    }

    /**
     * "New" is a client with exactly one order, this one. No threshold for a
     * regular is invented (ADR 0027 leaves it to the owner): the only other
     * state is "not new". Needs `orders_count` loaded on the customer.
     */
    public static function isNewClient(Order $order): bool
    {
        return $order->customer !== null && (int) $order->customer->orders_count === 1;
    }

    /** The product behind an item is gone when both catalogue keys are empty. */
    public static function productIsGone(OrderItem $item): bool
    {
        return $item->catalogue_product_id === null && $item->catalogue_product_variant_id === null;
    }

    /**
     * P-267: the closed set of tones for the dates of an order's rental lines. Four, because the most different
     * terms one order ever had is four (measured 2026-10-13, order legacy_id 1704); the tone is named, never
     * computed from a date. Each name is a CSS modifier `adm-ord-dates--<name>` (order-card.css).
     */
    public const DATE_TONES = ['1', '2', '3', '4'];

    /** P-267: the fifth and every further term: one neutral tone for all of them, the set does not wrap round. */
    public const DATE_TONE_MORE = 'more';

    /**
     * P-267: the tone of the dates cell of each line, in the order of `$items`; null where there is none.
     * Only lines that carry a booking take part. Fewer than two of them: no tone (nothing to compare with).
     * All with one term: no tone either (owner, 2026-10-13: only what differs is lit). Otherwise each term, in the order it first appears, takes the
     * next tone of {@see DATE_TONES}; lines of one term share it. More terms than tones: the rest get
     * {@see DATE_TONE_MORE}, which they share, so the fifth term is told from the first four but not from the sixth.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return list<?string>
     */
    public static function dateTones(Collection $items): array
    {
        // P-287: the owner's tick. Off is no colour at all, whatever the terms are; on is P-267 as it was.
        if (! (RentalShopSetting::current()->term_tones ?? true)) {
            return array_fill(0, $items->count(), null);
        }

        $terms = $items->values()->map(function (OrderItem $item): ?string {
            $booking = $item->rentalBooking;

            return $booking === null ? null : $booking->date_from?->format('Y-m-d').'|'.$booking->date_to?->format('Y-m-d');
        });

        $with = $terms->filter(fn (?string $t) => $t !== null);
        if ($with->count() < 2) {
            return array_fill(0, $terms->count(), null);
        }

        $distinct = $with->unique()->values();
        if ($distinct->count() === 1) {
            return array_fill(0, $terms->count(), null);
        }

        return $terms->map(fn (?string $t) => $t === null ? null : (self::DATE_TONES[$distinct->search($t)] ?? self::DATE_TONE_MORE))->all();
    }

    /**
     * P-287: the one term of a group, when the owner chose to say it once and it really is one: at least two lines have a
     * booking and every one of them has the same pair of dates. Else null, and the column stays. This is the exact
     * opposite of {@see dateTones()}, which paints only when the terms differ, so the two never meet on one table.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return array{0: CarbonInterface, 1: CarbonInterface}|null
     */
    public static function sharedTerm(Collection $items): ?array
    {
        if (RentalShopSetting::current()->term_repeat !== RentalShopSetting::REPEAT_ONCE) {
            return null;
        }

        $bookings = $items->map(fn (OrderItem $item) => $item->rentalBooking)->filter(fn ($b) => $b !== null && $b->date_from !== null && $b->date_to !== null)->values();
        $withAny = $items->filter(fn (OrderItem $item) => $item->rentalBooking !== null)->count();
        if ($bookings->count() < 2 || $bookings->count() !== $withAny) {
            return null;
        }
        if ($bookings->map(fn ($b) => $b->date_from->format('Y-m-d').'|'.$b->date_to->format('Y-m-d'))->unique()->count() !== 1) {
            return null;
        }

        return [$bookings[0]->date_from, $bookings[0]->date_to];
    }

    /**
     * P-282: the length of a term as it stands after the dates: `9 днів`. The word agrees with the number
     * (1 день, 2 дні, 5 днів, 11 днів, 21 день); the number itself is the stored `billed_days`, untouched.
     */
    public static function days(int $count): string
    {
        $last = $count % 10;
        // P-680: Ukrainian needs three forms; the other languages two (one, many).
        if (app()->getLocale() !== 'uk') {
            return $count.' '.($count === 1 ? __('день') : __('днів'));
        }

        $word = ($count % 100 >= 11 && $count % 100 <= 14) ? __('днів') : match (true) {
            $last === 1 => __('день'),
            $last >= 2 && $last <= 4 => __('дні'),
            default => __('днів'),
        };

        return $count.' '.$word;
    }

    /**
     * P-282 (the owner, 2026-10-14): the closing row says the length with its word — `6 днів`, not a bare `6`.
     * The number is the one the lines agree on, untouched; "різні" and "no booking at all" (null) say what they said.
     */
    private static function totalDays(?string $agreed): ?string
    {
        return $agreed === null ? null : ($agreed === self::TOTAL_DIFFERENT ? __(self::TOTAL_DIFFERENT) : self::days((int) $agreed));
    }

    /** P-275: the word for a column in which the lines do not agree. */
    public const TOTAL_DIFFERENT = 'різні';

    /**
     * P-275: the closing row of the rental table. Only what the lines already show is added up.
     *
     *  - quantity, sum, 30 % and deposit are sums; "30 %" adds the per-line figures AS SHOWN (each rounded to whole
     *    hryvnias), so the column adds up in front of the reader's eyes;
     *  - "days" and "weekend" are NEVER added: the value when every line with a booking agrees, else "різні";
     *  - a line that has no figure (30 % null, deposit null, no booking) is counted in `*_missing`, never summed
     *    as nought. All missing -> the cell says "unknown" (`*_state` = 'none'), some -> the sum and the count
     *    (`'partial'`), none -> the sum alone (`'all'`).
     *
     * @param  Collection<int, OrderItem>  $items
     * @return array<string, mixed>
     */
    public static function itemTotals(Collection $items): array
    {
        $items = $items->values();
        $bookings = $items->map(fn (OrderItem $i) => $i->rentalBooking)->filter(fn ($b) => $b !== null);

        $agree = function (string $field) use ($bookings): ?string {
            $values = $bookings->map(fn ($b) => $field === 'days' ? (string) $b->billed_days : ($b->is_weekend ? __('так') : __('ні')))->unique();

            return match ($values->count()) {
                0 => null,
                1 => $values->first(),
                default => self::TOTAL_DIFFERENT,
            };
        };

        $prepayKnown = $items->filter(fn (OrderItem $i) => $i->total_price !== null);
        $depositKnown = $bookings->filter(fn ($b) => $b->deposit_amount !== null);

        $state = fn (int $known, int $all): string => $known === 0 ? 'none' : ($known === $all ? 'all' : 'partial');

        return [
            'quantity' => rtrim(rtrim((string) $items->sum(fn (OrderItem $i) => (float) $i->quantity), '0'), '.'),
            'total' => self::money($items->sum(fn (OrderItem $i) => (float) $i->total_price)),
            'days' => self::totalDays($agree('days')),
            'weekend' => ($w = $agree('weekend')) === self::TOTAL_DIFFERENT ? __(self::TOTAL_DIFFERENT) : $w,
            'prepay' => self::money($prepayKnown->sum(fn (OrderItem $i) => round((float) $i->total_price * self::PREPAYMENT_RATE))),
            'prepay_state' => $state($prepayKnown->count(), $items->count()),
            'prepay_missing' => $items->count() - $prepayKnown->count(),
            'deposit' => self::money($depositKnown->sum(fn ($b) => (float) $b->deposit_amount)),
            'deposit_state' => $state($depositKnown->count(), $items->count()),
            'deposit_missing' => $items->count() - $depositKnown->count(),
        ];
    }

    /**
     * P-543, widened by P-573: the variant chosen on a rental line and what is left for the dates. The choice is
     * read off the line's ROLE (P-542), never off the variant's condition, and BOTH roles are shown now - a wish
     * («Побажання клієнта») and a chosen used piece («Обрано»), worded by the role itself
     * ({@see OrderItemVariantRole::noun()}) so that this screen and the issue form cannot word it differently.
     * Until P-573 a line naming a used piece showed nothing, which is the ordinary case of the catalogue.
     *
     * A line on which nothing was chosen says nothing, so an order whose visitor chose nothing shows nothing.
     *
     * P-574: `left` is counted only while the booking is still BEFORE THE ISSUE
     * ({@see BookingStatus::isBeforeIssuance()}) - the threshold is named there, once, not here and not in the
     * view. Under an issued, returned or cancelled booking «what is free for these dates» answers a question
     * nobody is asking any more; the LABEL stays in every state, because what the visitor chose is history.
     *
     * @return array{word: string, label: string, left: ?string}|null `left` is null when there are no dates to count for, or the booking is past the issue
     */
    public static function chosen(OrderItem $item): ?array
    {
        $finder = app(FreeByVariant::class);
        $chosen = $finder->chosen($item);
        if ($chosen === null) {
            return null;
        }

        $booking = $item->rentalBooking;
        $left = $booking === null || $item->catalogue_product_id === null || ! $booking->status->isBeforeIssuance()
            ? null
            : FreeByVariant::sentence($finder->left($item->catalogue_product_id, $booking->date_from, $booking->date_to, $booking->pickup_location_id));

        return ['word' => $chosen['role']->noun(), 'label' => $chosen['label'], 'left' => $left];
    }

    /**
     * @return array{rental: Collection<int, OrderItem>, sale: Collection<int, OrderItem>}
     */
    public static function itemGroups(Order $order): array
    {
        return [
            'rental' => $order->items->where('kind', OrderItemKind::Rental)->values(),
            'sale' => $order->items->where('kind', OrderItemKind::Sale)->values(),
        ];
    }
}
