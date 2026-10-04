<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Availability\OccupancyGrid;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/**
 * docs/tasks/P-102-occupancy-board.md, ADR 0010 / ADR 0011: models down, days across, in each
 * cell how many units are taken out of how many there are. Read-only: the only things that
 * change here are the window in the URL and which cell is open for a look. No route and no
 * Livewire method on this page writes anything.
 *
 * Access is the full-access role like the fleet register (ADR 0028); the board shows the size
 * of the fleet, which is exactly what ADR 0010 keeps behind the admin. It never reaches a
 * storefront.
 */
class OccupancyBoard extends Page
{
    public const DEFAULT_DAYS = 14;

    public const MAX_DAYS = 62;

    /** Said on the board itself: without it the board looks complete and it is not. */
    public const NOT_SHOWN = 'Дошка показує лише бронювання. Транзит Новою Поштою (туди й назад), обслуговування (чистка, доукомплектація, ремонт) і переміщення між пунктами прокату сюди ще не входять: таблиця зайнятості містить лише видані одиниці (їх пише видача), а транзит і обслуговування її не наповнюють. Клітинка, що виглядає вільною, може бути недоступною.';

    protected string $view = 'filament.rental.fleet.occupancy-board';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?string $navigationLabel = 'Дошка зайнятості';

    protected static ?string $title = 'Дошка зайнятості';

    protected static ?string $slug = 'occupancy-board';

    #[Url(as: 'from', except: '')]
    public string $from = '';

    #[Url(as: 'days', except: 14)]
    public int $days = self::DEFAULT_DAYS;

    #[Url(as: 'busy', except: false)]
    public bool $busy = false;

    /** "productId|YYYY-MM-DD" of the cell that is open, or empty. */
    public string $selected = '';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasFullAccess();
    }

    public function getSubheading(): ?string
    {
        return 'Лише читання. Скільки одиниць моделі зайнято бронюваннями з тих, що є.';
    }

    public function windowStart(): CarbonImmutable
    {
        return self::parseDay($this->from) ?? CarbonImmutable::today();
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

    public function windowDays(): int
    {
        return max(1, min(self::MAX_DAYS, $this->days));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        return app(OccupancyGrid::class)->build($this->windowStart(), $this->windowDays(), $this->busy);
    }

    /** @return list<CarbonImmutable> */
    public function dates(): array
    {
        $start = $this->windowStart();

        return array_map(fn (int $i) => $start->addDays($i), range(0, $this->windowDays() - 1));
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
     * @return array{name: string, date: CarbonImmutable, units: int|null, bookings: Collection<int, object>}|null
     */
    public function openCell(): ?array
    {
        if ($this->selected === '') {
            return null;
        }
        [$productId, $date] = explode('|', $this->selected);
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        $bookings = app(OccupancyGrid::class)->bookingsOn((int) $productId, $day);
        $row = collect($this->rows())->firstWhere('product_id', (int) $productId);

        return ['name' => $row['name'] ?? "#{$productId}", 'date' => $day, 'units' => $row['units'] ?? null, 'bookings' => $bookings];
    }

    public static function orderNumber(?int $number): string
    {
        return OrderNumber::format($number) ?? 'без номера';
    }

    public function shiftUrl(int $days): string
    {
        return static::getUrl(['from' => $this->windowStart()->addDays($days)->toDateString(), 'days' => $this->windowDays(), 'busy' => $this->busy ? 1 : null]);
    }
}
