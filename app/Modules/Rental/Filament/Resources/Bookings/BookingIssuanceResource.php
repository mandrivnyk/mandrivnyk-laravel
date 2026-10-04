<?php

namespace App\Modules\Rental\Filament\Resources\Bookings;

use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalBooking;
use BackedEnum;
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
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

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
            return "Одиниць цієї моделі в парку ще немає (парк заводить людина на екрані «Парк одиниць»). Видати нічого, доки вони не заведені.";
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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['product.translations', 'order', 'occupancies.fleetUnit']))
            ->defaultSort('date_from', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label('Статус')
                    ->options(collect(BookingStatus::cases())->mapWithKeys(fn (BookingStatus $s) => [$s->value => $s->value])->all())
                    ->default(BookingStatus::Issued->value),
            ])
            ->columns([
                TextColumn::make('id')->label('Бронь')->sortable(),
                TextColumn::make('order')
                    ->toggleable()
                    ->label('Замовлення')
                    ->state(fn (RentalBooking $record): string => OrderNumber::format($record->order?->number) ?? "id {$record->order_id}"),
                TextColumn::make('product')
                    ->toggleable()
                    ->label('Модель')
                    ->state(fn (RentalBooking $record): string => $record->product ? FleetUnitResource::productName($record->product) : 'без моделі'),
                TextColumn::make('quantity')
                    ->toggleable()->label('Кількість'),
                TextColumn::make('date_from')
                    ->toggleable()->label('Від')->date()->sortable(),
                TextColumn::make('date_to')
                    ->toggleable()->label('До')->date()->sortable(),
                TextColumn::make('status')
                    ->toggleable()->label('Статус')->badge(),
                TextColumn::make('units')
                    ->toggleable()
                    ->label('Видані одиниці')
                    ->placeholder('ще не видано')
                    ->state(fn (RentalBooking $record): ?string => $record->occupancies->pluck('fleetUnit.inventory_no')->filter()->sort()->implode(', ') ?: null),
            ])
            ->recordActions([
                static::issueAction(),
                static::receiveAction(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListBookingIssuance::route('/')];
    }
}
