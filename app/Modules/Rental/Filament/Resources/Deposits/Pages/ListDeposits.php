<?php

namespace App\Modules\Rental\Filament\Resources\Deposits\Pages;

use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Filament\Resources\Deposits\DepositResource;
use App\Modules\Rental\Models\Deposit;
use Filament\Resources\Pages\ListRecords;

/**
 * P-168: the screen ADR 0015 asks for. The subheading is the answer to "how much is on hand":
 * it counts every deposit with status `held`, whatever the table's filter shows.
 */
class ListDeposits extends ListRecords
{
    protected static string $resource = DepositResource::class;

    public function getSubheading(): string
    {
        $held = Deposit::query()->where('status', DepositStatus::Held->value);
        $documents = (clone $held)->where('kind', DepositKind::Document->value)->count();
        $money = (clone $held)->where('kind', '!=', DepositKind::Document->value);

        return __('На руках: :amount (:count шт.), документів: :documents.', ['amount' => OrderCardPresenter::money((float) $money->sum('held_amount')), 'count' => $money->count(), 'documents' => $documents]);
    }
}
