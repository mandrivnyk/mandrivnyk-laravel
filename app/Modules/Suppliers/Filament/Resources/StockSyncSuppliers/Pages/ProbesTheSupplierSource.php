<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\PriceListFetcher;

/**
 * P-520: "Перевірити джерело" - the legacy's `supplierProbe` button. The profile is SAVED first (the legacy's own
 * order: the probe reads the stored profile, so an unsaved form would test what is not there), then the file is
 * fetched with the stored settings and opened; the answer is a sentence next to the button.
 *
 * What the answer can say is P-487's: {@see PriceListFetcher::probe()} returns a reason that names its cause and
 * never carries a url with credentials, a login or a password (that is the point of FetchReason). The result is
 * kept in a public property, i.e. it travels to the browser - which is why nothing in it may be a secret.
 */
trait ProbesTheSupplierSource
{
    /** @var array{ok: bool, reason: string, message: string, name: string, size: int, sheets: list<string>}|null */
    public ?array $probeResult = null;

    /** Saves the form, then checks the source. The edit page saves in place; the create page creates and moves on. */
    abstract public function probeSource(): void;

    protected function probeStored(StockSyncSupplier $supplier): array
    {
        return PriceListFetcher::probe($supplier->refresh());
    }
}
