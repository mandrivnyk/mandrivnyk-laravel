<?php

namespace App\Modules\Rental\Filament;

use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Actions\ReturnDeposit;
use App\Modules\Rental\Actions\ReturnWholeDeposit;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Actions\TakeOrderDeposit;
use App\Modules\Rental\Actions\WithholdDeposit;
use App\Modules\Rental\Deposit\DepositTaking;
use App\Modules\Rental\Deposit\DepositWords;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalShopSetting;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * P-168: Filament wiring of the three deposit actions. The writes, the actor and the refusals are
 * the actions' own ({@see TakeDeposit}, {@see ReturnDeposit}, {@see WithholdDeposit}); nothing is
 * decided here. The actor is the signed-in user, never a form field. A deposit is found from
 * `$arguments['deposit']` (an id that came from the browser), and the role is checked here as well
 * as in the template.
 */
final class DepositActions
{
    /** @param Closure(): ?Order $order the order the page shows, read fresh */
    public static function take(Closure $order, Closure $after): Action
    {
        return Action::make('takeDeposit')
            ->label(fn () => __('Узяти заставу'))
            ->modalHeading(__('Узяти заставу'))
            ->modalSubmitActionLabel(__('Узяти'))
            ->schema(fn (): array => [
                Select::make('kind')->label(fn () => __('Що лишив клієнт'))
                    ->options(DepositTaking::options())
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set) use ($order): void {
                        // P-270: the rule proposes the sum of the CHOICE: with a document the share it leaves, else the full one.
                        $taking = DepositTaking::tryFrom((string) $state);
                        $o = $order();
                        if ($taking !== null && $o !== null) {
                            $set('amount', (new TakeDeposit)->expectedFor($o->load('items.rentalBooking', 'deposits'), $taking->withDocument()));
                        }
                    })
                    ->required(),
                TextInput::make('amount')->label(fn () => __('Скільки взято, грн'))
                    ->numeric()->minValue(0.01)
                    ->default(fn (): ?float => ($o = $order()) === null ? null : (new TakeDeposit)->expectedFor($o->load('items.rentalBooking', 'deposits'), false))
                    ->helperText(__('Очікується за правилом для цього вибору; запишіть те, що справді взято.'))
                    ->visible(fn (Get $get): bool => DepositTaking::tryFrom((string) $get('kind')) !== null)
                    ->required(),
                TextInput::make('document_kind')->label(fn () => __('Який документ'))
                    ->maxLength(64)
                    ->datalist(fn (): array => ($o = $order()) !== null && $o->deposit_documents ? array_values((array) $o->deposit_documents) : RentalShopSetting::current()->depositRule()->documents)
                    ->helperText(__('Лише вид. Номер документа не записується.'))
                    ->visible(fn (Get $get): bool => DepositTaking::tryFrom((string) $get('kind'))?->withDocument() === true)
                    ->required(fn (Get $get): bool => DepositTaking::tryFrom((string) $get('kind'))?->withDocument() === true),
            ])
            ->action(function (array $data) use ($order, $after): void {
                $o = $order();
                if ($o === null) {
                    Notification::make()->danger()->title(__('Замовлення не знайдено'))->send();

                    return;
                }
                // P-238: not the only door today (the page re-checks the same role on each request); this is the one that applies when `update` parts from `viewAny`. OrderActionsAskThePolicyTest.
                Gate::authorize('update', $o);

                try {
                    (new TakeOrderDeposit)($o, DepositTaking::from($data['kind']), auth()->user(),
                        isset($data['amount']) && $data['amount'] !== '' ? (float) $data['amount'] : null,
                        $data['document_kind'] ?? null);
                } catch (DepositRefused $e) {
                    Notification::make()->danger()->title(__('Заставу не взято'))->body($e->translated())->persistent()->send();

                    return;
                }
                $after();
                Notification::make()->success()->title(__('Заставу взято'))->send();
            });
    }

    /** P-270: every part still on hand goes back in one press; a part to be kept goes through "Утримати" first. */
    public static function returnAll(Closure $order, Closure $after): Action
    {
        return Action::make('returnAllDeposits')
            ->label(fn () => __('Повернути всю заставу'))
            ->requiresConfirmation()
            ->modalHeading(__('Повернути всю заставу'))
            ->modalDescription(function () use ($order): string {
                $held = ($o = $order()) === null ? collect() : $o->deposits()->where('status', DepositStatus::Held->value)->orderBy('id')->get();

                return ($held->isEmpty() ? __('На руках нічого немає.') : __('Повертається все, що на руках: :what.', ['what' => $held->map(fn (Deposit $d): string => DepositWords::what($d))->implode(', ')]))
                    .' '.__('Якщо щось утримано — закрийте цю частину кнопкою «Утримати».');
            })
            ->modalSubmitActionLabel(__('Повернути все'))
            ->action(function () use ($order, $after): void {
                $o = $order();
                if ($o === null) {
                    Notification::make()->danger()->title(__('Замовлення не знайдено'))->send();

                    return;
                }
                Gate::authorize('update', $o);

                try {
                    (new ReturnWholeDeposit)($o, auth()->user());
                } catch (DepositRefused $e) {
                    Notification::make()->danger()->title(__('Заставу не повернуто'))->body($e->translated())->persistent()->send();

                    return;
                }
                $after();
                Notification::make()->success()->title(__('Заставу повернуто'))->send();
            });
    }

    public static function return(Closure $after): Action
    {
        return Action::make('returnDeposit')
            ->label(fn () => __('Повернути'))
            ->requiresConfirmation()
            ->modalHeading(__('Повернути заставу повністю'))
            ->modalDescription(fn (array $arguments, ?Model $record): string => ($d = self::find($arguments, $record)) === null ? '' : __(':what. Повертається все; якщо щось утримано — закрийте кнопкою «Утримати».', ['what' => DepositWords::what($d)]))
            ->modalSubmitActionLabel(__('Повернути'))
            ->action(function (array $arguments, ?Model $record) use ($after): void {
                $deposit = self::find($arguments, $record);
                if ($deposit === null) {
                    Notification::make()->danger()->title(__('Заставу не знайдено'))->send();

                    return;
                }
                // P-238: not the only door today (the page re-checks the same role on each request); this is the one that applies when `update` parts from `viewAny`. OrderActionsAskThePolicyTest.
                Gate::authorize('update', $deposit);

                try {
                    (new ReturnDeposit)($deposit, auth()->user());
                } catch (DepositRefused $e) {
                    Notification::make()->danger()->title(__('Заставу не повернуто'))->body($e->translated())->persistent()->send();

                    return;
                }
                $after();
                Notification::make()->success()->title(__('Заставу повернуто'))->send();
            });
    }

    public static function withhold(Closure $after): Action
    {
        return Action::make('withholdDeposit')
            ->label(fn () => __('Утримати'))
            ->color('danger')
            ->modalHeading(__('Утримати заставу повністю або частково'))
            ->modalDescription(fn (array $arguments, ?Model $record): string => ($d = self::find($arguments, $record)) === null ? '' : __(':what. Скажіть, скільки повертається, за що утримано і за якою річчю.', ['what' => DepositWords::what($d)]))
            ->modalSubmitActionLabel(__('Утримати'))
            ->schema([
                TextInput::make('returned_amount')->label(fn () => __('Скільки повертається, грн'))
                    ->numeric()->minValue(0)->default(0)->required()
                    ->helperText(__('0 — утримується вся застава.')),
                Textarea::make('reason')->label(fn () => __('За що утримано'))->rows(3)->required()->maxLength(WithholdDeposit::MAX_REASON),
                Select::make('unit_id')->label(fn () => __('За якою річчю'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => FleetUnit::query()->with('product')
                        ->where('inventory_no', 'like', '%'.addcslashes($search, '%_\\').'%')->orderBy('inventory_no')->limit(30)->get()
                        ->mapWithKeys(fn (FleetUnit $u): array => [$u->getKey() => $u->inventory_no.' ('.$u->product?->slug.')'])->all())
                    ->getOptionLabelUsing(fn ($value): ?string => ($u = FleetUnit::query()->with('product')->find($value)) ? $u->inventory_no.' ('.$u->product?->slug.')' : null)
                    ->required(),
            ])
            ->action(function (array $arguments, array $data, ?Model $record) use ($after): void {
                $deposit = self::find($arguments, $record);
                if ($deposit === null) {
                    Notification::make()->danger()->title(__('Заставу не знайдено'))->send();

                    return;
                }
                // P-238: not the only door today (the page re-checks the same role on each request); this is the one that applies when `update` parts from `viewAny`. OrderActionsAskThePolicyTest.
                Gate::authorize('update', $deposit);

                try {
                    (new WithholdDeposit)($deposit, auth()->user(), (float) $data['returned_amount'], $data['reason'] ?? null, FleetUnit::query()->find($data['unit_id'] ?? null));
                } catch (DepositRefused $e) {
                    Notification::make()->danger()->title(__('Заставу не утримано'))->body($e->translated())->persistent()->send();

                    return;
                }
                $after();
                Notification::make()->success()->title(__('Заставу закрито з утриманням'))->send();
            });
    }

    /** A row of the list hands over its own deposit; the order's card passes the id in the arguments. */
    private static function find(array $arguments, ?Model $record = null): ?Deposit
    {
        if ($record instanceof Deposit) {
            return $record;
        }
        $id = $arguments['deposit'] ?? null;

        return is_numeric($id) ? Deposit::query()->find((int) $id) : null;
    }
}
