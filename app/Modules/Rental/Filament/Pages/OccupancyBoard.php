<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Access\PowerLayout;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\ShopTime;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/**
 * docs/tasks/P-105-board-as-the-sheet.md (on top of P-102), ADR 0010 / ADR 0011: a column is one
 * physical unit, a row is one day, a month at a time, like the manager's sheet. Read-only: the
 * only things that change here are the month, the chosen categories and the busy filter in the
 * URL, and which cell is open for a look. No route and no Livewire method on this page writes
 * anything.
 *
 * Access is the full-access role like the fleet register (ADR 0028); the board shows the size
 * of the fleet, which is exactly what ADR 0010 keeps behind the admin. It never reaches a
 * storefront.
 */
class OccupancyBoard extends Page
{
    /** P-170: the last sentence of NOT_SHOWN, also quoted by the folded line (P-156); one value, two readers. */
    public const NOT_SHOWN_HINT = 'Клітинка, що виглядає вільною, може бути недоступною.';

    /** Said on the board itself: without it the board looks complete and it is not. */
    public const NOT_SHOWN = 'Дошка показує бронювання, стани одиниць (чистка, доукомплектація, ремонт, списано) і транзит Новою Поштою туди й назад: від відправлення до підтвердженого прибуття, без жодного строку. Обслуговування моделей без поштучного обліку (його ніхто не записує) і переміщення між пунктами прокату сюди ще не входять: пункт один, переміщень нема. '.self::NOT_SHOWN_HINT;

    /** P-109: said when no group is declared, so the board is not mistaken for broken or for complete. */
    public const NO_TABS = 'Вкладок ще не оголошено, тому дошка показує всі моделі разом. Оголосіть вкладки (наприклад, «Намети», «Спальники») на екрані «Вкладки дошки»: категорія може бути лише в одній, а все нерозкладене стане вкладкою «Все інше».';

    /** Said when the fleet register is empty: there are no unit columns, and an empty grid would pass for "all free". */
    public const NO_UNITS = 'Одиниць парку ще не заведено, тому стовпців-одиниць немає. Увімкніть «стежимо поштучно» на картці моделі й заведіть її одиниці на екрані «Парк»: тоді кожна річ стане окремим стовпцем. Моделі без поштучного обліку показані безіменними місцями за введеним числом, а без числа — лише смугою «невідомо».';

    protected string $view = 'filament.rental.fleet.occupancy-board';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Дошка зайнятості');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Дошка зайнятості');
    }

    protected static ?string $slug = 'occupancy-board';

    /** `Y-m`, or empty for the current month. */
    #[Url(as: 'month', except: '')]
    public string $month = '';

    /**
     * Category ids chosen as buttons, scoped to the open tab's subcategories; empty means all of
     * the tab. Several at once union their subtrees into one custom list.
     *
     * @var list<string>
     */
    #[Url(as: 'category', except: [])]
    public array $categories = [];

    /** P-109: the key of the open tab (a group id or `other`); empty or unknown means the first tab. */
    #[Url(as: 'group', except: '')]
    public string $group = '';

    #[Url(as: 'busy', except: false)]
    public bool $busy = false;

    /** "productId|YYYY-MM-DD" of the cell that is open, or empty. */
    public string $selected = '';

    /** @var array<string, mixed>|null */
    private ?array $built = null;

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public function getSubheading(): ?string
    {
        return __('Лише читання. Стовпець — одна річ, рядок — один день.');
    }

    public function monthStart(): CarbonImmutable
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month)) {
            return CarbonImmutable::createFromFormat('!Y-m', $this->month);
        }

        return ShopTime::today()->startOfMonth();
    }

    /** A strict `Y-m-d`, or null: an empty or malformed date falls back instead of throwing. */
    private static function parseDay(string $value): ?CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $day !== false && $day->toDateString() === $value ? $day : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function grid(): array
    {
        return $this->built ??= app(OccupancyGrid::class)->build(
            $this->monthStart(),
            array_values(array_filter(array_map(fn (string $c) => ctype_digit($c) ? (int) $c : null, $this->categories))),
            $this->busy,
            $this->group,
        );
    }

    /** Toggles one category button on or off, building the custom list. */
    public function toggleCategory(string $id): void
    {
        $this->categories = in_array($id, $this->categories, true)
            ? array_values(array_diff($this->categories, [$id]))
            : [...$this->categories, $id];
    }

    /** P-109: picking a tab starts its subcategory buttons fresh; the previous tab's picks do not carry over. */
    public function openTab(string $key): void
    {
        $this->group = $key;
        $this->categories = [];
    }

    /** P-156: whether the caveats are unfolded; remembered per user in `users.board_notes_open`. */
    public function notesOpen(): bool
    {
        return (bool) auth()->user()?->boardNotesOpen();
    }

    /** P-156: unfolds or folds the caveats and remembers the choice. Writes the user, never the board's data. */
    public function toggleNotes(): void
    {
        $user = auth()->user();
        $user->board_notes_open = ! $user->boardNotesOpen();
        $user->save();
    }

    /** Opening a cell only remembers which one; nothing is written. */
    public function select(int $productId, string $date): void
    {
        $this->selected = self::parseDay($date) !== null ? "{$productId}|{$date}" : '';
    }

    public function close(): void
    {
        $this->selected = '';
    }

    /**
     * P-177: the panel's data. The name and the denominator come from the grid already built (no
     * query), so opening a cell costs exactly one query: `bookingsOn()` with the order and the client joined.
     *
     * @return array{name: string, date: CarbonImmutable, units: int|null, bookings: Collection<int, object>}|null
     */
    public function openCell(): ?array
    {
        if ($this->selected === '') {
            return null;
        }
        [$productId, $date] = explode('|', $this->selected);
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        $grid = app(OccupancyGrid::class);
        $model = collect($this->grid()['groups'])->flatMap(fn ($g) => $g['models'])->firstWhere('product_id', (int) $productId);

        return [
            'name' => $model['name'] ?? "#{$productId}",
            'date' => $day,
            'units' => $model !== null ? $model['units'] : $grid->unitsOf((int) $productId),
            'bookings' => $grid->bookingsOn((int) $productId, $day),
        ];
    }

    /** P-177: the real address of an order, so the middle button and Ctrl-click work. */
    public static function orderUrl(int $orderId): string
    {
        return OrderResource::getUrl('view', ['record' => $orderId]);
    }

    public static function orderNumber(?int $number): string
    {
        return OrderNumber::format($number) ?? __('без номера');
    }

    public function monthUrl(?int $shift): string
    {
        $month = $shift === null ? null : $this->monthStart()->addMonthsNoOverflow($shift)->format('Y-m');

        return static::getUrl(['month' => $month, 'category' => $this->categories !== [] ? $this->categories : null, 'busy' => $this->busy ? 1 : null, 'group' => $this->group !== '' ? $this->group : null]);
    }
}
