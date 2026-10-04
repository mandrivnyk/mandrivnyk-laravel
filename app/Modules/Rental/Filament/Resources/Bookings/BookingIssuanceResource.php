<?php

namespace App\Modules\Rental\Filament\Resources\Bookings;

use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Actions\UnpinUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Exceptions\UnitNotPinnable;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Fleet\PinReasons;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Labels\BookingStatusLabel;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalBooking;
use App\Providers\Filament\AdminPanelProvider;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-103-issue-and-return.md: the bookings of the rental with two
 * buttons, "issue" and "receive". The inspection is not here but on the fleet
 * register, because it is the unit that is inspected, not the booking.
 *
 * Nothing is created or edited here. Nothing is refused here either, except the
 * one thing the card forbids: a unit that is not `ready` (or is still out) is
 * issued only when the manager ticks "insist" and writes why.
 */
class BookingIssuanceResource extends Resource
{
    protected static ?string $model = RentalBooking::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $navigationLabel = 'Видача й повернення';

    protected static ?string $modelLabel = 'бронювання';

    protected static ?string $pluralModelLabel = 'видача й повернення';

    protected static ?string $slug = 'booking-issuance';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /** Statuses a booking can be issued from. A returned or cancelled booking has no issue button. */
    public static function canIssueFrom(BookingStatus $status): bool
    {
        return in_array($status, [BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid, BookingStatus::Issued], true);
    }

    public static function unitLabel(FleetUnit $unit): string
    {
        return $unit->inventory_no.($unit->size !== null ? " ({$unit->size})" : '');
    }

    /** What the issue form says about the free units. With none, it says so and what to do. */
    public static function freeUnitsText(RentalBooking $booking, int $free, int $all): string
    {
        $period = $booking->date_from->format('d.m.Y').' – '.$booking->date_to->format('d.m.Y');

        if ($all === 0) {
            return 'Одиниць цієї моделі в парку ще немає (парк заводить людина на екрані «Парк одиниць»). Видати нічого, доки вони не заведені.';
        }
        if ($free === 0) {
            return "Вільних одиниць на {$period} немає: готових і не зайнятих. Можна видати іншу, але лише наполягши й вказавши причину.";
        }

        return "Вільних одиниць на {$period}: {$free} з {$all}.";
    }

