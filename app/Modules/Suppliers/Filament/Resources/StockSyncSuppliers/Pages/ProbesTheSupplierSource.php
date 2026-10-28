<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\PriceListFetcher;
use Filament\Notifications\Notification;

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

    /**
     * P-530: and it ANSWERS OUT LOUD. Both buttons come through here - the English "Test connection" inside the
     * source block and "Перевірити джерело" in the footer - so neither can stay silent: the line beside the first
     * one is several blocks above the second, and at 1.3 s the spinner explains nothing. The sentence is the same
     * one the line says ({@see StockSyncSupplierResource::probeSentence()}), green on a file read and red on a
     * refusal, which is how this screen already speaks («Пароль стерто», «Профіль видалено.»).
     */
    protected function probeStored(StockSyncSupplier $supplier): array
    {
        $probe = PriceListFetcher::probe($supplier->refresh());

        $said = Notification::make()->title(StockSyncSupplierResource::probeSentence($probe));
        ($probe['ok'] ? $said->success() : $said->danger())->send();

        return $probe;
    }
}
