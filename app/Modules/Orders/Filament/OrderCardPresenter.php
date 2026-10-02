<?php

namespace App\Modules\Orders\Filament;

use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use Illuminate\Support\Collection;

/**
 * docs/tasks/P-60-orders-admin.md: labels and the three "unknown" rules of the
 * read-only order screen, kept in one place so the list and the card say the
 * same thing.
 *
 * The three places where history says "unknown" (P-58/P-59) are shown as
 * emptiness with a reason, never as a number or a made-up name:
 *  - deposit `null`  -> {@see self::DEPOSIT_UNKNOWN}, never "0" (ADR 0014);
 *  - product gone    -> `name_snapshot` plus {@see self::PRODUCT_GONE};
 *  - no event actor  -> an empty cell ({@see self::NO_ACTOR}), not "system".
 */
final class OrderCardPresenter
{
    public const DEPOSIT_UNKNOWN = 'невідомо';

    public const DEPOSIT_UNKNOWN_HINT = 'Легасі не зберегло суму застави. Це не означає, що застави не брали.';

    public const PRODUCT_GONE = 'товару більше немає';

    public const NO_ACTOR = '—';

    public const NO_NAME = 'назви в легасі немає';

    private const STATUS = [
        'request' => 'Заявка',
        'processing' => 'У роботі',
        'verbal' => 'Підтверджено по телефону',
        'paid' => 'Оплачена бронь',
        'issued' => 'Видано',
        'shipped' => 'Відправлено',
        'returned' => 'Здано',
    ];

    private const CHANNEL = [
        'site' => 'Сайт',
        'phone' => 'Телефон',
        'walk_in' => 'Особисто',
    ];

    public static function statusLabel(?OrderStatus $status): string
    {
        return $status === null ? '—' : self::STATUS[$status->value];
    }

    public static function channelLabel(?OrderChannel $channel): string
    {
        return $channel === null ? '—' : self::CHANNEL[$channel->value];
    }

    public static function money(null|string|float $amount): ?string
    {
        return $amount === null ? null : number_format((float) $amount, 2, ',', ' ').' грн';
    }

    /** The product behind an item is gone when both catalogue keys are empty. */
    public static function productIsGone(OrderItem $item): bool
    {
        return $item->catalogue_product_id === null && $item->catalogue_product_variant_id === null;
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