    public static function issueAction(): Action
    {
        return Action::make('issue')
            ->label('Видати')
            ->color('primary')
            ->visible(fn (RentalBooking $record): bool => static::canIssueFrom($record->status) && $record->catalogue_product_id !== null)
            ->authorize('issue')
            ->modalHeading('Видати одиницю')
            ->schema(function (RentalBooking $record): array {
                $free = app(UnitAvailability::class)->freeFor($record->catalogue_product_id, $record->date_from, $record->date_to);
                $all = FleetUnit::query()->where('catalogue_product_id', $record->catalogue_product_id)->orderBy('inventory_no')->get();

                return [
                    Text::make(static::freeUnitsText($record, $free->count(), $all->count())),
                    Select::make('unit_id')
                        ->label('Вільна одиниця')
                        ->options($free->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u)])->all())
                        ->required(fn (Get $get): bool => ! $get('insist'))
                        ->visible(fn (Get $get): bool => ! $get('insist')),
                    Toggle::make('insist')
                        ->label('Наполягти: видати іншу одиницю (не готову або ще на руках)')
                        ->live(),
                    Select::make('insist_unit_id')
                        ->label('Одиниця')
                        ->options($all->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u).' — '.$u->status->value])->all())
                        ->required()
                        ->visible(fn (Get $get): bool => (bool) $get('insist')),
                    Textarea::make('reason')
                        ->label('Причина')
                        ->maxLength(IssueUnit::MAX_REASON)
                        ->required()
                        ->visible(fn (Get $get): bool => (bool) $get('insist')),
                ];
            })
            ->action(function (RentalBooking $record, array $data): void {
                $insist = (bool) ($data['insist'] ?? false);
                $unit = FleetUnit::query()->findOrFail($insist ? $data['insist_unit_id'] : $data['unit_id']);

                app(IssueUnit::class)($record, $unit, auth()->user(), $insist ? $data['reason'] : null);

                Notification::make()->title("Видано: {$unit->inventory_no}")->success()->send();
            });
    }

    public static function receiveAction(): Action
    {
        return Action::make('receive')
            ->label('Прийняти назад')
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => $record->status === BookingStatus::Issued)
            ->authorize('receive')
            ->requiresConfirmation()
            ->modalHeading('Прийняти назад?')
            ->modalDescription('Бронювання стане «повернено», але одиниця ще не вільна: її треба оглянути на екрані «Парк одиниць».')
            ->action(function (RentalBooking $record): void {
                app(ReceiveBooking::class)($record, auth()->user());

                Notification::make()->title('Прийнято. Одиниця чекає на огляд.')->success()->send();
            });
    }

    /** P-121: the open rows of a booking that are pinned, not issued, with their units loaded by the list query. */
    private static function pinnedUnits(RentalBooking $booking): Collection
    {
        return $booking->occupancies->filter(fn ($o) => $o->actual_from === null && $o->actual_to === null && $o->fleet_unit_id !== null)
            ->map(fn ($o) => $o->fleetUnit)->filter()->sortBy('inventory_no')->values();
    }

    /** P-121: the units issued under the booking and not yet closed by an inspection. */
    private static function issuedUnits(RentalBooking $booking): Collection
    {
        return $booking->occupancies->filter(fn ($o) => $o->actual_from !== null && $o->actual_to === null)
            ->map(fn ($o) => $o->fleetUnit)->filter()->sortBy('inventory_no')->values();
    }

    /**
     * P-121: set a concrete unit aside for the booking before issue. The button is there for every booking
     * that has a model; when nothing can be pinned the modal says why, in words, and has no submit.
     */
    public static function pinAction(): Action
    {
        return Action::make('pin')
            ->label('Закріпити річ')
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => $record->catalogue_product_id !== null)
            ->authorize('pin')
            ->modalHeading('Закріпити річ за бронню')
            ->modalSubmitAction(fn (RentalBooking $record) => app(PinReasons::class)->whyBookingTakesNone($record) !== null ? false : null)
            ->schema(function (RentalBooking $record): array {
                $reasons = app(PinReasons::class);
                if (($none = $reasons->whyBookingTakesNone($record)) !== null) {
                    return [Text::make($none)];
                }
                $found = $reasons->forBooking($record);
                $period = $record->date_from->format('d.m.Y').' – '.$record->date_to->format('d.m.Y');

                $fields = [Text::make($found['free']->isEmpty()
                    ? "Закріпити нічого: на {$period} немає готових вільних речей."
                    : "Вільних речей на {$period}: {$found['free']->count()}. Закріплена річ не видана: її тримають для цієї броні, а видають окремо.")];
                if ($found['free']->isNotEmpty()) {
                    $fields[] = Select::make('unit_id')
                        ->label('Річ')
                        ->options($found['free']->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u)])->all())
                        ->required();
                }
                foreach ($found['refused'] as $sentence) {
                    $fields[] = Text::make($sentence);
                }

                return $fields;
            })
            ->action(function (RentalBooking $record, array $data): void {
                if (($none = app(PinReasons::class)->whyBookingTakesNone($record)) !== null || ! isset($data['unit_id'])) {
                    Notification::make()->title('Не закріплено')->body($none ?? 'Не обрано річ.')->danger()->send();

                    return;
                }

                try {
                    $unit = FleetUnit::query()->findOrFail($data['unit_id']);
                    $event = app(PinUnit::class)($record, $unit, auth()->user());
                } catch (UnitNotPinnable $e) {
                    Notification::make()->title('Не закріплено')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title($event === null ? "{$unit->inventory_no} уже закріплена за цією бронню" : "Закріплено: {$unit->inventory_no}")->success()->send();
            });
    }

    /** P-121: take a pin off. Only a pin: an issued unit is named in the modal with why it cannot be taken off here. */
    public static function unpinAction(): Action
    {
        return Action::make('unpin')
            ->label('Зняти закріплення')
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => $record->occupancies->contains(fn ($o) => $o->actual_to === null && $o->fleet_unit_id !== null))
            ->authorize('unpin')
            ->modalHeading('Зняти закріплення')
            ->modalSubmitAction(fn (RentalBooking $record) => static::pinnedUnits($record)->isEmpty() ? false : null)
            ->schema(function (RentalBooking $record): array {
                $pinned = static::pinnedUnits($record);
                $fields = [];
                if ($pinned->isEmpty()) {
                    $fields[] = Text::make('Закріплених речей немає: зняти нічого.');
                } else {
                    $fields[] = Select::make('unit_id')
                        ->label('Закріплена річ')
                        ->options($pinned->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u)])->all())
                        ->required();
                }
                foreach (static::issuedUnits($record) as $unit) {
                    $fields[] = Text::make("{$unit->inventory_no}: видана, а не закріплена. Її не знімають, а приймають назад поверненням.");
                }

                return $fields;
            })
            ->action(function (RentalBooking $record, array $data): void {
                if (! isset($data['unit_id'])) {
                    Notification::make()->title('Не знято')->body('Закріплених речей немає: зняти нічого.')->danger()->send();

                    return;
                }

                try {
                    $unit = FleetUnit::query()->findOrFail($data['unit_id']);
                    app(UnpinUnit::class)($record, $unit, auth()->user());
                } catch (UnitNotPinnable $e) {
                    Notification::make()->title('Не знято')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title("Закріплення знято: {$unit->inventory_no}")->success()->send();
            });
    }

    /**
     * P-104: the period every position of an order shares, as the earliest start and
     * the latest end among them. Carried by the query itself, together with the order's
     * number, so the group header and the "is this position different" test cost no query
     * per row, and the order is not loaded as a model at all.
     */
    private static function withOrderPeriod(Builder $query, ?string $status = null): Builder
    {
        $period = fn (string $function, string $column) => DB::table('rental_bookings as sibling')
            ->selectRaw("{$function}(sibling.{$column})")
            ->whereColumn('sibling.order_id', 'rental_bookings.order_id');

        return $query->select('rental_bookings.*')
            ->selectSub($period('min', 'date_from'), 'order_date_from')
            ->selectSub($period('max', 'date_to'), 'order_date_to')
            ->selectSub(
                DB::table('rental_bookings as sibling')->selectRaw('count(*)')->whereColumn('sibling.order_id', 'rental_bookings.order_id'),
                'order_positions',
            )
            ->selectSub(
                DB::table('rental_bookings as sibling')->selectRaw('count(*)')
                    ->whereColumn('sibling.order_id', 'rental_bookings.order_id')
                    ->when($status !== null && $status !== '', fn ($q) => $q->where('sibling.status', $status)),
                'order_positions_shown',
            )
            ->selectSub(DB::table('orders')->select('number')->whereColumn('orders.id', 'rental_bookings.order_id'), 'order_number');
    }

    public static function formatDate(mixed $date): string
    {
        return Carbon::parse($date)->translatedFormat(AdminPanelProvider::DATE_FORMAT);
    }

    /** True when the position's own period is not the one the group header states. */
    public static function hasOwnPeriod(RentalBooking $booking): bool
    {
        return $booking->date_from->toDateString() !== Carbon::parse($booking->order_date_from)->toDateString()
            || $booking->date_to->toDateString() !== Carbon::parse($booking->order_date_to)->toDateString();
    }

    /** Read by the list query itself (`order_number`), so showing it costs no query for the order. */
    public static function orderNumber(RentalBooking $booking): string
    {
        return OrderNumber::format($booking->order_number !== null ? (int) $booking->order_number : null) ?? "id {$booking->order_id}";
    }

    public static function groupTitle(RentalBooking $booking): string
    {
        $number = static::orderNumber($booking);
        $from = static::formatDate($booking->order_date_from);
        $to = static::formatDate($booking->order_date_to);

        $positions = "позицій у замовленні: {$booking->order_positions}";
        // P-106: the second number only when the status filter hides some of the order.
        if ((int) $booking->order_positions_shown !== (int) $booking->order_positions) {
            $positions .= ", показано: {$booking->order_positions_shown}";
        }

        return "{$number} · ".($from === $to ? $from : "{$from} – {$to}")." · {$positions}";
    }

    /** The status the filter currently narrows to, or null when it hides nothing. */
    private static function shownStatus(mixed $livewire): ?string
    {
        $value = $livewire->tableFilters['status']['value'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query, $livewire) => static::withOrderPeriod($query, static::shownStatus($livewire))->with(['product.translations', 'occupancies.fleetUnit']))
            ->groups([
                Group::make('order_id')
                    ->label('Замовлення')
                    ->getTitleFromRecordUsing(fn (RentalBooking $record): string => static::groupTitle($record))
                    ->orderQueryUsing(fn (Builder $query, string $direction) => $query
                        ->orderBy('order_date_from', $direction)
                        ->orderBy('rental_bookings.order_id', $direction))
                    ->collapsible(),
            ])
            ->defaultGroup('order_id', 'desc')
            ->groupingSettingsHidden()
            ->defaultSort('date_from', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label('Статус')
                    ->options(BookingStatusLabel::options())
                    ->default(BookingStatus::Issued->value),
            ])
            ->columns([
                TextColumn::make('id')->label('Бронь')->sortable(),
                TextColumn::make('order')
                    ->toggleable()
                    ->label('Замовлення')
                    ->state(fn (RentalBooking $record): string => static::orderNumber($record) ?? "id {$record->order_id}"),
                TextColumn::make('product')
                    ->toggleable()
                    ->label('Модель')
                    ->state(fn (RentalBooking $record): string => $record->product ? FleetUnitResource::productName($record->product) : 'без моделі'),
                TextColumn::make('quantity')
                    ->toggleable()->label('Кількість'),
                TextColumn::make('date_from')
                    ->toggleable()->label('Від')->sortable()
                    ->placeholder('як у замовлення')
                    ->state(fn (RentalBooking $record): ?string => static::hasOwnPeriod($record) ? static::formatDate($record->date_from) : null),
                TextColumn::make('date_to')
                    ->toggleable()->label('До')->sortable()
                    ->placeholder('як у замовлення')
                    ->state(fn (RentalBooking $record): ?string => static::hasOwnPeriod($record) ? static::formatDate($record->date_to) : null),
                TextColumn::make('status')
                    ->toggleable()->label('Статус')->badge()
                    ->formatStateUsing(fn (BookingStatus $state): string => BookingStatusLabel::label($state))
                    ->color(fn (BookingStatus $state): ?string => BookingStatusLabel::color($state))
                    ->icon(fn (BookingStatus $state): ?string => BookingStatusLabel::icon($state)),
                TextColumn::make('units')
                    ->toggleable()
                    ->label('Видані одиниці')
                    ->placeholder('ще не видано')
                    ->state(fn (RentalBooking $record): ?string => $record->occupancies->filter(fn ($o) => $o->actual_from !== null)->pluck('fleetUnit.inventory_no')->filter()->sort()->implode(', ') ?: null),
                TextColumn::make('pinned')
                    ->toggleable()
                    ->label('Закріплено, не видано')
                    ->placeholder('нічого не закріплено')
                    ->state(fn (RentalBooking $record): ?string => static::pinnedUnits($record)->map(fn (FleetUnit $u) => 'П '.$u->inventory_no)->implode(', ') ?: null),
            ])
            ->recordActions([
                static::issueAction(),
                static::receiveAction(),
                static::pinAction(),
                static::unpinAction(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListBookingIssuance::route('/')];
    }
}
