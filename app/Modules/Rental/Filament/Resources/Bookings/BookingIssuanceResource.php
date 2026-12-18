<?php

namespace App\Modules\Rental\Filament\Resources\Bookings;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Actions\AnswerReplacement;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\CancelIssue;
use App\Modules\Rental\Actions\ConfirmArrival;
use App\Modules\Rental\Actions\DispatchUnit;
use App\Modules\Rental\Actions\ExtendBooking;
use App\Modules\Rental\Actions\ExtendedBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\OfferReplacement;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Actions\RefundBooking;
use App\Modules\Rental\Actions\SendBackUnit;
use App\Modules\Rental\Actions\UnpinUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Enums\OfferAnswer;
use App\Modules\Rental\Exceptions\BookingNotCancellable;
use App\Modules\Rental\Exceptions\BookingNotExtendable;
use App\Modules\Rental\Exceptions\IssueCancelRefused;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Exceptions\ReplacementRefused;
use App\Modules\Rental\Exceptions\TransitRefused;
use App\Modules\Rental\Exceptions\UnitNotPinnable;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Fleet\FreeByVariant;
use App\Modules\Rental\Fleet\Overdue;
use App\Modules\Rental\Fleet\PinReasons;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Labels\BookingHistory;
use App\Modules\Rental\Labels\BookingStatusLabel;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingOffer;
use App\Modules\Rental\ShopTime;
use App\Providers\Filament\AdminPanelProvider;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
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
 *
 * P-238: every `->authorize()` below is not the only door today (`viewAny` is the same predicate and Filament
 * re-checks it on each request), so a user without the role never reaches a button; each is the one that
 * applies the day a policy method parts from `viewAny`. Proved by BookingActionsAskThePolicyTest.
 */
