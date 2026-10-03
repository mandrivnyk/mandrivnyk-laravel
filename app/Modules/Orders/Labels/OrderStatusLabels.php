<?php

namespace App\Modules\Orders\Labels;

use App\Modules\Orders\Enums\OrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * P-91: the one place a status caption comes from. Buttons, journal, list and
 * card all ask {@see OrderCardPresenter::statusLabel()}, which asks this, so
 * they cannot disagree (P-84). Bound `scoped` in the container, one read per
 * request, dropped when a caption is saved.
 *
 * Read-only for the rules: nothing that decides strength, occupancy, the
 * booking mapping, prepayment or who may move an order may call this.
 * `OrderStatusRulesDoNotReadCaptionsTest` keeps that.
 *
 * No caption -> the code, never emptiness and never an invented name. The
 * language is the interface's: `ru` for a Russian locale, Ukrainian otherwise
 * (the admin has no language switch yet and its words are Ukrainian).
 */
final class OrderStatusLabels
{
    /** The colours a badge can take; Filament's own names. */
    public const COLORS = [
        'gray' => 'Сірий', 'primary' => 'Бурштиновий', 'info' => 'Синій',
        'success' => 'Зелений', 'warning' => 'Жовтий', 'danger' => 'Червоний',
    ];

    /** The icons on offer; Heroicon outlines. */
    public const ICONS = [
        'heroicon-o-inbox-arrow-down' => 'Вхідна заявка',
        'heroicon-o-clock' => 'Годинник',
        'heroicon-o-phone' => 'Телефон',
        'heroicon-o-banknotes' => 'Гроші',
        'heroicon-o-arrow-up-tray' => 'Видача',
        'heroicon-o-truck' => 'Доставка',
        'heroicon-o-check-circle' => 'Готово',
        'heroicon-o-flag' => 'Прапорець',
    ];

    /** @var array<string, object>|null rows by code */
    private ?array $rows = null;

    public function label(OrderStatus $status): string
    {
        $row = $this->rows()[$status->value] ?? null;
        $name = $row === null ? null : trim((string) (app()->getLocale() === 'ru' ? $row->name_ru : $row->name_uk));

        return filled($name) ? $name : $status->value;
    }

    public function color(OrderStatus $status): ?string
    {
        $color = $this->rows()[$status->value]->color ?? null;

        return array_key_exists((string) $color, self::COLORS) ? $color : null;
    }

    public function icon(OrderStatus $status): ?string
    {
        $icon = $this->rows()[$status->value]->icon ?? null;

        return array_key_exists((string) $icon, self::ICONS) ? $icon : null;
    }

    /**
     * All seven in the owner's order; a status with no row goes last, in the
     * enum's order. Order is for the eye: it grants and forbids nothing.
     *
     * @return list<OrderStatus>
     */
    public function ordered(): array
    {
        $cases = OrderStatus::cases();
        $position = array_flip(array_map(fn (OrderStatus $s) => $s->value, $cases));
        $rows = $this->rows();

        usort($cases, function (OrderStatus $a, OrderStatus $b) use ($rows, $position): int {
            $sa = isset($rows[$a->value]) ? (int) $rows[$a->value]->sort_order : PHP_INT_MAX;
            $sb = isset($rows[$b->value]) ? (int) $rows[$b->value]->sort_order : PHP_INT_MAX;

            return [$sa, $position[$a->value]] <=> [$sb, $position[$b->value]];
        });

        return $cases;
    }

    public function forget(): void
    {
        $this->rows = null;
    }

    /** @return array<string, object> */
    private function rows(): array
    {
        return $this->rows ??= DB::table('order_status_labels')->get()->keyBy('code')->all();
    }
}
