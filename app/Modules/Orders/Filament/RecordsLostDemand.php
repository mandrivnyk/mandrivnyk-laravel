<?php

namespace App\Modules\Orders\Filament;

use App\Modules\Rental\Availability\LostDemand;
use App\Modules\Rental\Models\CatalogueProduct;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Throwable;

/**
 * P-194 / ADR 0010 item 5: the order form shows a collision and offers a button next to it; the
 * press is the only thing that writes a lost-demand row ({@see LostDemand}). Nothing in the
 * rendering calls this. The page remembers the requests it has already written down, so a
 * double click on the same request is one row; another request (other dates, other quantity,
 * other model) is offered again and is another row. That memory is this screen's, not a folding
 * rule of the record.
 */
trait RecordsLostDemand
{
    /** @var list<string> keys of {@see OrderFormPresenter::lostKey()} written down on this page */
    public array $lostDemandRecorded = [];

    public function recordLostDemand(int $productId, string $from, string $to, int $quantity): void
    {
        $actorId = auth()->id();
        $product = CatalogueProduct::query()->find($productId);
        try {
            $fromDate = CarbonImmutable::parse($from)->startOfDay();
            $toDate = CarbonImmutable::parse($to)->startOfDay();
        } catch (Throwable) {
            return;
        }
        if ($actorId === null || $product === null || $quantity < 1 || $toDate->lt($fromDate)) {
            return;
        }

        $key = OrderFormPresenter::lostKey($productId, $fromDate->toDateString(), $toDate->toDateString(), $quantity);
        if (in_array($key, $this->lostDemandRecorded, true)) {
            return;
        }

        $exceptOrderId = $this instanceof EditRecord ? (int) $this->getRecord()->getKey() : null;
        (new LostDemand)->record((int) $actorId, $product, $fromDate, $toDate, $quantity, $exceptOrderId);
        $this->lostDemandRecorded[] = $key;

        Notification::make()->title(__('Записано як втрачений попит'))->success()->send();
    }
}