class BookingIssuanceResource extends SentenceCaseResource
{
    protected static ?string $model = RentalBooking::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Видача й повернення');
    }

    public static function getModelLabel(): string
    {
        return __('бронювання');
    }

    public static function getPluralModelLabel(): string
    {
        return __('видача й повернення');
    }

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
        return $unit->inventory_no;
    }

    /** What the issue form says about the free units. With none, it says so and what to do. */
    public static function freeUnitsText(RentalBooking $booking, int $free, int $all): string
    {
        $period = ShopTime::span($booking->date_from, $booking->date_to);

        if ($all === 0) {
            return __('Одиниць цієї моделі в парку ще немає (парк заводить людина на екрані «Парк одиниць»). Видати нічого, доки вони не заведені.');
        }
        if ($free === 0) {
            return __('Вільних одиниць на :period немає: готових і не зайнятих. Можна видати іншу, але лише наполягши й вказавши причину.', ['period' => $period]);
        }

        return __('Вільних одиниць на :period: :free з :all.', ['period' => $period, 'free' => $free, 'all' => $all]);
    }

    /**
     * P-543, widened by P-573: the variant chosen on the order line this booking belongs to - a wish OR a chosen
     * used piece, worded by the role itself ({@see OrderItemVariantRole::noun()}), so this form and the order card
     * say the same thing. Empty when nothing was chosen on the line. Until P-573 the query filtered the role down
     * to `wish` in SQL, so the man at the counter could not see which used piece the visitor had picked.
     */
    public static function chosenText(RentalBooking $booking): string
    {
        $item = OrderItem::query()->with('variant.translations')
            ->where('rental_booking_id', $booking->getKey())
            ->whereNotNull('variant_role')
            ->first();
        $chosen = $item === null ? null : app(FreeByVariant::class)->chosen($item);

        return $chosen === null ? '' : $chosen['role']->noun().": {$chosen['label']}.";
    }

    public static function issueAction(): Action
    {
        return Action::make('issue')
            ->label(fn () => __('Видати'))
            ->color('primary')
            ->visible(fn (RentalBooking $record): bool => static::canIssueFrom($record->status) && $record->catalogue_product_id !== null)
            ->authorize('issue')
            ->modalHeading(__('Видати одиницю'))
            ->schema(function (RentalBooking $record): array {
                $free = app(UnitAvailability::class)->freeFor($record->catalogue_product_id, $record->date_from, $record->date_to, $record->pickup_location_id);
                $all = FleetUnit::query()->where('catalogue_product_id', $record->catalogue_product_id)->orderBy('inventory_no')->get();
                $chosen = static::chosenText($record);

                return [
                    Text::make(static::freeUnitsText($record, $free->count(), $all->count())),
                    Text::make($chosen)->visible($chosen !== ''),
                    Text::make(FreeByVariant::sentence(app(FreeByVariant::class)->left($record->catalogue_product_id, $record->date_from, $record->date_to, $record->pickup_location_id)))
                        ->visible($all->isNotEmpty()),
                    Select::make('unit_id')
                        ->label(fn () => __('Вільна одиниця'))
                        ->options($free->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u)])->all())
                        ->required(fn (Get $get): bool => ! $get('insist'))
                        ->visible(fn (Get $get): bool => ! $get('insist')),
                    Toggle::make('insist')
                        ->label(fn () => __('Наполягти: видати іншу одиницю (не готову або ще на руках)'))
                        ->live(),
                    Select::make('insist_unit_id')
                        ->label(fn () => __('Одиниця'))
                        ->options($all->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u).' — '.$u->status->value])->all())
                        ->required()
                        ->visible(fn (Get $get): bool => (bool) $get('insist')),
                    Textarea::make('reason')
                        ->label(fn () => __('Причина'))
                        ->maxLength(IssueUnit::MAX_REASON)
                        ->required()
                        ->visible(fn (Get $get): bool => (bool) $get('insist')),
                ];
            })
            ->action(function (RentalBooking $record, array $data): void {
                $insist = (bool) ($data['insist'] ?? false);
                $unit = FleetUnit::query()->findOrFail($insist ? $data['insist_unit_id'] : $data['unit_id']);

                app(IssueUnit::class)($record, $unit, auth()->user(), $insist ? $data['reason'] : null);

                Notification::make()->title(__('Видано: :unit', ['unit' => $unit->inventory_no]))->success()->send();
            });
    }

    public static function receiveAction(): Action
    {
        return Action::make('receive')
            ->label(fn () => __('Прийняти назад'))
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => $record->status === BookingStatus::Issued)
            ->authorize('receive')
            ->requiresConfirmation()
            ->modalHeading(__('Прийняти назад?'))
            ->modalDescription(__('Бронювання стане «повернено», але одиниця ще не вільна: її треба оглянути на екрані «Парк одиниць».'))
            ->action(function (RentalBooking $record): void {
                app(ReceiveBooking::class)($record, auth()->user());

                Notification::make()->title(__('Прийнято. Одиниця чекає на огляд.'))->success()->send();
            });
    }

    /**
     * P-176: the client rings that he hands the thing back later. Not "receive and issue again": the unit stays
     * out under the same booking. A clash with another booking is said in the notification, never refused (ADR 0010).
     */
    public static function extendAction(): Action
    {
        return Action::make('extend')
            ->label(fn () => __('Продовжити'))
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => $record->status === BookingStatus::Issued)
            ->authorize('extend')
            ->modalHeading(__('Продовжити прокат'))
            ->modalDescription(fn (RentalBooking $record): string => __('Зараз до :date. Річ лишається на руках, сума перерахується за тарифом, застава не зміниться.', ['date' => $record->date_to->format('d.m.Y')]))
            ->schema(fn (RentalBooking $record): array => [
                DatePicker::make('date_to')
                    ->label(fn () => __('Нова дата повернення'))
                    ->native(false)
                    ->minDate($record->date_to->copy()->addDay())
                    ->required(),
                Textarea::make('reason')->label(fn () => __('Чому'))->maxLength(ExtendBooking::MAX_REASON)->required(),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                try {
                    $done = app(ExtendBooking::class)($record, $data['date_to'], auth()->user(), $data['reason']);
                } catch (BookingNotExtendable|OrderEditRefused $e) {
                    Notification::make()->title(__('Не продовжено'))->body(OrderEditRefused::shown($e))->danger()->send();

                    return;
                }

                $note = Notification::make()->title(__('Продовжено до :date', ['date' => $done->booking->date_to->format('d.m.Y')]))->body(static::extensionSentence($done));
                ($done->conflicts->isEmpty() ? $note->success() : $note->warning())->send();
            });
    }

    /** P-176: the sum before and after, and the other bookings that now overlap, by name. */
    public static function extensionSentence(ExtendedBooking $done): string
    {
        $money = fn (string $v): string => number_format((float) $v, 0, '.', ' ').' '.__('грн');
        $text = __('Сума: :was → :now.', ['was' => $money($done->wasTotal), 'now' => $money($done->nowTotal)]);

        if ($done->conflicts->isEmpty()) {
            return $text.' '.__('Інших броней на ці дні немає.');
        }
        $named = $done->conflicts->map(function (RentalBooking $other) use ($done): string {
            $held = $done->unitConflicts->contains(fn ($o) => $o->booking_id === $other->id) ? __(', за нею закріплена ця ж річ') : '';

            return __('бронь :id (:span:held)', ['id' => $other->id, 'span' => ShopTime::span($other->date_from, $other->date_to), 'held' => $held]);
        })->implode('; ');

        return $text.' '.__('Ці дні вже обіцяні іншим, їх не чіпали, вирішує менеджер: :named.', ['named' => $named]);
    }

    /**
     * P-169: the client backed out. Offered where {@see CancelBooking} allows it (not issued, returned or cancelled);
     * the reason is required and shown in its own column afterwards.
     */
    public static function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label(fn () => __('Скасувати бронь'))
            ->color('danger')
            ->visible(fn (RentalBooking $record): bool => in_array($record->status, [BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid], true))
            ->authorize('cancel')
            ->modalHeading(__('Скасувати бронь?'))
            ->modalDescription(__('Бронь лишиться в історії зі статусом «скасовано», а закріплені за нею речі стануть вільні.'))
            ->schema([
                Select::make('kind')
                    ->label(fn () => __('Чия відмова'))
                    ->options(collect(CancellationKind::cases())->mapWithKeys(fn (CancellationKind $k) => [$k->value => $k->label()])->all())
                    ->helperText(__('Клієнт відмовився: гроші не повертаються. Форсмажор: ми не змогли видати, гроші за бронь можна повернути.'))
                    ->required(),
                Textarea::make('reason')->label(fn () => __('Причина'))->maxLength(CancelBooking::MAX_REASON)->required(),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                try {
                    app(CancelBooking::class)($record, auth()->user(), CancellationKind::from($data['kind']), $data['reason']);
                } catch (BookingNotCancellable $e) {
                    Notification::make()->title(__('Не скасовано'))->body($e->translated())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Бронь скасовано'))->success()->send();
            });
    }

    /**
     * P-232: the issue was a mistake. The action is not one of the row's buttons (the row is full, P-189, and
     * IssuanceRowFitsTest counts them): it is a page action, mounted by a click on the cell "Видані одиниці" of
     * an issued booking, where the issued unit is named. The booking comes in the arguments. Full access only.
     */
    private static function canCancelIssue(RentalBooking $booking): bool
    {
        return $booking->status === BookingStatus::Issued && static::issuedUnits($booking)->isNotEmpty();
    }

    public static function cancelIssueAction(): Action
    {
        return Action::make('cancelIssue')
            ->label(fn () => __('Скасувати видачу'))
            ->color('danger')
            ->record(fn (array $arguments): ?RentalBooking => RentalBooking::query()->with('occupancies.fleetUnit')->find($arguments['booking'] ?? 0))
            ->visible(fn (?RentalBooking $record): bool => $record !== null && static::canCancelIssue($record))
            ->authorize(fn (?RentalBooking $record): bool => $record !== null && (auth()->user()?->can('cancelIssue', $record) ?? false))
            ->modalHeading(__('Скасувати видачу?'))
            ->modalDescription(__('Для помилкової видачі: річ клієнту не віддавали. Це не повернення: бронь стане такою, якою була до видачі, у журналі одиниці лишиться запис про скасування з причиною. Якщо на замовленні взято заставу, спершу поверніть її.'))
            ->modalSubmitActionLabel(__('Скасувати видачу'))
            ->fillForm(function (RentalBooking $record): array {
                $units = static::issuedUnits($record);

                return $units->count() === 1 ? ['unit_id' => $units->first()->id] : [];
            })
            ->schema(fn (RentalBooking $record): array => [
                Select::make('unit_id')
                    ->label(fn () => __('Яка річ'))
                    ->options(static::issuedUnits($record)->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u)])->all())
                    ->required(),
                Textarea::make('reason')->label(fn () => __('Причина'))->maxLength(CancelIssue::MAX_REASON)->required(),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                try {
                    $unit = FleetUnit::query()->findOrFail($data['unit_id']);
                    app(CancelIssue::class)($record, $unit, auth()->user(), $data['reason']);
                } catch (IssueCancelRefused $e) {
                    Notification::make()->title(__('Видачу не скасовано'))->body($e->translated())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Видачу скасовано: :unit', ['unit' => $unit->inventory_no]))->success()->send();
            });
    }

    /**
     * P-235: what happened to the booking, from the events already written. Not a button of the row (the row is
     * full, P-189): a page action mounted by a click on the number of the booking, which reads its events only
     * then, so the list costs no query more.
     */
    public static function historyAction(): Action
    {
        return Action::make('history')
            ->label(fn () => __('Історія броні'))
            ->record(fn (array $arguments): ?RentalBooking => RentalBooking::query()->with('events.actor')->find($arguments['booking'] ?? 0))
            ->visible(fn (?RentalBooking $record): bool => $record !== null)
            ->authorize(fn (?RentalBooking $record): bool => $record !== null && (auth()->user()?->can('view', $record) ?? false))
            ->modalHeading(fn (?RentalBooking $record): string => __('Що сталося з бронню :id', ['id' => $record?->id]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Закрити'))
            ->schema(fn (RentalBooking $record): array => [
                ...array_map(fn (string $line) => Text::make($line), BookingHistory::lines($record)),
                Text::make(__(BookingHistory::ELSEWHERE)),
            ]);
    }

    /** The unanswered offer of a booking: one query, made only when an action asks for it, never per row of the list. */
    private static function openOffer(RentalBooking $booking): ?RentalBookingOffer
    {
        return $booking->offers()->whereNull('answer')->orderByDesc('id')->first();
    }

    /**
     * P-183: we cannot issue what was booked; other gear is offered and the offer is written down. The booking is untouched.
     */
    public static function offerAction(): Action
    {
        return Action::make('offer')
            ->label(fn () => __('Запропонувати заміну'))
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => in_array($record->status, [BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid], true)
                && (int) $record->offers_open === 0)
            ->authorize('offer')
            ->modalHeading(__('Запропонувати інше спорядження'))
            ->modalDescription(__('Скажіть клієнтові, що це форсмажор і від нас це не залежало. Бронь не зміниться, доки клієнт не відповість.'))
            ->schema([
                Textarea::make('offered')->label(fn () => __('Що пропонуємо замість'))->maxLength(OfferReplacement::MAX_OFFERED)->required(),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                try {
                    app(OfferReplacement::class)($record, auth()->user(), $data['offered']);
                } catch (RefundRefused $e) {
                    Notification::make()->title(__('Не записано'))->body($e->translated())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Заміну запропоновано'))->success()->send();
            });
    }

    /**
     * P-183: what the client said. A refusal cancels the booking as force majeure; the money is a separate act.
     */
    public static function answerAction(): Action
    {
        return Action::make('answer')
            ->label(fn () => __('Відповідь клієнта'))
            ->color('warning')
            ->visible(fn (RentalBooking $record): bool => (int) $record->offers_open > 0
                && in_array($record->status, [BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid], true))
            ->authorize('offer')
            ->modalHeading(__('Що відповів клієнт?'))
            ->modalDescription(fn (RentalBooking $record): string => __('Запропоновано: :offered. Відмова скасує бронь як форсмажор; гроші повертаються окремою дією. Згода переведе бронь на названий товар.', ['offered' => static::openOffer($record)?->offered]))
            ->schema([
                Select::make('answer')
                    ->label(fn () => __('Відповідь'))
                    ->options([OfferAnswer::Accepted->value => __('Погодився'), OfferAnswer::Declined->value => __('Відмовився')])
                    ->live()
                    ->required(),
                Select::make('replacement_id')
                    ->label(fn () => __('На який товар переводимо бронь'))
                    ->helperText(__('Бронь лишиться тією самою, але стане бронню цього товару: ціна, тариф і застава рахуються для нього заново, а речі, закріплені за старим товаром, відпускаються.'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => OrderFormPresenter::productOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => ($p = CatalogueProduct::query()->find($value)) ? OrderFormPresenter::productName($p) : null)
                    ->visible(fn (Get $get): bool => $get('answer') === OfferAnswer::Accepted->value)
                    ->required(fn (Get $get): bool => $get('answer') === OfferAnswer::Accepted->value),
                DatePicker::make('new_date_to')
                    ->label(fn () => __('Нова дата повернення (якщо інша)'))
                    ->native(false)
                    ->visible(fn (Get $get): bool => $get('answer') === OfferAnswer::Accepted->value),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                $offer = static::openOffer($record);
                try {
                    app(AnswerReplacement::class)(
                        $offer,
                        OfferAnswer::from($data['answer']),
                        auth()->user(),
                        empty($data['replacement_id']) ? null : CatalogueProduct::query()->findOrFail((int) $data['replacement_id']),
                        empty($data['replacement_id']) || empty($data['new_date_to']) ? null : Carbon::parse($data['new_date_to']),
                    );
                } catch (RefundRefused|BookingNotCancellable|ReplacementRefused|OrderEditRefused $e) {
                    Notification::make()->title(__('Не записано'))->body(OrderEditRefused::shown($e))->danger()->send();

                    return;
                }

                Notification::make()->title(__('Відповідь записано'))->success()->send();
            });
    }

    /**
     * P-183: money for a force majeure cancellation was given back. The amount is the manager's word;
     * this records a fact, it moves nothing.
     */
    public static function refundAction(): Action
    {
        return Action::make('refund')
            ->label(fn () => __('Гроші повернуто'))
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => RefundBooking::isOpenFor($record))
            ->authorize('refund')
            ->modalHeading(__('Записати повернення грошей'))
            ->modalDescription(__('Система нічого не повертає сама: тут записується, що гроші віддано клієнтові.'))
            ->schema([
                TextInput::make('amount')->label(fn () => __('Скільки повернуто, грн'))->numeric()->minValue(1)->step(1)->required(),
                Toggle::make('another_part')->label(fn () => __('Це ще одне повернення за цю бронь, а не повторне натискання')),
                Textarea::make('note')->label(fn () => __('Примітка'))->maxLength(RefundBooking::MAX_NOTE),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                try {
                    app(RefundBooking::class)($record, auth()->user(), (float) $data['amount'], $data['note'] ?? null, (bool) ($data['another_part'] ?? false));
                } catch (RefundRefused $e) {
                    Notification::make()->title(__('Не записано'))->body($e->translated())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Повернення записано'))->success()->send();
            });
    }

    /** P-183: what happened to the booking in words: the latest offer with the answer, the money returned. Needs the list query's columns. */
    public static function forceMajeureSentence(RentalBooking $booking): ?string
    {
        $parts = [];
        if ($booking->offer_text !== null) {
            $parts[] = __('Запропоновано:').' '.$booking->offer_text.match ($booking->offer_answer) {
                null => ' '.__('(без відповіді)'),
                OfferAnswer::Accepted->value => ' '.__('(погодився)'),
                default => ' '.__('(відмовився)'),
            };
        }
        if ($booking->refunded_total !== null) {
            $parts[] = __('Повернуто:').' '.number_format((float) $booking->refunded_total, 0, '.', ' ').' '.__('грн');
        }

        return $parts === [] ? null : implode('. ', $parts);
    }

    /** P-121: the open rows of a booking that are pinned, not issued, with their units loaded by the list query. */
    private static function pinnedUnits(RentalBooking $booking): Collection
    {
        return $booking->occupancies->filter(fn ($o) => $o->cause === OccupancyCause::Booking && $o->actual_from === null && $o->actual_to === null && $o->fleet_unit_id !== null)
            ->map(fn ($o) => $o->fleetUnit)->filter()->sortBy('inventory_no')->values();
    }

    /** P-121: the units issued under the booking and not yet closed by an inspection. */
    private static function issuedUnits(RentalBooking $booking): Collection
    {
        return $booking->occupancies->filter(fn ($o) => $o->cause === OccupancyCause::Booking && $o->actual_from !== null && $o->actual_to === null)
            ->map(fn ($o) => $o->fleetUnit)->filter()->sortBy('inventory_no')->values();
    }

    /** P-195: the units of the booking's rows that are on a road now (out or back), loaded by the list query. */
    private static function unitsOnTheRoad(RentalBooking $booking): Collection
    {
        return $booking->occupancies->filter(fn ($o) => in_array($o->cause, OccupancyCause::transit(), true) && $o->actual_to === null && $o->fleet_unit_id !== null)
            ->map(fn ($o) => $o->fleetUnit)->filter()->sortBy('inventory_no')->values();
    }

    /** P-195: the thing goes to the client by post. Offered while the booking is alive and not returned; nothing is refused but a unit already on a road. */
    public static function dispatchAction(): Action
    {
        return Action::make('dispatch')
            ->label(fn () => __('Відправити поштою'))
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => static::canIssueFrom($record->status) && $record->catalogue_product_id !== null)
            ->authorize('dispatchUnit')
            ->modalHeading(__('Відправити річ Новою Поштою'))
            ->modalDescription(__('Річ стане «у дорозі» й не пропонуватиметься нікому, доки хтось не підтвердить прибуття. Клієнт за дорогу не платить, строку в дороги нема.'))
            ->schema(fn (RentalBooking $record): array => [
                Select::make('unit_id')
                    ->label(fn () => __('Річ'))
                    ->options(FleetUnit::query()->where('catalogue_product_id', $record->catalogue_product_id)
                        ->whereNotExists(fn ($q) => $q->from('occupancies')->selectRaw('1')->whereColumn('occupancies.fleet_unit_id', 'fleet_units.id')
                            ->whereIn('occupancies.cause', array_map(fn (OccupancyCause $c) => $c->value, OccupancyCause::transit()))->whereNull('occupancies.actual_to'))
                        ->orderBy('inventory_no')->get()->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u).' — '.$u->status->label()])->all())
                    ->required(),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                try {
                    $unit = FleetUnit::query()->findOrFail($data['unit_id']);
                    app(DispatchUnit::class)($record, $unit, auth()->user());
                } catch (TransitRefused $e) {
                    Notification::make()->title(__('Не відправлено'))->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Відправлено: :unit', ['unit' => $unit->inventory_no]))->success()->send();
            });
    }

    /** P-195: the client handed the thing to the post on the way back. Offered for the units issued under the booking. */
    public static function sendBackAction(): Action
    {
        return Action::make('sendBack')
            ->label(fn () => __('Клієнт відправив назад'))
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => static::issuedUnits($record)->isNotEmpty())
            ->authorize('sendBack')
            ->modalHeading(__('Клієнт відправив річ назад поштою'))
            ->modalDescription(__('Річ стане «у дорозі» від клієнта до підтвердженого прибуття. Це ще не повернення: бронь прийме «Прийняти назад», а вільною річ стане після огляду.'))
            ->schema(fn (RentalBooking $record): array => [
                Select::make('unit_id')
                    ->label(fn () => __('Річ'))
                    ->options(static::issuedUnits($record)->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u)])->all())
                    ->required(),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                try {
                    $unit = FleetUnit::query()->findOrFail($data['unit_id']);
                    app(SendBackUnit::class)($record, $unit, auth()->user());
                } catch (TransitRefused $e) {
                    Notification::make()->title(__('Не записано'))->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Повертається поштою: :unit', ['unit' => $unit->inventory_no]))->success()->send();
            });
    }

    /** P-195: the only thing that ends a road. Offered where a unit of the booking is on one. */
    public static function confirmArrivalAction(): Action
    {
        return Action::make('confirmArrival')
            ->label(fn () => __('Річ прибула'))
            ->color('primary')
            ->visible(fn (RentalBooking $record): bool => static::unitsOnTheRoad($record)->isNotEmpty())
            ->authorize('confirmArrival')
            ->modalHeading(__('Підтвердити прибуття'))
            ->modalDescription(__('Дорога закриється з цього моменту. Бронь і стан речі не зміняться.'))
            ->schema(fn (RentalBooking $record): array => [
                Select::make('unit_id')
                    ->label(fn () => __('Яка річ прибула'))
                    ->options(static::unitsOnTheRoad($record)->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u)])->all())
                    ->required(),
            ])
            ->action(function (RentalBooking $record, array $data): void {
                $unit = FleetUnit::query()->findOrFail($data['unit_id']);
                app(ConfirmArrival::class)($unit, auth()->user());

                Notification::make()->title(__('Прибуло: :unit', ['unit' => $unit->inventory_no]))->success()->send();
            });
    }

    /**
     * P-121: set a concrete unit aside for the booking before issue. The button is there for every booking
     * that has a model; when nothing can be pinned the modal says why, in words, and has no submit.
     */
    public static function pinAction(): Action
    {
        return Action::make('pin')
            ->label(fn () => __('Закріпити річ'))
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => $record->catalogue_product_id !== null)
            ->authorize('pin')
            ->modalHeading(__('Закріпити річ за бронню'))
            ->modalSubmitAction(fn (RentalBooking $record) => app(PinReasons::class)->whyBookingTakesNone($record) !== null ? false : null)
            ->schema(function (RentalBooking $record): array {
                $reasons = app(PinReasons::class);
                if (($none = $reasons->whyBookingTakesNone($record)) !== null) {
                    return [Text::make($none)];
                }
                $found = $reasons->forBooking($record);
                $period = ShopTime::span($record->date_from, $record->date_to);

                $fields = [Text::make($found['free']->isEmpty()
                    ? __('Закріпити нічого: на :period немає готових вільних речей.', ['period' => $period])
                    : __('Вільних речей на :period: :count. Закріплена річ не видана: її тримають для цієї броні, а видають окремо.', ['period' => $period, 'count' => $found['free']->count()]))];
                if ($found['free']->isNotEmpty()) {
                    $fields[] = Select::make('unit_id')
                        ->label(fn () => __('Річ'))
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
                    Notification::make()->title(__('Не закріплено'))->body($none ?? __('Не обрано річ.'))->danger()->send();

                    return;
                }

                try {
                    $unit = FleetUnit::query()->findOrFail($data['unit_id']);
                    $event = app(PinUnit::class)($record, $unit, auth()->user());
                } catch (UnitNotPinnable $e) {
                    Notification::make()->title(__('Не закріплено'))->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title($event === null ? __(':unit уже закріплена за цією бронню', ['unit' => $unit->inventory_no]) : __('Закріплено: :unit', ['unit' => $unit->inventory_no]))->success()->send();
            });
    }

    /** P-121: take a pin off. Only a pin: an issued unit is named in the modal with why it cannot be taken off here. */
    public static function unpinAction(): Action
    {
        return Action::make('unpin')
            ->label(fn () => __('Зняти закріплення'))
            ->color('gray')
            ->visible(fn (RentalBooking $record): bool => $record->occupancies->contains(fn ($o) => $o->cause === OccupancyCause::Booking && $o->actual_to === null && $o->fleet_unit_id !== null))
            ->authorize('unpin')
            ->modalHeading(__('Зняти закріплення'))
            ->modalSubmitAction(fn (RentalBooking $record) => static::pinnedUnits($record)->isEmpty() ? false : null)
            ->schema(function (RentalBooking $record): array {
                $pinned = static::pinnedUnits($record);
                $fields = [];
                if ($pinned->isEmpty()) {
                    $fields[] = Text::make(__('Закріплених речей немає: зняти нічого.'));
                } else {
                    $fields[] = Select::make('unit_id')
                        ->label(fn () => __('Закріплена річ'))
                        ->options($pinned->mapWithKeys(fn (FleetUnit $u) => [$u->id => static::unitLabel($u)])->all())
                        ->required();
                }
                foreach (static::issuedUnits($record) as $unit) {
                    $fields[] = Text::make(__(':unit: видана, а не закріплена. Її не знімають, а приймають назад поверненням.', ['unit' => $unit->inventory_no]));
                }

                return $fields;
            })
            ->action(function (RentalBooking $record, array $data): void {
                if (! isset($data['unit_id'])) {
                    Notification::make()->title(__('Не знято'))->body(__('Закріплених речей немає: зняти нічого.'))->danger()->send();

                    return;
                }

                try {
                    $unit = FleetUnit::query()->findOrFail($data['unit_id']);
                    app(UnpinUnit::class)($record, $unit, auth()->user());
                } catch (UnitNotPinnable $e) {
                    Notification::make()->title(__('Не знято'))->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Закріплення знято: :unit', ['unit' => $unit->inventory_no]))->success()->send();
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
            // P-169: the reason of the latest cancellation rides on the list query, not on a query per row.
            ->selectSub(
                DB::table('rental_booking_events as cancelled_event')->select('cancelled_event.note')
                    ->whereColumn('cancelled_event.booking_id', 'rental_bookings.id')
                    ->where('cancelled_event.to_status', BookingStatus::Cancelled->value)
                    ->orderByDesc('cancelled_event.id')->limit(1),
                'cancel_reason',
            )
            // P-183: the latest offer, whether any is unanswered, and the money returned, on the list query too.
            ->selectSub(DB::table('rental_booking_offers as latest_offer')->select('latest_offer.offered')
                ->whereColumn('latest_offer.booking_id', 'rental_bookings.id')->orderByDesc('latest_offer.id')->limit(1), 'offer_text')
            ->selectSub(DB::table('rental_booking_offers as latest_offer')->select('latest_offer.answer')
                ->whereColumn('latest_offer.booking_id', 'rental_bookings.id')->orderByDesc('latest_offer.id')->limit(1), 'offer_answer')
            ->selectSub(DB::table('rental_booking_offers as open_offer')->selectRaw('count(*)')
                ->whereColumn('open_offer.booking_id', 'rental_bookings.id')->whereNull('open_offer.answer'), 'offers_open')
            ->selectSub(DB::table('rental_booking_refunds as refunded')->selectRaw('sum(refunded.amount)')
                ->whereColumn('refunded.booking_id', 'rental_bookings.id'), 'refunded_total')
            // P-196: what replacements took off the sum, from the journal; the refund button reads it without a query per row.
            ->selectSub(DB::table('rental_booking_price_changes as replaced')->selectRaw('sum(replaced.was_total - replaced.now_total)')
                ->whereColumn('replaced.booking_id', 'rental_bookings.id')->where('replaced.reason', 'replacement'), 'replacement_reduced')
            // P-214: the oldest planned end among the booking's overdue rows, by the one definition of "overdue"; the words in the row read it.
            ->selectSub(Overdue::constrain(DB::table('occupancies as overdue_occ')->selectRaw('min(overdue_occ.planned_to)')
                ->whereColumn('overdue_occ.booking_id', 'rental_bookings.id')
                ->where('overdue_occ.cause', OccupancyCause::Booking->value), 'overdue_occ'), 'overdue_since')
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

        $positions = __('позицій у замовленні: :count', ['count' => $booking->order_positions]);
        // P-106: the second number only when the status filter hides some of the order.
        if ((int) $booking->order_positions_shown !== (int) $booking->order_positions) {
            $positions .= __(', показано: :count', ['count' => $booking->order_positions_shown]);
        }

        return "{$number} · ".($from === $to ? $from : "{$from} – {$to}")." · {$positions}";
    }

    /** P-214: a booking is late when it is issued and one of its rows is overdue. A returned one waiting for inspection is not: the client has handed it back. */
    private static function whereOverdue(Builder $query): Builder
    {
        return $query->where('rental_bookings.status', BookingStatus::Issued->value)
            ->whereExists(fn ($q) => Overdue::constrain($q->from('occupancies as late')->selectRaw('1')
                ->whereColumn('late.booking_id', 'rental_bookings.id')
                ->where('late.cause', OccupancyCause::Booking->value), 'late'));
    }

    /** P-214: the words in the row. Null unless the booking is late; read from the list query, no query per row. */
    public static function overdueSentence(RentalBooking $booking): ?string
    {
        if ($booking->status !== BookingStatus::Issued || ($booking->overdue_since ?? null) === null) {
            return null;
        }

        return __('Прострочено на :days. Клієнт зазвичай продовжує: «Ще» → «Продовжити».', ['days' => Overdue::daysWords(Overdue::daysSince($booking->overdue_since))]);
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
                    ->label(fn () => __('Замовлення'))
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
                    ->label(fn () => __('Статус'))
                    ->options(BookingStatusLabel::options())
                    ->default(BookingStatus::Issued->value),
                // P-214: three quick cuts. Each only narrows what is shown (the status filter still applies); off, they change nothing.
                Filter::make('issue_today')
                    ->label(fn () => __('Сьогодні видати'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query
                        ->whereIn('rental_bookings.status', array_map(fn (BookingStatus $s) => $s->value, array_filter(BookingStatus::cases(), fn (BookingStatus $s) => static::canIssueFrom($s) && $s !== BookingStatus::Issued)))
                        ->whereDate('rental_bookings.date_from', Overdue::today())),
                Filter::make('return_today')
                    ->label(fn () => __('Сьогодні повернути'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query
                        ->where('rental_bookings.status', BookingStatus::Issued->value)
                        ->whereDate('rental_bookings.date_to', Overdue::today())),
                Filter::make('overdue')
                    ->label(fn () => __('Прострочено'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => static::whereOverdue($query)),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->columns([
                TextColumn::make('id')->label(fn () => __('Бронь'))->sortable()
                    ->extraCellAttributes(fn (RentalBooking $record): array => [
                        'wire:click' => "mountAction('history', { booking: {$record->id} })",
                        'title' => __('Що з нею було? Натисніть, щоб побачити історію'),
                        'style' => 'cursor: pointer;',
                    ]),
                TextColumn::make('order')
                    ->toggleable()
                    ->label(fn () => __('Замовлення'))
                    ->state(fn (RentalBooking $record): string => static::orderNumber($record) ?? "id {$record->order_id}"),
                TextColumn::make('product')
                    ->toggleable()
                    ->label(fn () => __('Модель'))
                    ->extraCellAttributes(['class' => 'adm-iss-flow'])
                    ->state(fn (RentalBooking $record): string => $record->product ? FleetUnitResource::productName($record->product) : __('без моделі')),
                TextColumn::make('quantity')
                    ->toggleable()->label(fn () => __('Кількість')),
                TextColumn::make('date_from')
                    ->toggleable()->label(fn () => __('Від'))->sortable()
                    ->placeholder(__('як у замовлення'))
                    ->state(fn (RentalBooking $record): ?string => static::hasOwnPeriod($record) ? static::formatDate($record->date_from) : null),
                TextColumn::make('date_to')
                    ->toggleable()->label(fn () => __('До'))->sortable()
                    ->placeholder(__('як у замовлення'))
                    ->state(fn (RentalBooking $record): ?string => static::hasOwnPeriod($record) ? static::formatDate($record->date_to) : null),
                TextColumn::make('status')
                    ->toggleable()->label(fn () => __('Статус'))->badge()
                    ->extraCellAttributes(['class' => 'adm-iss-flow'])
                    ->formatStateUsing(fn (BookingStatus $state): string => BookingStatusLabel::label($state))
                    ->color(fn (BookingStatus $state): ?string => BookingStatusLabel::color($state))
                    ->icon(fn (BookingStatus $state): ?string => BookingStatusLabel::icon($state))
                    // P-214: the days late are said in words under the badge, not in a colour and not in a column of their own (P-189).
                    ->description(fn (RentalBooking $record): ?string => static::overdueSentence($record)),
                TextColumn::make('cancel_reason')
                    ->toggleable()
                    ->label(fn () => __('Причина скасування'))
                    ->wrapHeader()->wrap()->extraHeaderAttributes(['class' => 'adm-iss-rare adm-iss-rare-head'])->extraCellAttributes(['class' => 'adm-iss-rare'])
                    ->placeholder('—')
                    ->state(fn (RentalBooking $record): ?string => $record->status === BookingStatus::Cancelled
                        ? trim(($record->cancellation_kind === null ? '' : $record->cancellation_kind->label().'. ').$record->cancel_reason)
                        : null),
                TextColumn::make('replacement')
                    ->toggleable()
                    ->label(fn () => __('Заміна й гроші'))
                    ->wrapHeader()->wrap()->extraHeaderAttributes(['class' => 'adm-iss-rare adm-iss-rare-head'])->extraCellAttributes(['class' => 'adm-iss-rare'])
                    ->placeholder('—')
                    ->state(fn (RentalBooking $record): ?string => static::forceMajeureSentence($record)),
                TextColumn::make('units')
                    ->toggleable()
                    ->label(fn () => __('Видані одиниці'))
                    ->extraCellAttributes(fn (RentalBooking $record): array => static::canCancelIssue($record) ? [
                        'wire:click' => "mountAction('cancelIssue', { booking: {$record->id} })",
                        'title' => __('Помилкова видача? Натисніть, щоб скасувати'),
                        'style' => 'cursor: pointer;',
                    ] : [])
                    ->placeholder(__('ще не видано'))
                    ->state(function (RentalBooking $record): ?string {
                        // P-195: a unit of the booking on a road is said in the same cell, not in a column of its own (P-189: the row fits).
                        $road = static::unitsOnTheRoad($record)->pluck('id')->all();
                        $names = $record->occupancies->filter(fn ($o) => $o->cause === OccupancyCause::Booking && $o->actual_from !== null)->pluck('fleetUnit')->filter()
                            ->merge(static::unitsOnTheRoad($record))->unique('id')->sortBy('inventory_no')
                            ->map(fn (FleetUnit $u) => $u->inventory_no.(in_array($u->id, $road, true) ? ' '.__('(у дорозі)') : ''));

                        return $names->implode(', ') ?: null;
                    }),
                TextColumn::make('pinned')
                    ->toggleable()
                    ->label(fn () => __('Закріплено, не видано'))
                    ->placeholder(__('нічого не закріплено'))
                    ->state(fn (RentalBooking $record): ?string => static::pinnedUnits($record)->map(fn (FleetUnit $u) => __('П').' '.$u->inventory_no)->implode(', ') ?: null),
            ])
            // P-189: issue and receive stay in the row, they are the daily work and never show together;
            // the other seven live under one "Ще" button. No action was removed, only grouped.
            ->recordActions([
                static::issueAction(),
                static::receiveAction(),
                ActionGroup::make([
                    static::dispatchAction(),
                    static::sendBackAction(),
                    static::confirmArrivalAction(),
                    static::extendAction(),
                    static::pinAction(),
                    static::unpinAction(),
                    static::offerAction(),
                    static::answerAction(),
                    static::cancelAction(),
                    static::refundAction(),
                ])->label(fn () => __('Ще'))->icon(Heroicon::EllipsisVertical)->button()->color('gray')->size('sm'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListBookingIssuance::route('/')];
    }
}
